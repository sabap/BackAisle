<?php
declare(strict_types=1);

/** Reseller listing accounts. Passwords stay in ProgramData, not the database. */

function ba_vendor_secret_path(): string
{
    return 'C:\\ProgramData\\BackAisle\\vendor_integrations.json';
}

function ba_ensure_integration_schema(PDO $db): void
{
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (ba_db_driver() === 'sqlsrv') {
        $db->exec("IF OBJECT_ID('dbo.vendor_integrations','U') IS NULL CREATE TABLE vendor_integrations (
            id INT IDENTITY(1,1) PRIMARY KEY,
            name NVARCHAR(128) NOT NULL,
            provider NVARCHAR(32) NOT NULL,
            environment NVARCHAR(16) NOT NULL,
            username NVARCHAR(255) NOT NULL,
            client_id NVARCHAR(128) NULL,
            assets_criteria NVARCHAR(4000) NULL,
            expirations_criteria NVARCHAR(4000) NULL,
            last_sync NVARCHAR(32) NULL,
            last_error NVARCHAR(400) NULL,
            last_assets INT NULL,
            last_matched INT NULL,
            last_warranties INT NULL,
            created_at NVARCHAR(32) NULL,
            updated_at NVARCHAR(32) NULL
        )");
        $text = 'NVARCHAR(4000) NULL';
        $short = 'NVARCHAR(255) NULL';
        $err = 'NVARCHAR(400) NULL';
        $stamp = 'NVARCHAR(32) NULL';
        $num = 'INT NULL';
        $doc = 'NVARCHAR(64) NULL';
        $client = 'NVARCHAR(128) NULL';
    } else {
        $db->exec("CREATE TABLE IF NOT EXISTS vendor_integrations (
            id INTEGER PRIMARY KEY,
            name TEXT NOT NULL,
            provider TEXT NOT NULL,
            environment TEXT NOT NULL,
            username TEXT NOT NULL,
            client_id TEXT,
            assets_criteria TEXT,
            expirations_criteria TEXT,
            last_sync TEXT,
            last_error TEXT,
            last_assets INTEGER,
            last_matched INTEGER,
            last_warranties INTEGER,
            created_at TEXT,
            updated_at TEXT
        )");
        $text = 'TEXT';
        $short = 'TEXT';
        $err = 'TEXT';
        $stamp = 'TEXT';
        $num = 'INTEGER';
        $doc = 'TEXT';
        $client = 'TEXT';
    }
    ba_ensure_column($db, 'vendor_integrations', 'client_id', $client);
    ba_ensure_column($db, 'vendor_integrations', 'assets_criteria', $text);
    ba_ensure_column($db, 'vendor_integrations', 'expirations_criteria', $text);
    ba_ensure_column($db, 'vendor_integrations', 'last_sync', $stamp);
    ba_ensure_column($db, 'vendor_integrations', 'last_error', $err);
    ba_ensure_column($db, 'vendor_integrations', 'last_assets', $num);
    ba_ensure_column($db, 'vendor_integrations', 'last_matched', $num);
    ba_ensure_column($db, 'vendor_integrations', 'last_warranties', $num);
    ba_ensure_column($db, 'vendor_integrations', 'created_at', $stamp);
    ba_ensure_column($db, 'vendor_integrations', 'updated_at', $stamp);
    ba_ensure_column($db, 'vendor_integrations', 'username', $short);
    ba_ensure_column($db, 'devices', 'invoice_number', $doc);
    ba_ensure_column($db, 'devices', 'po_number', $doc);
}

function ba_vendor_secret_read(): array
{
    $path = ba_vendor_secret_path();
    if (!is_file($path)) {
        return [];
    }
    $data = json_decode((string)file_get_contents($path), true);
    return is_array($data) ? $data : [];
}

function ba_vendor_secret_write(array $data): void
{
    $path = ba_vendor_secret_path();
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) {
        throw new RuntimeException('Could not store the vendor password.');
    }
    $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($json === false || @file_put_contents($path, $json, LOCK_EX) === false) {
        throw new RuntimeException('Could not store the vendor password.');
    }
}

function ba_vendor_secret_value(int $id, string $key): string
{
    if ($id < 1) {
        return '';
    }
    $rec = ba_vendor_secret_read()[(string)$id] ?? null;
    if (!is_array($rec)) {
        return '';
    }
    $value = $rec[$key] ?? '';
    return is_string($value) ? $value : '';
}

function ba_vendor_has(int $id, string $key): bool
{
    return ba_vendor_secret_value($id, $key) !== '';
}

function ba_vendor_store_secrets(int $id, ?string $password, ?string $clientSecret, bool $clearClientSecret): void
{
    if ($id < 1) {
        throw new RuntimeException('Could not store the vendor password.');
    }
    $data = ba_vendor_secret_read();
    $rec = $data[(string)$id] ?? [];
    if (!is_array($rec)) {
        $rec = [];
    }
    if ($password !== null && $password !== '') {
        $rec['password'] = $password;
    }
    if ($clearClientSecret) {
        unset($rec['client_secret']);
    } elseif ($clientSecret !== null && $clientSecret !== '') {
        $rec['client_secret'] = $clientSecret;
    }
    $data[(string)$id] = $rec;
    ba_vendor_secret_write($data);
}

function ba_vendor_forget(int $id): void
{
    if ($id < 1 || !is_file(ba_vendor_secret_path())) {
        return;
    }
    $data = ba_vendor_secret_read();
    unset($data[(string)$id]);
    ba_vendor_secret_write($data);
}

function ba_vendor_label(string $value, string $label, int $max, bool $required): string
{
    $value = trim($value);
    if ($value === '') {
        if ($required) {
            throw new RuntimeException($label . ' is required');
        }
        return '';
    }
    if (strlen($value) > $max || preg_match('/[\x00-\x1F]/', $value)) {
        throw new RuntimeException($label . ' is not valid');
    }
    return $value;
}

