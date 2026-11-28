# High-Availability Web Hosting Lab

A local WordPress deployment built with Vagrant and Ansible. The lab compares a single-server Apache/mod_php baseline with an HA stack using Nginx, PHP-FPM, shared state, and redundant load balancers.

## Architecture

| Role | Services | Address |
| --- | --- | --- |
| Load balancers | HAProxy, Keepalived, TLS | lb1 `192.168.56.21`, lb2 `192.168.56.22`, VIP `192.168.56.100` |
| Web | Nginx, PHP-FPM, WordPress | web1 `192.168.56.11`, web2 `192.168.56.12` |
| Data | MariaDB, Redis, NFS | `192.168.56.30` |
| Baseline | Apache/mod_php, MariaDB, WordPress | `192.168.56.10` (optional) |

HAProxy balances requests across the web nodes and checks their `/healthz` endpoint. Keepalived moves the VIP between the load balancers. MariaDB stores WordPress data, Redis shares PHP sessions, and NFS shares uploads. The baseline VM is excluded from the default `vagrant up` to reduce host memory use.

## Deploy

Requirements: Vagrant, VirtualBox, Ansible, and k6 for load tests.

```sh
vagrant up
cd ansible
ansible-playbook site.yml
```

The baseline is provisioned separately:

```sh
vagrant up baseline
cd ansible
ansible-playbook baseline.yml
```

## Access and tests

- WordPress: `https://192.168.56.100/`
- Node/session check: `https://192.168.56.100/info.php`
- HAProxy stats: `http://192.168.56.21:8404/`
- Load test: `k6 run --env BASE_URL=https://192.168.56.100 tests/load.js`

The local TLS certificates are self-signed, so browsers show a trust warning. The k6 script skips certificate verification for this lab. Per-request CSV files are ignored by Git; summary JSON and charts are kept under `results/`.

## Measured results

| Scenario | Requests | Failed | Request availability | p95 latency |
| --- | ---: | ---: | ---: | ---: |
| Baseline (historical) | 1,097 | 0 | 100.00% | 1.32 s |
| HA, steady | 434 | 0 | 100.00% | 5.45 s |
| Web node halted during load | 667 | 29 | 95.65% | 2.40 s |
| lb1 paused during load | 921 | 19 | 97.94% | 1.65 s |

Availability is calculated per test as `(requests - failures) / requests`. These short test windows do not establish the 99.9% monthly SLO. Host memory and swap pressure varied between runs, so the baseline and HA performance figures are not a controlled comparison. See [test details](results/test-results.md), [latency](results/latency-comparison.svg), [throughput](results/throughput-comparison.svg), and [availability](results/availability-comparison.svg).

## Limits

The certificates are not issued by a trusted CA. The data VM is a single point of failure; database redundancy is outside this lab's current design.
