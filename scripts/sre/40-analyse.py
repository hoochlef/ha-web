#!/usr/bin/env python3
"""
40-analyse.py — Analyse k6 et génération de graphiques SVG haute qualité.

Usage :
    python3 40-analyse.py --input <dossier-session> --output <dossier-graphs>

Le dossier d'entrée doit contenir des fichiers *-run*.jsonl (données brutes k6).
Le dossier de sortie recevra les SVG, les CSV et un rapport Markdown.
"""

import argparse
import csv
import json
import math
import statistics
from collections import defaultdict
from pathlib import Path

# ── Palette de couleurs par type de scénario ──────────────────────────────────
SCENARIO_COLORS = {
    "baseline":       "#64748b",   # gris ardoise
    "ha-steady":      "#2563eb",   # bleu
    "web1-failure":   "#ea580c",   # orange
    "web2-failure":   "#f59e0b",   # ambre
    "lb1-failure":    "#16a34a",   # vert
    "lb2-failure":    "#059669",   # vert émeraude
    "rolling-update": "#7c3aed",   # violet
}
SLO_LINE = 99.9   # ligne SLO tracée sur le graphique de disponibilité


# ── Utilitaires statistiques ──────────────────────────────────────────────────
def percentile(values: list[float], pct: float) -> float | None:
    if not values:
        return None
    ordered = sorted(values)
    pos = (len(ordered) - 1) * pct
    lo, hi = math.floor(pos), math.ceil(pos)
    return ordered[lo] + (ordered[hi] - ordered[lo]) * (pos - lo)


