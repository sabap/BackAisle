<?php
declare(strict_types=1);

function h(?string $s): string {
    return htmlspecialchars((string)$s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/** Map app paths to real IIS files (no URL Rewrite). */
function ba_href(string $pathAndQuery): string {
    $hash = '';
    $hpos = strpos($pathAndQuery, '#');
    if ($hpos !== false) {
        $hash = substr($pathAndQuery, $hpos);
        $pathAndQuery = substr($pathAndQuery, 0, $hpos);
    }
    $qpos = strpos($pathAndQuery, '?');
    $path = $qpos === false ? $pathAndQuery : substr($pathAndQuery, 0, $qpos);
    $qs = $qpos === false ? '' : substr($pathAndQuery, $qpos);
    $path = '/' . ltrim($path, '/');
    $path = rtrim($path, '/') ?: '/';
    $special = [
        '/writes/template' => '/writes.php?view=template',
        '/writes/job' => '/writes.php?view=job',
        '/admin/backup-download' => '/admin.php?download=1',
        '/admin/support-bundle' => '/admin.php?support=1',
        '/' => '/index.php',
        '/home' => '/home.php',
        '/login' => '/login.php',
        '/logout' => '/logout.php',
        '/api/noc' => '/api_noc.php',
    ];
    if (isset($special[$path])) {
        $base = $special[$path];
        if ($qs !== '') {
            $base .= (str_contains($base, '?') ? '&' : '?') . ltrim($qs, '?');
        }
        return $base . $hash;
    }
    if (str_ends_with($path, '.php')) {
        return $path . $qs . $hash;
    }
    return $path . '.php' . $qs . $hash;
}

function ba_request_path(): string {
    foreach (['HTTP_X_ORIGINAL_URL', 'UNENCODED_URL', 'HTTP_URL'] as $k) {
        if (empty($_SERVER[$k])) {
            continue;
        }
        $p = parse_url((string)$_SERVER[$k], PHP_URL_PATH);
        if (is_string($p) && $p !== '' && !preg_match('/\.php$/i', $p)) {
            $p = rtrim($p, '/') ?: '/';
            return $p === '/home' ? '/' : $p;
        }
    }
    $script = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? ''));
    $base = strtolower(basename($script));
    if ($base === 'writes.php') {
        $v = (string)($_GET['view'] ?? '');
        if ($v === 'template') {
            return '/writes/template';
        }
        if ($v === 'job') {
            return '/writes/job';
        }
        return '/writes';
    }
    if ($base === 'admin.php' && isset($_GET['support'])) {
        return '/admin/support-bundle';
    }
    if ($base === 'admin.php' && isset($_GET['download'])) {
        return '/admin/backup-download';
    }
    $map = [
        'index.php' => '/',
        'home.php' => '/',
        'login.php' => '/login',
        'logout.php' => '/logout',
        'fleet.php' => '/fleet',
        'idfs.php' => '/idfs',
        'rack.php' => '/rack',
        'climate.php' => '/climate',
        'batteries.php' => '/batteries',
        'battery.php' => '/battery',
        'alerts.php' => '/alerts',
        'events.php' => '/events',
        'devices.php' => '/devices',
        'device.php' => '/device',
        'topology.php' => '/topology',
        'templates.php' => '/templates',
        'admin.php' => '/admin',
        'users.php' => '/users',
        'account.php' => '/account',
        'writes.php' => '/writes',
        'vendors.php' => '/vendors',
        'org.php' => '/org',
        'snmp.php' => '/snmp',
        'models.php' => '/models',
        'api_health.php' => '/api/health',
        'api_noc.php' => '/api/noc',
        'noc.php' => '/noc',
        'api_series.php' => '/api/series',
        'api_dashboard.php' => '/api/dashboard',
        'api_notify.php' => '/api/notify',
        'api_search.php' => '/api/search',
    ];
    if (isset($map[$base]) && $base !== 'index.php') {
        return $map[$base];
    }
    $uri = parse_url((string)($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/';
    $uri = rtrim($uri, '/') ?: '/';
    if ($uri === '/login.php') {
        return '/login';
    }
    if ($uri === '/index.php' || $uri === '/index' || $uri === '/home.php' || $uri === '/home') {
        return '/';
    }
    $ubase = strtolower(basename($uri));
    if (isset($map[$ubase]) && $ubase !== 'index.php') {
        return $map[$ubase];
    }
    return $uri;
}

function ba_tech_mode(): bool {
    return (string)($_COOKIE['ba_tech'] ?? '') === '1';
}

function ba_tech_set(bool $on): void {
    $secure = !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off';
    setcookie('ba_tech', $on ? '1' : '0', [
        'expires' => time() + 86400 * 400,
        'path' => '/',
        'secure' => $secure,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    $_COOKIE['ba_tech'] = $on ? '1' : '0';
}

function ba_safe_next(string $next): string {
    $next = str_replace(["\r", "\n", "\0"], '', trim($next));
    if ($next === '' || $next[0] !== '/' || str_starts_with($next, '//') || str_contains($next, '\\') || str_contains($next, '://')) {
        return ba_href('/');
    }
    return $next;
}

function ba_tech_toggle(bool $compact = false): void {
    $on = ba_tech_mode();
    $next = (string)($_SERVER['REQUEST_URI'] ?? '/index.php');
    echo '<form method="post" action="'.h(ba_href('/')).'" class="tech-toggle'.($compact ? ' compact' : '').'">';
    echo '<input type="hidden" name="act" value="tech_mode">';
    echo '<input type="hidden" name="on" value="'.($on ? '0' : '1').'">';
    echo '<input type="hidden" name="next" value="'.h($next).'">';
    echo '<button type="submit" class="tech-switch'.($on ? ' on' : '').'" aria-pressed="'.($on ? 'true' : 'false').'">';
    echo '<span class="tech-switch-ui" aria-hidden="true"><span></span></span>';
    echo '<span class="tech-switch-copy"><strong>Tech Mode</strong>';
    if (!$compact) {
        echo '<small>'.($on ? 'Tablet layout on' : 'Tablet layout for racks and devices').'</small>';
    }
    echo '</span></button></form>';
}

function ba_version(): string {
    $path = BA_ROOT . DIRECTORY_SEPARATOR . 'VERSION';
    if (is_file($path)) {
        $v = trim((string)file_get_contents($path));
        if ($v !== '' && preg_match('/^\d+\.\d+/', $v)) {
            return ltrim($v, 'vV');
        }
    }
    return '0.0.0';
}

function ba_python(): string {
    $s = ba_secrets();
    $candidates = [];
    if (!empty($s['PYTHON'])) {
        $candidates[] = $s['PYTHON'];
    }
    $candidates = array_merge($candidates, [
        'C:\\Program Files\\Python312\\python.exe',
        'C:\\Program Files\\Python313\\python.exe',
        'C:\\Python312\\python.exe',
        'C:\\Program Files\\Python311\\python.exe',
        BA_ROOT . '\\runtime\\Python312\\python.exe',
        BA_ROOT . '\\runtime\\Python313\\python.exe',
    ]);
    $local = getenv('LOCALAPPDATA');
    if (is_string($local) && $local !== '') {
        $candidates[] = $local . '\\Programs\\Python\\Python312\\python.exe';
        $candidates[] = $local . '\\Programs\\Python\\Python313\\python.exe';
    }
    // A per-user python.org install is not on the app-pool account's PATH.
    foreach (glob('C:\\Users\\*\\AppData\\Local\\Programs\\Python\\Python3*\\python.exe') ?: [] as $found) {
        $candidates[] = $found;
    }
    foreach ($candidates as $p) {
        if (!is_string($p) || $p === '' || !is_file($p)) {
            continue;
        }
        if (stripos($p, 'WindowsApps') !== false) {
            continue;
        }
        $sz = @filesize($p);
        if ($sz !== false && $sz >= 2048) {
            return $p;
        }
    }
    return '';
}

/** @param list<string> $args */
function ba_ups_ids_for_scope(PDO $db, string $scope, array $selectedIds = [], ?int $groupId = null): array
{
    $ups = "(kind='ups' OR kind IS NULL OR kind='')";
    if ($scope === 'selected') {
        $ids = array_values(array_unique(array_filter(array_map('intval', $selectedIds), static fn (int $i): bool => $i > 0)));
        if (!$ids) {
            throw new RuntimeException('Select one or more UPS');
        }
        return $ids;
    }
    if ($scope === 'scheduled') {
        $out = [];
        foreach ($db->query("SELECT id FROM devices WHERE enabled=1 AND $ups") as $r) {
            $out[] = (int)$r['id'];
        }
        return $out;
    }
    if ($scope === 'group') {
        if (!$groupId) {
            throw new RuntimeException('Choose an IDF group');
        }
        $groups = function_exists('ba_groups') ? ba_groups($db) : $db->query('SELECT * FROM groups ORDER BY name')->fetchAll();
        $gids = function_exists('ba_group_descendant_ids') ? ba_group_descendant_ids($groups, $groupId) : [$groupId];
        $in = implode(',', array_map('intval', $gids));
        $out = [];
        foreach ($db->query("SELECT id FROM devices WHERE group_id IN ($in) AND $ups") as $r) {
            $out[] = (int)$r['id'];
        }
        return $out;
    }
    $out = [];
    foreach ($db->query("SELECT id FROM devices WHERE $ups") as $r) {
        $out[] = (int)$r['id'];
    }
    return $out;
}

function ba_assign_snmp_profile(PDO $db, int $profileId, string $scope, array $selectedIds = [], ?int $groupId = null): int
{
    if ($profileId < 1) {
        throw new RuntimeException('Choose SNMPv3 credentials');
    }
    $ups = "(kind='ups' OR kind IS NULL OR kind='')";
    if ($scope === 'selected') {
        $ids = array_values(array_unique(array_filter(array_map('intval', $selectedIds), static fn (int $i): bool => $i > 0)));
        if (!$ids) {
            throw new RuntimeException('Select one or more UPS');
        }
        $in = implode(',', $ids);
        $db->exec('UPDATE devices SET snmp_profile_id=' . $profileId . ' WHERE id IN (' . $in . ') AND ' . $ups);
        return (int)$db->query('SELECT COUNT(*) FROM devices WHERE snmp_profile_id=' . $profileId . ' AND id IN (' . $in . ')')->fetchColumn();
    }
    if ($scope === 'scheduled') {
        $db->exec('UPDATE devices SET snmp_profile_id=' . $profileId . ' WHERE enabled=1 AND ' . $ups);
        return (int)$db->query('SELECT COUNT(*) FROM devices WHERE snmp_profile_id=' . $profileId . ' AND enabled=1 AND ' . $ups)->fetchColumn();
    }
    if ($scope === 'group') {
        if (!$groupId) {
            throw new RuntimeException('Choose an IDF group');
        }
        $groups = function_exists('ba_groups') ? ba_groups($db) : $db->query('SELECT * FROM groups ORDER BY name')->fetchAll();
        $gids = function_exists('ba_group_descendant_ids') ? ba_group_descendant_ids($groups, $groupId) : [$groupId];
        $in = implode(',', array_map('intval', $gids));
        $db->exec('UPDATE devices SET snmp_profile_id=' . $profileId . ' WHERE group_id IN (' . $in . ') AND ' . $ups);
        return (int)$db->query('SELECT COUNT(*) FROM devices WHERE group_id IN (' . $in . ') AND snmp_profile_id=' . $profileId)->fetchColumn();
    }
    $db->exec('UPDATE devices SET snmp_profile_id=' . $profileId . ' WHERE ' . $ups);
    return (int)$db->query('SELECT COUNT(*) FROM devices WHERE snmp_profile_id=' . $profileId . ' AND ' . $ups)->fetchColumn();
}

function ba_python_run(array $args, ?string $cwd = null): array {
    if (function_exists('ba_sync_collector_json')) {
        try { ba_sync_collector_json(); } catch (Throwable $e) { /* poll still tries existing collector.json */ }
    }
    $py = ba_python();
    if ($py === '') {
        return ['code' => 127, 'stdout' => '', 'stderr' => 'python.exe not found (Microsoft Store stub is ignored). Install Python 3.12 from python.org.'];
    }
    $cmd = array_merge([$py], $args);
    $dspec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $p = @proc_open($cmd, $dspec, $pipes, $cwd ?? BA_ROOT, null, ['bypass_shell' => true]);
    if (!is_resource($p)) {
        return ['code' => 1, 'stdout' => '', 'stderr' => 'proc_open failed for ' . $py];
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($p);
    return ['code' => $code, 'stdout' => $stdout, 'stderr' => $stderr];
}

/** Start Python and return. The web request must not wait on a fleet poll. */
function ba_python_spawn(array $args): void
{
    if (function_exists('ba_sync_collector_json')) {
        try { ba_sync_collector_json(); } catch (Throwable $e) { /* poll still tries existing collector.json */ }
    }
    $py = ba_python();
    if ($py === '') {
        throw new RuntimeException('python.exe not found (Microsoft Store stub is ignored). Install Python 3.12 from python.org.');
    }
    $logDir = BA_ROOT . DIRECTORY_SEPARATOR . 'logs';
    if (!is_dir($logDir) && !@mkdir($logDir, 0775, true) && !is_dir($logDir)) {
        throw new RuntimeException('Could not create the log folder.');
    }
    $token = bin2hex(random_bytes(4));
    $out = $logDir . DIRECTORY_SEPARATOR . 'collector-once.stdout.log';
    $err = $logDir . DIRECTORY_SEPARATOR . 'collector-once.stderr.log';
    $specFile = $logDir . DIRECTORY_SEPARATOR . 'poll-once-' . $token . '.json';
    $launchFile = $logDir . DIRECTORY_SEPARATOR . 'poll-once-' . $token . '.py';
    // cmd start fails under IIS: the app pool has no console, so start exits
    // immediately. Python detaches the poll and returns; the request does not wait.
    $spec = json_encode([
        'argv' => array_merge([$py], $args),
        'cwd' => BA_ROOT,
        'out' => $out,
        'err' => $err,
    ], JSON_UNESCAPED_SLASHES);
    $launcher = <<<'PY'
import json, subprocess, sys
spec = json.load(open(sys.argv[1], encoding="utf-8"))
out = open(spec["out"], "ab", buffering=0)
err = open(spec["err"], "ab", buffering=0)
flags = 0x00000008 | 0x00000200
kw = dict(args=spec["argv"], cwd=spec["cwd"], stdin=subprocess.DEVNULL, stdout=out, stderr=err, close_fds=True)
try:
    subprocess.Popen(creationflags=flags | 0x01000000, **kw)
except OSError:
    subprocess.Popen(creationflags=flags, **kw)
out.close()
err.close()
PY;
    if ($spec === false || file_put_contents($specFile, $spec) === false || file_put_contents($launchFile, $launcher) === false) {
        @unlink($specFile);
        @unlink($launchFile);
        throw new RuntimeException('Could not start the poll.');
    }
    $desc = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $proc = @proc_open([$py, $launchFile, $specFile], $desc, $pipes, BA_ROOT, null, ['bypass_shell' => true]);
    if (!is_resource($proc)) {
        @unlink($specFile);
        @unlink($launchFile);
        throw new RuntimeException('Could not start the poll.');
    }
    fclose($pipes[0]);
    $stdout = (string)stream_get_contents($pipes[1]);
    $stderr = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($proc);
    @unlink($specFile);
    @unlink($launchFile);
    if ($code !== 0) {
        $detail = trim($stdout . "\n" . $stderr);
        if (strlen($detail) > 400) {
            $detail = substr($detail, -400);
        }
        throw new RuntimeException($detail !== '' ? ('Could not start the poll. ' . $detail) : 'Could not start the poll.');
    }
}

function ba_status_class(?int $output, ?int $onBatt, ?string $comm, ?float $temp, ?int $sensorExpected, ?int $sensorPresent): string {
    if ($comm === 'down') {
        return 'st-down';
    }
    if ($onBatt || $output === 3) {
        return 'st-batt';
    }
    if ($output && !in_array($output, [2, 8], true)) {
        return 'st-warn';
    }
    if ($sensorExpected && !$sensorPresent) {
        return 'st-warn';
    }
    if ($temp !== null && ($temp >= 85 || $temp <= 50)) {
        return 'st-hot';
    }
    if ($comm === 'degraded') {
        return 'st-warn';
    }
    return 'st-ok';
}

function ba_output_text(?int $v): string {
    return [
        1 => 'unknown', 2 => 'online', 3 => 'on battery', 4 => 'boost', 5 => 'sleep',
        6 => 'off', 7 => 'rebooting', 8 => 'eco', 9 => 'bypass', 10 => 'buck', 11 => 'overload',
    ][$v ?? 0] ?? '—';
}

function ba_fmt($v, string $unit = '', int $dec = 1): string {
    if ($v === null || $v === '') {
        return '—';
    }
    if (is_numeric($v)) {
        $s = $dec === 0 ? (string)(int)round((float)$v) : number_format((float)$v, $dec);
        return $unit === '' ? $s : "$s $unit";
    }
    return (string)$v;
}

function ba_qs(array $extra = []): string {
    return http_build_query(array_merge($_GET, $extra));
}

function ba_ups_only_sql(): string {
    return "IFNULL(d.kind,'ups')='ups'";
}

function ba_kind_label(?string $kind): string {
    return [
        'ups' => 'UPS',
        'switch' => 'Switch',
        'router' => 'Router',
        'patch_panel' => 'Patch panel',
        'other' => 'Other',
    ][$kind ?? 'ups'] ?? 'UPS';
}

function ba_kind_allowed(string $kind, string $fallback = 'ups'): string {
    $kind = strtolower(trim($kind));
    if (!in_array($kind, ['ups', 'switch', 'router', 'patch_panel', 'other'], true)) {
        return $fallback;
    }
    return $kind;
}

/** Compare vendor names without spaces or punctuation. CyberPower and Cyber Power match. */
function ba_vendor_key(string $label): string {
    $key = strtolower((string)preg_replace('/[^a-z0-9]+/i', '', $label));
    return $key;
}

function ba_ensure_snmp_schema(PDO $db): void {
    static $done = false;
    if ($done) {
        return;
    }
    if (!function_exists('ba_ensure_column')) {
        return;
    }
    $done = true;
    if (ba_db_driver() === 'sqlsrv') {
        ba_ensure_column($db, 'snmp_profiles', 'cred_style', "NVARCHAR(16) NOT NULL CONSTRAINT DF_snmp_profiles_cred_style DEFAULT 'authpriv'");
        return;
    }
    ba_ensure_column($db, 'snmp_profiles', 'cred_style', "TEXT DEFAULT 'authpriv'");
}

function ba_snmp_cred_style(array $row): string {
    $style = strtolower(trim((string)($row['cred_style'] ?? '')));
    return $style === 'password' ? 'password' : 'authpriv';
}

function ba_snmp_reject_password_profile(PDO $db, int $id): void {
    ba_ensure_snmp_schema($db);
    $st = $db->prepare('SELECT cred_style FROM snmp_profiles WHERE id=?');
    $st->execute([$id]);
    $row = $st->fetch();
    if (!$row) {
        throw new RuntimeException('Choose SNMPv3 credentials');
    }
    if (ba_snmp_cred_style($row) === 'password') {
        throw new RuntimeException('That credential profile is a username and password. It is not written to a UPS card.');
    }
}

/** Profiles that can be written onto a CyberPower card. Username-and-password profiles are excluded. */
function ba_snmp_card_profiles(PDO $db): array {
    ba_ensure_snmp_schema($db);
    $out = [];
    foreach ($db->query('SELECT id, name, cred_style FROM snmp_profiles ORDER BY name') as $p) {
        if (ba_snmp_cred_style($p) === 'authpriv') {
            $out[] = $p;
        }
    }
    return $out;
}

function ba_kind_options(?string $selected = 'ups'): string {
    $html = '';
    foreach (['ups' => 'UPS', 'switch' => 'Switch', 'router' => 'Router', 'patch_panel' => 'Patch panel', 'other' => 'Other'] as $k => $lab) {
        $sel = ($selected === $k) ? ' selected' : '';
        $html .= '<option value="'.h($k).'"'.$sel.'>'.h($lab).'</option>';
    }
    return $html;
}

function ba_worst(array $row): string {
    return ba_status_class(
        isset($row['output_status']) ? (int)$row['output_status'] : null,
        isset($row['on_battery']) ? (int)$row['on_battery'] : null,
        $row['comm_state'] ?? null,
        isset($row['temp_f']) ? (float)$row['temp_f'] : null,
        isset($row['sensor_expected']) ? (int)$row['sensor_expected'] : null,
        isset($row['sensor_present']) ? (int)$row['sensor_present'] : null
    );
}
