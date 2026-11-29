#!/usr/bin/env bash
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"
HA_URL="${HA_URL:-https://192.168.122.100}"
prefix="$RESULTS/rolling-update-${STAMP}"
K6_PID=''
DRAINED=''
COOKIE_JAR="$(mktemp)"
log() { printf '[%s] %s\n' "$(date -Is)" "$*" | tee -a "${prefix}.log"; }
restore() {
  local rc=$?
  trap - EXIT INT TERM
  if [[ -n "$DRAINED" ]]; then
    for lb in lb1 lb2; do haproxy_runtime "$lb" "set server wordpress_web/$DRAINED state ready" >/dev/null 2>&1 || true; done
  fi
  if [[ -n "$K6_PID" ]]; then kill -0 "$K6_PID" 2>/dev/null && wait "$K6_PID" || true; fi
  rm -f -- "$COOKIE_JAR"
  exit "$rc"
}
trap restore EXIT INT TERM
echo 'La procédure utilise le profil k6 fixe de 80 s; si Ansible dépasse cette durée, résultat non concluant.'
read -r -p 'Confirmez HA sain et cible de déploiement validée (ROLLING): ' confirm
[[ "$confirm" == ROLLING ]] || exit 1
BASE_URL="$HA_URL" k6 run --out "json=${prefix}.jsonl" --summary-export "${prefix}-summary.json" "$K6_SCRIPT" &
K6_PID=$!
for node in web1 web2; do
  log "Drain wordpress_web/$node sur lb1 et lb2"
  DRAINED="$node"
  for lb in lb1 lb2; do haproxy_runtime "$lb" "set server wordpress_web/$node state drain"; done
  log "Attente des connexions actives (maximum 60 s)"
  drained=0
  for i in $(seq 1 60); do
    active=0
    for lb in lb1 lb2; do
      n="$(ansible "$lb" -i "$INVENTORY" -b -m ansible.builtin.shell \
        -a "printf 'show stat\\n' | socat stdio /run/haproxy/admin.sock | awk -F, -v node='$node' '\$1==\"wordpress_web\" && \$2==node {print \$5}'" | tail -n 1 | tr -d '[:space:]')"
      [[ "$n" =~ ^[0-9]+$ ]] || { log "scur illisible pour $node sur $lb"; exit 1; }
      (( n == 0 )) || active=1
    done
    if (( active == 0 )); then drained=1; break; fi
    sleep 1
  done
  (( drained )) || { log "Connexions non drainées après 60 s; annulation"; exit 1; }
  log "Application Ansible limitée à $node"
  ansible-playbook -i "$INVENTORY" "$ANSIBLE_DIR/site.yml" --limit "$node"
  log "Vérification healthz, NFS et port MariaDB pour $node"
  ansible "$node" -i "$INVENTORY" -b -m ansible.builtin.shell -a \
    'set -e; curl -fsS http://127.0.0.1/healthz >/dev/null; mountpoint -q /var/www/html/wp-content/uploads; timeout 3 bash -c "</dev/tcp/192.168.122.30/3306"; timeout 3 bash -c "</dev/tcp/192.168.122.30/6379"' -o
  for lb in lb1 lb2; do haproxy_runtime "$lb" "set server wordpress_web/$node state ready"; done
  DRAINED=''
  curl -kfsS -c "$COOKIE_JAR" -b "$COOKIE_JAR" "$HA_URL/info.php" > "${prefix}-${node}-session1.txt"
  curl -kfsS -c "$COOKIE_JAR" -b "$COOKIE_JAR" "$HA_URL/info.php" > "${prefix}-${node}-session2.txt"
  h1="$(awk '/^session hits:/{print $3}' "${prefix}-${node}-session1.txt")"
  h2="$(awk '/^session hits:/{print $3}' "${prefix}-${node}-session2.txt")"
  [[ -n "$h1" && -n "$h2" && "$h2" -gt "$h1" ]] || { log "Session Redis non validée après $node"; exit 1; }
  rm -f -- "${prefix}-${node}-session1.txt" "${prefix}-${node}-session2.txt"
  log "$node remis ready"
done
k6_rc=0
wait "$K6_PID" || k6_rc=$?
K6_PID=''
python3 -c 'import json,sys; n=f=0
for line in open(sys.argv[1], encoding="utf-8"):
 try:
  p=json.loads(line).get("data",{}); m=p.get("metric"); v=float(p.get("value",0))
  if m=="http_req_duration": n+=1
  elif m=="http_req_failed" and v!=0: f+=1
 except (ValueError,TypeError,json.JSONDecodeError): pass
print(f"Requêtes observées={n}; échecs HTTP={f}")
sys.exit(1 if not n or f else 0)' "${prefix}.jsonl"
log 'Contrôle brut terminé : zéro échec requis; code non nul signifie campagne échouée.'
python3 "$ROOT/scripts/sre/40-analyse.py" --input "$RESULTS" --output "$GRAPHS"
if (( k6_rc != 0 )); then
  log "k6 a signalé un seuil dépassé (code $k6_rc); rapport produit, campagne en échec."
  exit "$k6_rc"
fi
