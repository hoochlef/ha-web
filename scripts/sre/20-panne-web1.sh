#!/usr/bin/env bash
# 20-panne-web1.sh — Panne du serveur web1 (nginx arrêté) pendant un test de charge
# Crée : results/sre/web1-failure-<STAMP>/
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"

HA_URL="${HA_URL:-https://192.168.122.100}"
K6_PID=''
PROBE_PID=''
FAULT_APPLIED=0

# ── Sonde de disponibilité (toutes les 250 ms) ────────────────────────────────
probe_loop() {
    while true; do
        status="$(curl -k -sS -o /dev/null -w '%{http_code}' \
            --connect-timeout 1 --max-time 1 "$HA_URL/healthz" 2>/dev/null || true)"
        [[ "$status" =~ ^[0-9]{3}$ ]] || status=000
        printf '%s %s\n' "$(date -Is)" "$status" >> "${RESULTS}/probe.log"
        sleep 0.25
    done
}

# ── Restauration automatique (EXIT / CTRL-C) ──────────────────────────────────
restore() {
    local rc=$?
    trap - EXIT INT TERM
    if (( FAULT_APPLIED )); then
        echo "[$(date -Is)] ROLLBACK : redémarrage nginx sur web1"
        ansible_service web1 nginx started \
            || echo 'ALERTE : lancer manuellement : ansible web1 -m service -a "name=nginx state=started" -b' >&2
        FAULT_APPLIED=0
    fi
    [[ -n "$PROBE_PID" ]] && { kill "$PROBE_PID" 2>/dev/null || true; wait "$PROBE_PID" 2>/dev/null || true; }
    [[ -n "$K6_PID"   ]] && { kill -0 "$K6_PID" 2>/dev/null && wait "$K6_PID" || true; }
    exit "$rc"
}
trap restore EXIT INT TERM

echo '╔══════════════════════════════════════════════════════╗'
echo '║  SCÉNARIO 20 — Panne serveur web1 (nginx)            ║'
echo '╚══════════════════════════════════════════════════════╝'
echo "URL : $HA_URL"
echo 'PRÉREQUIS : VMs HA actives, baseline arrêtée.'
echo 'Méthode : nginx arrêté sur web1 après 58 s de charge, redémarré après 12 s.'
echo ''
read -r -p 'Tapez PANNE-WEB1 pour confirmer 3 runs : ' confirm
[[ "$confirm" == PANNE-WEB1 ]] || { echo 'Annulé.'; exit 1; }

mk_session_dir "web1-failure"

for run in 1 2 3; do
    echo ""
    echo "── Run $run/3 ────────────────────────────────────────────"

    # Sonde en arrière-plan
    probe_loop &
    PROBE_PID=$!

    # k6 en arrière-plan
    BASE_URL="$HA_URL" k6 run \
        --out "json=${RESULTS}/web1-failure-run${run}.jsonl" \
        --summary-export "${RESULTS}/web1-failure-run${run}-summary.json" \
        "$K6_SCRIPT" &
    K6_PID=$!

    # Attendre le régime de croisière (rampe 20 s + 38 s de plateau = 58 s)
    sleep 58

    echo "[$(date -Is)] ⚡ PANNE : arrêt nginx sur web1 (run $run)"
    printf '%s panne\n' "$(date -Is)" >> "${RESULTS}/events-run${run}.log"
    FAULT_APPLIED=1
    ansible_service web1 nginx stopped

    sleep 12

    echo "[$(date -Is)] ✅ REPRISE : démarrage nginx sur web1 (run $run)"
    printf '%s reprise\n' "$(date -Is)" >> "${RESULTS}/events-run${run}.log"
    ansible_service web1 nginx started
    FAULT_APPLIED=0

    # Attendre la fin de k6
    k6_rc=0
    wait "$K6_PID" || k6_rc=$?
    K6_PID=''
    (( k6_rc == 99 )) && echo "k6 run $run : seuil dépassé (code 99) — résultats conservés." \
        || (( k6_rc == 0 )) || { echo "ERREUR k6 run $run code $k6_rc" >&2; exit "$k6_rc"; }

    # Arrêter la sonde
    kill "$PROBE_PID" 2>/dev/null || true
    wait "$PROBE_PID" 2>/dev/null || true
    PROBE_PID=''
done

run_analyse
print_summary

echo "[$(date -Is)] ✅ Session web1-failure terminée : $SESSION_DIR"