function ba_vendor_email(string $value): string
{
    $value = trim($value);
    if ($value === '') {
        throw new RuntimeException('Service account email is required');
    }
    if (strlen($value) > 255 || !preg_match('/^[^\s@]{1,64}@[^\s@]{1,190}$/', $value)) {
        throw new RuntimeException('Service account email is not valid');
    }
    return $value;
}

function ba_vendor_secret_text(string $value, string $label, bool $required): string
{
    if ($value === '') {
        if ($required) {
            throw new RuntimeException($label . ' is required');
        }
        return '';
    }
    if (strlen($value) > 256 || preg_match('/[\x00\r\n]/', $value)) {
        throw new RuntimeException($label . ' is not valid');
    }
    return $value;
}

function ba_vendor_criteria(string $value, string $label): string
{
    $value = trim($value);
    if ($value === '') {
        return '';
    }
    if (strlen($value) > 4000 || preg_match('/[\x00-\x1F]/', $value)) {
        throw new RuntimeException($label . ' is not valid');
    }
    return $value;
}

function ba_vendor_base(string $environment): string
{
    if ($environment === 'production') {
        return 'https://api.connection.com';
    }
    if ($environment === 'qa') {
        return 'https://api.webqa.moredirect.com';
    }
    throw new RuntimeException('Environment is not valid');
}

function ba_vendor_url_ok(string $url): bool
{
    $parts = parse_url($url);
    if (!is_array($parts)) {
        return false;
    }
    if (strtolower((string)($parts['scheme'] ?? '')) !== 'https') {
        return false;
    }
    if (isset($parts['port']) || isset($parts['user']) || isset($parts['pass'])) {
        return false;
    }
    $host = strtolower((string)($parts['host'] ?? ''));
    if ($host !== 'api.connection.com' && $host !== 'api.webqa.moredirect.com') {
        return false;
    }
    $path = (string)($parts['path'] ?? '');
    return str_starts_with($path, '/service/');
}

function ba_vendor_serial_key(string $serial): string
{
    if (preg_match('/[\x00-\x1F]/', $serial)) {
        return '';
    }
    $key = strtoupper(preg_replace('/\s+/u', '', $serial) ?? '');
    if ($key === '' || strlen($key) > 128) {
        return '';
    }
    return $key;
}

function ba_vendor_serial_list(mixed $value): array
{
    if (is_array($value)) {
        $items = $value;
    } elseif (is_string($value) || is_int($value) || is_float($value)) {
        $items = [$value];
    } else {
        $items = [];
    }
    $out = [];
    foreach ($items as $item) {
        if (is_array($item)) {
            continue;
        }
        $text = trim((string)$item);
        if (ba_vendor_serial_key($text) === '') {
            continue;
        }
        $out[] = $text;
    }
    return $out;
}

function ba_vendor_ymd(int $year, int $month, int $day): string
{
    if (!checkdate($month, $day, $year)) {
        return '';
    }
    return sprintf('%04d-%02d-%02d', $year, $month, $day);
}

function ba_vendor_date(mixed $value): string
{
    $text = trim((string)$value);
    if ($text === '') {
        return '';
    }
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $text, $match)) {
        return ba_vendor_ymd((int)$match[1], (int)$match[2], (int)$match[3]);
    }
    if (preg_match('#^(\d{1,2})/(\d{1,2})/(\d{4})#', $text, $match)) {
        return ba_vendor_ymd((int)$match[3], (int)$match[1], (int)$match[2]);
    }
    return '';
}

function ba_vendor_expiration_kind(mixed $type): string
{
    $text = strtolower(trim((string)$type));
    if ($text === '') {
        return '';
    }
    if (str_contains($text, 'warrant')) {
        return 'warranty';
    }
    if (str_contains($text, 'support')) {
        return 'support';
    }
    if (str_contains($text, 'licen')) {
        return 'license';
    }
    return '';
}

function ba_vendor_invoice(mixed $value): string
{
    if (is_int($value) || is_float($value)) {
        $number = (int)$value;
        return $number > 0 ? (string)$number : '';
    }
    $text = trim((string)$value);
    if ($text === '' || !preg_match('/^\d+$/', $text)) {
        return '';
    }
    $text = ltrim($text, '0');
    if ($text === '' || strlen($text) > 64) {
        return '';
    }
    return $text;
}

function ba_vendor_clip(mixed $value, int $max): string
{
    $text = trim((string)$value);
    if ($text === '' || preg_match('/[\x00-\x1F]/', $text)) {
        return '';
    }
    if (strlen($text) > $max) {
        $text = substr($text, 0, $max);
    }
    return $text;
}

function ba_vendor_redact(string $text): string
{
    $text = preg_replace('/Bearer\s+\S+/i', 'Bearer [redacted]', $text) ?? $text;
    $text = preg_replace('/((?:password|client_secret|access_token)\s*[=:]\s*)\S+/i', '$1[redacted]', $text) ?? $text;
    if (strlen($text) > 240) {
        $text = substr($text, 0, 240);
    }
    return $text;
}

function ba_vendor_safe_message(Throwable $e): string
{
    if ($e instanceof PDOException) {
        return 'Could not save the vendor match.';
    }
    $text = ba_vendor_redact($e->getMessage());
    return $text !== '' ? $text : 'Vendor sync failed.';
}

function ba_vendor_token_text(string $token): string
{
    $token = trim($token);
    if ($token === '' || strlen($token) > 8192 || preg_match('/\s/', $token) || str_contains($token, '<')) {
        throw new RuntimeException('Connection did not return an access token.');
    }
    return $token;
}

