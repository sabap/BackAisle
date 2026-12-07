<?php
declare(strict_types=1);

function ba_db_driver(): string {
    $d = strtolower((string)(ba_config()['db']['driver'] ?? 'sqlite'));
    return $d === 'sqlsrv' || $d === 'sqlserver' ? 'sqlsrv' : 'sqlite';
}

function ba_last_id(PDO $db): int
{
    if (ba_db_driver() === 'sqlsrv') {
        try {
            $v = $db->query('SELECT CAST(@@IDENTITY AS INT)')->fetchColumn();
            if ($v !== false && $v !== null && (int)$v > 0) {
                return (int)$v;
            }
        } catch (Throwable $e) {
        }
        try {
            $v = $db->query('SELECT CONVERT(int, SCOPE_IDENTITY())')->fetchColumn();
            return (int)$v;
        } catch (Throwable $e) {
            return 0;
        }
    }
    try {
        return (int)$db->lastInsertId();
    } catch (Throwable $e) {
        return 0;
    }
}

function ba_adapt_sql(string $sql): string {
    if (ba_db_driver() !== 'sqlsrv') {
        return $sql;
    }
    if (preg_match('/^\s*PRAGMA\b/i', $sql) || preg_match('/^\s*VACUUM\b/i', $sql)) {
        return 'SELECT 1';
    }
    $sql = preg_replace("/datetime\('now'\s*,\s*'-(\d+)\s*days?'\)/i", 'DATEADD(day, -$1, SYSUTCDATETIME())', $sql) ?? $sql;
    $sql = str_ireplace("datetime('now')", 'SYSUTCDATETIME()', $sql);
    $sql = str_ireplace('IFNULL(', 'ISNULL(', $sql);
    $sql = str_ireplace('INSERT OR IGNORE INTO', 'INSERT INTO', $sql);
    $sql = str_ireplace('INSERT OR REPLACE INTO', 'INSERT INTO', $sql);
    $sql = str_ireplace("strftime('%Y-%m-%d %H:00:00', ts)", "CONVERT(varchar(13), ts, 120) + ':00:00'", $sql);
    $sql = preg_replace_callback(
        '/\(\s*SELECT\s+(?!TOP\b)([^()]*?)\s+LIMIT\s+(\d+)\s*\)/is',
        static function (array $m): string {
            return '(SELECT TOP ' . $m[2] . ' ' . trim($m[1]) . ')';
        },
        $sql
    ) ?? $sql;
    if (preg_match('/^(.*)\s+LIMIT\s+(\d+)\s*$/is', $sql, $m)) {
        $inner = $m[1];
        $n = (int)$m[2];
        if (preg_match('/^\s*SELECT\s+/i', $inner) && !preg_match('/^\s*SELECT\s+TOP\s+/i', $inner)) {
            $inner = preg_replace('/^\s*SELECT\s+/i', 'SELECT TOP ' . $n . ' ', $inner, 1) ?? $inner;
        }
        $sql = $inner;
    }
    return $sql;
}

class BaPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare(ba_adapt_sql($query), $options);
    }

    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
    {
        $q = ba_adapt_sql($query);
        if ($fetchMode === null) {
            return parent::query($q);
        }
        return parent::query($q, $fetchMode, ...$fetchModeArgs);
    }

    public function exec(string $statement): int|false
    {
        return parent::exec(ba_adapt_sql($statement));
    }
}

function ba_sqlsrv_dsn(array $db, bool $includeDatabase = true): string
{
    $driver = $db['odbc_driver'] ?? 'ODBC Driver 18 for SQL Server';
    $host = $db['host'] ?? 'localhost';
    $port = (int)($db['port'] ?? 1433);
    $server = $port && $port !== 1433 ? $host . ',' . $port : $host;
    $enc = !empty($db['encrypt']) ? 'yes' : 'no';
    $trust = !empty($db['trust_server_certificate']) ? 'yes' : 'no';
    $dsn = "odbc:Driver={{$driver}};Server={$server};Encrypt={$enc};TrustServerCertificate={$trust}";
    if ($includeDatabase && !empty($db['database'])) {
        $dsn .= ';Database=' . $db['database'];
    }
    return $dsn;
}

