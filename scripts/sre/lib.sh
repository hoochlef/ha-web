#!/usr/bin/env bash
set -Eeuo pipefail
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
RESULTS="$ROOT/results/sre"
GRAPHS="$RESULTS/graphs"
ARCHIVE="$ROOT/results/archive"
mkdir -p "$RESULTS" "$GRAPHS" "$ARCHIVE"
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
K6_SCRIPT="$ROOT/tests/load.js"
INVENTORY="$ROOT/ansible/inventory-vmware.ini"
ANSIBLE_DIR="$ROOT/ansible"
export ANSIBLE_CONFIG="${ANSIBLE_CONFIG:-$ANSIBLE_DIR/ansible.cfg}"
export ANSIBLE_VAULT_PASSWORD_FILE="${ANSIBLE_VAULT_PASSWORD_FILE:-$ANSIBLE_DIR/.vault_pass}"

archive_if_exists() {
  local file="$1" name
  [[ -e "$file" ]] || return 0
  name="$(basename "$file")"
  cp -p -- "$file" "$ARCHIVE/${name%.json}-$STAMP.json"
}

run_k6() {
  local scenario="$1" url="$2" run="$3"
  local prefix="$RESULTS/${scenario}-${STAMP}-run${run}"
  command -v k6 >/dev/null || { echo 'ERREUR: k6 absent.' >&2; return 127; }
  archive_if_exists "$RESULTS/${scenario}-summary.json"
  echo "[$(date -Is)] k6 $scenario run $run BASE_URL=$url"
  BASE_URL="$url" k6 run --out "json=${prefix}.jsonl" \
    --summary-export "${prefix}-summary.json" "$K6_SCRIPT" \
    || echo "[k6] code de sortie $? (99 = seuil dépassé, résultats conservés)"
}

ansible_service() {
  local host="$1" service="$2" state="$3"
  ansible "$host" -i "$INVENTORY" -b -m ansible.builtin.service \
    -a "name=$service state=$state" -o
}

haproxy_runtime() {
  local lb="$1" command="$2"
  ansible "$lb" -i "$INVENTORY" -b -m ansible.builtin.shell \
    -a "printf '%s\\n' '$command' | socat stdio /run/haproxy/admin.sock" -o
}
