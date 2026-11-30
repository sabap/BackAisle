<?php
declare(strict_types=1);

/** Slow-page timings and the Admin support bundle. Lines omit names, addresses, and row data. */

const BA_DIAG_SLOW_MS = 500;
const BA_DIAG_SLOW_CAP = 524288;
const BA_DIAG_SPANS = [
    'database',
    'schema',
    'settings',
    'pending_updates',
    'latest_sample',
    'device_list',
    'chart_hourly',
    'chart_samples',
    'sample_index',
];

function ba_diag_boot(): void
{
    if (!isset($GLOBALS['ba_diag']) || !is_array($GLOBALS['ba_diag'])) {
        $GLOBALS['ba_diag'] = [
            't0' => microtime(true),
            'spans' => [],
            'open' => [],
            'route' => '/other',
            'verbose' => false,
        ];
    }
    static $hooked = false;
    if ($hooked) {
        return;
    }
    $hooked = true;
    register_shutdown_function('ba_diag_shutdown');
}

function ba_diag_route(string $path): void
{
    ba_diag_boot();
    $path = strtolower($path);
    if (!preg_match('#^/[a-z0-9/_-]{0,60}$#', $path)) {
        $path = '/other';
    }
    $GLOBALS['ba_diag']['route'] = $path;
}

function ba_diag_begin(string $name): void
{
    if (!in_array($name, BA_DIAG_SPANS, true)) {
        return;
    }
    ba_diag_boot();
    $GLOBALS['ba_diag']['open'][$name] = microtime(true);
}

function ba_diag_end(string $name): void
{
    if (!in_array($name, BA_DIAG_SPANS, true)) {
        return;
    }
    ba_diag_boot();
    $t0 = $GLOBALS['ba_diag']['open'][$name] ?? null;
    if (!is_float($t0) && !is_int($t0)) {
        return;
    }
    unset($GLOBALS['ba_diag']['open'][$name]);
    $ms = (microtime(true) - (float)$t0) * 1000;
    $have = $GLOBALS['ba_diag']['spans'][$name] ?? 0;
    $GLOBALS['ba_diag']['spans'][$name] = (float)$have + $ms;
}

function ba_diag_call(string $name, callable $fn): mixed
{
    ba_diag_begin($name);
    try {
        return $fn();
    } finally {
        ba_diag_end($name);
    }
}

function ba_diag_use_db(PDO $db): void
{
    ba_diag_boot();
    ba_diag_begin('settings');
    try {
        $st = $db->prepare('SELECT v FROM settings WHERE k=?');
        $st->execute(['diag_verbose']);
        $row = $st->fetch();
        $st->closeCursor();
        $value = '';
        if (is_array($row)) {
            $row = array_change_key_case($row, CASE_LOWER);
            $value = (string)($row['v'] ?? '');
        }
        $GLOBALS['ba_diag']['verbose'] = $value === '1';
    } catch (Throwable $e) {
        $GLOBALS['ba_diag']['verbose'] = false;
    } finally {
        ba_diag_end('settings');
    }
}

function ba_diag_verbose(PDO $db): bool
{
    try {
        return function_exists('ba_setting') && ba_setting($db, 'diag_verbose', '0') === '1';
    } catch (Throwable $e) {
        return false;
    }
}

function ba_diag_line(): ?string
{
    $bag = $GLOBALS['ba_diag'] ?? null;
    if (!is_array($bag) || !isset($bag['t0'])) {
        return null;
    }
    $total = (int)round((microtime(true) - (float)$bag['t0']) * 1000);
    if ($total < 0) {
        $total = 0;
    }
    $verbose = !empty($bag['verbose']);
    if ($total < BA_DIAG_SLOW_MS && !$verbose) {
        return null;
    }
    $route = (string)($bag['route'] ?? '/other');
    if (!preg_match('#^/[a-z0-9/_-]{0,60}$#', $route)) {
        $route = '/other';
    }
    $parts = [
        gmdate('Y-m-d\TH:i:s\Z'),
        'route=' . $route,
        'total_ms=' . $total,
        'verbose=' . ($verbose ? '1' : '0'),
    ];
    $spans = is_array($bag['spans'] ?? null) ? $bag['spans'] : [];
    foreach (BA_DIAG_SPANS as $name) {
        if (!isset($spans[$name])) {
            continue;
        }
        $parts[] = $name . '_ms=' . (int)round((float)$spans[$name]);
    }
    $line = implode(' ', $parts);
    return ba_diag_line_safe($line) ? $line : null;
}

