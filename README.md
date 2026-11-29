# High-Availability Web Hosting Lab

This repository implements Project 04, a local high-availability web hosting lab. It deploys WordPress on two web servers behind two redundant HAProxy load balancers. Keepalived manages a virtual IP address (VIP). Redis shares PHP sessions between web servers, and NFS shares WordPress uploads.

## Architecture

| Role | Services | Current address |
| --- | --- | --- |
| Load balancers | HAProxy, Keepalived, TLS | `lb1` `192.168.122.21`; `lb2` `192.168.122.22`; VIP `192.168.122.100` |
| Web servers | Nginx, PHP-FPM, WordPress | `web1` `192.168.122.11`; `web2` `192.168.122.12` |
| Shared data | MariaDB, Redis, NFS | `data` `192.168.122.30` |
| Optional baseline | Apache, mod_php, WordPress | `baseline` `192.168.122.10` |

The addresses above come from [`ansible/group_vars/all/lab-network.json`](ansible/group_vars/all/lab-network.json). The baseline VM is excluded from the default Vagrant startup.

## How high availability works

- HAProxy distributes HTTPS requests across `web1` and `web2`. It checks each server's `/healthz` endpoint every two seconds and removes an unhealthy server after three failed checks.
- Keepalived uses VRRP to move the VIP between `lb1` and `lb2` if the active load balancer fails.
- PHP-FPM stores sessions in Redis on the shared data VM, so either web server can read the same PHP session. HAProxy itself does not configure sticky sessions.
- NFS stores WordPress uploads in a directory shared by both web servers.
- HAProxy terminates TLS. The lab creates a self-signed certificate and checks it daily for renewal; it is not a publicly trusted certificate.

MariaDB, Redis, and NFS currently run on one data VM. The project does not provide failover for that VM.

## Deploy with Vagrant and Ansible

The default Vagrant provider is VirtualBox. Start the shared data VM first, then the remaining default VMs:

```sh
vagrant up data
vagrant up --no-parallel
```

Provision the high-availability stack from the repository root:

```sh
ansible-playbook -i ansible/inventory.ini ansible/site.yml
```

The optional single-server baseline is provisioned separately:

```sh
vagrant up baseline
ansible-playbook -i ansible/inventory.ini ansible/baseline.yml
```

## Access

- WordPress: <https://192.168.122.100/>
- Web node and PHP session check: <https://192.168.122.100/info.php>
- HAProxy statistics on `lb1`: <http://192.168.122.21:8404/>
- HAProxy statistics on `lb2`: <http://192.168.122.22:8404/>

The local TLS certificate is self-signed, so a browser will show a certificate warning. The `info.php` check displays the responding web host and increments a counter stored in the shared PHP session.

## Load and failover tests

The basic k6 scenario is in [`tests/load.js`](tests/load.js). It sends requests to the WordPress home page and measures request failures and latency. The script skips TLS verification for the lab certificate.

For the repeatable SRE scenarios, see [`docs/sre/README.md`](docs/sre/README.md). Those scripts use the VMware inventory and the current `192.168.122.x` network. They run load tests, simulate web and load-balancer failures, and perform a rolling update. Failure and update scenarios affect running services; use the documented preconditions and confirmation prompts.

## Recorded results

The tracked results under `results/` are historical measurements. They were collected against `192.168.56.100`, while the current Vagrant and Ansible configuration uses `192.168.122.x`. Do not treat those measurements as a fresh run of the current configuration.

| Scenario | Requests | Failed | Observed availability | p95 latency |
| --- | ---: | ---: | ---: | ---: |
| Baseline (historical) | 1,097 | 0 | 100.00% | 1.32 s |
| HA, steady load | 434 | 0 | 100.00% | 5.45 s |
| `web1` halted during load | 667 | 29 | 95.65% | 2.40 s |
| `lb1` paused during load | 921 | 19 | 97.94% | 1.65 s |

Observed availability is calculated as `(requests - failed requests) / requests * 100`. The two failover runs recorded request failures, so these observations do not meet the 99.9% availability target. The baseline and HA runs were not a controlled performance comparison; the recorded HA p95 latency was higher than the historical baseline p95. These short tests do not establish monthly availability.

Charts and source summaries are in `results/`. The historical chart files are `latency-comparison.svg`, `throughput-comparison.svg`, and `availability-comparison.svg`.

## Project limits

- The data VM is a single point of failure.
- The lab TLS certificate is self-signed.
- The historical results use an older network address range than the current configuration.
