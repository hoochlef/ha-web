<?php
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

$config = require __DIR__ . '/config.php';
$nodes = $config['nodes'];

function check_tcp(string $host, int $port, float $timeout = 1.0): array
{
    $start = microtime(true);
    $errno = 0;
    $errstr = '';
    $fp = @fsockopen($host, $port, $errno, $errstr, $timeout);
    $ms = round((microtime(true) - $start) * 1000, 1);
    if ($fp) {
        fclose($fp);
        return ['up' => true, 'latency_ms' => $ms, 'detail' => "TCP :$port OK"];
    }
    return ['up' => false, 'latency_ms' => $ms, 'detail' => "TCP :$port fermé ($errstr)"];
}

function check_http_healthz(string $host): array
{
    $start = microtime(true);
    $ctx = stream_context_create([
        'http' => [
            'method' => 'GET',
            'timeout' => 1.0,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents("http://$host/healthz", false, $ctx);
    $ms = round((microtime(true) - $start) * 1000, 1);
    $statusLine = $http_response_header[0] ?? '';
    $ok = ($body !== false && str_contains($statusLine, '200'));
    return [
        'up' => $ok,
        'latency_ms' => $ms,
        'detail' => $ok ? 'HTTP 200 /healthz' : ($statusLine ?: 'Injoignable'),
    ];
}

$nfsWritable = is_dir($config['nfs_mount']) && is_writable($config['nfs_mount']);

$result = [
    'timestamp' => date('H:i:s'),
    'served_by' => gethostname() ?: 'unknown',
    'vms' => [
        [
            'name' => 'lb1',
            'ip' => $nodes['lb1'],
            'role' => 'HAProxy + Keepalived (MASTER)',
            'checks' => [
                'HAProxy stats (:8404)' => check_tcp($nodes['lb1'], 8404),
                'HTTPS (:443)' => check_tcp($nodes['lb1'], 443),
            ],
        ],
        [
            'name' => 'lb2',
            'ip' => $nodes['lb2'],
            'role' => 'HAProxy + Keepalived (BACKUP)',
            'checks' => [
                'HAProxy stats (:8404)' => check_tcp($nodes['lb2'], 8404),
                'HTTPS (:443)' => check_tcp($nodes['lb2'], 443),
            ],
        ],
        [
            'name' => 'web1',
            'ip' => $nodes['web1'],
            'role' => 'Nginx + PHP-FPM',
            'checks' => [
                'Nginx /healthz (:80)' => check_http_healthz($nodes['web1']),
            ],
        ],
        [
            'name' => 'web2',
            'ip' => $nodes['web2'],
            'role' => 'Nginx + PHP-FPM',
            'checks' => [
                'Nginx /healthz (:80)' => check_http_healthz($nodes['web2']),
            ],
        ],
        [
            'name' => 'data',
            'ip' => $nodes['data'],
            'role' => 'MariaDB + Redis + NFS',
            'checks' => [
                'MariaDB (:3306)' => check_tcp($nodes['data'], 3306),
                'Redis (:6379)' => check_tcp($nodes['data'], 6379),
                'NFS (:2049)' => check_tcp($nodes['data'], 2049),
                'Montage local uploads' => [
                    'up' => $nfsWritable,
                    'latency_ms' => 0,
                    'detail' => $nfsWritable ? 'Monté et accessible en écriture' : 'Non accessible',
                ],
            ],
        ],
    ],
];

echo json_encode($result, JSON_UNESCAPED_UNICODE);
