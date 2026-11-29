# CCDAD-Shop High-Availability Lab

CCDAD-Shop is a local WordPress and reliability-engineering lab. It runs two Nginx/PHP-FPM web nodes behind two HAProxy load balancers. Keepalived moves a virtual IP (VIP) between the load balancers. MariaDB, Redis, and NFS run on one shared data node.

This repository is intended for coursework and testing on a private virtual network. It is not a production deployment and contains no production customer data.

## Architecture

| Node | Role | Private address |
| --- | --- | --- |
| `lb1` | HAProxy, Keepalived, TLS; preferred initial VIP owner | `192.168.122.21` |
| `lb2` | HAProxy, Keepalived, TLS; standby VIP owner | `192.168.122.22` |
| VIP | HTTPS entry point | `192.168.122.100` |
| `web1` | Nginx, PHP-FPM, WordPress | `192.168.122.11` |
| `web2` | Nginx, PHP-FPM, WordPress | `192.168.122.12` |
| `data` | MariaDB, Redis, NFS server | `192.168.122.30` |
| `baseline` | Optional Apache/mod_php comparison VM | `192.168.122.10` |

Addresses are defined in [`ansible/group_vars/all/lab-network.json`](ansible/group_vars/all/lab-network.json). The default HA lab consists of five Debian 12 VMs. `baseline` is optional and excluded from the default Vagrant startup. The Vagrantfile defines NAT plus a private network; its private adapter uses `auto_config: false`, so confirm the guest's private interface has the expected address before using the Ansible inventory.

### Request and shared-state flow

1. A browser connects over HTTPS to the VIP. HAProxy terminates TLS and distributes requests to the web nodes.
2. HAProxy checks `/healthz` on each web node. The endpoint checks PHP execution, MariaDB, Redis, and that the uploads mount path exists. The supervision page's NFS test separately verifies temporary write/read/delete operations.
3. PHP sessions are stored in Redis so a session can continue when requests land on different web nodes.
4. WordPress uploads are written to the NFS export `/srv/nfs/wordpress-uploads`, mounted at `/var/www/html/wp-content/uploads` on both web nodes.
5. Keepalived uses VRRP to transfer the VIP if the active load balancer becomes unhealthy.

The data node is a single point of failure: this lab does not replicate or fail over MariaDB, Redis, or NFS. The TLS certificate is self-signed and is not trusted by public browsers.

### TLS certificate lifecycle

HAProxy terminates TLS on port `443` and redirects HTTP on port `80` to HTTPS. The current lab role creates a 30-day self-signed certificate with the VIP in its subject alternative names. A persistent systemd timer checks it daily and replaces it when it has seven days or less remaining; the renewal script atomically installs the new PEM file and reloads HAProxy. This is automatic renewal for the isolated lab certificate, not ACME or a publicly trusted certificate. Each load balancer manages its local certificate independently.

## Prerequisites

- Windows 11 with VMware Workstation and the Vagrant VMware Desktop provider, or a compatible Vagrant/VMware host.
- WSL2 Ubuntu for Ansible and the SRE scripts. Install Vagrant, Ansible, Python 3, `curl`, SSH, and k6 in the environment where commands will run.
- Enough host memory for the five VMs and the host OS. The VMware definitions allocate about 2.75 GiB to the default VMs; the optional baseline adds 768 MiB.
- Ansible SSH keys readable from WSL. `ansible/inventory-vmware.ini` currently references `/home/asus_vivobook/.ssh/vagrant-keys/`. Adjust the inventory paths for your WSL account as needed. Keep private keys and the Vault password file private; never paste or commit their contents.
- A working host-only VMware network matching `192.168.122.0/24`. Check for overlapping VPN, LAN, WSL, or other VM networks.

WSL2 NAT networking may not route to VMware's VMnet1 host-only subnet. First test the VIP and guest addresses from Windows. If Windows can connect but WSL cannot, inspect WSL's network mode and routes before changing VM configuration.

## Start and provision the lab

From Windows PowerShell at the repository root, start the data node before the web nodes:

```powershell
vagrant up --provider=vmware_desktop data
vagrant up --provider=vmware_desktop --no-parallel web1 web2 lb1 lb2
```

Provision the HA stack from WSL:

