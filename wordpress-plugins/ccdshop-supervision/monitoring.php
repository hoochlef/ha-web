<?php
/**
 * Plugin Name: CCDAD-Shop Supervision
 * Description: Functional checks for the CCDAD-Shop test environment.
 * Version: 1.1.0
 * Requires PHP: 8.0
 */

if (!defined('ABSPATH')) {
    exit;
}

$ccdshop_supervision_config_file = __DIR__ . '/config.php';
$ccdshop_supervision_config = is_readable($ccdshop_supervision_config_file)
    ? require $ccdshop_supervision_config_file
    : [];

function ccdshop_supervision_config(string $key, $default = null)
{
    global $ccdshop_supervision_config;
    return is_array($ccdshop_supervision_config) && array_key_exists($key, $ccdshop_supervision_config)
        ? $ccdshop_supervision_config[$key]
        : $default;
}

function ccdshop_supervision_sslverify(string $url): bool
{
    $vip = wp_parse_url((string) ccdshop_supervision_config('vip_url', ''));
    $target = wp_parse_url($url);
    if (!is_array($vip) || !is_array($target)) {
        return true;
    }

    $vipPort = (int) ($vip['port'] ?? 443);
    $targetPort = (int) ($target['port'] ?? 443);
    $sameVipOrigin = strtolower((string) ($vip['scheme'] ?? '')) === 'https'
        && strtolower((string) ($target['scheme'] ?? '')) === 'https'
        && strtolower((string) ($vip['host'] ?? '')) === strtolower((string) ($target['host'] ?? ''))
        && $vipPort === $targetPort;

    return !$sameVipOrigin;
}

function ccdshop_supervision_classify_home(
    ?int $httpCode,
    string $body,
    float $latencyMs,
    string $shopName,
    float $thresholdMs,
    string $failure = ''
): array {
    if ($failure === 'probe') {
        return ['state' => 'Inconnu', 'summary' => 'Erreur interne de sonde', 'http_code' => $httpCode, 'latency_ms' => round($latencyMs, 1)];
    }
    if ($httpCode === null || $httpCode >= 500) {
        return ['state' => 'Hors service', 'summary' => 'Aucune réponse valide du site', 'http_code' => $httpCode, 'latency_ms' => round($latencyMs, 1)];
    }
    if ($httpCode !== 200) {
        return ['state' => 'Dégradé', 'summary' => 'Code HTTP inattendu', 'http_code' => $httpCode, 'latency_ms' => round($latencyMs, 1)];
    }
    if ($shopName === '' || !str_contains($body, $shopName)) {
        return ['state' => 'Dégradé', 'summary' => 'Nom de la boutique absent de la page', 'http_code' => $httpCode, 'latency_ms' => round($latencyMs, 1)];
    }
    if ($latencyMs > $thresholdMs) {
        return ['state' => 'Dégradé', 'summary' => 'Latence au-dessus du seuil', 'http_code' => $httpCode, 'latency_ms' => round($latencyMs, 1)];
    }
    return ['state' => 'OK', 'summary' => 'Page d’accueil et nom de boutique vérifiés', 'http_code' => $httpCode, 'latency_ms' => round($latencyMs, 1)];
}

function ccdshop_supervision_probe_home(): array
{
    $url = (string) ccdshop_supervision_config('vip_url', '');
    if ($url === '') {
        return ccdshop_supervision_classify_home(null, '', 0, '', 0, 'probe');
    }

    $start = microtime(true);
    try {
        $response = wp_remote_get($url, [
            'timeout' => 5,
            'redirection' => 0,
            'sslverify' => ccdshop_supervision_sslverify($url),
            'limit_response_size' => 1048576,
        ]);
        $latency = (microtime(true) - $start) * 1000;
        if (is_wp_error($response)) {
            $errorCode = $response->get_error_code();
            $failure = in_array($errorCode, ['http_request_failed', 'connect_error', 'curl_error'], true) ? '' : 'probe';
            return ccdshop_supervision_classify_home(null, '', $latency, '', 0, $failure);
        }

        return ccdshop_supervision_classify_home(
            (int) wp_remote_retrieve_response_code($response),
            (string) wp_remote_retrieve_body($response),
            $latency,
            (string) ccdshop_supervision_config('shop_name', 'CCDAD-Shop'),
            (float) ccdshop_supervision_config('latency_threshold_ms', 2000)
        );
    } catch (Throwable $error) {
        return ccdshop_supervision_classify_home(null, '', (microtime(true) - $start) * 1000, '', 0, 'probe');
    }
}

function ccdshop_supervision_classify_session(array $samples): array
{
    $hosts = [];
    $hits = [];
    foreach ($samples as $sample) {
        $host = trim((string) ($sample['host'] ?? ''));
        if ($host !== '') {
            $hosts[] = $host;
        }
        if (isset($sample['hits']) && is_numeric($sample['hits'])) {
            $hits[] = (int) $sample['hits'];
        }
    }

    $increments = count($hits) >= 2;
    for ($i = 1; $i < count($hits); $i++) {
        if ($hits[$i] !== $hits[$i - 1] + 1) {
            $increments = false;
            break;
        }
    }
    $uniqueHosts = array_values(array_unique($hosts));
    $ok = $increments && count($uniqueHosts) >= 2 && count($hosts) === count($hits);

    return [
        'state' => $ok ? 'OK' : 'Dégradé',
        'hosts' => $uniqueHosts,
        'hits' => $hits,
        'summary' => $ok ? 'Compteur Redis continu sur plusieurs nœuds web' : 'Continuité inter-nœuds non démontrée',
    ];
}

function ccdshop_supervision_probe_session(): array
{
    $url = trailingslashit((string) ccdshop_supervision_config('vip_url', '')) . 'info.php';
    $samples = [];
    $cookieHeader = '';
    $sessionFingerprint = '';

    try {
        for ($i = 0; $i < 3; $i++) {
            $args = [
                'timeout' => 4,
                'redirection' => 0,
                'sslverify' => ccdshop_supervision_sslverify($url),
            ];
            if ($cookieHeader !== '') {
                $args['headers'] = ['Cookie' => $cookieHeader];
            }
            $response = wp_remote_get($url, $args);
            if (is_wp_error($response) || (int) wp_remote_retrieve_response_code($response) !== 200) {
                return ['state' => 'Inconnu', 'hosts' => [], 'hits' => [], 'summary' => 'Sonde de session indisponible'];
            }

            $body = (string) wp_remote_retrieve_body($response);
            if (!preg_match('/^host:\s*(.+)$/mi', $body, $hostMatch)
                || !preg_match('/^session hits:\s*(\d+)\s*$/mi', $body, $hitsMatch)) {
                return ['state' => 'Inconnu', 'hosts' => [], 'hits' => [], 'summary' => 'Réponse de session illisible'];
            }
            $samples[] = ['host' => trim($hostMatch[1]), 'hits' => (int) $hitsMatch[1]];

            $cookies = function_exists('wp_remote_retrieve_cookies') ? wp_remote_retrieve_cookies($response) : [];
            $pairs = [];
            foreach ($cookies as $cookie) {
                if (is_object($cookie) && isset($cookie->name, $cookie->value)) {
                    $pairs[] = $cookie->name . '=' . $cookie->value;
                    if ($cookie->name === 'PHPSESSID') {
                        $sessionFingerprint = substr(hash('sha256', (string) $cookie->value), 0, 16);
                    }
                }
            }
            if ($pairs !== []) {
                $cookieHeader = implode('; ', $pairs);
            }
        }
    } catch (Throwable $error) {
        return ['state' => 'Inconnu', 'hosts' => [], 'hits' => [], 'summary' => 'Erreur de sonde de session'];
    }

    $result = ccdshop_supervision_classify_session($samples);
    $result['session_fingerprint'] = $sessionFingerprint;
    return $result;
}

