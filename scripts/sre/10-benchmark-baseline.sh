#!/usr/bin/env bash
# 10-benchmark-baseline.sh — Test de charge sur le serveur baseline (Apache/mod_php)
# Crée : results/sre/baseline-<STAMP>/
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"

BASELINE_URL="${BASELINE_URL:-http://192.168.122.10}"

echo '╔══════════════════════════════════════════════════════╗'
echo '║  SCÉNARIO 10 — Benchmark Baseline (Apache/mod_php)   ║'
echo '╚══════════════════════════════════════════════════════╝'
echo "URL : $BASELINE_URL"
echo 'PRÉREQUIS : VM baseline active et provisionnée ; VMs HA arrêtées.'
echo ''
read -r -p 'Tapez BASELINE pour confirmer et lancer 3 runs : ' confirm
[[ "$confirm" == BASELINE ]] || { echo 'Annulé.'; exit 1; }

mk_session_dir "baseline"

for run in 1 2 3; do
    run_k6 "baseline" "$BASELINE_URL" "$run"
done

run_analyse
print_summary

echo "[$(date -Is)] ✅ Session baseline terminée : $SESSION_DIR"