function ba_connect_sqlserver(array $db, bool $includeDatabase = true): PDO
{
    $dsn = ba_sqlsrv_dsn($db, $includeDatabase);
    // Username/password are PDO constructor args so ; { } & and other punctuation are allowed.
    $pdo = new BaPdo($dsn, (string)($db['username'] ?? ''), (string)($db['password'] ?? ''), [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    return $pdo;
}

function ba_schema_fingerprint(): string
{
    $rels = [
        'app/db.php',
        'app/access.php',
        'app/helpers.php',
        'app/ldap.php',
        'app/templates.php',
        'app/webcred.php',
        'app/vendor_api.php',
        'app/topology.php',
    ];
    $parts = [];
    foreach ($rels as $rel) {
        $path = BA_ROOT . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
        $mtime = @filemtime($path);
        $size = @filesize($path);
        $parts[] = $rel . ':' . ($mtime === false ? 'missing' : (string)$mtime) . ':' . ($size === false ? '0' : (string)$size);
    }
    return hash('sha256', implode("\n", $parts));
}

function ba_schema_rev_read(PDO $pdo): ?string
{
    try {
        $st = $pdo->prepare('SELECT v FROM settings WHERE k=?');
        $st->execute(['schema_rev']);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        $st->closeCursor();
        if (!is_array($row)) {
            return null;
        }
        $row = array_change_key_case($row, CASE_LOWER);
        $v = trim((string)($row['v'] ?? ''));
        return $v === '' ? null : $v;
    } catch (Throwable $e) {
        return null;
    }
}

function ba_sample_index_lock_path(): string
{
    return BA_ROOT . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'tmp' . DIRECTORY_SEPARATOR . 'sample_index.lock';
}

function ba_sample_index_clear_lock(): void
{
    $path = ba_sample_index_lock_path();
    if (is_file($path)) {
        @unlink($path);
    }
}

function ba_sample_index_mark_fail(): void
{
    $path = ba_sample_index_lock_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return;
    }
    @file_put_contents($path, 'fail');
}

/** Null when the samples table cannot be read yet. Otherwise the missing index names. */
function ba_sample_indexes_missing(PDO $db): ?array
{
    $want = ['ix_samples_dev_ts', 'ix_samples_climate'];
    try {
        if (ba_db_driver() === 'sqlsrv') {
            $exists = $db->query("SELECT OBJECT_ID(N'samples')");
            $id = $exists instanceof PDOStatement ? $exists->fetchColumn() : false;
            if ($exists instanceof PDOStatement) {
                $exists->closeCursor();
            }
            if ($id === false || $id === null || $id === '') {
                return null;
            }
            $st = $db->query("SELECT name FROM sys.indexes WHERE object_id = OBJECT_ID(N'samples') AND name IS NOT NULL");
        } else {
            $exists = $db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='samples'");
            $id = $exists instanceof PDOStatement ? $exists->fetchColumn() : false;
            if ($exists instanceof PDOStatement) {
                $exists->closeCursor();
            }
            if ($id === false || $id === null) {
                return null;
            }
            $st = $db->query("SELECT name FROM sqlite_master WHERE type='index' AND tbl_name='samples'");
        }
        if (!$st instanceof PDOStatement) {
            return null;
        }
        $have = [];
        foreach ($st->fetchAll() as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row = array_change_key_case($row, CASE_LOWER);
            $name = (string)($row['name'] ?? '');
            if ($name !== '') {
                $have[$name] = true;
            }
        }
        $st->closeCursor();
    } catch (Throwable $e) {
        return null;
    }
    $missing = [];
    foreach ($want as $name) {
        if (!isset($have[$name])) {
            $missing[] = $name;
        }
    }
    return $missing;
}

function ba_sample_index_sql(string $name, string $driver): ?string
{
    if ($driver === 'sqlsrv') {
        if ($name === 'ix_samples_dev_ts') {
            return "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'ix_samples_dev_ts' AND object_id = OBJECT_ID(N'samples')) "
                . 'CREATE INDEX ix_samples_dev_ts ON samples(device_id, ts)';
        }
        if ($name === 'ix_samples_climate') {
            return "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'ix_samples_climate' AND object_id = OBJECT_ID(N'samples')) "
                . 'CREATE INDEX ix_samples_climate ON samples(device_id, ts) WHERE temp_f IS NOT NULL';
        }
        return null;
    }
    if ($name === 'ix_samples_dev_ts') {
        return 'CREATE INDEX IF NOT EXISTS ix_samples_dev_ts ON samples(device_id, ts)';
    }
    if ($name === 'ix_samples_climate') {
        return 'CREATE INDEX IF NOT EXISTS ix_samples_climate ON samples(device_id, ts) WHERE temp_f IS NOT NULL';
    }
    return null;
}

function ba_php_cli(): ?string
{
    $cands = [];
    $bin = defined('PHP_BINARY') ? (string)PHP_BINARY : '';
    if ($bin !== '') {
        if (preg_match('/php\.exe$/i', $bin)) {
            $cands[] = $bin;
        }
        $cands[] = dirname($bin) . DIRECTORY_SEPARATOR . 'php.exe';
    }
    $cands[] = 'C:\\PHP\\php.exe';
    foreach ($cands as $path) {
        if ($path === '' || !is_file($path)) {
            continue;
        }
        $size = @filesize($path);
        if ($size !== false && $size >= 2048) {
            return $path;
        }
    }
    return null;
}

/** True when a builder is already running or a new one was started. */
function ba_sample_index_spawn(): bool
{
    $path = ba_sample_index_lock_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
        return false;
    }
    if (is_file($path)) {
        $age = time() - (int)@filemtime($path);
        $body = (string)@file_get_contents($path);
        $wait = str_starts_with($body, 'fail') ? 600 : 2700;
        if ($age >= 0 && $age < $wait) {
            return true;
        }
        @unlink($path);
    }
    $php = ba_php_cli();
    $script = BA_ROOT . DIRECTORY_SEPARATOR . 'app' . DIRECTORY_SEPARATOR . 'sample_index_cli.php';
    if ($php === null || !is_file($script)) {
        return false;
    }
    $fh = @fopen($path, 'x');
    if ($fh === false) {
        return true;
    }
    fwrite($fh, 'run');
    fclose($fh);
    $ini = BA_ROOT . DIRECTORY_SEPARATOR . 'php.ini';
    $args = escapeshellarg($php);
    if (is_file($ini)) {
        $args .= ' -c ' . escapeshellarg($ini);
    }
    $args .= ' ' . escapeshellarg($script);
    // start returns at once. The page request must not own CREATE INDEX:
    // IIS requestTimeout kills the page and SQL Server rolls the build back.
    $proc = @popen('cmd.exe /c start "" /b ' . $args, 'r');
    if (is_resource($proc)) {
        pclose($proc);
        return true;
    }
    ba_sample_index_mark_fail();
    return false;
}

