#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"
HA_URL="${HA_URL:-https://192.168.122.100}"
echo 'PRÉREQUIS: data/web1/web2/lb1/lb2 actives; baseline arrêtée; précontrôles réussis.'
read -r -p "Confirmez ces prérequis (HA, URL=$HA_URL): " confirm
[[ "$confirm" == HA ]] || { echo 'Annulé.'; exit 1; }
for run in 1 2 3; do run_k6 ha-steady "$HA_URL" "$run"; done
python3 "$ROOT/scripts/sre/40-analyse.py" --input "$RESULTS" --output "$GRAPHS"
