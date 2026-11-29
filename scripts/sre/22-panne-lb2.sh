#!/usr/bin/env bash
# 22-panne-lb2.sh — Panne de lb2 (Keepalived arrêté) pendant un test de charge
# Crée : results/sre/lb2-failure-<STAMP>/
#
# Stratégie pour mettre la VIP sur lb2 :
#   1. Arrêter Keepalived sur lb1  → lb2 prend la VIP automatiquement (VRRP)
#   2. Laisser lb1 Keepalived ARRÊTÉ pendant toute la session
#   3. Pendant le test : arrêter lb2 Keepalived → plus personne n'a la VIP (panne)
#      Aussitôt : redémarrer lb1 Keepalived → lb1 reprend la VIP (reprise)
#   4. À la fin de chaque run : remettre lb2 en MASTER
#      (arrêter lb1, lb2 reprend, redémarrer lb1 en BACKUP)
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"

HA_URL="${HA_URL:-https://192.168.122.100}"
K6_PID=''
PROBE_PID=''
FAULT_APPLIED=0
LB1_STOPPED=0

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
    # Remettre lb2 en état si panne active
    if (( FAULT_APPLIED )); then
        echo "[$(date -Is)] ROLLBACK : redémarrage Keepalived sur lb2"
        ansible_service lb2 keepalived started || true
        FAULT_APPLIED=0
    fi
    # Remettre lb1 en état si on l'avait arrêté
    if (( LB1_STOPPED )); then
        echo "[$(date -Is)] ROLLBACK : redémarrage Keepalived sur lb1"
        ansible_service lb1 keepalived started || true
        LB1_STOPPED=0
    fi
    [[ -n "$PROBE_PID" ]] && { kill "$PROBE_PID" 2>/dev/null || true; wait "$PROBE_PID" 2>/dev/null || true; }
    [[ -n "$K6_PID"   ]] && { kill -0 "$K6_PID" 2>/dev/null && wait "$K6_PID" || true; }
    exit "$rc"
}
trap restore EXIT INT TERM

echo '╔══════════════════════════════════════════════════════╗'
echo '║  SCÉNARIO 22 — Panne équilibreur lb2 (Keepalived)    ║'
echo '╚══════════════════════════════════════════════════════╝'
echo "URL : $HA_URL"
echo 'PRÉREQUIS : VMs HA actives, baseline arrêtée.'
echo ''
echo 'Ce script transfère automatiquement la VIP sur lb2 avant chaque run.'
echo 'Méthode : lb1 Keepalived arrêté → lb2 prend la VIP → test → panne lb2'
echo '          → lb1 Keepalived redémarré → lb1 reprend la VIP.'
echo ''
read -r -p 'Tapez PANNE-LB2 pour confirmer 3 runs : ' confirm
[[ "$confirm" == PANNE-LB2 ]] || { echo 'Annulé.'; exit 1; }

mk_session_dir "lb2-failure"

for run in 1 2 3; do
    echo ""
    echo "── Run $run/3 ────────────────────────────────────────────"

    # ── Étape 1 : transférer la VIP sur lb2 ──────────────────────
    echo "[$(date -Is)] ⚙️  Transfert VIP vers lb2 : arrêt Keepalived sur lb1..."
    ansible_service lb1 keepalived stopped
    LB1_STOPPED=1

    echo "[$(date -Is)] ⏳ Attente que lb2 prenne la VIP (max 10 s)..."
    vip_ok=0
    for i in $(seq 1 20); do
        if ansible lb2 -i "$INVENTORY" -b -m ansible.builtin.shell \
            -a "ip -4 addr show | grep -q '192.168.122.100'" -o 2>/dev/null; then
            vip_ok=1
            break
        fi
        sleep 0.5
    done
    if (( ! vip_ok )); then
        echo "[$(date -Is)] ERREUR : lb2 n'a pas pris la VIP après 10 s." >&2
        exit 1
    fi
    echo "[$(date -Is)] ✅ VIP confirmée sur lb2 — démarrage du test."

    # ── Étape 2 : lancer sonde + k6 ──────────────────────────────
    probe_loop &
    PROBE_PID=$!

    BASE_URL="$HA_URL" k6 run \
        --out "json=${RESULTS}/lb2-failure-run${run}.jsonl" \
        --summary-export "${RESULTS}/lb2-failure-run${run}-summary.json" \
        "$K6_SCRIPT" &
    K6_PID=$!

    # Attendre le régime de croisière
    sleep 58

    # ── Étape 3 : injecter la panne sur lb2 ──────────────────────
    echo "[$(date -Is)] ⚡ PANNE : arrêt Keepalived sur lb2 (run $run)"
    printf '%s panne\n' "$(date -Is)" >> "${RESULTS}/events-run${run}.log"
    FAULT_APPLIED=1
    ansible_service lb2 keepalived stopped

    # Redémarrer lb1 immédiatement pour reprendre la VIP
    echo "[$(date -Is)] ▶  Redémarrage Keepalived sur lb1 (reprise VIP)..."
    ansible_service lb1 keepalived started
    LB1_STOPPED=0

    sleep 12

    # ── Étape 4 : restaurer lb2 ───────────────────────────────────
    echo "[$(date -Is)] ✅ REPRISE : redémarrage Keepalived sur lb2 (run $run)"
    printf '%s reprise\n' "$(date -Is)" >> "${RESULTS}/events-run${run}.log"
    ansible_service lb2 keepalived started
    FAULT_APPLIED=0

    # Attendre la fin de k6
    k6_rc=0
    wait "$K6_PID" || k6_rc=$?
    K6_PID=''
    (( k6_rc == 99 )) && echo "k6 run $run : seuil dépassé (code 99) — résultats conservés." \
        || (( k6_rc == 0 )) || { echo "ERREUR k6 run $run code $k6_rc" >&2; exit "$k6_rc"; }

    kill "$PROBE_PID" 2>/dev/null || true
    wait "$PROBE_PID" 2>/dev/null || true
    PROBE_PID=''

    # ── Étape 5 : re-transférer la VIP sur lb2 pour le run suivant
    if (( run < 3 )); then
        echo "[$(date -Is)] ⚙️  Préparation run suivant : re-transfert VIP vers lb2..."
        ansible_service lb1 keepalived stopped
        LB1_STOPPED=1
        sleep 5
    fi
done

# S'assurer que lb1 est bien redémarré à la fin
if (( LB1_STOPPED )); then
    ansible_service lb1 keepalived started
    LB1_STOPPED=0
fi

run_analyse
print_summary

echo "[$(date -Is)] ✅ Session lb2-failure terminée : $SESSION_DIR"
