#!/usr/bin/env python3
"""Build SVG comparison charts from the checked-in k6 summary JSON files."""

import json
from pathlib import Path


ROOT = Path(__file__).resolve().parent
RUNS = [
    ("Baseline", "baseline-summary.json", "#64748b"),
    ("HA steady", "ha-load-summary.json", "#2563eb"),
    ("Web failure", "web-failover-summary.json", "#ea580c"),
    ("LB failure", "lb-failover-captured-summary.json", "#16a34a"),
]


def load_run(label, summary_name, color):
    summary = json.loads((ROOT / summary_name).read_text())["metrics"]
    requests = int(summary["http_reqs"]["count"])
    failures = round(requests * summary["http_req_failed"]["value"])
    return {
        "label": label,
        "color": color,
        "requests": requests,
        "failures": failures,
        "availability": 100 * (requests - failures) / requests,
        "p95_ms": summary["http_req_duration"]["p(95)"],
        "rps": summary["http_reqs"]["rate"],
    }


def chart(filename, title, metric, unit, maximum, formatter, note):
    width, height = 1000, 540
    left, top, plot_width, plot_height = 100, 105, 830, 300
    baseline_y = top + plot_height
    bars = [load_run(*run) for run in RUNS]
    bar_width = 140
    gap = (plot_width - len(bars) * bar_width) / (len(bars) + 1)
    parts = [
        f'<svg xmlns="http://www.w3.org/2000/svg" width="{width}" height="{height}" viewBox="0 0 {width} {height}">',
        '<rect width="100%" height="100%" fill="#ffffff"/>',
        '<style>text{font-family:Arial,sans-serif;fill:#172033}.title{font-size:27px;font-weight:700}.axis{font-size:14px}.value{font-size:16px;font-weight:700}.note{font-size:14px;fill:#475569}</style>',
        f'<text class="title" x="{left}" y="45">{title}</text>',
    ]
    for tick in range(6):
        value = maximum * tick / 5
        y = baseline_y - plot_height * tick / 5
        parts.append(f'<line x1="{left}" y1="{y:.1f}" x2="{left + plot_width}" y2="{y:.1f}" stroke="#e2e8f0"/>')
        parts.append(f'<text class="axis" x="{left - 12}" y="{y + 5:.1f}" text-anchor="end">{formatter(value)}</text>')
    for index, run in enumerate(bars):
        x = left + gap + index * (bar_width + gap)
        value = run[metric]
        bar_height = max(2, plot_height * value / maximum)
        y = baseline_y - bar_height
        parts.append(f'<rect x="{x:.1f}" y="{y:.1f}" width="{bar_width}" height="{bar_height:.1f}" rx="5" fill="{run["color"]}"/>')
        parts.append(f'<text class="value" x="{x + bar_width / 2:.1f}" y="{y - 10:.1f}" text-anchor="middle">{formatter(value)}</text>')
        parts.append(f'<text class="axis" x="{x + bar_width / 2:.1f}" y="{baseline_y + 28}" text-anchor="middle">{run["label"]}</text>')
        parts.append(f'<text class="axis" x="{x + bar_width / 2:.1f}" y="{baseline_y + 50}" text-anchor="middle">{run["requests"]} requests, {run["failures"]} failed</text>')
    parts.extend([
        f'<text class="axis" x="25" y="{top + plot_height / 2}" text-anchor="middle" transform="rotate(-90 25 {top + plot_height / 2})">{unit}</text>',
        f'<text class="note" x="{left}" y="500">{note}</text>',
        '</svg>',
    ])
    (ROOT / filename).write_text("\n".join(parts))


chart(
    "latency-comparison.svg",
    "k6 p95 response time",
    "p95_ms",
    "milliseconds",
    6000,
    lambda value: f"{value / 1000:.1f}s" if value >= 1000 else f"{value:.0f}ms",
    "Baseline is historical; HA runs were captured with the host under memory and swap pressure.",
)
chart(
    "throughput-comparison.svg",
    "k6 request throughput",
    "rps",
    "requests per second",
    20,
    lambda value: f"{value:.1f}",
    "30-VU staged tests; the failure runs include their respective handoff intervals.",
)
chart(
    "availability-comparison.svg",
    "Request success during each k6 run",
    "availability",
    "successful requests (%)",
    100,
    lambda value: f"{value:.1f}%",
    "Request availability = (requests - failed requests) / requests; not monthly uptime.",
)

print("Wrote three SVG comparison charts to", ROOT)