function ba_sample_index_build(PDO $db): void
{
    $missing = ba_sample_indexes_missing($db);
    if ($missing === null || $missing === []) {
        return;
    }
    $timed = function_exists('ba_diag_begin');
    if ($timed) {
        ba_diag_begin('sample_index');
    }
    try {
        if (ba_db_driver() === 'sqlsrv') {
            try {
                $db->exec('SET ANSI_NULLS ON');
            } catch (Throwable $e) {
            }
            try {
                $db->exec('SET QUOTED_IDENTIFIER ON');
            } catch (Throwable $e) {
            }
            try {
                $db->exec('SET LOCK_TIMEOUT 120000');
            } catch (Throwable $e) {
            }
        }
        foreach ($missing as $name) {
            $sql = ba_sample_index_sql($name, ba_db_driver());
            if ($sql === null) {
                continue;
            }
            try {
                $db->exec($sql);
            } catch (Throwable $e) {
                // A second builder can lose the race. The catalog check decides.
            }
        }
    } finally {
        if (ba_db_driver() === 'sqlsrv') {
            try {
                $db->exec('SET LOCK_TIMEOUT -1');
            } catch (Throwable $e) {
            }
        }
        if ($timed) {
            ba_diag_end('sample_index');
        }
    }
}

function ba_ensure_sample_indexes(PDO $db): void
{
    static $ready = false;
    if ($ready) {
        return;
    }
    $missing = ba_sample_indexes_missing($db);
    if ($missing === null) {
        return;
    }
    if ($missing === []) {
        ba_sample_index_clear_lock();
        $ready = true;
        return;
    }
    $inline = (defined('BA_SAMPLE_INDEX_BUILD') && BA_SAMPLE_INDEX_BUILD) || ba_db_driver() !== 'sqlsrv';
    if (!$inline) {
        if (ba_sample_index_spawn()) {
            return;
        }
        @set_time_limit(0);
        @ignore_user_abort(true);
    }
    ba_sample_index_build($db);
    $left = ba_sample_indexes_missing($db);
    if ($left === []) {
        ba_sample_index_clear_lock();
        $ready = true;
        return;
    }
    if ($left !== null) {
        ba_sample_index_mark_fail();
    }
}

