<?php
require __DIR__ . '/layout.php';
$config = require __DIR__ . '/config.php';

render_header('Monitoring temps réel', 'monitoring');
?>

<h1>Monitoring des VMs et services</h1>
<p class="subtitle">
    Vérification en direct depuis le cluster (rafraîchissement toutes les 2 secondes).
</p>

<div class="card">
    <div style="display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:10px; margin-bottom:12px;">
        <div>
            <strong>Dernière mesure :</strong> <span id="last-update">—</span>
            · <strong>API servie par :</strong> <span id="served-by">—</span>
        </div>
        <div style="display:flex; gap:8px;">
            <button type="button" id="btn-refresh" class="btn-secondary">Rafraîchir</button>
            <button type="button" id="btn-toggle" class="btn-secondary">Pause</button>
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th>VM</th>
                <th>Adresse IP</th>
                <th>Rôle</th>
                <th>Services &amp; Latence</th>
                <th>État global</th>
            </tr>
        </thead>
        <tbody id="vm-table-body">
            <tr><td colspan="5" class="muted">Chargement des sondes…</td></tr>
        </tbody>
    </table>
</div>

<div class="grid-2">
    <div class="card">
        <h2>Test Round-Robin &amp; Session Redis en direct</h2>
        <p class="muted">
            Envoie 10 requêtes consécutives vers <code>/info.php</code> via la VIP pour observer la répartition
            entre <code>web1</code> et <code>web2</code> et la continuité du compteur de session.
        </p>
        <button type="button" id="btn-rr">Lancer 10 requêtes</button>
        <div id="rr-summary" style="margin-top:12px;" class="muted">En attente…</div>
        <pre id="rr-log" style="margin-top:10px; max-height:200px;"></pre>
    </div>

    <div class="card">
        <h2>Interfaces HAProxy Statistics</h2>
        <p class="muted">
            Accès direct aux tableaux de bord natifs HAProxy sur chaque répartiteur de charge (port 8404) :
        </p>
        <table>
            <tbody>
                <tr>
                    <td><strong>lb1</strong></td>
                    <td><code>http://<?= htmlspecialchars($config['nodes']['lb1'], ENT_QUOTES, 'UTF-8') ?>:8404/</code></td>
                </tr>
                <tr>
                    <td><strong>lb2</strong></td>
                    <td><code>http://<?= htmlspecialchars($config['nodes']['lb2'], ENT_QUOTES, 'UTF-8') ?>:8404/</code></td>
                </tr>
                <tr>
                    <td><strong>VIP</strong></td>
                    <td><code>https://<?= htmlspecialchars($config['nodes']['vip'], ENT_QUOTES, 'UTF-8') ?>/</code></td>
                </tr>
            </tbody>
        </table>
    </div>
</div>

<script>
(function () {
    let paused = false;
    let timer = null;

    const tbody = document.getElementById('vm-table-body');
    const lastUpdate = document.getElementById('last-update');
    const servedBy = document.getElementById('served-by');
    const btnToggle = document.getElementById('btn-toggle');
    const btnRefresh = document.getElementById('btn-refresh');

    function escapeHtml(str) {
        return String(str).replace(/[&<>"']/g, s => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'
        }[s]));
    }

    async function fetchStatus() {
        try {
            const res = await fetch('api-status.php', { cache: 'no-store' });
            if (!res.ok) throw new Error('HTTP ' + res.status);
            const data = await res.json();

            lastUpdate.textContent = data.timestamp;
            servedBy.textContent = data.served_by;

            tbody.innerHTML = data.vms.map(vm => {
                const entries = Object.entries(vm.checks);
                const allUp = entries.every(([, c]) => c.up);
                const anyUp = entries.some(([, c]) => c.up);
                const globalBadge = allUp
                    ? '<span class="badge badge-ok">UP</span>'
                    : (anyUp ? '<span class="badge badge-warn">DÉGRADÉ</span>' : '<span class="badge badge-down">DOWN</span>');

                const checksHtml = entries.map(([label, c]) => {
                    const cls = c.up ? 'badge-ok' : 'badge-down';
                    const lat = c.latency_ms > 0 ? ` (${c.latency_ms} ms)` : '';
                    return `<div style="margin-bottom:4px;">
                        <span class="badge ${cls}">${c.up ? 'OK' : 'KO'}</span>
                        <strong>${escapeHtml(label)}</strong> — ${escapeHtml(c.detail)}${lat}
                    </div>`;
                }).join('');

                return `<tr>
                    <td><strong>${escapeHtml(vm.name)}</strong></td>
                    <td><code>${escapeHtml(vm.ip)}</code></td>
                    <td>${escapeHtml(vm.role)}</td>
                    <td>${checksHtml}</td>
                    <td>${globalBadge}</td>
                </tr>`;
            }).join('');
        } catch (err) {
            tbody.innerHTML = `<tr><td colspan="5"><span class="badge badge-down">Erreur</span> Impossible de joindre api-status.php (${escapeHtml(err.message)})</td></tr>`;
        }
    }

    btnToggle.addEventListener('click', () => {
        paused = !paused;
        btnToggle.textContent = paused ? 'Reprendre' : 'Pause';
    });

    btnRefresh.addEventListener('click', fetchStatus);

    fetchStatus();
    timer = setInterval(() => {
        if (!paused) fetchStatus();
    }, 2000);

    // Test Round-Robin
    const btnRR = document.getElementById('btn-rr');
    const rrSummary = document.getElementById('rr-summary');
    const rrLog = document.getElementById('rr-log');

    btnRR.addEventListener('click', async () => {
        btnRR.disabled = true;
        rrLog.textContent = '';
        const counts = {};
        for (let i = 1; i <= 10; i++) {
            try {
                const r = await fetch('/info.php', { cache: 'no-store' });
                const text = (await r.text()).trim();
                const match = text.match(/host:\s*(\S+)/);
                const host = match ? match[1] : 'inconnu';
                counts[host] = (counts[host] || 0) + 1;
                rrLog.textContent += `#${i} -> ${text.replace(/\n/g, ' | ')}\n`;
            } catch (e) {
                rrLog.textContent += `#${i} -> ERREUR (${e.message})\n`;
            }
        }
        const summary = Object.entries(counts).map(([k, v]) => `${k}: ${v} req`).join(' · ');
        rrSummary.textContent = summary || 'Aucun résultat';
        btnRR.disabled = false;
    });
})();
</script>

<?php render_footer(); ?>
