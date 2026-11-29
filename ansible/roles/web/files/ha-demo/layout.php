<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

function render_header(string $title, string $active): void
{
    $host = htmlspecialchars(gethostname() ?: 'unknown', ENT_QUOTES, 'UTF-8');
    $ip = htmlspecialchars($_SERVER['SERVER_ADDR'] ?? '-', ENT_QUOTES, 'UTF-8');
    $pages = [
        'index'      => ['label' => 'Présentation', 'href' => 'index.php'],
        'monitoring' => ['label' => 'Monitoring VMs', 'href' => 'monitoring.php'],
        'data'       => ['label' => 'MariaDB / Redis / NFS', 'href' => 'data-lab.php'],
    ];
    ?>
<!DOCTYPE html>
<html lang="fr">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($title, ENT_QUOTES, 'UTF-8') ?> — Projet 04 HA-Web</title>
    <link rel="stylesheet" href="style.css">
</head>
<body>
<header class="topbar">
    <div class="topbar-inner">
        <div class="brand">Projet 04 · HA-Web</div>
        <nav class="nav">
            <?php foreach ($pages as $key => $item): ?>
                <a href="<?= $item['href'] ?>" class="<?= $active === $key ? 'active' : '' ?>">
                    <?= htmlspecialchars($item['label'], ENT_QUOTES, 'UTF-8') ?>
                </a>
            <?php endforeach; ?>
            <a href="/">WordPress</a>
        </nav>
        <div class="host-pill">
            Nœud actif : <strong><?= $host ?></strong> (<?= $ip ?>)
        </div>
    </div>
</header>
<main class="container">
    <?php
}

function render_footer(): void
{
    $host = htmlspecialchars(gethostname() ?: 'unknown', ENT_QUOTES, 'UTF-8');
    $sid = htmlspecialchars(session_id(), ENT_QUOTES, 'UTF-8');
    ?>
</main>
<footer class="footer">
    <span>Mastère CCDAD · ISET Sousse — Projet 04 Hébergement Web Haute Disponibilité</span>
    <span>Réponse générée par <strong><?= $host ?></strong> · Session <code><?= substr($sid, 0, 12) ?>…</code></span>
</footer>
</body>
</html>
    <?php
}
