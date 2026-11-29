#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"
BASELINE_URL="${BASELINE_URL:-http://192.168.122.10}"
echo 'PRÉREQUIS: baseline active/provisionnée; toutes les VM HA arrêtées.'
read -r -p "Confirmez ces prérequis (BASELINE, URL=$BASELINE_URL): " confirm
[[ "$confirm" == BASELINE ]] || { echo 'Annulé.'; exit 1; }
for run in 1 2 3; do run_k6 baseline "$BASELINE_URL" "$run"; done
python3 "$ROOT/scripts/sre/40-analyse.py" --input "$RESULTS" --output "$GRAPHS"
