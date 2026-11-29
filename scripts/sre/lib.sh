#!/usr/bin/env bash
# lib.sh — bibliothèque commune à tous les scripts SRE
# Source this file: source "$(dirname "$0")/lib.sh"
set -Eeuo pipefail

# ── Racines du projet ──────────────────────────────────────────────────────────
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
ANSIBLE_DIR="$ROOT/ansible"
K6_SCRIPT="$ROOT/tests/load.js"
INVENTORY="${INVENTORY:-$ANSIBLE_DIR/inventory-vmware.ini}"
export ANSIBLE_CONFIG="${ANSIBLE_CONFIG:-$ANSIBLE_DIR/ansible.cfg}"
export ANSIBLE_VAULT_PASSWORD_FILE="${ANSIBLE_VAULT_PASSWORD_FILE:-$ANSIBLE_DIR/.vault_pass}"

# ── Horodatage de session ──────────────────────────────────────────────────────
# SESSION_DIR est créé par chaque script de test avec mk_session_dir
STAMP="$(date -u +%Y%m%dT%H%M%SZ)"

# ── Répertoires globaux (résultats aggrégés + graphiques de synthèse) ──────────
RESULTS_ROOT="$ROOT/results/sre"
GRAPHS_ROOT="$RESULTS_ROOT/graphs"
mkdir -p "$RESULTS_ROOT" "$GRAPHS_ROOT"

# ── Crée un dossier de session horodaté pour un scénario ──────────────────────
# Usage : mk_session_dir <nom-scenario>
# Exporte SESSION_DIR, RESULTS (alias pour SESSION_DIR), GRAPHS
mk_session_dir() {
    local scenario="$1"
    SESSION_DIR="$RESULTS_ROOT/${scenario}-${STAMP}"
    mkdir -p "$SESSION_DIR"
    # Alias pratiques
    RESULTS="$SESSION_DIR"
    GRAPHS="$SESSION_DIR/graphs"
    mkdir -p "$GRAPHS"
    echo "[$(date -Is)] Session créée : $SESSION_DIR"
}

# ── Lancer k6 pour un run numéroté ────────────────────────────────────────────
# Usage : run_k6 <label> <base-url> <numero-run>
# Produit dans $RESULTS/ : <label>-run<N>.jsonl et <label>-run<N>-summary.json
run_k6() {
    local label="$1" url="$2" run="$3"
    local prefix="$RESULTS/${label}-run${run}"
    command -v k6 >/dev/null || { echo 'ERREUR: k6 absent.' >&2; return 127; }
    echo "[$(date -Is)] k6 — scénario=$label run=$run BASE_URL=$url"
    BASE_URL="$url" k6 run \
        --out "json=${prefix}.jsonl" \
        --summary-export "${prefix}-summary.json" \
        "$K6_SCRIPT" \
        || { local rc=$?; (( rc == 99 )) && echo "[k6] seuil dépassé (code 99) — résultats conservés" || { echo "ERREUR k6 code $rc" >&2; return "$rc"; }; }
}

# ── Contrôle d'un service Ansible ─────────────────────────────────────────────
ansible_service() {
    local host="$1" service="$2" state="$3"
    ansible "$host" -i "$INVENTORY" -b -m ansible.builtin.service \
        -a "name=$service state=$state" -o
}

# ── Commande HAProxy via socket runtime ───────────────────────────────────────
haproxy_runtime() {
    local lb="$1" command="$2"
    ansible "$lb" -i "$INVENTORY" -b -m ansible.builtin.shell \
        -a "printf '%s\n' '$command' | socat stdio /run/haproxy/admin.sock" -o
}

# ── Lancer l'analyse + graphiques sur la session courante ─────────────────────
run_analyse() {
    echo "[$(date -Is)] Génération des graphiques dans $GRAPHS"
    python3 "$ROOT/scripts/sre/40-analyse.py" \
        --input "$RESULTS" \
        --output "$GRAPHS"
    echo "[$(date -Is)] Graphiques disponibles dans $GRAPHS"
}

# ── Afficher un résumé lisible de la session ──────────────────────────────────
print_summary() {
    local csv="$GRAPHS/scenario-metrics.csv"
    [[ -f "$csv" ]] || return 0
    echo ""
    echo "┌─────────────────────────────────────────────────────────────────┐"
    echo "│  RÉSULTATS DE SESSION : $SESSION_DIR"
    echo "├──────────────────────────┬─────────┬────────┬───────────┬───────┤"
    echo "│ Scénario                 │  Req.   │ Échecs │   Dispo   │  p95  │"
    echo "├──────────────────────────┼─────────┼────────┼───────────┼───────┤"
    tail -n +2 "$csv" | while IFS=, read -r scenario requests failures avail p95 _rest; do
        printf "│ %-24s │ %7s │ %6s │ %8.2f%% │ %5.0fms│\n" \
            "${scenario:0:24}" "$requests" "$failures" "$avail" "$p95"
    done
    echo "└──────────────────────────┴─────────┴────────┴───────────┴───────┘"
    echo ""
}
