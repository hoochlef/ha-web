# Reliability Test Procedures

These procedures use the scripts in `scripts/sre/`, the k6 scenario in `tests/load.js`, and the VMware inventory in `ansible/inventory-vmware.ini`. The scripts are configured for the current lab network and VIP `192.168.122.100`.

## Environment and prerequisites

Run the procedures from WSL Ubuntu at the repository root. The VMware inventory contains SSH key paths under `/home/asus_vivobook/.ssh/vagrant-keys/`; confirm that these paths match the local environment before running Ansible. The scripts require Ansible, k6, Python 3, and curl. Do not run scenarios in parallel.

The failure and rolling-update procedures stop services or drain web nodes while load is running. Read each script's preconditions and enter its requested confirmation word only when the described environment is ready.

## Scenario order

### 1. Baseline

Start and provision only the optional baseline VM. Stop the HA VMs before the baseline measurement. From WSL, run:

```bash
bash scripts/sre/10-benchmark-baseline.sh
```

The script requests the confirmation word `BASELINE` and runs the baseline scenario three times. The default target is `http://192.168.122.10`; override it with `BASELINE_URL` if needed.

### 2. HA steady load

Stop the baseline VM and start the `data`, `web1`, `web2`, `lb1`, and `lb2` VMs. Provision the stack and verify the inventory, service reachability, VIP, and HAProxy before measuring. Run:

```bash
bash scripts/sre/00-prechecks.sh
bash scripts/sre/11-benchmark-ha.sh
```

The benchmark requests confirmation with `HA` and runs three tests against `https://192.168.122.100` by default.

### 3. Web-server failure under load

With the HA stack running and baseline stopped, run:

```bash
bash scripts/sre/20-panne-web1.sh
```

The script requests confirmation with `PANNE-WEB1`. It runs three tests, stops Nginx on `web1` during load, and starts it again. A rollback handler attempts to restart Nginx if the procedure exits while the simulated failure is active.

### 4. Load-balancer failure under load

Ensure the VIP is on `lb1`, `lb2` is healthy, all HA VMs are running, and baseline is stopped. Run:

```bash
bash scripts/sre/21-panne-lb1.sh
```

The script requests confirmation with `PANNE-LB1`. It runs three tests, stops Keepalived on `lb1` during load, and starts it again. A rollback handler attempts to restart Keepalived if needed.

### 5. Rolling update

Verify that the HA stack is healthy and review the target deployment before running:

```bash
bash scripts/sre/30-rolling-update.sh
```

The script requests confirmation with `ROLLING`. It drains each web node from both HAProxy instances, waits for active connections to finish, runs the Ansible playbook for that node, checks its health endpoint, NFS mount, MariaDB port, and Redis port, then returns it to service. It also checks that the PHP session counter increases through the load-balanced URL. If a node cannot drain or a check fails, the script exits and attempts to restore a drained node.

The script uses a fixed 80-second k6 profile. If a rolling update exceeds that test window, the load result is inconclusive.

### 6. Recalculate graphs and metrics

The benchmark and failure scripts call the analysis script after their runs. To recalculate from the available SRE result files manually, run:

```bash
python3 scripts/sre/40-analyse.py --input results/sre --output results/sre/graphs
```

The analysis reads k6 summary JSON files and, when available, raw JSONL observations. It writes CSV summaries and SVG charts under `results/sre/graphs/`; previous graph files are archived under `results/archive/`.

## Interpreting the tracked results

The summaries and comparison charts directly under `results/` are historical and refer to `192.168.56.100`. The current inventory and SRE scripts use `192.168.122.x`. Keep this distinction when reviewing old measurements; results from the two network configurations are not interchangeable.

Availability is calculated per test as `(requests - failed requests) / requests * 100`. Compare the observed result with the 99.9% target, and report the test window and request count. A short load test does not establish monthly availability.
