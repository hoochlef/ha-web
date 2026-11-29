# SRE Test and Operations Guide

This guide documents the reliability scripts in `scripts/sre/` for the CCDAD-Shop lab. They target the VMware inventory at `ansible/inventory-vmware.ini`, the `192.168.122.0/24` private network, and the HTTPS VIP `192.168.122.100` by default.

> **These are operational tests, not read-only diagnostics.** Benchmark scripts write result files. The NFS check creates and removes a temporary file. Failure tests stop and restart services, and the rolling update drains and redeploys web nodes. Run them only in the lab, after reading the scenario preconditions, and never in parallel.

## Topology and dependencies

| Node | Address | Role |
| --- | --- | --- |
| `lb1` | `192.168.122.21` | HAProxy and Keepalived |
| `lb2` | `192.168.122.22` | HAProxy and Keepalived |
| VIP | `192.168.122.100` | HTTPS endpoint used by load tests |
| `web1` | `192.168.122.11` | Nginx, PHP-FPM, WordPress |
| `web2` | `192.168.122.12` | Nginx, PHP-FPM, WordPress |
| `data_vm` | `192.168.122.30` | MariaDB, Redis, NFS |
| `baseline` | `192.168.122.10` | Optional Apache/mod_php comparison |

The lab network is read from `ansible/group_vars/all/lab-network.json`. The web nodes use the shared MariaDB database, Redis PHP session store, and NFS uploads export. The data VM is a single point of failure.

## Workstation prerequisites

Run the commands from WSL2 Ubuntu, in the repository root. Required commands include `ansible`, `ansible-playbook`, `k6`, `python3`, `curl`, and SSH. The project also requires the VMware Vagrant provider on the Windows host.

The SRE library uses these paths by default:

- Inventory: `ansible/inventory-vmware.ini`
- Ansible configuration: `ansible/ansible.cfg`
- Vault password file: `ansible/.vault_pass`
- SSH private keys: paths configured in the VMware inventory (currently under `/home/asus_vivobook/.ssh/vagrant-keys/`)

Make sure those files are available to WSL and the key paths match your account. Keep the Vault password and private keys out of source control, screenshots, and terminal output. The helper scripts export `ANSIBLE_CONFIG` and `ANSIBLE_VAULT_PASSWORD_FILE` automatically.

WSL2 NAT networking may not route to VMware VMnet1. Verify the VIP from Windows first; if Windows can reach it and WSL cannot, inspect WSL's routes/networking mode before changing the lab. Also check for overlapping VPN, LAN, WSL, or VM subnets.

## Prepare the lab

Start the data VM first, then the HA nodes from the repository root in Windows PowerShell:

```powershell
vagrant up --provider=vmware_desktop data
vagrant up --provider=vmware_desktop --no-parallel web1 web2 lb1 lb2
```

Provision the cluster from WSL:

```bash
ANSIBLE_CONFIG=ansible/ansible.cfg ANSIBLE_VAULT_PASSWORD_FILE=ansible/.vault_pass \
  ansible-playbook -i ansible/inventory-vmware.ini ansible/site.yml
```

The `site.yml` playbook configures data, web, and load-balancer roles. Startup and provisioning are separate. Check the inventory, private interface addresses, SSH access, and secret-file paths before running the playbook.

The optional baseline requires a separate start and provisioning step. Do not run baseline and HA load tests at the same time:

```powershell
vagrant up --provider=vmware_desktop baseline
```

```bash
ANSIBLE_CONFIG=ansible/ansible.cfg ANSIBLE_VAULT_PASSWORD_FILE=ansible/.vault_pass \
  ansible-playbook -i ansible/inventory-vmware.ini ansible/baseline.yml
```

## TLS termination and certificate renewal