function ba_vendor_token_from_body(string $body): string
{
    $trim = trim($body);
    if ($trim === '') {
        throw new RuntimeException('Connection did not return an access token.');
    }
    $json = json_decode($trim, true);
    if (is_string($json)) {
        return ba_vendor_token_text($json);
    }
    if (is_array($json)) {
        $token = $json['access_token'] ?? '';
        if (!is_string($token) || $token === '') {
            throw new RuntimeException('Connection did not return an access token.');
        }
        return ba_vendor_token_text($token);
    }
    return ba_vendor_token_text($trim);
}

function ba_vendor_entities(array $json): array
{
    if (array_is_list($json)) {
        return $json;
    }
    foreach (['_embedded', 'embedded'] as $key) {
        if (!isset($json[$key]) || !is_array($json[$key])) {
            continue;
        }
        $embedded = $json[$key];
        if (isset($embedded['entities']) && is_array($embedded['entities'])) {
            return array_values($embedded['entities']);
        }
        if (array_is_list($embedded)) {
            return $embedded;
        }
    }
    if (isset($json['entities']) && is_array($json['entities'])) {
        return array_values($json['entities']);
    }
    return [];
}

function ba_vendor_total_pages(array $json): int
{
    $page = $json['page'] ?? null;
    if (!is_array($page)) {
        return 0;
    }
    $count = $page['totalPages'] ?? 0;
    if (is_int($count) || is_float($count)) {
        return max(0, (int)$count);
    }
    if (is_string($count) && preg_match('/^\d+$/', $count)) {
        return (int)$count;
    }
    return 0;
}

function ba_vendor_listing_pages(callable $fetch, int $size = 200, int $cap = 50): array
{
    if ($size < 1) {
        $size = 1;
    }
    if ($cap < 1) {
        $cap = 1;
    }
    $all = [];
    for ($page = 0; $page < $cap; $page++) {
        $res = $fetch($page, $size);
        $status = (int)($res['status'] ?? 0);
        if ($status === 404) {
            break;
        }
        if ($status === 401) {
            throw new RuntimeException('Connection refused the service account.');
        }
        if ($status === 403) {
            throw new RuntimeException('Connection refused the listing.');
        }
        if ($status < 200 || $status >= 300) {
            throw new RuntimeException('Connection listing failed (HTTP ' . $status . ').');
        }
        $body = (string)($res['body'] ?? '');
        if (strlen($body) > 8388608) {
            throw new RuntimeException('Connection listing was too large.');
        }
        $json = json_decode($body, true);
        if (!is_array($json)) {
            throw new RuntimeException('Could not read the Connection listing.');
        }
        $entities = ba_vendor_entities($json);
        foreach ($entities as $entity) {
            $all[] = $entity;
        }
        $totalPages = ba_vendor_total_pages($json);
        if (count($entities) < $size) {
            break;
        }
        if ($totalPages > 0 && ($page + 1) >= $totalPages) {
            break;
        }
    }
    return $all;
}

function ba_vendor_blank_hit(): array
{
    return [
        'invoice' => '',
        'po' => '',
        'warranty' => '',
        'warranty_from_exp' => false,
        'mfg' => '',
    ];
}

function ba_vendor_merge_hit(?array $row, array $patch, bool $fromExpiration): array
{
    $row = $row ?? ba_vendor_blank_hit();
    $invoice = (string)($patch['invoice'] ?? '');
    $po = (string)($patch['po'] ?? '');
    $mfg = (string)($patch['mfg'] ?? '');
    $warranty = (string)($patch['warranty'] ?? '');
    if ($invoice !== '' && (!$fromExpiration || $row['invoice'] === '')) {
        $row['invoice'] = $invoice;
    }
    if ($po !== '' && (!$fromExpiration || $row['po'] === '')) {
        $row['po'] = $po;
    }
    if ($mfg !== '' && $row['mfg'] === '') {
        $row['mfg'] = $mfg;
    }
    if ($warranty !== '') {
        if ($fromExpiration) {
            if (!$row['warranty_from_exp'] || $warranty > $row['warranty']) {
                $row['warranty'] = $warranty;
            }
            $row['warranty_from_exp'] = true;
        } elseif (!$row['warranty_from_exp'] && ($row['warranty'] === '' || $warranty > $row['warranty'])) {
            $row['warranty'] = $warranty;
        }
    }
    return $row;
}

function ba_vendor_touch(array &$map, array $serials, array $patch, bool $fromExpiration): void
{
    $keys = [];
    foreach ($serials as $serial) {
        $key = ba_vendor_serial_key((string)$serial);
        if ($key !== '') {
            $keys[$key] = true;
        }
    }
    foreach (array_keys($keys) as $key) {
        $map[$key] = ba_vendor_merge_hit($map[$key] ?? null, $patch, $fromExpiration);
    }
}

function ba_vendor_asset_patch(array $row): array
{
    $kind = ba_vendor_expiration_kind($row['expirationType'] ?? '');
    return [
        'serials' => ba_vendor_serial_list([
            $row['serialNumber'] ?? '',
            $row['normalizedSerialNumber'] ?? '',
        ]),
        'invoice' => ba_vendor_invoice($row['invoiceNumber'] ?? ''),
        'po' => ba_vendor_clip($row['customerPo'] ?? '', 64),
        'mfg' => ba_vendor_clip($row['mfg'] ?? '', 128),
        'warranty' => $kind === 'warranty' ? ba_vendor_date($row['expirationDate'] ?? '') : '',
    ];
}