function ba_diag_line_safe(string $line): bool
{
    return (bool)preg_match(
        '/^[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z route=\/[a-z0-9\/_-]* total_ms=\d+ verbose=[01]( [a-z_]+_ms=\d+)*$/',
        $line
    );
}

function ba_diag_slow_path(): string
{
    return BA_ROOT . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'slow.log';
}

function ba_diag_error_path(): string
{
    return BA_ROOT . DIRECTORY_SEPARATOR . 'logs' . DIRECTORY_SEPARATOR . 'php-error.log';
}

function ba_diag_write(string $line): void
{
    if (!ba_diag_line_safe($line)) {
        return;
    }
    $dir = BA_ROOT . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return;
    }
    $path = ba_diag_slow_path();
    $fh = @fopen($path, 'c+');
    if ($fh === false) {
        return;
    }
    try {
        if (!flock($fh, LOCK_EX)) {
            return;
        }
        $size = (int)@filesize($path);
        $tail = '';
        if ($size > BA_DIAG_SLOW_CAP) {
            $start = $size - (int)(BA_DIAG_SLOW_CAP / 2);
            if ($start < 0) {
                $start = 0;
            }
            fseek($fh, $start);
            $tail = (string)stream_get_contents($fh);
            $nl = strpos($tail, "\n");
            if ($nl !== false) {
                $tail = substr($tail, $nl + 1);
            }
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, $tail);
        }
        fseek($fh, 0, SEEK_END);
        fwrite($fh, $line . "\n");
        fflush($fh);
    } finally {
        flock($fh, LOCK_UN);
        fclose($fh);
    }
}

function ba_diag_shutdown(): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    $line = ba_diag_line();
    if ($line === null) {
        return;
    }
    ba_diag_write($line);
}

function ba_diag_filter_slow(string $raw): string
{
    $out = [];
    foreach (preg_split("/\r\n|\n|\r/", $raw) ?: [] as $line) {
        $line = trim((string)$line);
        if ($line !== '' && ba_diag_line_safe($line)) {
            $out[] = $line;
        }
    }
    $text = implode("\n", $out);
    if (strlen($text) > 262144) {
        $text = substr($text, -262144);
        $nl = strpos($text, "\n");
        if ($nl !== false) {
            $text = substr($text, $nl + 1);
        }
    }
    return $text === '' ? '' : $text . "\n";
}

function ba_diag_redact(string $text): string
{
    $text = preg_replace('/(?i)\b(password|passwd|pwd|secret|community|authorization|bearer)\b\s*[=:]\s*\S+/', '$1=[redacted]', $text) ?? $text;
    $text = preg_replace('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', '[email]', $text) ?? $text;
    $text = preg_replace('/\b(?:\d{1,3}\.){3}\d{1,3}\b/', '[address]', $text) ?? $text;
    $text = preg_replace('/\b(?=[0-9a-f:]{2,}\b)(?=[0-9a-f:]*[a-f])(?:[0-9a-f]{0,4}:){2,7}[0-9a-f]{0,4}\b/i', '[address]', $text) ?? $text;
    $text = preg_replace('/\b(?:[0-9A-Fa-f]{2}[:-]){5}[0-9A-Fa-f]{2}\b/', '[mac]', $text) ?? $text;
    $text = preg_replace('/[A-Za-z]:\\\\Users\\\\[^\\\\\s]+/', '[user]', $text) ?? $text;
    return $text;
}

function ba_diag_error_text(string $raw): string
{
    $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
    if (count($lines) > 200) {
        $lines = array_slice($lines, -200);
    }
    $text = ba_diag_redact(implode("\n", $lines));
    if (strlen($text) > 48000) {
        $text = substr($text, -48000);
        $nl = strpos($text, "\n");
        if ($nl !== false) {
            $text = substr($text, $nl + 1);
        }
    }
    return $text;
}

function ba_diag_recent(int $limit = 15): array
{
    $path = ba_diag_slow_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return [];
    }
    $lines = array_values(array_filter(explode("\n", rtrim(ba_diag_filter_slow($raw), "\n")), static function (string $line): bool {
        return $line !== '';
    }));
    if ($limit < 1) {
        return [];
    }
    return array_slice($lines, -$limit);
}