function ba_db_ensure(PDO $pdo): void
{
    ba_ensure_sample_indexes($pdo);
    $ready = function_exists('ba_ensure_access_schema')
        && function_exists('ba_ensure_webcred_schema')
        && function_exists('ba_ensure_snmp_schema')
        && function_exists('ba_ensure_floor_schema')
        && function_exists('ba_ensure_column')
        && function_exists('ba_set_setting');
    $rev = ba_schema_fingerprint();
    $have = ba_schema_rev_read($pdo);
    // A restored database carries the old revision, so the next full request migrates it.
    if ($ready && is_string($have) && hash_equals($rev, $have)) {
        return;
    }
    ba_ensure_infra_schema($pdo);
    if (function_exists('ba_ensure_access_schema')) {
        ba_ensure_access_schema($pdo);
    }
    if (function_exists('ba_ensure_webcred_schema')) {
        ba_ensure_webcred_schema($pdo);
    }
    if (function_exists('ba_ensure_snmp_schema')) {
        ba_ensure_snmp_schema($pdo);
    }
    if (function_exists('ba_ensure_floor_schema')) {
        ba_ensure_floor_schema($pdo);
    }
    if (function_exists('ba_ensure_column')) {
        $spec = ba_db_driver() === 'sqlsrv' ? 'NVARCHAR(64) NULL' : 'TEXT';
        ba_ensure_column($pdo, 'devices', 'agent_firmware', $spec);
    }
    if (function_exists('ba_ensure_integration_schema')) {
        ba_ensure_integration_schema($pdo);
    }
    if (function_exists('ba_ensure_topology_schema')) {
        ba_ensure_topology_schema($pdo);
    }
    if ($ready) {
        try {
            ba_set_setting($pdo, 'schema_rev', $rev);
        } catch (Throwable $e) {
            // Leave schema_rev unset so the next full request runs the ensures again.
        }
    }
}

function ba_db(bool $reconnect = false): PDO {
    static $pdo = null;
    if ($reconnect) {
        $pdo = null;
    }
    if ($pdo instanceof PDO) {
        return $pdo;
    }
    $timed = function_exists('ba_diag_begin');
    if ($timed) {
        ba_diag_begin('database');
    }
    try {
        $cfg = ba_config();
        $db = $cfg['db'] ?? ['driver' => 'sqlite', 'path' => BA_DB];
        if (ba_db_driver() === 'sqlsrv') {
            $pdo = ba_connect_sqlserver($db, true);
        } else {
            $path = (string)($db['path'] ?? BA_DB);
            if (!is_file($path)) {
                throw new RuntimeException('Database not initialized. Run setup.php or collector seed first.');
            }
            $pdo = new BaPdo('sqlite:' . $path, null, null, [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            ]);
            $pdo->exec('PRAGMA journal_mode=WAL');
            $pdo->exec('PRAGMA foreign_keys=ON');
            $pdo->exec('PRAGMA busy_timeout=30000');
        }
    } finally {
        if ($timed) {
            ba_diag_end('database');
        }
    }
    if ($timed) {
        ba_diag_begin('schema');
    }
    try {
        ba_db_ensure($pdo);
    } finally {
        if ($timed) {
            ba_diag_end('schema');
        }
    }
    return $pdo;
}

