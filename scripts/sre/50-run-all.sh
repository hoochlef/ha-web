#!/usr/bin/env bash
# 50-run-all.sh — Lance tous les scénarios SRE dans l'ordre
# Crée un dossier de session par scénario + un rapport global de synthèse à la fin.
#
# Usage :
#   ./scripts/sre/50-run-all.sh                   # tous les scénarios
#   ./scripts/sre/50-run-all.sh --skip-baseline   # sans le baseline (déjà fait)
#
# Chaque scénario demande une confirmation interactive avant de démarrer.
set -Eeuo pipefail
source "$(dirname "$0")/lib.sh"

SKIP_BASELINE=0
for arg in "$@"; do
    [[ "$arg" == "--skip-baseline" ]] && SKIP_BASELINE=1
done

HA_URL="${HA_URL:-https://192.168.122.100}"
BASELINE_URL="${BASELINE_URL:-http://192.168.122.10}"
GLOBAL_STAMP="$STAMP"

echo '╔════════════════════════════════════════════════════════════╗'
echo '║   SRE COMPLET — Projet 04 · CCDAD · ISET Sousse           ║'
echo '╚════════════════════════════════════════════════════════════╝'
echo "Session globale : $GLOBAL_STAMP"
echo ""
echo "Scénarios qui seront exécutés :"
(( SKIP_BASELINE )) || echo "  10 — Benchmark baseline (Apache/mod_php)"
echo "  11 — Benchmark HA état stable"
echo "  20 — Panne web1 (nginx) × 3 runs"
echo "  21 — Panne lb1 (Keepalived) × 3 runs"
echo "  22 — Panne lb2 (Keepalived) × 3 runs  [VIP doit être sur lb2]"
echo "  23 — Panne web2 (nginx) × 3 runs"
echo "  30 — Rolling update sans interruption"
echo ""
echo "Chaque scénario crée son propre dossier : results/sre/<scenario>-<STAMP>/"
echo ""
read -r -p 'Tapez ALL pour lancer la campagne complète : ' confirm
[[ "$confirm" == ALL ]] || { echo 'Annulé.'; exit 1; }

SCRIPT_DIR="$(dirname "$0")"

run_scenario() {
    local script="$1"
    echo ""
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    echo "  Lancement : $script"
    echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
    bash "$SCRIPT_DIR/$script"
}

(( SKIP_BASELINE )) || run_scenario "10-benchmark-baseline.sh"
run_scenario "11-benchmark-ha.sh"
run_scenario "20-panne-web1.sh"
run_scenario "21-panne-lb1.sh"
run_scenario "22-panne-lb2.sh"
run_scenario "23-panne-web2.sh"
run_scenario "30-rolling-update.sh"

# ── Rapport de synthèse globale ───────────────────────────────────────────────
echo ""
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"
echo "  SYNTHÈSE GLOBALE DE LA CAMPAGNE"
echo "━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━━"

GLOBAL_GRAPHS="$RESULTS_ROOT/graphs-${GLOBAL_STAMP}"
mkdir -p "$GLOBAL_GRAPHS"

# Copier tous les JSONL et summary de la campagne dans un dossier temporaire
GLOBAL_DATA="$(mktemp -d)"
for session in "$RESULTS_ROOT"/*-"${GLOBAL_STAMP}"; do
    [[ -d "$session" ]] || continue
    cp "$session"/*.jsonl "$GLOBAL_DATA/" 2>/dev/null || true
    cp "$session"/*-summary.json "$GLOBAL_DATA/" 2>/dev/null || true
done

if ls "$GLOBAL_DATA"/*.jsonl >/dev/null 2>&1; then
    python3 "$ROOT/scripts/sre/40-analyse.py" \
        --input "$GLOBAL_DATA" \
        --output "$GLOBAL_GRAPHS"
    echo ""
    echo "📊 Graphiques de synthèse : $GLOBAL_GRAPHS"
fi
rm -rf "$GLOBAL_DATA"

echo ""
echo "✅ Campagne SRE complète terminée — $(date -Is)"
echo "   Dossiers de session : $RESULTS_ROOT/*-${GLOBAL_STAMP}/"
echo "   Graphiques globaux  : $GLOBAL_GRAPHS/"
