<?php
require __DIR__ . '/layout.php';
$config = require __DIR__ . '/config.php';

$host = gethostname() ?: 'unknown';
$messages = [];
$errors = [];

// ── 1. Connexion MariaDB & table de démo isolée ──────────────────────────────
$pdo = null;
$dbRows = [];
try {
    $dsn = sprintf('mysql:host=%s;dbname=%s;charset=utf8mb4', $config['db']['host'], $config['db']['name']);
    $pdo = new PDO($dsn, $config['db']['user'], $config['db']['pass'], [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_TIMEOUT => 2,
    ]);
    $pdo->exec('CREATE TABLE IF NOT EXISTS ha_demo_notes (
        id INT AUTO_INCREMENT PRIMARY KEY,
        note VARCHAR(255) NOT NULL,
        served_by VARCHAR(64) NOT NULL,
        created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
} catch (Throwable $e) {
    $errors[] = 'MariaDB indisponible : ' . $e->getMessage();
}

// ── 2. Connexion Redis directe (pour inspection des clés) ────────────────────
$redis = null;
$redisInfo = [];
try {
    $redis = new Redis();
    $redis->connect($config['redis']['host'], (int)$config['redis']['port'], 1.5);
    $redisInfo = [
        'ping' => $redis->ping() ? 'PONG' : 'KO',
        'keys_count' => count($redis->keys('haweb:*')),
    ];
} catch (Throwable $e) {
    $errors[] = 'Redis indisponible : ' . $e->getMessage();
}

// ── 3. Dossier NFS dédié aux tests ───────────────────────────────────────────
$nfsDir = rtrim($config['nfs_mount'], '/') . '/ha-demo';
if (!is_dir($nfsDir)) {
    @mkdir($nfsDir, 0775, true);
}

// ── Traitement des formulaires POST ──────────────────────────────────────────
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'session_set') {
        $k = trim((string)($_POST['sess_key'] ?? ''));
        $v = trim((string)($_POST['sess_val'] ?? ''));
        if ($k !== '') {
            $_SESSION['custom'][$k] = $v;
            $messages[] = "Clé de session '$k' enregistrée dans Redis par $host.";
        }
    } elseif ($action === 'session_clear') {
        $_SESSION['custom'] = [];
        $messages[] = "Variables personnalisées de session vidées par $host.";
    } elseif ($action === 'db_add' && $pdo) {
        $note = trim((string)($_POST['note'] ?? ''));
        if ($note !== '') {
            $stmt = $pdo->prepare('INSERT INTO ha_demo_notes (note, served_by) VALUES (?, ?)');
            $stmt->execute([$note, $host]);
            $messages[] = "Note ajoutée dans MariaDB via $host.";
        }
    } elseif ($action === 'db_del' && $pdo) {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmt = $pdo->prepare('DELETE FROM ha_demo_notes WHERE id = ?');
            $stmt->execute([$id]);
            $messages[] = "Note #$id supprimée de MariaDB via $host.";
        }
    } elseif ($action === 'nfs_write') {
        $fname = preg_replace('/[^a-zA-Z0-9._-]/', '_', (string)($_POST['filename'] ?? 'test.txt'));
        $content = (string)($_POST['filecontent'] ?? '');
        if ($fname === '' || $fname === '.' || $fname === '..') {
            $fname = 'note-' . time() . '.txt';
        }
        $target = $nfsDir . '/' . $fname;
        $payload = "[Écrit par $host à " . date('Y-m-d H:i:s') . "]\n" . $content . "\n";
        if (@file_put_contents($target, $payload) !== false) {
            $messages[] = "Fichier '$fname' écrit sur NFS via $host.";
        } else {
            $errors[] = "Impossible d'écrire '$fname' dans $nfsDir.";
        }
    } elseif ($action === 'nfs_del') {
        $fname = basename((string)($_POST['filename'] ?? ''));
        $target = $nfsDir . '/' . $fname;
        if ($fname !== '' && is_file($target) && @unlink($target)) {
            $messages[] = "Fichier '$fname' supprimé du partage NFS via $host.";
        }
    }
}

if ($pdo) {
    $dbRows = $pdo->query('SELECT id, note, served_by, created_at FROM ha_demo_notes ORDER BY id DESC LIMIT 20')->fetchAll(PDO::FETCH_ASSOC);
}

$nfsFiles = [];
if (is_dir($nfsDir)) {
    foreach (scandir($nfsDir) as $f) {
        if ($f === '.' || $f === '..') continue;
        $full = $nfsDir . '/' . $f;
        if (is_file($full)) {
            $nfsFiles[] = [
                'name' => $f,
                'size' => filesize($full),
                'mtime' => date('Y-m-d H:i:s', filemtime($full)),
                'preview' => (string)@file_get_contents($full, false, null, 0, 200),
            ];
        }
    }
}

render_header('Manipulation MariaDB, Redis et NFS', 'data');
?>

<h1>Manipulation des données partagées</h1>
<p class="subtitle">
    Démonstration de la cohérence entre <code>web1</code> et <code>web2</code> via Redis (sessions),
    MariaDB (base de données) et NFS (fichiers).
</p>

<?php foreach ($messages as $m): ?>
    <div class="alert alert-ok"><?= htmlspecialchars($m, ENT_QUOTES, 'UTF-8') ?></div>
<?php endforeach; ?>
<?php foreach ($errors as $e): ?>
    <div class="alert alert-err"><?= htmlspecialchars($e, ENT_QUOTES, 'UTF-8') ?></div>
