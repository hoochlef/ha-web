<?php
require __DIR__ . '/layout.php';
$config = require __DIR__ . '/config.php';

$_SESSION['demo_views'] = ($_SESSION['demo_views'] ?? 0) + 1;
$host = gethostname() ?: 'unknown';

render_header('Présentation du projet', 'index');
?>

<h1>Hébergement Web Haute Disponibilité — Projet 04</h1>
<p class="subtitle">
    Architecture redondante pour CCDAD-Corp : migration d'un serveur unique Apache/mod_php vers une grappe
    HAProxy + Keepalived + Nginx + PHP-FPM avec partage d'état (Redis, NFS, MariaDB).
</p>

<div class="grid-3">
    <div class="stat-box">
        <div class="stat-label">Nœud qui répond</div>
        <div class="stat-value"><?= htmlspecialchars($host, ENT_QUOTES, 'UTF-8') ?></div>
        <div class="muted">Actualiser (F5) pour observer le round-robin</div>
    </div>
    <div class="stat-box">
        <div class="stat-label">Visites sur cette session</div>
        <div class="stat-value"><?= (int)$_SESSION['demo_views'] ?></div>
        <div class="muted">Session partagée via Redis (<code><?= htmlspecialchars($config['redis']['host'], ENT_QUOTES, 'UTF-8') ?></code>)</div>
    </div>
    <div class="stat-box">
        <div class="stat-label">Objectif SLO</div>
        <div class="stat-value">99,9 %</div>
        <div class="muted">Point d'entrée VIP <code><?= htmlspecialchars($config['nodes']['vip'], ENT_QUOTES, 'UTF-8') ?></code></div>
    </div>
</div>

<div class="card" style="margin-top: 18px;">
    <h2>Architecture logique</h2>
    <pre>Client HTTPS (<?= htmlspecialchars($config['nodes']['vip'], ENT_QUOTES, 'UTF-8') ?>)
   │
   ▼  Keepalived VRRP (bascule automatique lb1 ↔ lb2)
┌──────────────────────┐       ┌──────────────────────┐
│  lb1 (<?= htmlspecialchars($config['nodes']['lb1'], ENT_QUOTES, 'UTF-8') ?>) │       │  lb2 (<?= htmlspecialchars($config['nodes']['lb2'], ENT_QUOTES, 'UTF-8') ?>) │
│  HAProxy MASTER      │◄─────►│  HAProxy BACKUP      │
└──────────┬───────────┘ VRRP  └──────────┬───────────┘
           │  Round-Robin + /healthz      │
     ┌─────┴──────────────┬───────────────┘
     ▼                    ▼
┌─────────────────┐  ┌─────────────────┐
│ web1            │  │ web2            │
│ <?= htmlspecialchars($config['nodes']['web1'], ENT_QUOTES, 'UTF-8') ?>  │  │ <?= htmlspecialchars($config['nodes']['web2'], ENT_QUOTES, 'UTF-8') ?>  │
│ Nginx + PHP-FPM │  │ Nginx + PHP-FPM │
└────────┬────────┘  └────────┬────────┘
         └──────────┬─────────┘
                    ▼
     ┌──────────────────────────────┐
     │ data (<?= htmlspecialchars($config['nodes']['data'], ENT_QUOTES, 'UTF-8') ?>)        │
     │ MariaDB :3306 · Redis :6379  │
     │ NFS :2049 (uploads partagés) │
     └──────────────────────────────┘</pre>
</div>

<div class="card">
    <h2>Rôle des composants</h2>
    <table>
        <thead>
            <tr>
                <th>Composant</th>
                <th>Machines</th>
                <th>Rôle dans la haute disponibilité</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td><strong>Keepalived (VRRP)</strong></td>
                <td><code>lb1</code>, <code>lb2</code></td>
                <td>Gère l'adresse IP virtuelle <code><?= htmlspecialchars($config['nodes']['vip'], ENT_QUOTES, 'UTF-8') ?></code> et la bascule en cas de panne du répartiteur actif.</td>
            </tr>
            <tr>
                <td><strong>HAProxy</strong></td>
                <td><code>lb1</code>, <code>lb2</code></td>
                <td>Terminaison TLS (HTTPS), répartition <em>round-robin</em>, contrôle <code>/healthz</code> toutes les 2 s et interface stats sur <code>:8404</code>.</td>
            </tr>
            <tr>
                <td><strong>Nginx + PHP-FPM</strong></td>
                <td><code>web1</code>, <code>web2</code></td>
                <td>Traitement asynchrone des requêtes HTTP et exécution PHP via socket Unix FastCGI.</td>
            </tr>
            <tr>
                <td><strong>Redis</strong></td>
                <td><code>data</code></td>
                <td>Stockage centralisé des sessions PHP (<code>session.save_handler = redis</code>) pour éviter toute déconnexion lors d'une bascule.</td>
            </tr>
            <tr>
                <td><strong>NFS</strong></td>
                <td><code>data</code> → <code>web1</code>, <code>web2</code></td>
                <td>Partage du dossier <code>wp-content/uploads</code> entre les deux serveurs web.</td>
            </tr>
            <tr>
                <td><strong>MariaDB</strong></td>
                <td><code>data</code></td>
                <td>Base de données relationnelle partagée par WordPress et les nœuds applicatifs.</td>
            </tr>
        </tbody>
    </table>
</div>

<div class="card">
    <h2>Synthèse des tests SRE (k6 — 30 VUs)</h2>
    <table>
        <thead>
            <tr>
                <th>Scénario</th>
                <th>Disponibilité observée</th>
                <th>Latence p95 médiane</th>
                <th>SLO 99,9 %</th>
            </tr>
        </thead>
        <tbody>
            <tr>
                <td>Baseline (Apache / mod_php)</td>
                <td>100,00 %</td>
                <td>2 374 ms</td>
                <td><span class="badge badge-ok">Atteint</span></td>
            </tr>
            <tr>
                <td>HA état stable (Nginx + PHP-FPM)</td>
                <td>100,00 %</td>
                <td>2 455 ms</td>
                <td><span class="badge badge-ok">Atteint</span></td>
            </tr>
            <tr>
                <td>Rolling update (drain HAProxy + Ansible)</td>
                <td>100,00 %</td>
                <td>2 134 ms</td>
                <td><span class="badge badge-ok">Atteint</span></td>
            </tr>
            <tr>
                <td>Panne équilibreur <code>lb1</code> (VRRP)</td>
                <td>99,85 %</td>
                <td>2 783 ms</td>
                <td><span class="badge badge-ok">Atteint</span></td>
            </tr>
            <tr>
                <td>Panne serveur web (<code>web1</code> / <code>web2</code>)</td>
                <td>~97,4 %</td>
                <td>2 779 – 2 915 ms</td>
                <td><span class="badge badge-down">Non atteint (délai HAProxy 6 s)</span></td>
            </tr>
        </tbody>
    </table>
</div>

<?php render_footer(); ?>