function ba_vendor_expiration_patch(array $row): array
{
    $kind = ba_vendor_expiration_kind($row['expirationType'] ?? '');
    $mfg = ba_vendor_clip($row['manufacturerName'] ?? '', 128);
    if ($mfg === '') {
        $mfg = ba_vendor_clip($row['warrantyManufacturerName'] ?? '', 128);
    }
    return [
        'serials' => ba_vendor_serial_list($row['serialNumber'] ?? null),
        'invoice' => ba_vendor_invoice($row['invoiceNumber'] ?? ''),
        'po' => ba_vendor_clip($row['customerPo'] ?? '', 64),
        'mfg' => $mfg,
        'warranty' => $kind === 'warranty' ? ba_vendor_date($row['expirationDate'] ?? '') : '',
    ];
}

function ba_vendor_fold(array $assets, array $expirations): array
{
    $map = [];
    $assetCount = 0;
    foreach ($assets as $row) {
        if (!is_array($row)) {
            continue;
        }
        $assetCount++;
        $patch = ba_vendor_asset_patch($row);
        ba_vendor_touch($map, $patch['serials'], $patch, false);
    }
    foreach ($expirations as $row) {
        if (!is_array($row)) {
            continue;
        }
        $patch = ba_vendor_expiration_patch($row);
        ba_vendor_touch($map, $patch['serials'], $patch, true);
    }
    return ['map' => $map, 'assets' => $assetCount];
}

function ba_vendor_device_changes(array $device, array $hit, string $sourceName): array
{
    $out = [];
    $invoice = (string)($hit['invoice'] ?? '');
    $po = (string)($hit['po'] ?? '');
    $warranty = (string)($hit['warranty'] ?? '');
    $mfg = (string)($hit['mfg'] ?? '');
    if ($invoice !== '' && $invoice !== trim((string)($device['invoice_number'] ?? ''))) {
        $out['invoice_number'] = $invoice;
    }
    if ($po !== '' && $po !== trim((string)($device['po_number'] ?? ''))) {
        $out['po_number'] = $po;
    }
    if ($warranty !== '' && $warranty !== trim((string)($device['warranty_expires'] ?? ''))) {
        $out['warranty_expires'] = $warranty;
    }
    if (trim((string)($device['warranty_vendor'] ?? '')) === '' && $mfg !== '') {
        $out['warranty_vendor'] = $mfg;
    }
    if (trim((string)($device['purchased_from'] ?? '')) === '' && $sourceName !== '') {
        $out['purchased_from'] = ba_vendor_clip($sourceName, 128);
    }
    return $out;
}

function ba_vendor_http(string $method, string $url, array $headers, ?string $body): array
{
    if (!ba_vendor_url_ok($url)) {
        throw new RuntimeException('Vendor address is not allowed.');
    }
    if (!function_exists('curl_init')) {
        throw new RuntimeException('Could not reach Connection.');
    }
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Could not reach Connection.');
    }
    $opts = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 15,
        CURLOPT_TIMEOUT => 45,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_USERAGENT => 'BackAisle',
    ];
    if (defined('CURLPROTO_HTTPS')) {
        $opts[CURLOPT_PROTOCOLS] = CURLPROTO_HTTPS;
    }
    if (defined('CURLSSLOPT_NATIVE_CA')) {
        $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
    }
    if (class_exists('BackAisleUpdate')) {
        $caPath = (string)(BackAisleUpdate::caBundleStatus()['path'] ?? '');
        if ($caPath !== '' && is_file($caPath)) {
            $opts[CURLOPT_CAINFO] = $caPath;
        }
    }
    if ($method === 'POST') {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = $body ?? '';
    } else {
        $opts[CURLOPT_HTTPGET] = true;
    }
    curl_setopt_array($ch, $opts);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    if ($raw === false) {
        if (stripos($err, 'certificate') !== false || stripos($err, 'SSL') !== false) {
            throw new RuntimeException('Could not reach Connection. PHP could not verify the TLS certificate.');
        }
        throw new RuntimeException('Could not reach Connection.');
    }
    $text = (string)$raw;
    if (strlen($text) > 8388608) {
        throw new RuntimeException('Connection listing was too large.');
    }
    return ['status' => $status, 'body' => $text];
}

function ba_vendor_token(string $base, string $username, string $password, string $clientId, string $clientSecret): string
{
    $fields = [
        'grant_type' => 'password',
        'username' => $username,
        'password' => $password,
    ];
    if ($clientId !== '') {
        $fields['client_id'] = $clientId;
    }
    if ($clientSecret !== '') {
        $fields['client_secret'] = $clientSecret;
    }
    $res = ba_vendor_http(
        'POST',
        $base . '/service/rest/auth/oauth2',
        [
            'Content-Type: application/x-www-form-urlencoded',
            'Accept: application/json, text/plain',
        ],
        http_build_query($fields)
    );
    $status = (int)$res['status'];
    if ($status === 401 || $status === 403) {
        throw new RuntimeException('Connection refused the service account.');
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Connection did not return an access token (HTTP ' . $status . ').');
    }
    return ba_vendor_token_from_body((string)$res['body']);
}

function ba_vendor_listing(string $base, string $token, string $name, string $criteria): array
{
    if ($name !== 'assets' && $name !== 'expirations') {
        throw new RuntimeException('Unknown Connection listing.');
    }
    return ba_vendor_listing_pages(static function (int $page, int $size) use ($base, $token, $name, $criteria): array {
        $query = [
            'page' => $page,
            'size' => $size,
            'returnPagination' => 'true',
        ];
        if ($criteria !== '') {
            $query['criteria'] = $criteria;
        }
        $url = $base . '/service/rest/listing/' . $name . '?' . http_build_query($query);
        return ba_vendor_http('GET', $url, [
            'Authorization: Bearer ' . $token,
            'Accept: application/json',
        ], null);
    });
}