HAProxy terminates client TLS on port `443`; port `80` redirects to HTTPS, and backend traffic to the web nodes uses HTTP on the isolated lab network. The load-balancer role creates a 30-day self-signed certificate containing the VIP address in its subject alternative names. A persistent systemd timer checks daily. When the certificate has seven days or less remaining (or is missing/invalid), the renewal script creates a replacement, atomically installs the combined certificate/key PEM, and reloads HAProxy if it is active.

This is automatic renewal of a lab self-signed certificate, not a public CA or ACME integration. The two load balancers currently generate certificates independently, so a VIP failover can present a different certificate fingerprint and cause a browser warning. Do not use this certificate setup for an internet-facing service.

Inspect the timer and the certificate on each load balancer from WSL:

```bash
export ANSIBLE_CONFIG=ansible/ansible.cfg
export ANSIBLE_VAULT_PASSWORD_FILE=ansible/.vault_pass

for host in lb1 lb2; do
  ansible "$host" -i ansible/inventory-vmware.ini -b -m command \
    -a 'systemctl is-enabled renew-haproxy-certificate.timer && systemctl is-active renew-haproxy-certificate.timer'
  ansible "$host" -i ansible/inventory-vmware.ini -b -m command \
    -a 'openssl x509 -in /etc/haproxy/certs/lab.pem -noout -subject -issuer -dates -ext subjectAltName'
  ansible "$host" -i ansible/inventory-vmware.ini -b -m command \
    -a 'haproxy -c -f /etc/haproxy/haproxy.cfg && systemctl is-active haproxy'
done
```

The dashboard/browser probe allows the self-signed certificate only for the configured VIP origin. `curl -k` is used by lab checks; avoid disabling certificate verification globally.

## Safe prechecks and NFS validation

### Cluster prechecks

```bash
bash scripts/sre/00-prechecks.sh
```

This checks that the inventory parses, Ansible can reach the data/web/load-balancer hosts, the VIP responds over HTTPS, HAProxy is active, and HAProxy stats are readable from `lb1`. The HTTPS request uses `curl -k` for the lab's self-signed certificate.

### Shared uploads/NFS check

```bash
bash scripts/sre/60-check-nfs.sh
```

The script checks the uploads mount on both web nodes and runs the plugin's temporary filesystem probe. It then writes a uniquely named marker as `www-data` through `web1`, reads it from both web nodes, and removes the temporary file on exit. It also checks the plugin style output and database catalogue. This test writes a temporary file and should not be described as strictly read-only.

## Scenario order

Run one scenario at a time. Scripts prompt for the exact confirmation word shown below. A cancelled confirmation exits without starting that scenario.

### 1. Baseline load

Precondition: baseline is active and provisioned; all HA VMs are stopped. The script creates three k6 runs against `http://192.168.122.10` by default.

```bash
bash scripts/sre/10-benchmark-baseline.sh
```

Confirmation: `BASELINE`. Override the target with `BASELINE_URL` if appropriate.

### 2. HA steady-state load

Precondition: `data`, `web1`, `web2`, `lb1`, and `lb2` are active and healthy; baseline is stopped. Run prechecks first. The script creates three runs against the VIP.

```bash
bash scripts/sre/00-prechecks.sh
bash scripts/sre/11-benchmark-ha.sh
```

Confirmation: `HA`. Override the target with `HA_URL` if required.

### 3. Web-node failure

The web failure scripts run k6 while stopping Nginx on one web node for about 12 seconds after 58 seconds of load. They perform three runs and collect HTTP probes approximately every 250 ms. A cleanup handler attempts to start Nginx if the script exits while the failure is active.

```bash
bash scripts/sre/20-panne-web1.sh
bash scripts/sre/23-panne-web2.sh
```

Confirm with `PANNE-WEB1` or `PANNE-WEB2`, respectively. The other web node must be healthy and the baseline VM must be stopped.

### 4. Load-balancer failure

These scripts stop Keepalived during load to measure VIP failover. `21-panne-lb1.sh` requires the VIP to start on `lb1`. `22-panne-lb2.sh` first moves the VIP to `lb2`, then tests the failure and restores the nodes' Keepalived services. Both scripts perform three runs and have cleanup handlers.