# ── Lecture des données brutes k6 (JSONL) ────────────────────────────────────
def from_raw(path: Path, bucket_width: int = 5) -> tuple[dict, list[dict]]:
    buckets: dict = defaultdict(lambda: {"latencies": [], "requests": 0,
                                          "failures": 0, "invalid_durations": 0})
    totals: dict = {"requests": 0, "failures": 0,
                    "latencies": [], "invalid_durations": 0}
    first_ts = None

    for line in path.open(encoding="utf-8"):
        try:
            point = json.loads(line)
            data = point.get("data", {})
            metric = point.get("metric", data.get("metric"))
            value = data.get("value")
            stamp = data.get("time")
            if (point.get("type") != "Point"
                    or metric not in ("http_reqs", "http_req_duration", "http_req_failed")
                    or stamp is None):
                continue
            from datetime import datetime
            seconds = datetime.fromisoformat(stamp.replace("Z", "+00:00")).timestamp()
            if first_ts is None:
                first_ts = seconds
            bucket_idx = int((seconds - first_ts) // bucket_width)
            b = buckets[bucket_idx]
            if metric == "http_req_duration":
                dur = float(value)
                if dur < 0:
                    b["invalid_durations"] += 1
                    totals["invalid_durations"] += 1
                else:
                    b["latencies"].append(dur)
                    totals["latencies"].append(dur)
            elif metric == "http_reqs":
                b["requests"] += 1
                totals["requests"] += 1
            elif float(value) != 0:
                b["failures"] += 1
                totals["failures"] += 1
        except (ValueError, TypeError, json.JSONDecodeError):
            continue

    series = []
    for idx in sorted(buckets):
        b = buckets[idx]
        req = b["requests"]
        series.append({
            "second": idx * bucket_width,
            "requests": req,
            "failures": b["failures"],
            "availability_pct": (100 * (req - b["failures"]) / req if req else None),
            "p95_ms": percentile(b["latencies"], 0.95),
            "invalid_durations": b["invalid_durations"],
        })
    return totals, series


def from_summary(path: Path) -> dict:
    m = json.loads(path.read_text(encoding="utf-8")).get("metrics", {})
    requests = int(m.get("http_reqs", {}).get("count", 0))
    failed_rate = float(m.get("http_req_failed", {}).get("value", 0))
    failures = round(requests * failed_rate)
    return {
        "requests": requests,
        "failures": failures,
        "availability_pct": 100 * (requests - failures) / requests if requests else None,
        "p95_ms": m.get("http_req_duration", {}).get("p(95)"),
    }


# ── Couleur d'un scénario ─────────────────────────────────────────────────────
def color_for(scenario: str) -> str:
    for key, col in SCENARIO_COLORS.items():
        if scenario.startswith(key):
            return col
    return "#94a3b8"


# ── Générateur de graphiques SVG (code fourni par l'utilisateur, étendu) ──────
def chart(filepath: Path, title: str, rows: list[dict], metric: str,
          unit: str, maximum: float | None = None,
          formatter=None, note: str = "", slo: float | None = None) -> None:
    """Génère un SVG à barres avec ligne SLO optionnelle."""
    if formatter is None:
        formatter = lambda v: f"{v:.1f}"

    bars = [r for r in rows if r.get(metric) is not None]
    if not bars:
        return

    if maximum is None:
        maximum = max(r[metric] for r in bars) * 1.15 or 1

    # Dimensions
    width, height = 1100, 580
    left, top = 110, 115
    plot_w, plot_h = 900, 310
    baseline_y = top + plot_h
    bar_w = min(140, int(plot_w / (len(bars) + 1)))
    gap = (plot_w - len(bars) * bar_w) / (len(bars) + 1)

    parts = [
        f'<svg xmlns="http://www.w3.org/2000/svg" width="{width}" height="{height}" '
        f'viewBox="0 0 {width} {height}">',
        '<rect width="100%" height="100%" fill="#f8fafc"/>',
        '<style>'
        'text{font-family:Arial,sans-serif;fill:#172033}'
        '.title{font-size:22px;font-weight:700;fill:#0f172a}'
        '.subtitle{font-size:13px;fill:#64748b}'
        '.axis{font-size:13px;fill:#475569}'
        '.value{font-size:15px;font-weight:700}'
        '.note{font-size:12px;fill:#94a3b8}'
        '.slo{font-size:12px;fill:#dc2626;font-weight:600}'
        '</style>',
        # Titre
        f'<text class="title" x="{left}" y="42">{title}</text>',
        f'<text class="subtitle" x="{left}" y="62">SLO : {SLO_LINE}% — Projet 04 CCDAD · ISET Sousse</text>',
        # Cadre du graphique
        f'<rect x="{left}" y="{top}" width="{plot_w}" height="{plot_h}" '
        f'fill="#ffffff" stroke="#e2e8f0" rx="4"/>',
    ]

    # Grille horizontale (6 niveaux)
    for tick in range(7):
        v = maximum * tick / 6
        y = baseline_y - plot_h * tick / 6
        parts.append(
            f'<line x1="{left}" y1="{y:.1f}" x2="{left+plot_w}" y2="{y:.1f}" '
            f'stroke="{"#cbd5e1" if tick > 0 else "#94a3b8"}" '
            f'stroke-dasharray="{"4,4" if tick > 0 else ""}"/>'
        )
        parts.append(
            f'<text class="axis" x="{left-8}" y="{y+4:.1f}" text-anchor="end">'
            f'{formatter(v)}</text>'
        )

    # Ligne SLO (uniquement pour la dispo)
    if slo is not None and maximum > 0:
        slo_y = baseline_y - plot_h * slo / maximum
        parts.append(
            f'<line x1="{left}" y1="{slo_y:.1f}" x2="{left+plot_w}" y2="{slo_y:.1f}" '
            f'stroke="#dc2626" stroke-width="2" stroke-dasharray="8,4"/>'
        )
        parts.append(
            f'<text class="slo" x="{left+plot_w+6}" y="{slo_y+4:.1f}">SLO {slo}%</text>'
        )

    # Barres
    for i, row in enumerate(bars):
        x = left + gap + i * (bar_w + gap)
        value = row[metric]
        bar_h = max(3, plot_h * value / maximum)
        y = baseline_y - bar_h
        col = color_for(row.get("scenario", row.get("label", "")))

        # Couleur rouge si dispo < SLO
        if metric == "availability_pct" and value < SLO_LINE:
            col = "#dc2626"

        # Barre avec dégradé subtil
        grad_id = f"g{i}"
        parts.append(
            f'<defs><linearGradient id="{grad_id}" x1="0" y1="0" x2="0" y2="1">'
            f'<stop offset="0%" stop-color="{col}" stop-opacity="1"/>'
            f'<stop offset="100%" stop-color="{col}" stop-opacity="0.75"/>'
            f'</linearGradient></defs>'
        )
        parts.append(
            f'<rect x="{x:.1f}" y="{y:.1f}" width="{bar_w}" height="{bar_h:.1f}" '
            f'rx="4" fill="url(#{grad_id})"/>'
        )
        # Valeur au-dessus de la barre
        parts.append(
            f'<text class="value" x="{x + bar_w/2:.1f}" y="{y-8:.1f}" '
            f'text-anchor="middle" fill="{col}">{formatter(value)}</text>'
        )
        # Étiquette scénario
        label = row.get("scenario", row.get("label", ""))
        # Couper au tiret de run pour affichage court
        short = label.rsplit("-run", 1)[0] if "-run" in label else label
        parts.append(
            f'<text class="axis" x="{x + bar_w/2:.1f}" y="{baseline_y+22}" '
            f'text-anchor="middle">{short[:20]}</text>'
        )
        # Détails req / échecs
        req = row.get("requests", "")
        fail = row.get("failures", "")
        if req != "":
            parts.append(
                f'<text class="axis" x="{x + bar_w/2:.1f}" y="{baseline_y+40}" '
                f'text-anchor="middle" font-size="11">{req} req · {fail} ✗</text>'
            )

    # Légende des axes
    parts.append(
        f'<text class="axis" x="22" y="{top + plot_h//2}" text-anchor="middle" '
        f'transform="rotate(-90 22 {top + plot_h//2})">{unit}</text>'
    )
    # Note de bas de page
    if note:
        parts.append(
            f'<text class="note" x="{left}" y="{height-14}">{note}</text>'
        )
    parts.append('</svg>')

    filepath.write_text("\n".join(parts), encoding="utf-8")
    print(f"  → {filepath.name}")


# ── Graphique comparatif global (4 scénarios canoniques comme le code fourni) ─
def build_comparison_charts(session_dir: Path, graphs_dir: Path,
                             summaries: list[dict]) -> None:
    """
    Génère les 3 graphiques de comparaison canoniques demandés :
    latency-comparison.svg, throughput-comparison.svg, availability-comparison.svg
    en agrégeant les runs par scénario (médiane).
    """
    # Agréger les runs par scénario de base
    by_base: dict = defaultdict(list)
    for r in summaries:
        base = r["scenario"].rsplit("-run", 1)[0]
        # Supprimer l'horodatage (ex: web1-failure-20261129T062536Z → web1-failure)
        import re
        base = re.sub(r"-\d{8}T\d{6}Z$", "", base)
        by_base[base].append(r)

    canonical = []
    for base, runs in by_base.items():
        p95s = [r["p95_ms"] for r in runs if r.get("p95_ms")]
        avails = [r["availability_pct"] for r in runs if r.get("availability_pct")]
        reqs = [r["requests"] for r in runs]
        fails = [r["failures"] for r in runs]
        rates = [r["requests"] for r in runs]  # approximation rps via count
        canonical.append({
            "scenario": base,
            "label": base,
            "p95_ms": statistics.median(p95s) if p95s else 0,
            "availability": statistics.median(avails) if avails else 0,
            "availability_pct": statistics.median(avails) if avails else 0,
            "rps": statistics.median(rates) / 80,  # durée test ~80s
            "requests": sum(reqs),
            "failures": sum(fails),
        })

    chart(
        graphs_dir / "latency-comparison.svg",
        "k6 p95 — Temps de réponse par scénario",
        canonical, "p95_ms", "millisecondes", 6000,
        lambda v: f"{v/1000:.1f}s" if v >= 1000 else f"{v:.0f}ms",
        note="Médiane des runs par scénario · Projet 04 CCDAD · ISET Sousse",
    )
    chart(
        graphs_dir / "throughput-comparison.svg",
        "k6 — Débit (requêtes / seconde)",
        canonical, "rps", "req/s", None,
        lambda v: f"{v:.1f}",
        note="30 VUs — profil ramp-up 20s / plateau 40s / ramp-down 20s",
    )
    chart(
        graphs_dir / "availability-comparison.svg",
        "Disponibilité observée par scénario (%)",
        canonical, "availability", "disponibilité (%)", 100,
        lambda v: f"{v:.2f}%",
        note="Disponibilité = (requêtes − échecs) / requêtes × 100 · SLO cible : 99,9 %",
        slo=SLO_LINE,
    )


# ── Rapport Markdown de session ───────────────────────────────────────────────
def write_markdown_report(session_dir: Path, graphs_dir: Path,
                           summaries: list[dict]) -> None:
    lines = [
        "# Rapport de session SRE\n",
        f"**Dossier :** `{session_dir.name}`\n",
        "",
        "## Résultats par run\n",
        "| Scénario | Requêtes | Échecs | Dispo (%) | p95 (ms) |",
        "|---|---:|---:|---:|---:|",
    ]
    for r in summaries:
        ok = "✅" if (r.get("availability_pct") or 0) >= SLO_LINE else "❌"
        lines.append(
            f"| {r['scenario']} | {r['requests']} | {r['failures']} "
            f"| {ok} {r.get('availability_pct', 0):.2f}% "
            f"| {r.get('p95_ms', 0):.0f} |"
        )
    lines += [
        "",
        "## Graphiques générés\n",
        "| Fichier | Description |",
        "|---|---|",
        "| `graphs/availability-comparison.svg` | Disponibilité agrégée par scénario |",
        "| `graphs/latency-comparison.svg` | p95 latence agrégée |",
        "| `graphs/throughput-comparison.svg` | Débit par scénario |",
        "| `graphs/availability.svg` | Disponibilité de chaque run |",
        "| `graphs/p95-latency.svg` | p95 de chaque run |",
        "| `graphs/failed-requests.svg` | Échecs de chaque run |",
        "| `graphs/availability-over-time.svg` | Dispo par tranche de 5 s |",
        "",
        f"> SLO cible : **{SLO_LINE} %**",
    ]
    (session_dir / "rapport.md").write_text("\n".join(lines), encoding="utf-8")
    print(f"  → rapport.md")


# ── Point d'entrée ────────────────────────────────────────────────────────────
def main() -> None:
    parser = argparse.ArgumentParser(description="Analyse k6 et graphiques SVG")
    parser.add_argument("--input", required=True, type=Path,
                        help="Dossier de session contenant les *.jsonl")
    parser.add_argument("--output", required=True, type=Path,
                        help="Dossier de sortie pour les graphiques")
    args = parser.parse_args()

    args.output.mkdir(parents=True, exist_ok=True)

    summaries: list[dict] = []
    series_rows: list[dict] = []

    for summary_path in sorted(args.input.glob("*-summary.json")):
        metrics = from_summary(summary_path)
        raw_path = summary_path.with_name(
            summary_path.name.replace("-summary.json", ".jsonl")
        )
        if raw_path.exists():
            raw_totals, series = from_raw(raw_path)
            metrics.update({
                "requests": raw_totals["requests"],
                "failures": raw_totals["failures"],
                "availability_pct": (
                    100 * (raw_totals["requests"] - raw_totals["failures"])
                    / raw_totals["requests"] if raw_totals["requests"] else None
                ),
                "p95_ms": percentile(raw_totals["latencies"], 0.95),
                "invalid_durations": raw_totals["invalid_durations"],
                "source": "raw JSONL",
            })
            for point in series:
                series_rows.append({"file": raw_path.name, **point})
        else:
            metrics["source"] = "summary uniquement"

        scenario_name = summary_path.name.replace("-summary.json", "")
        summaries.append({"scenario": scenario_name, **metrics})

    if not summaries:
        print("Aucun fichier *-summary.json trouvé dans", args.input)
        return

    # ── CSV de synthèse ───────────────────────────────────────────────────────
    with (args.output / "scenario-metrics.csv").open("w", newline="",
                                                       encoding="utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=[
            "scenario", "requests", "failures", "availability_pct",
            "p95_ms", "invalid_durations", "source",
        ])
        writer.writeheader()
        writer.writerows(summaries)

    if series_rows:
        with (args.output / "time-series.csv").open("w", newline="",
                                                      encoding="utf-8") as f:
            writer = csv.DictWriter(f, fieldnames=[
                "file", "second", "requests", "failures",
                "availability_pct", "p95_ms", "invalid_durations",
            ])
            writer.writeheader()
            writer.writerows(series_rows)

    print(f"\n📊 Génération des graphiques dans {args.output}")

    # ── Graphiques par run ────────────────────────────────────────────────────
    chart(args.output / "availability.svg",
          "Disponibilité par run (%)", summaries,
          "availability_pct", "%", 100,
          lambda v: f"{v:.2f}%",
          slo=SLO_LINE)

    chart(args.output / "p95-latency.svg",
          "p95 latence par run (ms)", summaries,
          "p95_ms", "ms", None,
          lambda v: f"{v/1000:.1f}s" if v >= 1000 else f"{v:.0f}ms")

    chart(args.output / "failed-requests.svg",
          "Requêtes en échec par run", summaries,
          "failures", "requêtes",
          max(1, max((r["failures"] for r in summaries), default=1)))

    # ── Graphiques sur le temps ───────────────────────────────────────────────
    if series_rows:
        for row in series_rows:
            stem = Path(row["file"]).stem
            import re
            short = re.sub(r"-\d{8}T\d{6}Z", "", stem)
            row["scenario"] = f"{short}:{row['second']}s"
            row["label"] = row["scenario"]

        chart(args.output / "availability-over-time.svg",
              "Disponibilité par tranche de 5 s", series_rows,
              "availability_pct", "%", 100,
              lambda v: f"{v:.0f}%",
              slo=SLO_LINE)

        chart(args.output / "p95-latency-over-time.svg",
              "p95 latence par tranche de 5 s", series_rows,
              "p95_ms", "ms", None,
              lambda v: f"{v:.0f}ms")

        chart(args.output / "failed-requests-over-time.svg",
              "Échecs par tranche de 5 s", series_rows,
              "failures", "requêtes")

    # ── Graphiques comparatifs canoniques (style code fourni) ─────────────────
    build_comparison_charts(args.input, args.output, summaries)

    # ── Rapport Markdown ──────────────────────────────────────────────────────
    write_markdown_report(args.input, args.output, summaries)

    # ── Tableau console ───────────────────────────────────────────────────────
    print("\n┌──────────────────────────────────────────────────────────────────┐")
    print("│  RÉSULTATS DE LA SESSION                                         │")
    print("├─────────────────────────────┬───────┬──────┬──────────┬──────────┤")
    print("│ Scénario                    │  Req  │  ✗   │  Dispo   │   p95    │")
    print("├─────────────────────────────┼───────┼──────┼──────────┼──────────┤")
    for r in summaries:
        ok = "✅" if (r.get("availability_pct") or 0) >= SLO_LINE else "❌"
        print(f"│ {r['scenario'][:27]:<27} │ {r['requests']:5} │ {r['failures']:4} "
              f"│ {ok}{r.get('availability_pct', 0):6.2f}% │ "
              f"{r.get('p95_ms', 0):6.0f}ms │")
    print("└─────────────────────────────┴───────┴──────┴──────────┴──────────┘\n")


if __name__ == "__main__":
    main()
