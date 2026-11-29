#!/usr/bin/env bash
# 21-panne-lb1.sh — Panne de lb1 (Keepalived arrêté) pendant un test de charge
# Crée : results/sre/lb1-failure-<STAMP>/
# La VIP doit être sur lb1 au départ (MASTER VRRP).
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"

HA_URL="${HA_URL:-https://192.168.122.100}"
K6_PID=''
PROBE_PID=''
FAULT_APPLIED=0

probe_loop() {
    while true; do
        status="$(curl -k -sS -o /dev/null -w '%{http_code}' \
            --connect-timeout 1 --max-time 1 "$HA_URL/healthz" 2>/dev/null || true)"
        [[ "$status" =~ ^[0-9]{3}$ ]] || status=000
        printf '%s %s\n' "$(date -Is)" "$status" >> "${RESULTS}/probe.log"
        sleep 0.25
    done
}

restore() {
    local rc=$?
    trap - EXIT INT TERM
    if (( FAULT_APPLIED )); then
        echo "[$(date -Is)] ROLLBACK : redémarrage Keepalived sur lb1"
        ansible_service lb1 keepalived started \
            || echo 'ALERTE : lancer manuellement : ansible lb1 -m service -a "name=keepalived state=started" -b' >&2
        FAULT_APPLIED=0
    fi
    [[ -n "$PROBE_PID" ]] && { kill "$PROBE_PID" 2>/dev/null || true; wait "$PROBE_PID" 2>/dev/null || true; }
    [[ -n "$K6_PID"   ]] && { kill -0 "$K6_PID" 2>/dev/null && wait "$K6_PID" || true; }
    exit "$rc"
}
trap restore EXIT INT TERM

echo '╔══════════════════════════════════════════════════════╗'
echo '║  SCÉNARIO 21 — Panne équilibreur lb1 (Keepalived)    ║'
echo '╚══════════════════════════════════════════════════════╝'
echo "URL : $HA_URL"
echo 'PRÉREQUIS : la VIP est sur lb1 (MASTER) ; lb2 sain ; VMs HA actives.'
echo 'Méthode : Keepalived arrêté sur lb1 après 58 s — VIP bascule sur lb2 via VRRP.'
echo ''
read -r -p 'Tapez PANNE-LB1 pour confirmer 3 runs : ' confirm
[[ "$confirm" == PANNE-LB1 ]] || { echo 'Annulé.'; exit 1; }

mk_session_dir "lb1-failure"

for run in 1 2 3; do
    echo ""
    echo "── Run $run/3 ────────────────────────────────────────────"

    # Vérifier que la VIP est bien sur lb1 avant chaque run
    echo "[$(date -Is)] Vérification : VIP sur lb1..."
    ansible lb1 -i "$INVENTORY" -b -m ansible.builtin.shell \
        -a "ip -4 addr show | grep -q '192.168.122.100'" -o \
        || { echo "ERREUR : la VIP n'est pas sur lb1. Attendre la reconvergence VRRP ou relancer."; exit 1; }

    probe_loop &
    PROBE_PID=$!

    BASE_URL="$HA_URL" k6 run \
        --out "json=${RESULTS}/lb1-failure-run${run}.jsonl" \
        --summary-export "${RESULTS}/lb1-failure-run${run}-summary.json" \
        "$K6_SCRIPT" &
    K6_PID=$!

    sleep 58

    echo "[$(date -Is)] ⚡ PANNE : arrêt Keepalived sur lb1 (run $run)"
    printf '%s panne\n' "$(date -Is)" >> "${RESULTS}/events-run${run}.log"
    FAULT_APPLIED=1
    ansible_service lb1 keepalived stopped

    sleep 12

    echo "[$(date -Is)] ✅ REPRISE : démarrage Keepalived sur lb1 (run $run)"
    printf '%s reprise\n' "$(date -Is)" >> "${RESULTS}/events-run${run}.log"
    ansible_service lb1 keepalived started
    FAULT_APPLIED=0

    k6_rc=0
    wait "$K6_PID" || k6_rc=$?
    K6_PID=''
    (( k6_rc == 99 )) && echo "k6 run $run : seuil dépassé (code 99) — résultats conservés." \
        || (( k6_rc == 0 )) || { echo "ERREUR k6 run $run code $k6_rc" >&2; exit "$k6_rc"; }

    kill "$PROBE_PID" 2>/dev/null || true
    wait "$PROBE_PID" 2>/dev/null || true
    PROBE_PID=''

    # Laisser VRRP reconverger vers lb1 (MASTER) avant le run suivant
    echo "[$(date -Is)] Attente reconvergence VRRP (10 s)..."
    sleep 10
done

run_analyse
print_summary

echo "[$(date -Is)] ✅ Session lb1-failure terminée : $SESSION_DIR"