function ba_diag_count(PDO $db, string $sql): string
{
    try {
        $st = $db->query($sql);
        if (!$st instanceof PDOStatement) {
            return 'unknown';
        }
        $n = $st->fetchColumn();
        $st->closeCursor();
        if ($n === false || !is_numeric($n)) {
            return 'unknown';
        }
        return (string)(int)$n;
    } catch (Throwable $e) {
        return 'unknown';
    }
}

function ba_diag_index_names(PDO $db): string
{
    try {
        if (function_exists('ba_db_driver') && ba_db_driver() === 'sqlsrv') {
            $sql = "SELECT i.name AS name FROM sys.indexes i INNER JOIN sys.tables t ON t.object_id = i.object_id WHERE t.name = 'samples' AND i.name IS NOT NULL";
        } else {
            $sql = "SELECT name FROM sqlite_master WHERE type = 'index' AND tbl_name = 'samples'";
        }
        $st = $db->query($sql);
        if (!$st instanceof PDOStatement) {
            return 'unknown';
        }
        $names = [];
        foreach ($st->fetchAll() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row = array_change_key_case($row, CASE_LOWER);
            $name = (string)($row['name'] ?? '');
            if (preg_match('/^[A-Za-z0-9_]+$/', $name)) {
                $names[] = $name;
            }
        }
        $st->closeCursor();
        $names = array_values(array_unique($names));
        sort($names);
        return $names === [] ? 'none' : implode(',', $names);
    } catch (Throwable $e) {
        return 'unknown';
    }
}

function ba_diag_fact(string $key, string $value): string
{
    $key = preg_replace('/[^a-z0-9_]/', '', strtolower($key)) ?? 'fact';
    if ($key === '') {
        $key = 'fact';
    }
    $value = preg_replace('/[^A-Za-z0-9_.,:\/ +-]/', '', $value) ?? '';
    return $key . '=' . $value;
}

function ba_diag_bundle_files(PDO $db): array
{
    $driver = function_exists('ba_db_driver') ? ba_db_driver() : 'unknown';
    $schema = 'unknown';
    if (function_exists('ba_schema_fingerprint') && function_exists('ba_schema_rev_read')) {
        try {
            $have = ba_schema_rev_read($db);
            $schema = (is_string($have) && hash_equals(ba_schema_fingerprint(), $have)) ? 'yes' : 'no';
        } catch (Throwable $e) {
            $schema = 'unknown';
        }
    }
    $opcache = 'off';
    if (function_exists('opcache_get_status')) {
        $status = @opcache_get_status(false);
        if (is_array($status) && !empty($status['opcache_enabled'])) {
            $opcache = 'on';
        }
    }
    $free = @disk_free_space(BA_ROOT);
    $total = @disk_total_space(BA_ROOT);
    $slowPath = ba_diag_slow_path();
    $errorPath = ba_diag_error_path();
    $slowRaw = is_file($slowPath) ? (string)@file_get_contents($slowPath) : '';
    $errorRaw = is_file($errorPath) ? (string)@file_get_contents($errorPath) : '';
    $pending = BA_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'has_pending_updates.flag';
    $facts = [
        ba_diag_fact('generated_utc', gmdate('Y-m-d\TH:i:s\Z')),
        ba_diag_fact('app_version', function_exists('ba_version') ? ba_version() : 'unknown'),
        ba_diag_fact('php_version', PHP_VERSION),
        ba_diag_fact('sapi', PHP_SAPI),
        ba_diag_fact('os', php_uname('s') . ' ' . php_uname('r')),
        ba_diag_fact('db_driver', $driver),
        ba_diag_fact('opcache', $opcache),
        ba_diag_fact('ext_zip', extension_loaded('zip') ? 'yes' : 'no'),
        ba_diag_fact('ext_pdo_odbc', extension_loaded('pdo_odbc') ? 'yes' : 'no'),
        ba_diag_fact('ext_curl', extension_loaded('curl') ? 'yes' : 'no'),
        ba_diag_fact('ext_openssl', extension_loaded('openssl') ? 'yes' : 'no'),
        ba_diag_fact('ext_com_dotnet', extension_loaded('com_dotnet') ? 'yes' : 'no'),
        ba_diag_fact('device_count', ba_diag_count($db, 'SELECT COUNT(*) FROM devices')),
        ba_diag_fact('sample_count', ba_diag_count($db, 'SELECT COUNT(*) FROM samples')),
        ba_diag_fact('hourly_count', ba_diag_count($db, 'SELECT COUNT(*) FROM samples_hourly')),
        ba_diag_fact('samples_indexes', ba_diag_index_names($db)),
        ba_diag_fact('schema_current', $schema),
        ba_diag_fact('pending_update_flag', is_file($pending) ? 'yes' : 'no'),
        ba_diag_fact('diag_verbose', ba_diag_verbose($db) ? 'on' : 'off'),
        ba_diag_fact('slow_threshold_ms', (string)BA_DIAG_SLOW_MS),
        ba_diag_fact('site_disk_free_bytes', is_float($free) || is_int($free) ? (string)(int)$free : 'unknown'),
        ba_diag_fact('site_disk_total_bytes', is_float($total) || is_int($total) ? (string)(int)$total : 'unknown'),
        ba_diag_fact('slow_log_bytes', is_file($slowPath) ? (string)(int)filesize($slowPath) : '0'),
        ba_diag_fact('error_log_bytes', is_file($errorPath) ? (string)(int)filesize($errorPath) : '0'),
        ba_diag_fact('steps', implode(',', BA_DIAG_SPANS)),
    ];
    $readme = <<<TXT
BackAisle support bundle

Send this file when a page is slow or a page fails. It contains the version, the database type, row counts, index names, the timing log, and a shortened error log.

A page that takes longer than half a second writes one timing line. Detailed timing, on the Admin page, writes a line for every signed-in page while it is on. Turn that switch off after the slow page has been opened once.

The timing line names the page and the steps that ran. Time that is not named in a step is the rest of that page. The line leaves out device names, addresses, and row data.

Addresses and passwords are removed from the error log. An error sentence can still contain a name that was already in that sentence. Read this bundle before you send it.

TXT;
    return [
        'README.txt' => $readme,
        'facts.txt' => implode("\n", $facts) . "\n",
        'slow.log' => ba_diag_filter_slow($slowRaw),
        'php-error.txt' => ba_diag_error_text($errorRaw),
    ];
}

