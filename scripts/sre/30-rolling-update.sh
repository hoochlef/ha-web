#!/usr/bin/env bash
# 30-rolling-update.sh — Mise à jour sans interruption (rolling update web1 puis web2)
# Crée : results/sre/rolling-update-<STAMP>/
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"

HA_URL="${HA_URL:-https://192.168.122.100}"
K6_PID=''
DRAINED=''
COOKIE_JAR="$(mktemp)"

log() { printf '[%s] %s\n' "$(date -Is)" "$*" | tee -a "${RESULTS}/rolling-update.log"; }

restore() {
    local rc=$?
    trap - EXIT INT TERM
    if [[ -n "$DRAINED" ]]; then
        log "ROLLBACK : remise en état ready de $DRAINED sur lb1 et lb2"
        for lb in lb1 lb2; do
            haproxy_runtime "$lb" "set server wordpress_web/$DRAINED state ready" >/dev/null 2>&1 || true
        done
    fi
    [[ -n "$K6_PID" ]] && { kill -0 "$K6_PID" 2>/dev/null && wait "$K6_PID" || true; }
    rm -f -- "$COOKIE_JAR"
    exit "$rc"
}
trap restore EXIT INT TERM

echo '╔══════════════════════════════════════════════════════╗'
echo '║  SCÉNARIO 30 — Rolling update sans interruption      ║'
echo '╚══════════════════════════════════════════════════════╝'
echo "URL : $HA_URL"
echo 'PRÉREQUIS : stack HA saine ; préchecks passés ; playbook Ansible validé.'
echo 'Profil k6 : 80 s — le déploiement Ansible doit finir dans ce délai.'
echo ''
read -r -p 'Tapez ROLLING pour confirmer : ' confirm
[[ "$confirm" == ROLLING ]] || { echo 'Annulé.'; exit 1; }

mk_session_dir "rolling-update"

# Lancer k6 en arrière-plan dès le début
BASE_URL="$HA_URL" k6 run \
    --out "json=${RESULTS}/rolling-update.jsonl" \
    --summary-export "${RESULTS}/rolling-update-summary.json" \
    "$K6_SCRIPT" &
K6_PID=$!

for node in web1 web2; do
    log "▶  Drain de wordpress_web/$node sur lb1 et lb2"
    DRAINED="$node"
    for lb in lb1 lb2; do
        haproxy_runtime "$lb" "set server wordpress_web/$node state drain"
    done

    log "⏳ Attente drainage connexions actives (max 60 s)..."
    drained_ok=0
    for i in $(seq 1 60); do
        active=0
        for lb in lb1 lb2; do
            n="$(ansible "$lb" -i "$INVENTORY" -b -m ansible.builtin.shell \
                -a "printf 'show stat\n' | socat stdio /run/haproxy/admin.sock \
                    | awk -F, -v node='$node' '\$1==\"wordpress_web\" && \$2==node {print \$5}'" \
                | tail -n 1 | tr -d '[:space:]')"
            [[ "$n" =~ ^[0-9]+$ ]] || { log "scur illisible pour $node sur $lb"; exit 1; }
            (( n == 0 )) || active=1
        done
        (( active == 0 )) && { drained_ok=1; break; }
        sleep 1
    done
    (( drained_ok )) || { log "ERREUR : connexions non drainées après 60 s — annulation"; exit 1; }

    log "🚀 Déploiement Ansible sur $node"
    ansible-playbook -i "$INVENTORY" "$ANSIBLE_DIR/site.yml" --limit "$node"

    log "🔍 Vérification healthz + NFS + MariaDB + Redis sur $node"
    ansible "$node" -i "$INVENTORY" -b -m ansible.builtin.shell -a \
        'set -e
         curl -fsS http://127.0.0.1/healthz >/dev/null
         mountpoint -q /var/www/html/wp-content/uploads
         timeout 3 bash -c "</dev/tcp/192.168.122.30/3306"
         timeout 3 bash -c "</dev/tcp/192.168.122.30/6379"' -o

    for lb in lb1 lb2; do
        haproxy_runtime "$lb" "set server wordpress_web/$node state ready"
    done
    DRAINED=''

    # Vérification de la persistance de session Redis
    curl -kfsS -c "$COOKIE_JAR" -b "$COOKIE_JAR" "$HA_URL/info.php" > "${RESULTS}/${node}-sess1.txt"
    curl -kfsS -c "$COOKIE_JAR" -b "$COOKIE_JAR" "$HA_URL/info.php" > "${RESULTS}/${node}-sess2.txt"
    h1="$(awk '/^session hits:/{print $3}' "${RESULTS}/${node}-sess1.txt" || echo 0)"
    h2="$(awk '/^session hits:/{print $3}' "${RESULTS}/${node}-sess2.txt" || echo 0)"
    if [[ -n "$h1" && -n "$h2" && "$h2" -gt "$h1" ]]; then
        log "✅ Session Redis persistante après mise à jour de $node (hits $h1 → $h2)"
    else
        log "⚠️  Session Redis non vérifiée pour $node (h1=$h1 h2=$h2) — continuer manuellement"
    fi
    rm -f -- "${RESULTS}/${node}-sess1.txt" "${RESULTS}/${node}-sess2.txt"

    log "✅ $node remis en état ready"
done

# Attendre k6
k6_rc=0
wait "$K6_PID" || k6_rc=$?
K6_PID=''
(( k6_rc == 99 )) && log "k6 : seuil dépassé (code 99) — résultats conservés." \
    || (( k6_rc == 0 )) || { log "ERREUR k6 code $k6_rc"; exit "$k6_rc"; }

run_analyse
print_summary

log "✅ Rolling update terminé avec succès : $SESSION_DIR"