<?php endforeach; ?>

<div class="grid-2">
    <!-- REDIS -->
    <div class="card">
        <h2>Redis — Sessions PHP partagées</h2>
        <p class="muted">
            État Redis (<code><?= htmlspecialchars($config['redis']['host'], ENT_QUOTES, 'UTF-8') ?>:6379</code>) :
            <?php if ($redisInfo): ?>
                <span class="badge badge-ok"><?= htmlspecialchars($redisInfo['ping'], ENT_QUOTES, 'UTF-8') ?></span>
                · <?= (int)$redisInfo['keys_count'] ?> session(s) active(s)
            <?php else: ?>
                <span class="badge badge-down">KO</span>
            <?php endif; ?>
        </p>

        <form method="post" class="form-row">
            <input type="hidden" name="action" value="session_set">
            <input type="text" name="sess_key" placeholder="Clé (ex: panier)" required>
            <input type="text" name="sess_val" placeholder="Valeur (ex: 3 articles)" required>
            <button type="submit">Enregistrer</button>
        </form>
        <form method="post" style="margin-bottom:12px;">
            <input type="hidden" name="action" value="session_clear">
            <button type="submit" class="btn-secondary">Vider les clés perso</button>
        </form>

        <pre>session_id : <?= htmlspecialchars(session_id(), ENT_QUOTES, 'UTF-8') ?>

served_by  : <?= htmlspecialchars($host, ENT_QUOTES, 'UTF-8') ?>

$_SESSION  : <?= htmlspecialchars(json_encode($_SESSION, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8') ?></pre>
    </div>

    <!-- MARIADB -->
    <div class="card">
        <h2>MariaDB — Table <code>ha_demo_notes</code></h2>
        <p class="muted">
            Base <code><?= htmlspecialchars($config['db']['name'], ENT_QUOTES, 'UTF-8') ?></code> sur
            <code><?= htmlspecialchars($config['db']['host'], ENT_QUOTES, 'UTF-8') ?></code>
            (table isolée de WordPress).
        </p>

        <form method="post" class="form-row">
            <input type="hidden" name="action" value="db_add">
            <input type="text" name="note" placeholder="Nouvelle note de test..." required>
            <button type="submit">Ajouter</button>
        </form>

        <table>
            <thead>
                <tr>
                    <th>ID</th>
                    <th>Note</th>
                    <th>Inséré par</th>
                    <th>Date</th>
                    <th></th>
                </tr>
            </thead>
            <tbody>
                <?php if (!$dbRows): ?>
                    <tr><td colspan="5" class="muted">Aucune note enregistrée.</td></tr>
                <?php else: foreach ($dbRows as $row): ?>
                    <tr>
                        <td><?= (int)$row['id'] ?></td>
                        <td><?= htmlspecialchars($row['note'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td><code><?= htmlspecialchars($row['served_by'], ENT_QUOTES, 'UTF-8') ?></code></td>
                        <td class="muted"><?= htmlspecialchars($row['created_at'], ENT_QUOTES, 'UTF-8') ?></td>
                        <td>
                            <form method="post" style="margin:0;">
                                <input type="hidden" name="action" value="db_del">
                                <input type="hidden" name="id" value="<?= (int)$row['id'] ?>">
                                <button type="submit" class="btn-danger">Suppr.</button>
                            </form>
                        </td>
                    </tr>
                <?php endforeach; endif; ?>
            </tbody>
        </table>
    </div>
</div>

<!-- NFS -->
<div class="card">
    <h2>NFS — Stockage de fichiers partagé</h2>
    <p class="muted">
        Répertoire partagé : <code><?= htmlspecialchars($nfsDir, ENT_QUOTES, 'UTF-8') ?></code>.
        Un fichier créé via <code>web1</code> est immédiatement visible depuis <code>web2</code>.
    </p>

    <form method="post" class="form-row">
        <input type="hidden" name="action" value="nfs_write">
        <input type="text" name="filename" placeholder="Nom du fichier (ex: demo.txt)" value="demo-<?= time() ?>.txt" required>
        <input type="text" name="filecontent" placeholder="Contenu du fichier..." required>
        <button type="submit">Créer sur NFS</button>
    </form>

    <table>
        <thead>
            <tr>
                <th>Fichier</th>
                <th>Taille</th>
                <th>Modifié le</th>
                <th>Aperçu</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
            <?php if (!$nfsFiles): ?>
                <tr><td colspan="5" class="muted">Aucun fichier de test dans le partage NFS.</td></tr>
            <?php else: foreach ($nfsFiles as $f): ?>
                <tr>
                    <td><code><?= htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8') ?></code></td>
                    <td><?= (int)$f['size'] ?> o</td>
                    <td class="muted"><?= htmlspecialchars($f['mtime'], ENT_QUOTES, 'UTF-8') ?></td>
                    <td><code><?= htmlspecialchars(trim($f['preview']), ENT_QUOTES, 'UTF-8') ?></code></td>
                    <td>
                        <form method="post" style="margin:0;">
                            <input type="hidden" name="action" value="nfs_del">
                            <input type="hidden" name="filename" value="<?= htmlspecialchars($f['name'], ENT_QUOTES, 'UTF-8') ?>">
                            <button type="submit" class="btn-danger">Suppr.</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; endif; ?>
        </tbody>
    </table>
</div>

<?php render_footer(); ?>
