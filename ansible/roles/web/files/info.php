<?php
session_start();
$_SESSION['hits'] = ($_SESSION['hits'] ?? 0) + 1;
header('Content-Type: text/plain');
echo "host: " . gethostname() . "\n";
echo "session hits: " . $_SESSION['hits'] . "\n";