function ccdshop_supervision_test_database(): array
{
    global $wpdb;
    $steps = ['create' => false, 'read' => false, 'update' => false, 'delete' => false, 'cleanup' => false];
    if (!isset($wpdb)) {
        return ['state' => 'Hors service', 'steps' => $steps];
    }

    $key = '_ccdshop_supervision_probe_' . str_replace('-', '', wp_generate_uuid4());
    $created = false;
    try {
        $first = wp_generate_uuid4();
        $second = wp_generate_uuid4();
        $created = add_option($key, $first, '', false);
        $steps['create'] = $created;
        if ($created) {
            $steps['read'] = get_option($key) === $first;
            $steps['update'] = update_option($key, $second, false) && get_option($key) === $second;
            $steps['delete'] = delete_option($key);
        }
    } catch (Throwable $error) {
        // The dashboard reports a failed step without exposing database details.
    } finally {
        if ($created) {
            delete_option($key);
            $steps['cleanup'] = get_option($key, null) === null;
        }
    }

    $ok = !in_array(false, $steps, true);
    return ['state' => $ok ? 'OK' : 'Dégradé', 'steps' => $steps];
}

/** Ensure a real, isolated WordPress table exists for the demonstration CRUD. */
function ccdshop_supervision_products_table(): string
{
    global $wpdb;
    return $wpdb->prefix . 'ccdshop_demo_products';
}

function ccdshop_supervision_install_products_table(): void
{
    global $wpdb;
    if (!isset($wpdb)) {
        return;
    }
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';
    $table = ccdshop_supervision_products_table();
    $charset = $wpdb->get_charset_collate();
    dbDelta("CREATE TABLE {$table} (
        id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
        sku varchar(64) NOT NULL,
        name varchar(190) NOT NULL,
        description text NOT NULL,
        price decimal(10,2) NOT NULL DEFAULT 0.00,
        updated_at datetime NOT NULL,
        PRIMARY KEY  (id),
        UNIQUE KEY sku (sku)
    ) {$charset};");
    $createdTable = $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
    if ($createdTable === $table) {
        update_option('ccdshop_supervision_schema', '1', false);
    }
}

function ccdshop_supervision_products_schema(): void
{
    if (get_option('ccdshop_supervision_schema') !== '1') {
        ccdshop_supervision_install_products_table();
    }
}

function ccdshop_supervision_products(): array
{
    global $wpdb;
    if (!isset($wpdb)) {
        return [];
    }
    $table = ccdshop_supervision_products_table();
    return $wpdb->get_results("SELECT id, sku, name, description, price, updated_at FROM {$table} ORDER BY id DESC LIMIT 100", ARRAY_A) ?: [];
}

function ccdshop_supervision_database_state(): string
{
    global $wpdb;
    if (!isset($wpdb)) {
        return 'Hors service';
    }
    try {
        return (string) $wpdb->get_var('SELECT 1') === '1' ? 'OK' : 'Hors service';
    } catch (Throwable $error) {
        return 'Hors service';
    }
}

function ccdshop_supervision_product_action(string $operation): void
{
    global $wpdb;
    ccdshop_supervision_admin_post('ccdshop_product_' . $operation, 'ccdshop_product_' . $operation, static function () use ($operation): void {
        global $wpdb;
        ccdshop_supervision_install_products_table();
        $table = ccdshop_supervision_products_table();
        $id = absint($_POST['product_id'] ?? 0);
        if ($operation === 'delete') {
            $ok = $id > 0 && $wpdb->delete($table, ['id' => $id], ['%d']);
        } else {
            $sku = sanitize_text_field(wp_unslash($_POST['sku'] ?? ''));
            $name = sanitize_text_field(wp_unslash($_POST['name'] ?? ''));
            $description = sanitize_textarea_field(wp_unslash($_POST['description'] ?? ''));
            $rawPrice = str_replace(',', '.', sanitize_text_field(wp_unslash($_POST['price'] ?? '')));
            if ($sku === '' || $name === '' || $rawPrice === '' || !is_numeric($rawPrice) || (float) $rawPrice < 0) {
                ccdshop_supervision_redirect('product_invalid');
            }
            $price = number_format((float) $rawPrice, 2, '.', '');
            $data = ['sku' => $sku, 'name' => $name, 'description' => $description, 'price' => $price, 'updated_at' => current_time('mysql')];
            if ($operation === 'update' && $id > 0) {
                $ok = $wpdb->update($table, $data, ['id' => $id], ['%s', '%s', '%s', '%f', '%s'], ['%d']);
            } else {
                $ok = $wpdb->insert($table, $data, ['%s', '%s', '%s', '%f', '%s']);
            }
        }
        ccdshop_supervision_redirect($ok ? 'product_saved' : 'product_failed');
    });
}

function ccdshop_supervision_test_redis(): array
{
    $steps = ['connect' => false, 'write' => false, 'read' => false, 'delete' => false];
    if (!class_exists('Redis')) {
        return ['state' => 'Dégradé', 'steps' => $steps];
    }

    $redis = new Redis();
    $key = 'ccdshop:supervision:probe:' . bin2hex(random_bytes(8));
    $marker = bin2hex(random_bytes(16));
    try {
        $steps['connect'] = $redis->connect(
            (string) ccdshop_supervision_config('redis_host', '192.168.122.30'),
            (int) ccdshop_supervision_config('redis_port', 6379),
            1.5
        );
        if ($steps['connect']) {
            $steps['write'] = $redis->setex($key, 20, $marker) === true;
            $steps['read'] = $steps['write'] && $redis->get($key) === $marker;
            $steps['delete'] = $redis->del($key) === 1;
        }
    } catch (Throwable $error) {
        // Do not expose Redis connection details in the administration page.
    } finally {
        if ($steps['connect']) {
            try {
                $redis->del($key);
                $redis->close();
            } catch (Throwable $error) {
                // The probe key has a short TTL if cleanup cannot reach Redis.
            }
        }
    }

    $ok = !in_array(false, $steps, true);
    return ['state' => $ok ? 'OK' : 'Dégradé', 'steps' => $steps];
}

function ccdshop_supervision_upload_dir(): ?string
{
    if (!function_exists('wp_upload_dir')) {
        return null;
    }
    $uploads = wp_upload_dir(null, false);
    if (!empty($uploads['error']) || empty($uploads['basedir'])) {
        return null;
    }
    return trailingslashit($uploads['basedir']) . 'ccdshop-supervision';
}

function ccdshop_supervision_ensure_upload_dir(): ?string
{
    $dir = ccdshop_supervision_upload_dir();
    if ($dir === null || (!is_dir($dir) && !wp_mkdir_p($dir)) || !is_writable($dir)) {
        return null;
    }
    $index = trailingslashit($dir) . 'index.php';
    if (!file_exists($index)) {
        @file_put_contents($index, "<?php\n// Silence is golden.\n", LOCK_EX);
    }
    return $dir;
}

function ccdshop_supervision_test_filesystem(): array
{
    $steps = ['directory' => false, 'write' => false, 'read' => false, 'delete' => false];
    $dir = ccdshop_supervision_ensure_upload_dir();
    if ($dir === null) {
        return ['state' => 'Dégradé', 'steps' => $steps];
    }
    $steps['directory'] = true;
    // Use the WP-FPM user: NFS root-squash can reject root's writes.
    $path = trailingslashit($dir) . 'probe-' . bin2hex(random_bytes(8)) . '.txt';
    $marker = bin2hex(random_bytes(16));
    try {
        $steps['write'] = @file_put_contents($path, $marker, LOCK_EX) === strlen($marker);
        $steps['read'] = $steps['write'] && @file_get_contents($path) === $marker;
    } finally {
        if (file_exists($path)) {
            $steps['delete'] = @unlink($path);
        }
    }
    $ok = !in_array(false, $steps, true);
    return ['state' => $ok ? 'OK' : 'Dégradé', 'steps' => $steps];
}

