#!/usr/bin/env bash
# 11-benchmark-ha.sh — Test de charge en mode HA stable (aucune panne)
# Crée : results/sre/ha-steady-<STAMP>/
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"

HA_URL="${HA_URL:-https://192.168.122.100}"

echo '╔══════════════════════════════════════════════════════╗'
echo '║  SCÉNARIO 11 — Benchmark HA état stable              ║'
echo '╚══════════════════════════════════════════════════════╝'
echo "URL : $HA_URL"
echo 'PRÉREQUIS : data / web1 / web2 / lb1 / lb2 actives ; baseline arrêtée.'
echo ''
read -r -p 'Tapez HA pour confirmer et lancer 3 runs : ' confirm
[[ "$confirm" == HA ]] || { echo 'Annulé.'; exit 1; }

mk_session_dir "ha-steady"

for run in 1 2 3; do
    run_k6 "ha-steady" "$HA_URL" "$run"
done

run_analyse
print_summary

echo "[$(date -Is)] ✅ Session HA steady terminée : $SESSION_DIR"