```bash
bash scripts/sre/21-panne-lb1.sh
bash scripts/sre/22-panne-lb2.sh
```

Confirm with `PANNE-LB1` or `PANNE-LB2`. Keep both web nodes healthy and stop the baseline VM first. Watch the console and confirm the VIP returns to a known owner after the test.

### 5. Rolling update

The rolling-update script runs k6 while draining `web1`, then `web2`, from both HAProxy instances. For each web node it waits up to 60 seconds for active connections to drain, runs the Ansible playbook limited to that node, checks `/healthz`, the NFS mount, and TCP reachability to MariaDB and Redis, then returns the node to service. It also checks that the PHP session counter advances through the VIP.

```bash
bash scripts/sre/30-rolling-update.sh
```

Confirm with `ROLLING` only after prechecks pass and the target playbook is reviewed. Its k6 profile is fixed at 80 seconds; if the Ansible update outlasts that window, the load result is inconclusive. If drain times out, the script cancels and tries to return the node to service.

### 6. Full campaign

`50-run-all.sh` sequences baseline, steady load, all four failure scenarios, and rolling update. It has an outer `ALL` confirmation and each individual script asks for its own confirmation. It can cause extended service interruptions; run only when you intend the entire campaign.

```bash
bash scripts/sre/50-run-all.sh
# Or skip the baseline stage:
bash scripts/sre/50-run-all.sh --skip-baseline
```

## Supervision plugin

Install or update the local WordPress plugin on both web nodes with:

```bash
bash scripts/sre/install-wordpress-plugin.sh
```

Then sign in at `https://192.168.122.100/wp-admin/` and open **Supervision CCDAD-Shop**. The dashboard includes home-page content/HTTP/latency checks, PHP session continuity through `/info.php` with a masked fingerprint of its Redis-backed session ID, live topology, database CRUD, Redis SET/GET/DEL, NFS filesystem checks, product catalogue CRUD, and uploads. The fingerprint is a truncated SHA-256 digest; the session ID itself is never rendered. Uploads accept JPG, PNG, GIF, PDF, or TXT with a 5 MiB application limit and are stored in the shared `wp-content/uploads/ccdshop-supervision` directory. The upload panel is intended for test files.

## Result files and analysis

Each scenario creates a UTC-stamped directory under `results/sre/`. Depending on the script, it contains k6 JSONL data, k6 summary JSON, probe and event logs, a short Markdown report, and graphs. The aggregate analyzer can be run manually:

```bash
python3 scripts/sre/40-analyse.py --input results/sre --output results/sre/graphs
```

It writes CSV metrics and SVG charts. Treat output as measurements of the recorded test window, not as a service-level guarantee. The analysis may encounter incomplete or invalid durations; review the raw summaries and logs when interpreting p95 or availability.

Historical result files may use `192.168.56.x`, while the current inventory uses `192.168.122.x`. Do not compare them as if they were collected under the same topology. For each test, report the scenario, run count, request count, failed requests, availability, p95 latency, test duration, and any threshold failures. A short lab test cannot establish monthly availability.

## Troubleshooting pointers

- **Ansible timeout:** check that Windows and WSL can route to the host-only subnet, that each VM has its expected address, and that the inventory key paths are valid.
- **Vault error:** verify `ansible/.vault_pass` is readable by WSL; never print its contents to diagnose it.
- **VIP unavailable:** run prechecks, inspect both HAProxy/Keepalived services, VIP ownership, backend status, and the `/healthz` result.
- **NFS check fails:** inspect the mount source and filesystem type on both web nodes, export availability on the data node, and write/read permissions as `www-data`.
- **k6 threshold exit code 99:** k6 crossed one or more configured thresholds; its result files are still useful observations. Distinguish threshold failure from a script or connectivity error.
- **Rolling update cancellation:** inspect connection counts and Ansible output. The script may attempt to restore a drained node, but verify HAProxy server state after any interruption.