function ba_vendor_probe(string $base, string $token, string $criteria): void
{
    $query = [
        'page' => 0,
        'size' => 1,
        'returnPagination' => 'true',
    ];
    if ($criteria !== '') {
        $query['criteria'] = $criteria;
    }
    $url = $base . '/service/rest/listing/assets?' . http_build_query($query);
    $res = ba_vendor_http('GET', $url, [
        'Authorization: Bearer ' . $token,
        'Accept: application/json',
    ], null);
    $status = (int)$res['status'];
    if ($status === 401) {
        throw new RuntimeException('Connection refused the service account.');
    }
    if ($status === 403) {
        throw new RuntimeException('Connection refused the listing.');
    }
    if ($status === 404) {
        return;
    }
    if ($status < 200 || $status >= 300) {
        throw new RuntimeException('Connection listing failed (HTTP ' . $status . ').');
    }
    $json = json_decode((string)$res['body'], true);
    if (!is_array($json)) {
        throw new RuntimeException('Could not read the Connection listing.');
    }
    ba_vendor_entities($json);
}

function ba_vendor_require_row(PDO $db): array
{
    ba_ensure_integration_schema($db);
    $id = (int)($_POST['id'] ?? 0);
    if ($id < 1) {
        throw new RuntimeException('Unknown vendor integration');
    }
    $st = $db->prepare('SELECT * FROM vendor_integrations WHERE id=?');
    $st->execute([$id]);
    $row = $st->fetch();
    $st->closeCursor();
    if (!is_array($row)) {
        throw new RuntimeException('Unknown vendor integration');
    }
    return $row;
}

function ba_vendor_stamp(): string
{
    return gmdate('Y-m-d H:i:s');
}

function ba_vendor_note_error(PDO $db, int $id, string $message): void
{
    try {
        ba_pp_exec($db, 'UPDATE vendor_integrations SET last_error=?, updated_at=? WHERE id=?', [$message, ba_vendor_stamp(), $id]);
    } catch (Throwable $e) {
    }
}

function ba_vendor_guard(PDO $db, int $id, callable $fn): string
{
    try {
        return (string)$fn();
    } catch (Throwable $e) {
        $safe = ba_vendor_safe_message($e);
        ba_vendor_note_error($db, $id, $safe);
        throw new RuntimeException($safe);
    }
}

function ba_vendor_take_posted_secrets(): array
{
    $password = (string)($_POST['password'] ?? '');
    $clientSecret = (string)($_POST['client_secret'] ?? '');
    unset($_POST['password'], $_POST['client_secret']);
    return [$password, $clientSecret];
}

function ba_vendor_save(PDO $db, bool $editing): string
{
    ba_ensure_integration_schema($db);
    [$password, $clientSecret] = ba_vendor_take_posted_secrets();
    $name = ba_vendor_label((string)($_POST['name'] ?? ''), 'Name', 128, true);
    $provider = trim((string)($_POST['provider'] ?? ''));
    if ($provider !== 'connection') {
        throw new RuntimeException('Vendor is not valid');
    }
    $environment = trim((string)($_POST['environment'] ?? ''));
    ba_vendor_base($environment);
    $username = ba_vendor_email((string)($_POST['username'] ?? ''));
    $clientId = ba_vendor_label((string)($_POST['client_id'] ?? ''), 'Client ID', 128, false);
    $assets = ba_vendor_criteria((string)($_POST['assets_criteria'] ?? ''), 'Assets criteria');
    $expirations = ba_vendor_criteria((string)($_POST['expirations_criteria'] ?? ''), 'Expirations criteria');
    $password = ba_vendor_secret_text($password, 'Password', !$editing);
    $clientSecret = ba_vendor_secret_text($clientSecret, 'Client secret', false);
    $id = (int)($_POST['id'] ?? 0);
    if ($editing) {
        if ($id < 1) {
            throw new RuntimeException('Unknown vendor integration');
        }
        $cur = $db->prepare('SELECT id FROM vendor_integrations WHERE id=?');
        $cur->execute([$id]);
        $found = $cur->fetch();
        $cur->closeCursor();
        if (!$found) {
            throw new RuntimeException('Unknown vendor integration');
        }
        if ($password === '' && !ba_vendor_has($id, 'password')) {
            throw new RuntimeException('Password is required');
        }
    }
    $dupSql = $editing
        ? 'SELECT id FROM vendor_integrations WHERE name=? AND id<>?'
        : 'SELECT id FROM vendor_integrations WHERE name=?';
    $dup = $db->prepare($dupSql);
    $dup->execute($editing ? [$name, $id] : [$name]);
    $clash = $dup->fetch();
    $dup->closeCursor();
    if ($clash) {
        throw new RuntimeException('An integration with that name already exists');
    }
    $now = ba_vendor_stamp();
    $clientValue = $clientId === '' ? null : $clientId;
    $assetValue = $assets === '' ? null : $assets;
    $expirationValue = $expirations === '' ? null : $expirations;
    if ($editing) {
        ba_pp_exec(
            $db,
            'UPDATE vendor_integrations SET name=?, provider=?, environment=?, username=?, client_id=?, assets_criteria=?, expirations_criteria=?, updated_at=? WHERE id=?',
            [$name, $provider, $environment, $username, $clientValue, $assetValue, $expirationValue, $now, $id]
        );
    } else {
        ba_pp_exec(
            $db,
            'INSERT INTO vendor_integrations (name, provider, environment, username, client_id, assets_criteria, expirations_criteria, created_at, updated_at) VALUES (?,?,?,?,?,?,?,?,?)',
            [$name, $provider, $environment, $username, $clientValue, $assetValue, $expirationValue, $now, $now]
        );
        $id = ba_last_id($db);
        if ($id < 1) {
            throw new RuntimeException('Could not store the vendor password.');
        }
    }
    try {
        ba_vendor_store_secrets($id, $password === '' ? null : $password, $clientSecret === '' ? null : $clientSecret, $clientId === '');
    } catch (Throwable $e) {
        if (!$editing) {
            ba_pp_exec($db, 'DELETE FROM vendor_integrations WHERE id=?', [$id]);
        }
        throw new RuntimeException('Could not store the vendor password.');
    }
    ba_audit($db, 'vendor_save', 'vendor_integration', (string)$id, $provider . ' ' . $environment);
    return 'Vendor integration saved';
}