function ccdshop_supervision_upload_filter(array $dirs): array
{
    static $inProgress = false;
    if ($inProgress || empty($dirs['basedir']) || empty($dirs['baseurl'])) {
        return $dirs;
    }

    $inProgress = true;
    try {
        $path = trailingslashit($dirs['basedir']) . 'ccdshop-supervision';
        if (!is_dir($path) && !wp_mkdir_p($path)) {
            return $dirs;
        }

        $dirs['path'] = $path;
        $dirs['url'] = trailingslashit($dirs['baseurl']) . 'ccdshop-supervision';
        $dirs['subdir'] = '';
        return $dirs;
    } finally {
        $inProgress = false;
    }
}

function ccdshop_supervision_admin_post(string $action, string $nonceAction, callable $callback): void
{
    add_action('admin_post_' . $action, static function () use ($nonceAction, $callback): void {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Accès réservé aux administrateurs.', 'ccdshop-supervision'), '', ['response' => 403]);
        }
        check_admin_referer($nonceAction);
        $callback();
    });
}

function ccdshop_supervision_redirect(string $notice): void
{
    wp_safe_redirect(add_query_arg(
        ['page' => 'ccdshop-supervision', 'ccdshop_notice' => sanitize_key($notice)],
        admin_url('admin.php')
    ));
    exit;
}