function ba_diag_send_bundle(PDO $db): void
{
    $files = ba_diag_bundle_files($db);
    $stamp = gmdate('YmdHis');
    if (!class_exists('ZipArchive')) {
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="backaisle-support-' . $stamp . '.txt"');
        foreach ($files as $name => $body) {
            echo '===== ' . $name . " =====\n" . $body . "\n";
        }
        exit;
    }
    $dir = BA_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tmp';
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not build the support bundle.');
    }
    $tmp = $dir . DIRECTORY_SEPARATOR . 'backaisle-support-' . $stamp . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($tmp, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Could not build the support bundle.');
    }
    foreach ($files as $name => $body) {
        $zip->addFromString($name, $body);
    }
    $zip->close();
    header('Content-Type: application/zip');
    header('Content-Disposition: attachment; filename="backaisle-support-' . $stamp . '.zip"');
    header('Content-Length: ' . (string)filesize($tmp));
    readfile($tmp);
    @unlink($tmp);
    exit;
}

function ba_diag_admin_section(PDO $db): void
{
    $on = ba_diag_verbose($db);
    $recent = ba_diag_recent(15);
    echo '<section class="ucard" id="support">';
    echo '<div class="ucard-head"><h3>Support</h3>';
    echo '<div class="head-actions"><a class="btn" href="' . h(ba_href('/admin/support-bundle')) . '">Download support bundle</a></div>';
    echo '</div><div class="ucard-body">';
    echo '<p class="muted">A page that takes longer than half a second writes a timing line. The line names the page and the steps that ran. It leaves out device names, addresses, and row data. A faster page writes nothing.</p>';
    echo '<p class="muted">Detailed timing writes a line for every signed-in page while it is on. Turn it off after the slow page has been opened once. Download a support bundle and send that file when you ask for help. The bundle has the version, the database type, row counts, index names, the timing log, and a shortened error log. Addresses and passwords are removed. An error sentence can still contain a name that was already in that sentence. Read the bundle before you send it.</p>';
    echo '<form method="post" action="' . h(ba_href('/admin')) . '" class="stack">';
    echo '<label><input type="checkbox" name="diag_verbose" value="1"' . ($on ? ' checked' : '') . '> Detailed timing</label>';
    echo '<button name="diag_verbose_save" value="1">Save</button>';
    echo '</form>';
    if (!$recent) {
        echo '<p class="muted">No slow pages have been recorded.</p>';
    } else {
        echo '<p class="muted">Newest timing lines on this server.</p>';
        echo '<pre class="update-notes">' . h(implode("\n", $recent)) . '</pre>';
    }
    echo '</div></section>';
}