function ba_vendor_delete(PDO $db): string
{
    $row = ba_vendor_require_row($db);
    $id = (int)$row['id'];
    $name = (string)$row['name'];
    ba_pp_exec($db, 'DELETE FROM vendor_integrations WHERE id=?', [$id]);
    ba_vendor_forget($id);
    ba_audit($db, 'vendor_delete', 'vendor_integration', (string)$id, $name);
    return 'Vendor integration removed';
}

function ba_vendor_credentials(array $row): array
{
    $id = (int)$row['id'];
    $password = ba_vendor_secret_value($id, 'password');
    if ($password === '') {
        throw new RuntimeException('Password is required');
    }
    if ((string)$row['provider'] !== 'connection') {
        throw new RuntimeException('Vendor is not valid');
    }
    return [
        'base' => ba_vendor_base((string)$row['environment']),
        'username' => (string)$row['username'],
        'password' => $password,
        'client_id' => trim((string)($row['client_id'] ?? '')),
        'client_secret' => ba_vendor_secret_value($id, 'client_secret'),
    ];
}

function ba_vendor_test(PDO $db): string
{
    @set_time_limit(60);
    $row = ba_vendor_require_row($db);
    $id = (int)$row['id'];
    return ba_vendor_guard($db, $id, static function () use ($db, $row, $id): string {
        $cred = ba_vendor_credentials($row);
        $token = ba_vendor_token($cred['base'], $cred['username'], $cred['password'], $cred['client_id'], $cred['client_secret']);
        ba_vendor_probe($cred['base'], $token, trim((string)($row['assets_criteria'] ?? '')));
        ba_pp_exec($db, 'UPDATE vendor_integrations SET last_error=?, updated_at=? WHERE id=?', [null, ba_vendor_stamp(), $id]);
        ba_audit($db, 'vendor_test', 'vendor_integration', (string)$id, (string)$row['environment']);
        return 'Connection accepted the service account.';
    });
}

function ba_vendor_count_phrase(int $count, string $one, string $many): string
{
    return $count . ' ' . ($count === 1 ? $one : $many);
}

function ba_vendor_apply_hit(PDO $db, array $device, array $changes): void
{
    $allowed = [
        'invoice_number' => true,
        'po_number' => true,
        'warranty_expires' => true,
        'warranty_vendor' => true,
        'purchased_from' => true,
    ];
    $sets = [];
    $params = [];
    foreach ($changes as $column => $value) {
        if (!isset($allowed[$column])) {
            continue;
        }
        $sets[] = $column . '=?';
        $params[] = $value;
    }
    if ($sets === []) {
        return;
    }
    $params[] = (int)$device['id'];
    ba_pp_exec($db, 'UPDATE devices SET ' . implode(', ', $sets) . ' WHERE id=?', $params);
}

