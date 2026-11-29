#!/usr/bin/env python3
"""Recompute k6 request metrics from JSON lines and generate small SVGs (stdlib only)."""
import argparse
import csv
import json
import math
import shutil
import statistics
from collections import defaultdict
from pathlib import Path


def percentile(values, pct):
    if not values:
        return None
    ordered = sorted(values)
    pos = (len(ordered) - 1) * pct
    lo, hi = math.floor(pos), math.ceil(pos)
    return ordered[lo] + (ordered[hi] - ordered[lo]) * (pos - lo)


def from_raw(path, width=5):
    buckets = defaultdict(lambda: {"latencies": [], "requests": 0, "failures": 0, "invalid_durations": 0})
    totals = {"requests": 0, "failures": 0, "latencies": [], "invalid_durations": 0}
    first = None
    for line in path.open(encoding="utf-8"):
        try:
            point = json.loads(line)
            data = point.get("data", {})
            metric = point.get("metric", data.get("metric"))
            value = data.get("value")
            stamp = data.get("time")
            if point.get("type") != "Point" or metric not in ("http_reqs", "http_req_duration", "http_req_failed") or stamp is None:
                continue
            from datetime import datetime
            seconds = datetime.fromisoformat(stamp.replace("Z", "+00:00")).timestamp()
            first = seconds if first is None else first
            bucket = int((seconds - first) // width)
            b = buckets[bucket]
            if metric == "http_req_duration":
                duration = float(value)
                if duration < 0:
                    b["invalid_durations"] += 1
                    totals["invalid_durations"] += 1
                else:
                    b["latencies"].append(duration)
                    totals["latencies"].append(duration)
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
        series.append({"second": idx * width, "requests": b["requests"],
                       "failures": b["failures"],
                       "availability_pct": (100 * (b["requests"] - b["failures"]) / b["requests"]
                                            if b["requests"] else None),
                       "p95_ms": percentile(b["latencies"], .95),
                       "invalid_durations": b["invalid_durations"]})
    return totals, series


def from_summary(path):
    m = json.loads(path.read_text(encoding="utf-8")).get("metrics", {})
    requests = int(m.get("http_reqs", {}).get("count", 0))
    failed_rate = float(m.get("http_req_failed", {}).get("value", 0))
    failures = round(requests * failed_rate)
    return {"requests": requests, "failures": failures,
            "availability_pct": 100 * (requests - failures) / requests if requests else None,
            "p95_ms": m.get("http_req_duration", {}).get("p(95)")}


def svg_chart(path, title, rows, key, unit, max_value=None):
    width, height, left, top, plot_w, plot_h = 900, 440, 90, 70, 760, 280
    vals = [r[key] for r in rows if r.get(key) is not None]
    maximum = max_value or (max(vals, default=1) * 1.1 or 1)
    parts = [f'<svg xmlns="http://www.w3.org/2000/svg" width="{width}" height="{height}">',
             '<rect width="100%" height="100%" fill="white"/>',
             '<style>text{font:14px Arial;fill:#172033}.title{font-size:22px;font-weight:bold}</style>',
             f'<text class="title" x="{left}" y="35">{title}</text>']
    for i in range(6):
        y = top + plot_h - plot_h * i / 5
        v = maximum * i / 5
        parts += [f'<line x1="{left}" y1="{y:.1f}" x2="{left+plot_w}" y2="{y:.1f}" stroke="#ddd"/>',
                  f'<text x="{left-8}" y="{y+5:.1f}" text-anchor="end">{v:.1f}</text>']
    gap = plot_w / max(1, len(rows))
    bar = min(55, gap * .58)
    for i, row in enumerate(rows):
        value = row.get(key)
        if value is None:
            continue
        x = left + i * gap + (gap - bar) / 2
        bh = max(1, plot_h * value / maximum)
        parts.append(f'<rect x="{x:.1f}" y="{top+plot_h-bh:.1f}" width="{bar:.1f}" height="{bh:.1f}" fill="#2563eb"/>')
        label = str(row.get("scenario", row.get("second", i)))
        parts.append(f'<text x="{x+bar/2:.1f}" y="{top+plot_h+20}" text-anchor="middle">{label[:12]}</text>')
    parts.append(f'<text x="{left}" y="{height-20}">{unit}; source k6 summary and/or raw JSONL</text></svg>')
    path.write_text("\n".join(parts), encoding="utf-8")


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument("--input", type=Path, required=True)
    parser.add_argument("--output", type=Path, required=True)
    args = parser.parse_args()
    args.output.mkdir(parents=True, exist_ok=True)
    archive_dir = args.output.parent.parent / "archive"
    archive_dir.mkdir(parents=True, exist_ok=True)
    from datetime import datetime, timezone
    stamp = datetime.now(timezone.utc).strftime("%Y%m%dT%H%M%SZ")
    for old in list(args.output.iterdir()):
        if old.is_file() and old.name != ".gitkeep":
            target = archive_dir / f"{old.stem}-{stamp}{old.suffix}"
            if target.exists():
                target = archive_dir / f"{old.stem}-{stamp}-{len(list(archive_dir.iterdir()))}{old.suffix}"
            shutil.copy2(old, target)
    summaries = []
    series_rows = []
    for path in sorted(args.input.glob("*-summary.json")):
        metrics = from_summary(path)
        raw_path = path.with_name(path.name.replace("-summary.json", ".jsonl"))
        if raw_path.exists():
            raw_totals, series = from_raw(raw_path)
            # Raw observations are primary. Keep the exported summary beside them for audit.
            metrics.update({"requests": raw_totals["requests"], "failures": raw_totals["failures"],
                            "availability_pct": 100 * (raw_totals["requests"] - raw_totals["failures"]) / raw_totals["requests"]
                            if raw_totals["requests"] else None,
                            "p95_ms": percentile(raw_totals["latencies"], .95),
                            "invalid_durations": raw_totals["invalid_durations"], "source": "raw JSONL"})
            for point in series:
                series_rows.append({"file": raw_path.name, **point})
        else:
            metrics["source"] = "summary only; raw points unavailable"
        summaries.append({"scenario": path.name.replace("-summary.json", ""), **metrics})
    if not summaries:
        print("Aucun résumé k6 trouvé; aucun résultat inventé.")
        return
    with (args.output / "scenario-metrics.csv").open("w", newline="", encoding="utf-8") as f:
        writer = csv.DictWriter(f, fieldnames=["scenario", "requests", "failures", "availability_pct", "p95_ms", "invalid_durations", "source"])
        writer.writeheader()
        writer.writerows(summaries)
    with (args.output / "time-series.csv").open("w", newline="", encoding="utf-8") as f:
        fields = ["file", "second", "requests", "failures", "availability_pct", "p95_ms", "invalid_durations"]
        writer = csv.DictWriter(f, fieldnames=fields)
        writer.writeheader()
        writer.writerows(series_rows)
    available = [r for r in summaries if r.get("availability_pct") is not None]
    svg_chart(args.output / "p95-latency.svg", "k6 p95 par scénario (ms)", summaries, "p95_ms", "ms")
    svg_chart(args.output / "availability.svg", "Disponibilité par requête (%)", summaries,
              "availability_pct", "%", 100)
    failures_rows = [dict(r, scenario=r["scenario"]) for r in summaries]
    svg_chart(args.output / "failed-requests.svg", "Requêtes en échec par scénario", failures_rows,
              "failures", "requêtes", max(1, max((r["failures"] for r in summaries), default=1)))
    if series_rows:
        for row in series_rows:
            row["scenario"] = f"{Path(row['file']).stem[:9]}:{row['second']}s"
        svg_chart(args.output / "p95-latency-over-time.svg", "p95 par tranche de 5 s", series_rows,
                  "p95_ms", "ms")
        svg_chart(args.output / "availability-over-time.svg", "Disponibilité par tranche de 5 s", series_rows,
                  "availability_pct", "%", 100)
        svg_chart(args.output / "failed-requests-over-time.svg", "Échecs par tranche de 5 s", series_rows,
                  "failures", "requêtes")
    by_scenario = defaultdict(list)
    for r in summaries:
        by_scenario[r["scenario"].rsplit("-run", 1)[0]].append(r)
    print("scenario\tN\tmédiane p95 (ms)\tétendue p95 (ms)\tmédiane dispo (%)\tdurées invalides")
    for name, group in sorted(by_scenario.items()):
        p95s = [r["p95_ms"] for r in group if r.get("p95_ms") is not None]
        avails = [r["availability_pct"] for r in group if r.get("availability_pct") is not None]
        invalid_durations = sum(r.get("invalid_durations", 0) for r in group)
        print(f"{name}\t{len(group)}\t{statistics.median(p95s) if p95s else 'À MESURER'}\t"
              f"{(max(p95s)-min(p95s)) if p95s else 'À MESURER'}\t"
              f"{statistics.median(avails) if avails else 'À MESURER'}\t{invalid_durations}")


if __name__ == "__main__":
    main()