function ba_apply_sqlserver_schema(PDO $pdo): void {
    $file = BA_ROOT . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'schema.sql';
    $sql = @file_get_contents($file);
    if ($sql === false) {
        throw new RuntimeException('Missing sql/schema.sql');
    }
    $parts = preg_split('/^\s*GO\s*$/mi', $sql);
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') continue;
        $pdo->exec($part);
    }
}

function ba_add_col(PDO $db, string $table, string $col, string $spec): void {
    $have = [];
    foreach ($db->query('PRAGMA table_info(' . $table . ')') as $r) {
        $have[$r['name']] = true;
    }
    if (empty($have[$col])) {
        $db->exec("ALTER TABLE $table ADD COLUMN $col $spec");
    }
}

function ba_ensure_infra_schema(PDO $db): void {
    if (ba_db_driver() === 'sqlsrv') {
        return;
    }
    $db->exec(
        "CREATE TABLE IF NOT EXISTS racks (
            id INTEGER PRIMARY KEY,
            group_id INTEGER NOT NULL,
            name TEXT NOT NULL,
            u_height INTEGER NOT NULL DEFAULT 42,
            sort_order INTEGER NOT NULL DEFAULT 0,
            notes TEXT,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now')),
            FOREIGN KEY (group_id) REFERENCES groups(id)
        )"
    );
    $db->exec('CREATE INDEX IF NOT EXISTS ix_racks_group ON racks(group_id)');
    ba_add_col($db, 'devices', 'kind', "TEXT NOT NULL DEFAULT 'ups'");
    ba_add_col($db, 'devices', 'rack_id', 'INTEGER');
    ba_add_col($db, 'devices', 'position_u', 'INTEGER');
    ba_add_col($db, 'devices', 'u_height', 'INTEGER NOT NULL DEFAULT 1');
    ba_add_col($db, 'devices', 'face', "TEXT NOT NULL DEFAULT 'both'");
    ba_add_col($db, 'devices', 'port_count', 'INTEGER');
    ba_add_col($db, 'devices', 'manufacturer', 'TEXT');
    ba_add_col($db, 'devices', 'template_id', 'INTEGER');
    ba_add_col($db, 'devices', 'on_floor', 'INTEGER NOT NULL DEFAULT 0');
    ba_add_col($db, 'devices', 'agent_firmware', 'TEXT');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS device_templates (
            id INTEGER PRIMARY KEY,
            manufacturer TEXT,
            model TEXT NOT NULL,
            kind TEXT NOT NULL DEFAULT 'other',
            u_height INTEGER NOT NULL DEFAULT 1,
            face TEXT NOT NULL DEFAULT 'both',
            port_count INTEGER,
            va_rating REAL,
            watts REAL,
            weight_kg REAL,
            notes TEXT,
            front_picture TEXT,
            rear_picture TEXT,
            mount_form TEXT NOT NULL DEFAULT 'rackmount',
            is_active INTEGER NOT NULL DEFAULT 1,
            created_at TEXT NOT NULL DEFAULT (datetime('now')),
            updated_at TEXT NOT NULL DEFAULT (datetime('now'))
        )"
    );
    if ((int)$db->query('SELECT COUNT(*) FROM device_templates')->fetchColumn() === 0) {
        $seed = [
            ['CyberPower', 'PR2000RT2UC', 'ups', 2, 'both', null, 2000, null, 'Lab / campus PR-series UPS'],
            ['Panduit', '24-port Cat6', 'patch_panel', 1, 'front', 24, null, null, '1U 24-port patch panel'],
            ['Panduit', '48-port Cat6', 'patch_panel', 1, 'front', 48, null, null, '1U 48-port patch panel'],
            ['Cisco', '1U access switch', 'switch', 1, 'both', 24, null, null, 'Generic 1U closet switch'],
        ];
        $ins = $db->prepare('INSERT INTO device_templates (manufacturer, model, kind, u_height, face, port_count, va_rating, watts, notes) VALUES (?,?,?,?,?,?,?,?,?)');
        foreach ($seed as $row) {
            $ins->execute($row);
        }
    }
}