```bash
ANSIBLE_CONFIG=ansible/ansible.cfg ANSIBLE_VAULT_PASSWORD_FILE=ansible/.vault_pass \
  ansible-playbook -i ansible/inventory-vmware.ini ansible/site.yml
```

The playbook configures the data services first, then web nodes one at a time, and finally both load balancers. It installs WordPress, configures the shared Redis session handler and NFS mount, and deploys the health and demonstration pages. Vagrant startup and Ansible provisioning are separate steps in this project.

For the optional comparison VM, start it from Windows PowerShell, then provision it from WSL:

```powershell
vagrant up --provider=vmware_desktop baseline
```

```bash
ANSIBLE_CONFIG=ansible/ansible.cfg ANSIBLE_VAULT_PASSWORD_FILE=ansible/.vault_pass \
  ansible-playbook -i ansible/inventory-vmware.ini ansible/baseline.yml
```

Before running Ansible, ensure the inventory's SSH key paths and `ansible/.vault_pass` match your local WSL setup. Do not put passwords or key material in this README.

## Access the application

- WordPress: <https://192.168.122.100/>
- WordPress administration: <https://192.168.122.100/wp-admin/>
- HA supervision plugin: **Supervision CCDAD-Shop** in the administration menu (install with the command below if it is not present).
- Health endpoint: <https://192.168.122.100/healthz>
- Shared PHP session demonstration: <https://192.168.122.100/info.php>
- HAProxy statistics: <http://192.168.122.21:8404/> and <http://192.168.122.22:8404/>
- HA demonstration portal: <http://192.168.122.11/ha-demo/> or <http://192.168.122.12/ha-demo/>

The browser will warn about the lab's self-signed certificate. The supervision probe allows that certificate only for the configured VIP origin; do not disable TLS verification globally.

## Install the supervision plugin

From WSL at the repository root, with both web nodes reachable and the Vault password file configured:

```bash
bash scripts/sre/install-wordpress-plugin.sh
```

The script copies the local plugin source and configuration to both web nodes, prepares its upload directory, activates it in WordPress, and checks activation. The administration page provides a functional home-page probe, HA session-continuity check with a masked Redis-backed session fingerprint, live node/service status, temporary MariaDB CRUD and Redis SET/GET/DEL checks, an NFS write/read/delete probe, and a persistent test-product catalogue. Its upload form accepts JPG, PNG, GIF, PDF, and TXT files up to 5 MiB in the shared uploads directory.

## Tests and operations

Run the non-disruptive SRE prechecks first:

```bash
bash scripts/sre/00-prechecks.sh
```

The project includes k6 load scenarios, failover tests for each web and load-balancer node, a rolling update, NFS verification, and result analysis. Start with [`docs/sre/README.md`](docs/sre/README.md) for prerequisites, scenario order, confirmation prompts, effects, and commands. Failure and rolling-update scripts deliberately stop services or drain nodes; they are not read-only diagnostics. Do not run them against a system you cannot interrupt.

The lightweight k6 scenario is [`tests/load.js`](tests/load.js). Local PHP helper tests are in [`tests/test_supervision.py`](tests/test_supervision.py) and require PHP CLI and pytest. Example result files and graphs are stored under `results/` and `results/sre/`.

## Repository map

```text
ansible/                 Inventory, playbooks, roles, and templates
scripts/sre/             Prechecks, deployment, NFS check, benchmarks, failover
wordpress-plugins/       Local CCDAD-Shop supervision plugin
tests/                   k6 load scenario and PHP helper tests
docs/sre/                SRE scenario guide
results/                 Captured reports, metrics, and charts
```

## Results and interpretation

Treat result files as observations from their recorded run, not as promises of future availability. Some older summaries use the former `192.168.56.x` network while the current inventory uses `192.168.122.x`; compare only runs with matching configuration and workload. Availability is measured over each short test window as `(requests - failed requests) / requests`. A short benchmark does not establish monthly availability or a production SLO.

## Known limitations

- MariaDB, Redis, and NFS share one data VM and have no redundancy in this lab.
- The TLS certificate is self-signed.
- The self-signed certificate is generated independently on each load balancer; a VIP failover can therefore present a different certificate fingerprint.
- Private-network routing from WSL2 depends on the WSL networking mode and Windows host configuration.
- Load-test results depend on host resources and VM contention; p95 thresholds can fail even when no HTTP request fails.
- The baseline and HA workloads are comparable only when run with the same test profile, target capacity, and host conditions.
