# k6 and failover observations

Date: 2026-11-28. The baseline result is historical; the three HA results were run against `https://192.168.56.100` with up to 30 VUs for 80 seconds. TLS certificate verification was skipped for the lab's self-signed certificate.

| Run | Requests | Failed | Request availability | p95 latency | Throughput | Outcome |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Baseline (historical) | 1,097 | 0 | 100.00% | 1.322 s | 13.68 req/s | Request and latency thresholds reported as failing in the old summary JSON despite the raw CSV showing zero errors and p95 below 2 s; rerun to replace it. |
| HA, steady | 434 | 0 | 100.00% | 5.454 s | 5.39 req/s | No request failures; p95 exceeded the 2 s target. |
| HA, web1 halted during load | 667 | 29 | 95.65% | 2.403 s | 8.31 req/s | 638 requests succeeded; HTTP failure threshold and p95 target were missed. |
| HA, lb1 paused during load | 921 | 19 | 97.94% | 1.650 s | 11.44 req/s | lb2 acquired the VIP and returned HTTP 200; p95 passed, but the HTTP failure threshold was missed. |

For these test windows, request availability is calculated as `(requests - failed requests) / requests × 100`. The steady HA run had no failed requests, but that short test does not establish the 99.9% monthly SLO. The web-failure run's 95.65% is limited to that test window and includes the time HAProxy took to mark the halted backend down.

The host reported about 6.6 GiB RAM in use and almost all 2 GiB of swap in use during the HA steady-load run. Later runs had more available memory, so their performance is not directly comparable. Repeat the baseline and HA steady tests under the same host conditions for controlled benchmark numbers.

The web-failure run halted web1 during k6; 29 requests failed while HAProxy detected the unavailable backend. The LB-failure run paused lb1 during k6; lb2 acquired the VIP and returned HTTP 200, with 19 requests failing during handoff. Afterward, lb1 was resumed and the VIP returned to it. The project owner tested NFS and confirmed the HAProxy stats page showed both web nodes.

Generated charts: `latency-comparison.svg`, `throughput-comparison.svg`, and `availability-comparison.svg`.

Per-request CSV files are kept locally but ignored by Git. The tracked summary JSON files are sufficient to regenerate the charts with `python3 results/plot_k6_results.py`.