function ccdshop_supervision_register_actions(): void
{
    ccdshop_supervision_product_action('create');
    ccdshop_supervision_product_action('update');
    ccdshop_supervision_product_action('delete');
    ccdshop_supervision_admin_post('ccdshop_supervision_refresh', 'ccdshop_supervision_refresh', static function (): void {
        set_transient('ccdshop_supervision_home', ccdshop_supervision_probe_home(), 30);
        set_transient('ccdshop_supervision_session', ccdshop_supervision_probe_session(), 30);
        ccdshop_supervision_redirect('refreshed');
    });
    ccdshop_supervision_admin_post('ccdshop_supervision_redis_test', 'ccdshop_supervision_redis_test', static function (): void {
        set_transient('ccdshop_supervision_redis', ccdshop_supervision_test_redis(), HOUR_IN_SECONDS);
        ccdshop_supervision_redirect('redis');
    });
    ccdshop_supervision_admin_post('ccdshop_supervision_fs_test', 'ccdshop_supervision_fs_test', static function (): void {
        set_transient('ccdshop_supervision_filesystem_v2', ccdshop_supervision_test_filesystem(), HOUR_IN_SECONDS);
        ccdshop_supervision_redirect('filesystem');
    });
    ccdshop_supervision_admin_post('ccdshop_supervision_upload', 'ccdshop_supervision_upload', static function (): void {
        $file = $_FILES['ccdshop_file'] ?? null;
        if (!is_array($file) || empty($file['tmp_name']) || (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            ccdshop_supervision_redirect('upload_failed');
        }
        $maxBytes = 5 * 1024 * 1024;
        if ((int) ($file['size'] ?? 0) > $maxBytes || ccdshop_supervision_ensure_upload_dir() === null) {
            ccdshop_supervision_redirect('upload_failed');
        }
        $filter = 'ccdshop_supervision_upload_filter';
        add_filter('upload_dir', $filter);
        try {
            $result = wp_handle_upload($file, [
                'test_form' => false,
                'mimes' => [
                    'jpg|jpeg|jpe' => 'image/jpeg',
                    'png' => 'image/png',
                    'gif' => 'image/gif',
                    'pdf' => 'application/pdf',
                    'txt' => 'text/plain',
                ],
            ]);
        } finally {
            remove_filter('upload_dir', $filter);
        }
        ccdshop_supervision_redirect(is_array($result) && empty($result['error']) ? 'uploaded' : 'upload_failed');
    });
}

function ccdshop_supervision_activate(): void
{
    ccdshop_supervision_ensure_upload_dir();
    ccdshop_supervision_install_products_table();
}

if (function_exists('register_activation_hook')) {
    register_activation_hook(__FILE__, 'ccdshop_supervision_activate');
}

function ccdshop_supervision_menu(): void
{
    add_menu_page(
        'CCDAD-Shop, Supervision',
        'Supervision CCDAD-Shop',
        'manage_options',
        'ccdshop-supervision',
        'ccdshop_supervision_page',
        'dashicons-chart-area',
        3
    );
}

function ccdshop_supervision_admin_title(string $adminTitle): string
{
    if (isset($_GET['page']) && sanitize_key(wp_unslash($_GET['page'])) === 'ccdshop-supervision') {
        return 'CCDAD-Shop, Supervision';
    }
    return $adminTitle;
}

function ccdshop_supervision_styles(): void
{
    if (!isset($_GET['page']) || sanitize_key(wp_unslash($_GET['page'])) !== 'ccdshop-supervision') {
        return;
    }
    echo <<<'CSS'
<style>
.ccdshop-wrap{--ccd-bg:#f4f6fa;--ccd-card:#fff;--ccd-text:#172b43;--ccd-muted:#5b697a;--ccd-border:#d8e0ea;--ccd-blue:#2271b1;--ccd-green:#12945c;--ccd-orange:#c77700;--ccd-red:#c62828;max-width:1500px;color:var(--ccd-text);font-family:inherit}
.ccdshop-wrap *{box-sizing:border-box}.ccdshop-head{display:flex;justify-content:space-between;align-items:center;gap:20px;min-height:104px;margin:12px 0 16px;padding:18px 24px;background:#14243b;color:#fff;border:1px solid #203a5c;border-radius:12px;box-shadow:0 4px 14px #172b4310}.ccdshop-head h1{margin:4px 0;font-size:28px;font-weight:600;line-height:1.2;color:#fff}.ccdshop-kicker{margin:0;color:#bdcadd;font-size:12px;text-transform:uppercase;letter-spacing:.08em}.ccdshop-subtitle{margin:0;color:#d6deea;font-size:13px}.ccdshop-head-side{display:flex;align-items:flex-end;gap:8px;flex-direction:column}.ccdshop-test-badge{display:inline-flex;align-items:center;gap:6px;padding:6px 11px;background:#f3e6bd;color:#473b19;border:1px solid #d9c27d;border-radius:20px;font-size:12px;font-weight:700;white-space:nowrap}.ccdshop-refresh-row{display:flex;align-items:center;gap:7px;color:#d6deea;font-size:12px}.ccdshop-live-dot{display:inline-block;width:8px;height:8px;flex:0 0 8px;border-radius:50%;background:#12945c;box-shadow:0 0 0 3px #12945c25;animation:ccdshop-pulse 2.2s ease-in-out infinite}.ccdshop-refresh-row button{color:#fff!important;border-color:#8292a6!important;background:#263b55!important}
.ccdshop-wrap>.ccdshop-notice{position:static;display:flex;align-items:center;gap:10px;margin:0 0 16px;padding:12px 16px;border:1px solid var(--ccd-border);border-left:4px solid var(--ccd-blue);border-radius:8px;background:var(--ccd-card);box-shadow:0 2px 8px #172b4308}.ccdshop-wrap>.ccdshop-notice.notice-success{border-left-color:var(--ccd-green)}.ccdshop-wrap>.ccdshop-notice.notice-error{border-left-color:var(--ccd-red)}.ccdshop-wrap>.ccdshop-notice.notice-warning{border-left-color:var(--ccd-orange)}.ccdshop-wrap>.ccdshop-notice p{margin:0;color:var(--ccd-text)}
.ccdshop-overview{display:flex;align-items:center;justify-content:space-between;gap:20px;margin-bottom:14px;padding:18px 20px;background:var(--ccd-card);border:1px solid var(--ccd-border);border-left:4px solid var(--ccd-blue);border-radius:12px;box-shadow:0 3px 12px #172b4308}.ccdshop-overview h2{margin:3px 0;font-size:20px;font-weight:600;color:var(--ccd-text)}.ccdshop-overview p{margin:0;color:var(--ccd-muted);font-size:12px}.ccdshop-label{font-size:11px;text-transform:uppercase;letter-spacing:.07em;color:var(--ccd-muted);font-weight:700}.ccdshop-overview-data{display:flex;align-items:center;gap:18px}.ccdshop-overview-metric small{display:block;color:var(--ccd-muted);font-size:12px}.ccdshop-overview-metric strong{display:block;color:var(--ccd-text);font-size:20px;font-variant-numeric:tabular-nums}
.ccdshop-kpis{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:12px;margin-bottom:14px}.ccdshop-kpi{display:flex;align-items:center;gap:12px;min-width:0;min-height:76px;padding:12px 14px;background:var(--ccd-card);border:1px solid var(--ccd-border);border-left:4px solid #8b98a8;border-radius:10px}.ccdshop-kpi.ccdshop-border-ok{border-left-color:var(--ccd-green)}.ccdshop-kpi.ccdshop-border-warn{border-left-color:var(--ccd-orange)}.ccdshop-kpi.ccdshop-border-down{border-left-color:var(--ccd-red)}.ccdshop-kpi-icon{font-size:21px;color:var(--ccd-blue)}.ccdshop-kpi-copy{flex:1;min-width:0}.ccdshop-kpi-label{display:block;margin-bottom:3px;color:var(--ccd-muted);font-size:12px}.ccdshop-kpi strong{display:block;overflow:hidden;color:var(--ccd-text);font-size:15px;font-weight:600;text-overflow:ellipsis;white-space:nowrap}.ccdshop-kpi .ccdshop-state{margin-left:auto}
.ccdshop-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));grid-auto-flow:dense;gap:12px;align-items:start}.ccdshop-live-layout{display:grid;grid-template-columns:minmax(0,1.7fr) minmax(280px,1fr);gap:12px;margin:0 0 14px}.ccdshop-card{min-width:0;padding:18px;background:var(--ccd-card);border:1px solid var(--ccd-border);border-radius:12px;box-shadow:0 2px 8px #172b4308}.ccdshop-card h2{margin:0;color:var(--ccd-text);font-size:16px;font-weight:600;line-height:1.35}.ccdshop-card-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;margin-bottom:10px}.ccdshop-card-head p{margin:0 0 3px}.ccdshop-muted{color:var(--ccd-muted);font-size:13px;line-height:1.5}.ccdshop-actions{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-top:12px}.ccdshop-wrap .button{min-height:36px;padding:0 12px;border-radius:7px}.ccdshop-wrap .button-primary{background:var(--ccd-blue);border-color:var(--ccd-blue)}.ccdshop-wrap .button-primary:hover{background:#175d95;border-color:#175d95}
.ccdshop-state{display:inline-flex;align-items:center;gap:6px;padding:5px 9px;border-radius:20px;font-size:12px;font-weight:700;white-space:nowrap}.ccdshop-state-dot{width:7px;height:7px;border-radius:50%;background:currentColor}.ccdshop-ok{background:#e2f3e9;color:#087246}.ccdshop-warn{background:#fff1d6;color:#805000}.ccdshop-down{background:#fde8e7;color:#a51d19}.ccdshop-unknown{background:#edf0f4;color:#526174}.ccdshop-live-toolbar{display:flex;align-items:center;justify-content:space-between;gap:12px;margin-bottom:12px}.ccdshop-live-label{display:flex;align-items:center;gap:7px;color:var(--ccd-muted);font-size:12px}.ccdshop-node-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(145px,1fr));gap:9px}.ccdshop-node{min-width:0;padding:11px;background:var(--ccd-bg);border:1px solid var(--ccd-border);border-top:3px solid #8b98a8;border-radius:8px}.ccdshop-node-ok{border-top-color:var(--ccd-green)}.ccdshop-node-warn{border-top-color:var(--ccd-orange)}.ccdshop-node-down{border-top-color:var(--ccd-red)}.ccdshop-node-title{display:flex;align-items:center;justify-content:space-between;gap:7px;margin-bottom:5px}.ccdshop-node-title strong{color:var(--ccd-text);font-size:14px}.ccdshop-node-role{display:flex;align-items:center;gap:5px;min-height:26px;color:var(--ccd-muted);font-size:11px}.ccdshop-node-role .dashicons{font-size:15px}.ccdshop-node-checks{display:grid;gap:5px;margin-top:8px;color:var(--ccd-muted);font-size:11px}.ccdshop-node-check{display:flex;align-items:flex-start;justify-content:space-between;gap:6px}.ccdshop-check-ok{color:var(--ccd-green);font-weight:700}.ccdshop-check-down{color:var(--ccd-red);font-weight:700}.ccdshop-empty{padding:18px;border:1px dashed var(--ccd-border);border-radius:8px;color:var(--ccd-muted);text-align:center;font-size:13px}
.ccdshop-events{max-height:270px;overflow:auto;padding:12px;background:#14243b;border-radius:9px;color:#dbe7f3;font:12px/1.55 ui-monospace,SFMono-Regular,Consolas,monospace}.ccdshop-events ol{margin:0;padding-left:22px}.ccdshop-events li{padding:6px 0;border-bottom:1px solid #ffffff12}.ccdshop-events li:last-child{border-bottom:0}.ccdshop-events time{margin-right:7px;color:#7dd3fc}.ccdshop-event-ok{color:#86efac}.ccdshop-event-warn{color:#fde68a}.ccdshop-event-down{color:#fca5a5}
.ccdshop-steps{display:flex;align-items:center;gap:7px;flex-wrap:wrap;margin:12px 0 0;padding:0;list-style:none}.ccdshop-steps li{display:inline-flex;align-items:center;gap:5px;padding:6px 9px;background:var(--ccd-bg);border:1px solid var(--ccd-border);border-radius:20px;font-size:12px}.ccdshop-step-icon{font-size:15px}.ccdshop-step-ok{color:#087246}.ccdshop-step-fail{color:#a51d19}.ccdshop-wide{grid-column:1/-1}
.ccdshop-product-form{display:grid;grid-template-columns:1fr 1.3fr .7fr 1.5fr auto;align-items:end;gap:10px;margin:14px 0;padding:14px;background:var(--ccd-bg);border:1px solid var(--ccd-border);border-radius:9px}.ccdshop-product-form label,.ccdshop-product-edit label{display:grid;gap:5px;min-width:0;color:var(--ccd-muted);font-size:12px;font-weight:600}.ccdshop-product-form input,.ccdshop-product-edit input{width:100%;height:40px;min-height:40px;padding:0 10px;border:1px solid #b8c4d2;border-radius:8px;background:var(--ccd-card);color:var(--ccd-text)}.ccdshop-product-form button{height:40px;white-space:nowrap}.ccdshop-product-edit{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:9px;margin-top:10px}.ccdshop-table-wrap{overflow:auto;margin-top:12px;border:1px solid var(--ccd-border);border-radius:9px}.ccdshop-table-wrap table{min-width:740px;border:0;border-collapse:collapse}.ccdshop-table-wrap thead th{padding:10px 12px;background:#edf2f7;color:#46566a;font-size:11px;font-weight:700;letter-spacing:.06em;text-align:left;text-transform:uppercase}.ccdshop-table-wrap tbody td{padding:10px 12px;border-bottom:1px solid #e8edf3;color:var(--ccd-text);vertical-align:middle}.ccdshop-table-wrap tbody tr:hover td{background:#f7f9fc}.ccdshop-table-wrap tbody tr:last-child td{border-bottom:0}.ccdshop-table-wrap .ccdshop-price{text-align:right;font-variant-numeric:tabular-nums}.ccdshop-description{max-width:260px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.ccdshop-table-actions{display:flex;align-items:center;gap:6px}.ccdshop-button-compact{min-height:30px!important;padding:0 9px!important;font-size:12px!important}.ccdshop-wrap .ccdshop-button-danger{color:#a51d19!important;border-color:#e4a6a2!important;background:#fff7f6!important}.ccdshop-wrap .ccdshop-button-danger:hover{color:#fff!important;border-color:#a51d19!important;background:#a51d19!important}
.ccdshop-upload-form{display:grid;grid-template-columns:1fr auto;gap:10px;align-items:center;margin-top:12px}.ccdshop-dropzone{display:flex;align-items:center;justify-content:center;gap:10px;min-height:92px;padding:16px;border:1.5px dashed #9eafc2;border-radius:10px;background:var(--ccd-bg);color:var(--ccd-text);cursor:pointer;text-align:center}.ccdshop-dropzone:hover,.ccdshop-dropzone-active{border-color:var(--ccd-blue);background:#eef5fb}.ccdshop-dropzone .dashicons{color:var(--ccd-blue);font-size:24px}.ccdshop-file-input{position:absolute;width:1px;height:1px;overflow:hidden;clip:rect(0,0,0,0);white-space:nowrap;clip-path:inset(50%)}.ccdshop-upload-form:focus-within .ccdshop-dropzone{outline:3px solid #63a7dc}.ccdshop-file-name{display:block;color:var(--ccd-muted);font-size:12px}.ccdshop-files{display:grid;gap:6px;margin:12px 0 0;padding:0;list-style:none}.ccdshop-files li{display:flex;align-items:center;gap:8px;padding:9px 10px;border:1px solid var(--ccd-border);border-radius:8px}.ccdshop-files .dashicons{color:var(--ccd-blue)}.ccdshop-file-meta{margin-left:auto;color:var(--ccd-muted);font-size:12px;white-space:nowrap}.ccdshop-wrap .notice{box-sizing:border-box}
.ccdshop-wrap :focus-visible{outline:3px solid #2271b1;outline-offset:2px}.ccdshop-node .ccdshop-live-dot{animation:none}.ccdshop-node-ok .ccdshop-live-dot{animation:ccdshop-pulse 2.2s ease-in-out infinite}@keyframes ccdshop-pulse{50%{box-shadow:0 0 0 5px #12945c12}}
body.is-dark-theme .ccdshop-wrap,body.admin-color-midnight .ccdshop-wrap{--ccd-bg:#1d2735;--ccd-card:#242f3e;--ccd-text:#edf2f7;--ccd-muted:#bdc8d5;--ccd-border:#3b4a5d}.ccdshop-wrap .ccdshop-test-badge{color:#473b19}body.is-dark-theme .ccdshop-wrap .ccdshop-table-wrap thead th,body.admin-color-midnight .ccdshop-wrap .ccdshop-table-wrap thead th{background:#303e50;color:#edf2f7}body.is-dark-theme .ccdshop-wrap .ccdshop-table-wrap tbody tr:hover td,body.admin-color-midnight .ccdshop-wrap .ccdshop-table-wrap tbody tr:hover td{background:#2b394a}body.is-dark-theme .ccdshop-wrap .ccdshop-dropzone:hover,body.is-dark-theme .ccdshop-wrap .ccdshop-dropzone-active{background:#26384d}
@media(max-width:1100px){.ccdshop-kpis{grid-template-columns:repeat(2,minmax(0,1fr))}.ccdshop-live-layout{grid-template-columns:1fr}.ccdshop-product-form{grid-template-columns:repeat(2,minmax(0,1fr))}.ccdshop-product-form button{grid-column:1/-1;justify-self:start}}
@media(max-width:700px){.ccdshop-head{align-items:flex-start;flex-direction:column;padding:16px}.ccdshop-head h1{font-size:24px}.ccdshop-head-side{align-items:flex-start}.ccdshop-overview{align-items:flex-start;flex-direction:column}.ccdshop-overview-data{gap:14px;flex-wrap:wrap}.ccdshop-kpis{grid-template-columns:1fr 1fr}.ccdshop-grid{grid-template-columns:1fr}.ccdshop-wide{grid-column:auto}.ccdshop-node-grid{grid-template-columns:1fr 1fr}.ccdshop-live-toolbar{align-items:flex-start;flex-direction:column}.ccdshop-product-form{grid-template-columns:1fr}.ccdshop-product-form button{grid-column:auto}.ccdshop-upload-form{grid-template-columns:1fr}.ccdshop-upload-form>button{justify-self:start}}
@media(max-width:420px){.ccdshop-kpis{grid-template-columns:1fr}.ccdshop-node-grid{grid-template-columns:1fr}.ccdshop-card{padding:14px}.ccdshop-overview-data{align-items:flex-start}.ccdshop-events{font-size:11px}}
@media(prefers-reduced-motion:reduce){.ccdshop-live-dot,.ccdshop-card{animation:none!important;transition:none!important}}
</style>
CSS;
}
function ccdshop_supervision_status_class(string $state): string
{
    if ($state === 'OK') {
        return 'ccdshop-ok';
    }
    if (in_array($state, ['Degrade', 'Dégradé'], true)) {
        return 'ccdshop-warn';
    }
    if ($state === 'Hors service') {
        return 'ccdshop-down';
    }
    return 'ccdshop-unknown';
}

function ccdshop_supervision_render_badge(string $state): void
{
    $label = in_array($state, ['À tester', 'Inconnu', ''], true) ? 'Non testé' : $state;
    printf('<span class="ccdshop-state %s"><span class="ccdshop-state-dot" aria-hidden="true"></span>%s</span>', esc_attr(ccdshop_supervision_status_class($label)), esc_html($label));
}

function ccdshop_supervision_render_steps(array $steps, array $labels): void
{
    echo '<ul class="ccdshop-steps">';
    foreach ($labels as $key => $label) {
        $passed = !empty($steps[$key]);
        $class = $passed ? 'ccdshop-step-ok' : 'ccdshop-step-fail';
        $icon = $passed ? 'dashicons-yes-alt' : 'dashicons-dismiss';
        $value = $passed ? 'OK' : 'Échec';
        printf('<li class="%s"><span class="dashicons %s ccdshop-step-icon" aria-hidden="true"></span><span>%s</span><strong>%s</strong></li>', esc_attr($class), esc_attr($icon), esc_html($label), esc_html($value));
    }
    echo '</ul>';
}
function ccdshop_supervision_render_form(string $action, string $label): void
{
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ccdshop-actions">';
    echo '<input type="hidden" name="action" value="' . esc_attr($action) . '">';
    wp_nonce_field($action);
    echo '<button type="submit" class="button button-primary">' . esc_html($label) . '</button></form>';
}

function ccdshop_supervision_notice(): void
{
    $messages = [
        'refreshed' => 'Sondes actualisées.',
        'redis' => 'Test Redis terminé.',
        'filesystem' => 'Test du stockage terminé.',
        'uploaded' => 'Fichier déposé dans le dossier de supervision.',
        'upload_failed' => 'Dépôt refusé : vérifiez le format, la taille (5 Mo maximum) et le stockage.',
        'product_saved' => 'Produit de test enregistré dans MariaDB.',
        'product_failed' => 'Échec de l’opération MariaDB : vérifiez la base et la référence unique.',
        'product_invalid' => 'Vérifiez la référence, le nom et le prix saisis.',
    ];
    $notice = isset($_GET['ccdshop_notice']) ? sanitize_key(wp_unslash($_GET['ccdshop_notice'])) : '';
    if (!isset($messages[$notice])) {
        return;
    }
    $type = in_array($notice, ['uploaded', 'product_saved'], true) ? 'success' : 'info';
    if (in_array($notice, ['upload_failed', 'product_failed', 'product_invalid'], true)) {
        $type = 'error';
    }
    printf('<div class="notice notice-%s ccdshop-notice is-dismissible" role="%s"><p>%s</p></div>', esc_attr($type), $type === 'error' ? 'alert' : 'status', esc_html($messages[$notice]));
}
function ccdshop_supervision_page(): void
{
    if (!current_user_can('manage_options')) {
        return;
    }

    $home = get_transient('ccdshop_supervision_home');
    if (!is_array($home)) {
        $home = ccdshop_supervision_probe_home();
        set_transient('ccdshop_supervision_home', $home, 30);
    }
    $session = get_transient('ccdshop_supervision_session');
    if (!is_array($session)) {
        $session = ccdshop_supervision_probe_session();
        set_transient('ccdshop_supervision_session', $session, 30);
    }
    $redis = get_transient('ccdshop_supervision_redis');
    $filesystem = get_transient('ccdshop_supervision_filesystem_v2');
    $products = ccdshop_supervision_products();
    $homeState = (string) ($home['state'] ?? 'Inconnu');
    $homeLabel = match ($homeState) {
        'OK' => 'accessible',
        'Dégradé' => 'dégradée',
        'Hors service' => 'indisponible',
        default => 'Non testé',
    };
    $sessionState = (string) ($session['state'] ?? 'Inconnu');
    $dbState = ccdshop_supervision_database_state();
    $redisState = is_array($redis) ? (string) ($redis['state'] ?? 'Inconnu') : 'À tester';
    $filesystemState = is_array($filesystem) ? (string) ($filesystem['state'] ?? 'Inconnu') : 'À tester';
    $dir = ccdshop_supervision_ensure_upload_dir();
    $files = [];
    if ($dir !== null) {
        foreach (array_diff(scandir($dir) ?: [], ['.', '..', 'index.php']) as $name) {
            $path = trailingslashit($dir) . $name;
            if (is_file($path) && !str_starts_with($name, 'probe-')) {
                $files[] = ['name' => $name, 'size' => (int) filesize($path), 'modified' => (int) filemtime($path)];
            }
        }
        usort($files, static fn(array $a, array $b): int => strcmp($b['name'], $a['name']));
        $files = array_slice($files, 0, 8);
    }

    $liveEndpoint = trailingslashit(home_url('/')) . 'ha-demo/api-status.php';
    echo '<div class="wrap ccdshop-wrap" id="ccdshop-monitor" data-api-url="' . esc_url($liveEndpoint) . '">';
    echo '<header class="ccdshop-head"><div><p class="ccdshop-kicker">Administration / supervision</p><h1>CCDAD-Shop, Supervision</h1><p class="ccdshop-subtitle">État des services et tests fonctionnels de votre boutique.</p></div><div class="ccdshop-head-side"><span class="ccdshop-test-badge">Environnement de test</span><div class="ccdshop-refresh-row"><span class="ccdshop-live-dot" aria-hidden="true"></span>Actualisation dans <strong id="ccdshop-countdown">15</strong> s</div><button id="ccdshop-pause-refresh" type="button" class="button">Pause</button></div></header>';
    ccdshop_supervision_notice();
    echo '<section class="ccdshop-overview"><div><span class="ccdshop-label">Vue d’ensemble · état du site</span>';
    printf('<h2>%s : %s</h2><p>Dernière collecte : %s</p></div>',
        esc_html((string) ccdshop_supervision_config('shop_name', 'CCDAD-Shop')),
        esc_html($homeLabel),
        esc_html(wp_date('H:i:s')));
    echo '<div class="ccdshop-overview-data"><div class="ccdshop-overview-metric"><small>Code HTTP</small><strong>' . esc_html(isset($home['http_code']) ? (string) $home['http_code'] : '—') . '</strong></div><div class="ccdshop-overview-metric"><small>Latence</small><strong>' . esc_html(isset($home['latency_ms']) ? (string) $home['latency_ms'] : '—') . ' ms</strong></div>';
    ccdshop_supervision_render_badge($homeState);
    echo '</div></section><section class="ccdshop-kpis" aria-label="État synthétique des services">';
    $kpis = [
        ['Site web', (string) ccdshop_supervision_config('shop_name', 'CCDAD-Shop'), $homeState, 'dashicons-store'],
        ['Session HA', $sessionState === 'OK' ? 'Continuité validée' : '3 appels via la VIP', $sessionState, 'dashicons-controls-repeat'],
        ['MariaDB', $dbState === 'OK' ? 'Connectée' : 'Indisponible', $dbState, 'dashicons-database'],
        ['Redis', 'Port ' . (int) ccdshop_supervision_config('redis_port', 6379), $redisState, 'dashicons-performance'],
    ];
    foreach ($kpis as [$label, $value, $state, $icon]) {
        $borderClass = $state === 'OK' ? 'ccdshop-border-ok' : (in_array($state, ['Dégradé', 'Degrade'], true) ? 'ccdshop-border-warn' : ($state === 'Hors service' ? 'ccdshop-border-down' : ''));
        echo '<article class="ccdshop-kpi ' . esc_attr($borderClass) . '"><span class="dashicons ' . esc_attr($icon) . ' ccdshop-kpi-icon" aria-hidden="true"></span><div class="ccdshop-kpi-copy"><span class="ccdshop-kpi-label">' . esc_html($label) . '</span><strong>' . esc_html($value) . '</strong></div>';
        ccdshop_supervision_render_badge((string) $state);
        echo '</article>';
    }
    echo '</section><section class="ccdshop-live-layout" aria-label="Suivi temps réel du cluster">';
    echo '<section class="ccdshop-card"><div class="ccdshop-live-toolbar"><div><div class="ccdshop-card-head"><div><p class="ccdshop-label">Topologie HA</p><h2>État vivant des nœuds et services</h2></div></div><span class="ccdshop-live-label"><span class="ccdshop-live-dot" aria-hidden="true"></span><span id="ccdshop-live-status" aria-live="polite">Connexion à la sonde…</span></span></div><button id="ccdshop-refresh-now" type="button" class="button">Actualiser</button></div><div id="ccdshop-live-nodes" class="ccdshop-node-grid" aria-live="polite"><div class="ccdshop-empty">Chargement des nœuds…</div></div></section>';
    echo '<section class="ccdshop-card"><div class="ccdshop-card-head"><div><p class="ccdshop-label">Événements récents</p><h2>Journal de supervision</h2></div><span class="ccdshop-test-badge">Live</span></div><div class="ccdshop-events"><ol id="ccdshop-events" aria-live="polite"><li>En attente de la première mesure.</li></ol></div></section></section><div class="ccdshop-grid">';

    echo '<section class="ccdshop-card"><h2>Disponibilité de la boutique</h2><p class="ccdshop-muted">La sonde vérifie le code HTTP, la présence du nom configuré et le seuil de latence. Le corps reçu n’est jamais affiché.</p>';
    echo '<p>'; ccdshop_supervision_render_badge($homeState); echo ' &nbsp; HTTP ' . esc_html(isset($home['http_code']) ? (string) $home['http_code'] : '—') . ' · ' . esc_html(isset($home['latency_ms']) ? (string) $home['latency_ms'] : '—') . ' ms</p>';
    ccdshop_supervision_render_form('ccdshop_supervision_refresh', 'Actualiser les sondes');
    echo '</section>';

    echo '<section class="ccdshop-card"><h2>Continuité de session HA</h2><p class="ccdshop-muted">Trois appels à <code>/info.php</code> passent par la VIP. Le compteur doit progresser sur au moins deux nœuds web.</p><p>';
    ccdshop_supervision_render_badge((string) ($session['state'] ?? 'Inconnu'));
    echo ' &nbsp; ' . esc_html((string) ($session['summary'] ?? 'En attente de mesure')) . '</p>';
    if (!empty($session['hosts'])) {
        echo '<p>Nœuds : ' . esc_html(implode(' → ', $session['hosts'])) . ' &nbsp;·&nbsp; compteurs : ' . esc_html(implode(' → ', $session['hits'] ?? [])) . '</p>';
    }
    echo '<p class="ccdshop-muted">Empreinte de session Redis : <code>' . esc_html((string) ($session['session_fingerprint'] ?? 'Non disponible')) . '</code> <small>(identifiant masqué)</small></p>';
    echo '</section>';



    echo '<section class="ccdshop-card"><h2>Redis · test SET / GET / DEL</h2><p class="ccdshop-muted">Écrit une clé de sonde éphémère, la relit, puis la supprime. Aucun contenu de session n’est affiché.</p>';
    echo '<p class="ccdshop-muted">Point de contrôle du cluster : nœud <code>data</code> · Redis <code>' . esc_html((string) ccdshop_supervision_config('redis_host', 'non configuré')) . ':' . esc_html((string) ccdshop_supervision_config('redis_port', 6379)) . '</code>. La topologie affiche aussi son test TCP en direct.</p>';
    ccdshop_supervision_render_badge((string) ($redis['state'] ?? 'Inconnu'));
    if (is_array($redis) && isset($redis['steps'])) {
        ccdshop_supervision_render_steps($redis['steps'], ['connect' => 'Connexion', 'write' => 'Écriture', 'read' => 'Lecture', 'delete' => 'Suppression']);
    }
    ccdshop_supervision_render_form('ccdshop_supervision_redis_test', 'Tester Redis');
    echo '</section>';

    echo '<section class="ccdshop-card"><h2>Stockage NFS</h2><p class="ccdshop-muted">Dossier : <code>wp-content/uploads/ccdshop-supervision</code>. Écriture, lecture et suppression temporaires dans le montage NFS, exécutées par www-data.</p>';
    ccdshop_supervision_render_badge((string) ($filesystem['state'] ?? 'Inconnu'));
    if (is_array($filesystem) && isset($filesystem['steps'])) {
        ccdshop_supervision_render_steps($filesystem['steps'], ['directory' => 'Dossier', 'write' => 'Écriture', 'read' => 'Lecture', 'delete' => 'Nettoyage']);
    }
    ccdshop_supervision_render_form('ccdshop_supervision_fs_test', 'Tester le stockage');
    echo '</section></div>';
    echo '<section class="ccdshop-card ccdshop-wide"><div class="ccdshop-card-head"><div><p class="ccdshop-label">MariaDB / WordPress</p><h2>Catalogue de test · CRUD persistant</h2></div><span class="ccdshop-test-badge">' . esc_html((string) count($products)) . ' enregistrement(s)</span></div>';
    echo '<p class="ccdshop-muted">Ces lignes sont enregistrées dans une table dédiée de la base WordPress. Créez, modifiez et supprimez les données ici ; aucune extension boutique n’est requise.</p>';
    echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ccdshop-product-form"><input type="hidden" name="action" value="ccdshop_product_create">';
    wp_nonce_field('ccdshop_product_create');
    echo '<label>Référence <input name="sku" maxlength="64" required></label><label>Nom <input name="name" maxlength="190" required></label><label>Prix <input name="price" type="number" min="0" step="0.01" required></label><label>Description <input name="description" maxlength="500" placeholder="Facultatif"></label><button class="button button-primary" type="submit">Créer le produit</button></form>';
    if ($products !== []) {
        $hasDescriptions = count(array_filter($products, static fn(array $product): bool => trim((string) ($product['description'] ?? '')) !== '')) > 0;
        echo '<div class="ccdshop-table-wrap"><table class="widefat striped"><thead><tr><th>ID</th><th>Référence</th><th>Nom</th>';
        if ($hasDescriptions) {
            echo '<th>Description</th>';
        }
        echo '<th class="ccdshop-price">Prix</th><th>Actions</th></tr></thead><tbody>';
        foreach ($products as $product) {
            echo '<tr><td>' . esc_html((string) $product['id']) . '</td><td>' . esc_html($product['sku']) . '</td><td>' . esc_html($product['name']) . '</td>';
            if ($hasDescriptions) {
                $description = trim((string) ($product['description'] ?? ''));
                echo '<td><span class="ccdshop-description" title="' . esc_attr($description) . '">' . esc_html($description !== '' ? $description : '—') . '</span></td>';
            }
            echo '<td class="ccdshop-price">' . esc_html(number_format((float) $product['price'], 2, ',', ' ')) . '</td><td><div class="ccdshop-table-actions"><details><summary class="button ccdshop-button-compact">Modifier</summary><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="ccdshop-product-edit"><input type="hidden" name="action" value="ccdshop_product_update"><input type="hidden" name="product_id" value="' . esc_attr((string) $product['id']) . '">';
            wp_nonce_field('ccdshop_product_update');
            echo '<label>Référence <input name="sku" maxlength="64" value="' . esc_attr($product['sku']) . '" required></label><label>Nom <input name="name" maxlength="190" value="' . esc_attr($product['name']) . '" required></label><label>Prix <input name="price" type="number" min="0" step="0.01" value="' . esc_attr((string) $product['price']) . '" required></label><label>Description <input name="description" maxlength="500" value="' . esc_attr($product['description']) . '"></label><button class="button button-primary ccdshop-button-compact" type="submit">Enregistrer</button></form></details><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="ccdshop_product_delete"><input type="hidden" name="product_id" value="' . esc_attr((string) $product['id']) . '">';
            wp_nonce_field('ccdshop_product_delete');
            echo '<button class="button ccdshop-button-compact ccdshop-button-danger" type="submit" onclick="return confirm(\'Supprimer cette ligne de test ?\')">Supprimer</button></form></div></td></tr>';
        }
        echo '</tbody></table></div>';
    } else {
        echo '<p class="ccdshop-empty">La table est vide. Créez une ligne ci-dessus pour démontrer le CRUD.</p>';
    }
    echo '</section>';
    echo '<section class="ccdshop-card ccdshop-wide"><h2>Fichiers · uploads partagés</h2><p class="ccdshop-muted">Les fichiers sont écrits dans <code>wp-content/uploads/ccdshop-supervision</code>, sur le stockage NFS partagé.</p>';
    echo '<form class="ccdshop-upload-form" method="post" enctype="multipart/form-data" action="' . esc_url(admin_url('admin-post.php')) . '">';
    echo '<input type="hidden" name="action" value="ccdshop_supervision_upload">';
    wp_nonce_field('ccdshop_supervision_upload');
    echo '<input class="ccdshop-file-input" id="ccdshop-file" type="file" name="ccdshop_file" accept=".jpg,.jpeg,.png,.gif,.pdf,.txt" required>';
    echo '<label class="ccdshop-dropzone" for="ccdshop-file"><span class="dashicons dashicons-cloud-upload" aria-hidden="true"></span><span><strong>Glissez un fichier ou cliquez pour choisir</strong><span class="ccdshop-file-name" id="ccdshop-selected-file" aria-live="polite">Aucun fichier sélectionné</span><small>JPG, PNG, GIF, PDF ou TXT · 5 Mo maximum</small></span></label>';
    echo '<button class="button" type="submit">Envoyer (5 Mo max.)</button></form>';
    if ($files !== []) {
        echo '<ul class="ccdshop-files">';
        foreach ($files as $file) {
            printf('<li><span class="dashicons dashicons-media-document" aria-hidden="true"></span><a href="%s">%s</a><span class="ccdshop-file-meta">%s · %s</span></li>',
                esc_url(trailingslashit(wp_upload_dir()['baseurl']) . 'ccdshop-supervision/' . rawurlencode($file['name'])),
                esc_html($file['name']), esc_html(size_format($file['size'])), esc_html(wp_date('d/m/Y H:i', $file['modified'])));
        }
        echo '</ul>';
    } else {
        echo '<p class="ccdshop-muted">Aucun fichier déposé pour le moment.</p>';
    }
    echo '</section></div>';
    echo '<script>(function(){
    const root=document.getElementById("ccdshop-monitor"), api=root&&root.dataset.apiUrl;
    const nodeList=document.getElementById("ccdshop-live-nodes"), eventList=document.getElementById("ccdshop-events");
    const liveStatus=document.getElementById("ccdshop-live-status"), countdown=document.getElementById("ccdshop-countdown");
    const pauseButton=document.getElementById("ccdshop-pause-refresh"), refreshButton=document.getElementById("ccdshop-refresh-now");
    const fileInput=document.getElementById("ccdshop-file"), selectedFile=document.getElementById("ccdshop-selected-file");
    const dropzone=document.querySelector(".ccdshop-dropzone");
    function showSelectedFile(file){if(selectedFile)selectedFile.textContent=file?file.name:"Aucun fichier sélectionné";}
    if(fileInput){
      fileInput.addEventListener("change",function(){showSelectedFile(fileInput.files&&fileInput.files[0]);});
    }
    if(dropzone&&fileInput){
      dropzone.addEventListener("dragover",function(event){event.preventDefault();dropzone.classList.add("ccdshop-dropzone-active");});
      dropzone.addEventListener("dragleave",function(){dropzone.classList.remove("ccdshop-dropzone-active");});
      dropzone.addEventListener("drop",function(event){
        event.preventDefault();dropzone.classList.remove("ccdshop-dropzone-active");
        if(event.dataTransfer&&event.dataTransfer.files&&event.dataTransfer.files.length){
          try{fileInput.files=event.dataTransfer.files;showSelectedFile(fileInput.files[0]);}catch(error){showSelectedFile(event.dataTransfer.files[0]);}
        }
      });
    }
    if(!root||!api||!nodeList||!eventList)return;
    const intervalSeconds=15; let remaining=intervalSeconds, paused=false, busy=false, previous={};
    function stateClass(ok){return ok?"ccdshop-check-ok":"ccdshop-check-down";}
    function addEvent(message, kind, time){
      const item=document.createElement("li"), stamp=document.createElement("time"), text=document.createElement("span");
      stamp.textContent=time||new Date().toLocaleTimeString(); text.className=kind; text.textContent=message;
      item.append(stamp,text); eventList.prepend(item); while(eventList.children.length>6)eventList.lastElementChild.remove();
    }
    function renderNodes(data){
      const vms=Array.isArray(data.vms)?data.vms:[]; if(!vms.length)throw new Error("empty metrics");
      const fragment=document.createDocumentFragment(), now=data.timestamp||new Date().toLocaleTimeString();
      vms.forEach(function(vm){
        const checks=vm.checks&&typeof vm.checks==="object"?Object.entries(vm.checks):[];
        const passed=checks.filter(function(entry){return entry[1]&&entry[1].up===true;}).length;
        const ok=checks.length>0&&passed===checks.length;
        const severity=ok?"ok":(passed>0?"warn":"down");
        const state=severity==="ok"?"OK":(severity==="warn"?"Dégradé":"Hors service"), prior=previous[vm.name];
        if(prior===undefined||prior!==ok)addEvent((vm.name||"Nœud")+" : "+state,ok?"ccdshop-event-ok":(severity==="warn"?"ccdshop-event-warn":"ccdshop-event-down"),now);
        previous[vm.name]=ok;
        const card=document.createElement("article");card.className="ccdshop-node ccdshop-node-"+severity;
        const head=document.createElement("div");head.className="ccdshop-node-title";
        const name=document.createElement("strong");name.textContent=vm.name||"Nœud";
        const badge=document.createElement("span");badge.className="ccdshop-state "+(ok?"ccdshop-ok":(severity==="warn"?"ccdshop-warn":"ccdshop-down"));
        const dot=document.createElement("span");dot.className="ccdshop-state-dot";dot.setAttribute("aria-hidden","true");badge.append(dot,document.createTextNode(state));head.append(name,badge);card.append(head);
        const role=document.createElement("div");role.className="ccdshop-node-role";
        const roleIcon=document.createElement("span");roleIcon.className="dashicons "+((vm.name||"").startsWith("lb")?"dashicons-randomize":((vm.name||"")==="data"?"dashicons-database":"dashicons-admin-site-alt3"));roleIcon.setAttribute("aria-hidden","true");
        const roleText=document.createElement("span");roleText.textContent=vm.role||vm.ip||"Service";role.append(roleIcon,roleText);card.append(role);
        const list=document.createElement("div");list.className="ccdshop-node-checks";
        checks.forEach(function(entry){const row=document.createElement("div");row.className="ccdshop-node-check";const label=document.createElement("span");label.textContent=entry[0];const result=document.createElement("strong");result.className=stateClass(!!(entry[1]&&entry[1].up));result.textContent=entry[1]&&entry[1].up?"OK":"KO";row.append(label,result);list.append(row);});
        card.append(list);fragment.append(card);
      });
      nodeList.replaceChildren(fragment);
      const servedBy=String(data.served_by||"inconnu");
      if(previous.servedBy!==servedBy){addEvent("API de supervision répond via "+servedBy,"ccdshop-event-ok",now);previous.servedBy=servedBy;}
      const names=Object.keys(previous).filter(function(key){return key!=="servedBy";});
      const total=names.length, active=names.filter(function(key){return previous[key]===true;}).length;
      liveStatus.textContent="API servie par "+servedBy+" · "+active+"/"+total+" nœuds sains · dernière mesure "+now;
    }
    async function poll(){
      if(paused||busy||document.hidden)return;busy=true;
      try{const response=await fetch(api+(api.includes("?")?"&":"?")+"t="+Date.now(),{cache:"no-store",credentials:"same-origin"});if(!response.ok)throw new Error("http");const data=await response.json();renderNodes(data);remaining=intervalSeconds;}
      catch(error){liveStatus.textContent="Sonde de cluster indisponible";addEvent("Impossible de lire les métriques du cluster","ccdshop-event-down");}
      finally{busy=false;remaining=intervalSeconds;if(countdown&&!paused)countdown.textContent=String(intervalSeconds);}
    }
    if(pauseButton)pauseButton.addEventListener("click",function(){paused=!paused;pauseButton.textContent=paused?"Reprendre":"Pause";if(!paused)poll();});
    if(refreshButton)refreshButton.addEventListener("click",function(){remaining=intervalSeconds;poll();});
    window.setInterval(function(){if(paused||document.hidden)return;remaining-=1;if(countdown)countdown.textContent=String(Math.max(remaining,0));if(remaining<=0)poll();},1000);
    poll();
  }());</script>';
}

ccdshop_supervision_register_actions();
add_action('admin_menu', 'ccdshop_supervision_menu');
add_action('admin_init', 'ccdshop_supervision_products_schema');
add_action('admin_head', 'ccdshop_supervision_styles');
add_filter('admin_title', 'ccdshop_supervision_admin_title');