function ba_vendor_sync(PDO $db): string
{
    @set_time_limit(180);
    $row = ba_vendor_require_row($db);
    $id = (int)$row['id'];
    return ba_vendor_guard($db, $id, static function () use ($db, $row, $id): string {
        $cred = ba_vendor_credentials($row);
        $token = ba_vendor_token($cred['base'], $cred['username'], $cred['password'], $cred['client_id'], $cred['client_secret']);
        $assets = ba_vendor_listing($cred['base'], $token, 'assets', trim((string)($row['assets_criteria'] ?? '')));
        $expirations = ba_vendor_listing($cred['base'], $token, 'expirations', trim((string)($row['expirations_criteria'] ?? '')));
        $folded = ba_vendor_fold($assets, $expirations);
        unset($assets, $expirations, $token);
        $map = $folded['map'];
        $st = $db->query('SELECT id, serial, invoice_number, po_number, warranty_expires, warranty_vendor, purchased_from FROM devices');
        $devices = $st->fetchAll();
        $st->closeCursor();
        $matched = 0;
        $warranties = 0;
        $source = ba_vendor_clip((string)$row['name'], 128);
        $db->beginTransaction();
        try {
            foreach ($devices as $device) {
                if (!is_array($device)) {
                    continue;
                }
                $key = ba_vendor_serial_key((string)($device['serial'] ?? ''));
                if ($key === '' || !isset($map[$key])) {
                    continue;
                }
                $matched++;
                $hit = $map[$key];
                if ((string)($hit['warranty'] ?? '') !== '') {
                    $warranties++;
                }
                ba_vendor_apply_hit($db, $device, ba_vendor_device_changes($device, $hit, $source));
            }
            ba_pp_exec(
                $db,
                'UPDATE vendor_integrations SET last_sync=?, last_error=?, last_assets=?, last_matched=?, last_warranties=?, updated_at=? WHERE id=?',
                [ba_vendor_stamp(), null, (int)$folded['assets'], $matched, $warranties, ba_vendor_stamp(), $id]
            );
            $db->commit();
        } catch (Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
        ba_audit(
            $db,
            'vendor_sync',
            'vendor_integration',
            (string)$id,
            'assets=' . (int)$folded['assets'] . ' matched=' . $matched . ' warranties=' . $warranties
        );
        return 'Synced ' . ba_vendor_count_phrase((int)$folded['assets'], 'asset', 'assets')
            . ', ' . ba_vendor_count_phrase($matched, 'matched device', 'matched devices')
            . ', ' . ba_vendor_count_phrase($warranties, 'warranty date', 'warranty dates') . '.';
    });
}

function ba_vendor_handle(PDO $db, string $act): string
{
    if ($act === 'add_vendor') {
        return ba_vendor_save($db, false);
    }
    if ($act === 'save_vendor') {
        return ba_vendor_save($db, true);
    }
    if ($act === 'del_vendor') {
        return ba_vendor_delete($db);
    }
    if ($act === 'test_vendor') {
        return ba_vendor_test($db);
    }
    if ($act === 'sync_vendor') {
        return ba_vendor_sync($db);
    }
    throw new RuntimeException('Unknown vendor action');
}

function ba_vendor_provider_label(string $provider): string
{
    if ($provider === 'connection') {
        return 'Connection (MarkITplace)';
    }
    return $provider;
}

function ba_vendor_environment_label(string $environment): string
{
    if ($environment === 'production') {
        return 'Production';
    }
    if ($environment === 'qa') {
        return 'QA';
    }
    return $environment;
}

function ba_vendor_tls_error_open(PDO $db): bool
{
    $rows = $db->query('SELECT last_error FROM vendor_integrations');
    $open = false;
    if ($rows !== false) {
        foreach ($rows as $row) {
            if (str_contains((string)($row['last_error'] ?? ''), 'PHP could not verify the TLS certificate')) {
                $open = true;
                break;
            }
        }
        if ($rows instanceof PDOStatement) {
            $rows->closeCursor();
        }
    }
    return $open;
}

function ba_vendor_ca_prompt(PDO $db, string $msg, string $act): void
{
    $installed = str_contains($msg, 'CA certificates installed');
    $failedInstall = $act === 'install_vendor_ca' && str_starts_with($msg, 'Error');
    $need = !$installed && (
        $failedInstall
        || str_contains($msg, 'PHP could not verify the TLS certificate')
        || ba_vendor_tls_error_open($db)
    );
    if (!$need) {
        return;
    }
    $actor = ba_user() ?? [];
    $can = ($actor['role'] ?? '') === 'admin' || (function_exists('ba_can') && ba_can($actor, 'manage_settings'));
    if (!$can) {
        echo '<p class="muted">An administrator installs the CA certificate list from Admin, Updates. Run Test again after that install.</p>';
        return;
    }
    $confirm = json_encode(
        'Download the public CA certificate list and install it for this site?',
        JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG
    );
    echo '<form method="post" action="' . h(ba_href('/org?tab=integrations')) . '" class="stack" onsubmit="return confirm(' . h((string)$confirm) . ')">';
    echo '<input type="hidden" name="act" value="install_vendor_ca"><input type="hidden" name="tab" value="integrations">';
    echo '<p class="muted">BackAisle can download the public CA certificate list and install it for this site. Run Test again after it finishes.</p>';
    echo '<button class="btn" type="submit">Install CA certificates</button></form>';
}

function ba_vendor_org_section(PDO $db, string $msg): void
{
    ba_ensure_integration_schema($db);
    unset($_POST['password'], $_POST['client_secret']);
    $act = (string)($_POST['act'] ?? '');
    $reopen = str_starts_with($msg, 'Error') && ($act === 'add_vendor' || $act === 'save_vendor');
    $editId = (int)($_GET['vendor'] ?? 0);
    $draft = null;
    if ($reopen) {
        $draft = $_POST;
        $editId = (int)($_POST['id'] ?? 0);
    }
    $edit = null;
    if ($editId > 0) {
        $st = $db->prepare('SELECT * FROM vendor_integrations WHERE id=?');
        $st->execute([$editId]);
        $edit = $st->fetch() ?: null;
        $st->closeCursor();
        if (!$edit) {
            $editId = 0;
        }
    }
    $src = is_array($draft) ? $draft : ($edit ?? []);
    $environment = trim((string)($src['environment'] ?? 'production'));
    if ($environment !== 'production' && $environment !== 'qa') {
        $environment = 'production';
    }
    $preopen = $reopen || ($editId > 0 && (int)($_GET['vendor'] ?? 0) === $editId);
    $button = $editId > 0 ? 'Edit vendor' : 'Add vendor';
    $actions = '<button type="button" class="btn" data-open-modal="modal-vendor">' . h($button) . '</button>';
    ba_card_open('Vendor integrations', $actions);
    ba_vendor_ca_prompt($db, $msg, $act);
    echo '<p class="muted">Add a reseller account and BackAisle can fill invoice number, PO number, and warranty expiration on devices that share a serial number. Sync runs when you click it. It does not run on a timer.</p>';
    echo '<p class="muted">Connection reads the Assets listing and the Expirations listing. The service account uses an OAuth2 password grant. Production and QA are the only addresses BackAisle will call. The password and client secret go to C:\\ProgramData\\BackAisle\\vendor_integrations.json and are never shown again.</p>';
    echo '<p class="muted">Assets criteria and Expirations criteria are optional. Paste the criteria from a saved Assets report when the listing should match that report. Leave both blank to read the account listing. This tab is separate from Power, Vendors. That page holds CyberPower onboarding defaults.</p>';
    echo '<table><thead><tr><th>Name</th><th>Provider</th><th>Environment</th><th>Account</th><th>Last sync</th><th>Matched</th><th></th></tr></thead><tbody>';
    $rows = $db->query('SELECT id, name, provider, environment, username, last_sync, last_error, last_matched FROM vendor_integrations ORDER BY name');
    $any = false;
    foreach ($rows as $row) {
        $any = true;
        $id = (int)$row['id'];
        echo '<tr><td>' . h((string)$row['name']);
        $err = trim((string)($row['last_error'] ?? ''));
        if ($err !== '') {
            echo '<div class="muted">' . h($err) . '</div>';
        }
        echo '</td><td>' . h(ba_vendor_provider_label((string)$row['provider'])) . '</td>';
        echo '<td>' . h(ba_vendor_environment_label((string)$row['environment'])) . '</td>';
        echo '<td>' . h((string)$row['username']);
        echo '<div class="muted">' . (ba_vendor_has($id, 'password') ? 'password stored' : 'password missing') . '</div></td>';
        $when = trim((string)($row['last_sync'] ?? ''));
        echo '<td>' . h($when !== '' ? $when : 'not yet') . '</td>';
        $matched = $row['last_matched'];
        echo '<td>' . (($matched === null || $matched === '') ? '—' : h((string)(int)$matched)) . '</td><td>';
        echo '<a href="' . h(ba_href('/org?tab=integrations&vendor=' . $id)) . '">edit</a> ';
        echo '<form method="post" action="' . h(ba_href('/org?tab=integrations')) . '" style="display:inline">';
        echo '<input type="hidden" name="act" value="test_vendor"><input type="hidden" name="tab" value="integrations"><input type="hidden" name="id" value="' . $id . '">';
        echo '<button>Test</button></form> ';
        $syncConfirm = json_encode('Sync invoice number, PO number, and warranty expiration onto devices that share a serial number?', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG);
        echo '<form method="post" action="' . h(ba_href('/org?tab=integrations')) . '" style="display:inline" onsubmit="return confirm(' . h($syncConfirm) . ')">';
        echo '<input type="hidden" name="act" value="sync_vendor"><input type="hidden" name="tab" value="integrations"><input type="hidden" name="id" value="' . $id . '">';
        echo '<button>Sync</button></form> ';
        $removeConfirm = json_encode('Remove ' . $row['name'] . '? Stored credentials for this integration are deleted. Device invoice, PO, and warranty values stay as they are.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG);
        echo '<form method="post" action="' . h(ba_href('/org?tab=integrations')) . '" style="display:inline" onsubmit="return confirm(' . h($removeConfirm) . ')">';
        echo '<input type="hidden" name="act" value="del_vendor"><input type="hidden" name="tab" value="integrations"><input type="hidden" name="id" value="' . $id . '">';
        echo '<button class="btn-quiet">Remove</button></form>';
        echo '</td></tr>';
    }
    if ($rows instanceof PDOStatement) {
        $rows->closeCursor();
    }
    if (!$any) {
        echo '<tr><td colspan="7" class="muted">No vendor integrations yet.</td></tr>';
    }
    echo '</tbody></table>';
    ba_card_close();
    $title = $editId > 0 ? 'Edit vendor' : 'Add vendor';
    $closeHref = $preopen ? ba_href('/org?tab=integrations') : '';
    ba_users_modal_open('modal-vendor', $title, $preopen, $closeHref, true);
    echo '<form method="post" action="' . h(ba_href('/org?tab=integrations')) . '" class="stack" autocomplete="off">';
    if ($editId > 0) {
        echo '<input type="hidden" name="act" value="save_vendor"><input type="hidden" name="id" value="' . $editId . '">';
    } else {
        echo '<input type="hidden" name="act" value="add_vendor">';
    }
    echo '<input type="hidden" name="tab" value="integrations">';
    echo '<label>Name</label><input name="name" required maxlength="128" value="' . h(trim((string)($src['name'] ?? ''))) . '">';
    echo '<label>Vendor</label><select name="provider" required><option value="connection" selected>Connection (MarkITplace)</option></select>';
    echo '<label>Environment</label><select name="environment">';
    echo '<option value="production"' . ($environment === 'production' ? ' selected' : '') . '>Production</option>';
    echo '<option value="qa"' . ($environment === 'qa' ? ' selected' : '') . '>QA</option>';
    echo '</select>';
    echo '<label>Service account email</label><input name="username" required maxlength="255" autocomplete="off" value="' . h(trim((string)($src['username'] ?? ''))) . '">';
    $passLabel = $editId > 0 ? 'Password (blank keeps the stored password)' : 'Password';
    echo '<label>' . h($passLabel) . '</label><input type="password" name="password" maxlength="256" autocomplete="new-password"' . ($editId > 0 ? '' : ' required') . '>';
    if ($editId > 0) {
        $stored = ba_vendor_has($editId, 'password') ? 'A password is already stored.' : 'No password is stored yet.';
        echo '<p class="muted">' . h($stored) . '</p>';
    }
    echo '<label>Client ID (optional)</label><input name="client_id" maxlength="128" autocomplete="off" value="' . h(trim((string)($src['client_id'] ?? ''))) . '">';
    $secretLabel = $editId > 0 ? 'Client secret (blank keeps the stored secret)' : 'Client secret (optional)';
    echo '<label>' . h($secretLabel) . '</label><input type="password" name="client_secret" maxlength="256" autocomplete="new-password">';
    if ($editId > 0 && ba_vendor_has($editId, 'client_secret')) {
        echo '<p class="muted">A client secret is already stored.</p>';
    }
    echo '<p class="muted">Client ID and client secret are optional. Leave them blank unless Connection gave you a client pair.</p>';
    echo '<label>Assets criteria (optional)</label><textarea name="assets_criteria" maxlength="4000" rows="3">' . h(trim((string)($src['assets_criteria'] ?? ''))) . '</textarea>';
    echo '<label>Expirations criteria (optional)</label><textarea name="expirations_criteria" maxlength="4000" rows="3">' . h(trim((string)($src['expirations_criteria'] ?? ''))) . '</textarea>';
    echo '<p class="muted">Sync matches serial numbers already on devices. It fills invoice number, PO number, and warranty expiration. It does not add devices. It does not clear a warranty date when Connection sends none. Test checks the service account and one listing page, and it does not write device records. Save before Test or Sync.</p>';
    echo '<button>' . ($editId > 0 ? 'Save changes' : 'Save vendor') . '</button></form>';
    ba_users_modal_close();
}
