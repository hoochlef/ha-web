#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"
HA_URL="${HA_URL:-https://192.168.122.100}"
K6_PID=''
PROBE_PID=''
FAULT_APPLIED=0
probe_loop() {
  while true; do
    status="$(curl -k -sS -o /dev/null -w '%{http_code}' --connect-timeout 1 --max-time 1 "$HA_URL/healthz" 2>/dev/null || true)"
    [[ "$status" =~ ^[0-9]{3}$ ]] || status=000
    printf '%s %s\n' "$(date -Is)" "$status" >> "${prefix}-probe.log"
    sleep 0.25
  done
}
restore() {
  local rc=$?
  trap - EXIT INT TERM
  if (( FAULT_APPLIED )); then
    echo "[$(date -Is)] ROLLBACK: Keepalived sur lb1"
    ansible_service lb1 keepalived started || echo 'ALERTE: lancer ansible lb1 -m service -a "name=keepalived state=started" -b' >&2
  fi
  if [[ -n "$PROBE_PID" ]]; then kill "$PROBE_PID" 2>/dev/null || true; wait "$PROBE_PID" 2>/dev/null || true; fi
  if [[ -n "$K6_PID" ]]; then kill -0 "$K6_PID" 2>/dev/null && wait "$K6_PID" || true; fi
  exit "$rc"
}
trap restore EXIT INT TERM
echo 'PRÉREQUIS: la VIP est sur lb1; lb2 sain; VM HA actives; baseline arrêtée.'
read -r -p 'Tapez PANNE-LB1 pour confirmer trois runs: ' confirm
[[ "$confirm" == PANNE-LB1 ]] || exit 1
for run in 1 2 3; do
  prefix="$RESULTS/lb1-failure-${STAMP}-run${run}"
  ansible lb1 -i "$INVENTORY" -b -m ansible.builtin.shell -a \
    "ip -4 addr show | grep -q '192.168.122.100'" -o
  probe_loop &
  PROBE_PID=$!
  BASE_URL="$HA_URL" k6 run --out "json=${prefix}.jsonl" --summary-export "${prefix}-summary.json" "$K6_SCRIPT" &
  K6_PID=$!
  sleep 58
  echo "[$(date -Is)] PANNE lb1 Keepalived (run $run)"
  printf '%s panne\n' "$(date -Is)" >> "${prefix}-events.log"
  FAULT_APPLIED=1
  ansible_service lb1 keepalived stopped
  sleep 12
  echo "[$(date -Is)] REPRISE lb1 Keepalived (run $run)"
  printf '%s reprise\n' "$(date -Is)" >> "${prefix}-events.log"
  ansible_service lb1 keepalived started
  FAULT_APPLIED=0
  if wait "$K6_PID"; then
    k6_rc=0
  else
    k6_rc=$?
  fi
  K6_PID=''
  if (( k6_rc == 99 )); then
    echo "k6 run $run: seuil dépassé (code 99), observations conservées; poursuite des répétitions."
  elif (( k6_rc != 0 )); then
    echo "ERREUR: k6 run $run terminé avec code $k6_rc." >&2
    exit "$k6_rc"
  fi
  kill "$PROBE_PID" 2>/dev/null || true
  wait "$PROBE_PID" 2>/dev/null || true
  PROBE_PID=''
done
python3 "$ROOT/scripts/sre/40-analyse.py" --input "$RESULTS" --output "$GRAPHS"
echo 'Bascule VIP et indisponibilité exactes: À MESURER via probes, ip addr et journaux.'
