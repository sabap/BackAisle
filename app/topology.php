<?php
declare(strict_types=1);

function ba_ensure_topology_schema(PDO $db): void {
    static $done = false;
    if ($done) {
        return;
    }
    $done = true;
    if (ba_db_driver() === 'sqlsrv') {
        ba_ensure_column($db, 'devices', 'switch_role', 'NVARCHAR(16) NULL');
        ba_ensure_column($db, 'devices', 'switch_vrrp', 'INT NULL');
        ba_ensure_column($db, 'devices', 'topology_exclude', 'INT NULL');
        ba_ensure_column($db, 'devices', 'switch_stack', 'INT NULL');
        ba_ensure_column($db, 'devices', 'switch_member', 'INT NULL');
        ba_ensure_column($db, 'devices', 'stack_role', 'NVARCHAR(16) NULL');
        ba_ensure_column($db, 'devices', 'stack_master_id', 'INT NULL');
        $db->exec(
            "IF OBJECT_ID('dbo.switch_stack_members','U') IS NULL CREATE TABLE switch_stack_members ("
            . "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, member_no INT NOT NULL, "
            . "position_u INT NOT NULL, u_height INT NOT NULL)"
        );
        $db->exec(
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_stack_members_device' AND object_id=OBJECT_ID(N'switch_stack_members')) "
            . "CREATE INDEX ix_switch_stack_members_device ON switch_stack_members(device_id)"
        );
        $db->exec(
            "IF OBJECT_ID('dbo.switch_links','U') IS NULL CREATE TABLE switch_links ("
            . "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, local_ifindex INT NULL, "
            . "local_port NVARCHAR(128) NULL, neighbor_device_id INT NULL, neighbor_name NVARCHAR(255) NULL, "
            . "neighbor_ip NVARCHAR(64) NULL, neighbor_port NVARCHAR(128) NULL, platform NVARCHAR(128) NULL, "
            . "capabilities INT NULL, source NVARCHAR(16) NOT NULL CONSTRAINT DF_switch_links_source DEFAULT 'cdp', "
            . "seen_at NVARCHAR(32) NOT NULL)"
        );
        $db->exec(
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_links_device' AND object_id=OBJECT_ID(N'switch_links')) "
            . "CREATE INDEX ix_switch_links_device ON switch_links(device_id)"
        );
        $db->exec(
            "IF OBJECT_ID('dbo.switch_walk','U') IS NULL CREATE TABLE switch_walk ("
            . "device_id INT NOT NULL PRIMARY KEY, requested INT NOT NULL CONSTRAINT DF_switch_walk_req DEFAULT 0, "
            . "last_attempt NVARCHAR(32) NULL, last_success NVARCHAR(32) NULL, error_class NVARCHAR(32) NULL, "
            . "neighbor_count INT NULL, switch_count INT NULL)"
        );
        $db->exec(
            "IF OBJECT_ID('dbo.switch_entity','U') IS NULL CREATE TABLE switch_entity ("
            . "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, member_no INT NULL, "
            . "ent_name NVARCHAR(128) NULL, serial NVARCHAR(128) NULL, model NVARCHAR(128) NULL, "
            . "firmware NVARCHAR(64) NULL, read_at NVARCHAR(32) NOT NULL)"
        );
        $db->exec(
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_entity_device' AND object_id=OBJECT_ID(N'switch_entity')) "
            . "CREATE INDEX ix_switch_entity_device ON switch_entity(device_id)"
        );
        $db->exec(
            "IF OBJECT_ID('dbo.switch_if_stat','U') IS NULL CREATE TABLE switch_if_stat ("
            . "device_id INT NOT NULL, if_index INT NOT NULL, if_name NVARCHAR(128) NULL, oper_status INT NULL, "
            . "speed_mbps INT NULL, in_octets NVARCHAR(32) NULL, out_octets NVARCHAR(32) NULL, "
            . "prev_in_octets NVARCHAR(32) NULL, prev_out_octets NVARCHAR(32) NULL, prev_read_at NVARCHAR(32) NULL, "
            . "read_at NVARCHAR(32) NOT NULL, CONSTRAINT PK_switch_if_stat PRIMARY KEY (device_id, if_index))"
        );
        $db->exec(
            "IF OBJECT_ID('dbo.switch_if_samples','U') IS NULL CREATE TABLE switch_if_samples ("
            . "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, if_index INT NOT NULL, "
            . "if_name NVARCHAR(128) NULL, oper_status INT NULL, speed_mbps INT NULL, "
            . "in_octets NVARCHAR(32) NULL, out_octets NVARCHAR(32) NULL, read_at NVARCHAR(32) NOT NULL)"
        );
        $db->exec(
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_if_samples_device' AND object_id=OBJECT_ID(N'switch_if_samples')) "
            . "CREATE INDEX ix_switch_if_samples_device ON switch_if_samples(device_id, read_at)"
        );
        ba_stack_clear_legacy_rows($db);
        return;
    }
    ba_ensure_column($db, 'devices', 'switch_role', 'TEXT');
    ba_ensure_column($db, 'devices', 'switch_vrrp', 'INTEGER');
    ba_ensure_column($db, 'devices', 'topology_exclude', 'INTEGER');
    ba_ensure_column($db, 'devices', 'switch_stack', 'INTEGER');
    ba_ensure_column($db, 'devices', 'switch_member', 'INTEGER');
    ba_ensure_column($db, 'devices', 'stack_role', 'TEXT');
    ba_ensure_column($db, 'devices', 'stack_master_id', 'INTEGER');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS switch_stack_members (
            id INTEGER PRIMARY KEY,
            device_id INTEGER NOT NULL,
            member_no INTEGER NOT NULL,
            position_u INTEGER NOT NULL,
            u_height INTEGER NOT NULL
        )"
    );
    $db->exec('CREATE INDEX IF NOT EXISTS ix_switch_stack_members_device ON switch_stack_members(device_id)');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS switch_links (
            id INTEGER PRIMARY KEY,
            device_id INTEGER NOT NULL,
            local_ifindex INTEGER,
            local_port TEXT,
            neighbor_device_id INTEGER,
            neighbor_name TEXT,
            neighbor_ip TEXT,
            neighbor_port TEXT,
            platform TEXT,
            capabilities INTEGER,
            source TEXT NOT NULL DEFAULT 'cdp',
            seen_at TEXT NOT NULL
        )"
    );
    $db->exec('CREATE INDEX IF NOT EXISTS ix_switch_links_device ON switch_links(device_id)');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS switch_walk (
            device_id INTEGER PRIMARY KEY,
            requested INTEGER NOT NULL DEFAULT 0,
            last_attempt TEXT,
            last_success TEXT,
            error_class TEXT,
            neighbor_count INTEGER,
            switch_count INTEGER
        )"
    );
    $db->exec(
        "CREATE TABLE IF NOT EXISTS switch_entity (
            id INTEGER PRIMARY KEY,
            device_id INTEGER NOT NULL,
            member_no INTEGER,
            ent_name TEXT,
            serial TEXT,
            model TEXT,
            firmware TEXT,
            read_at TEXT NOT NULL
        )"
    );
    $db->exec('CREATE INDEX IF NOT EXISTS ix_switch_entity_device ON switch_entity(device_id)');
    $db->exec(
        "CREATE TABLE IF NOT EXISTS switch_if_stat (
            device_id INTEGER NOT NULL,
            if_index INTEGER NOT NULL,
            if_name TEXT,
            oper_status INTEGER,
            speed_mbps INTEGER,
            in_octets TEXT,
            out_octets TEXT,
            prev_in_octets TEXT,
            prev_out_octets TEXT,
            prev_read_at TEXT,
            read_at TEXT NOT NULL,
            PRIMARY KEY (device_id, if_index)
        )"
    );
    $db->exec(
        "CREATE TABLE IF NOT EXISTS switch_if_samples (
            id INTEGER PRIMARY KEY,
            device_id INTEGER NOT NULL,
            if_index INTEGER NOT NULL,
            if_name TEXT,
            oper_status INTEGER,
            speed_mbps INTEGER,
            in_octets TEXT,
            out_octets TEXT,
            read_at TEXT NOT NULL
        )"
    );
    $db->exec('CREATE INDEX IF NOT EXISTS ix_switch_if_samples_device ON switch_if_samples(device_id, read_at)');
    ba_stack_clear_legacy_rows($db);
}

/** The old stack rows were extra U positions on one device. Each switch is now its own device. */
function ba_stack_clear_legacy_rows(PDO $db): void {
    try {
        $db->exec('DELETE FROM switch_stack_members');
    } catch (Throwable $e) {
    }
}

function ba_stack_has_dependents(PDO $db, int $deviceId): bool {
    if ($deviceId < 1) {
        return false;
    }
    $st = $db->prepare("SELECT id FROM devices WHERE stack_master_id=? AND id<>? AND LOWER(COALESCE(stack_role,''))='member'");
    $st->execute([$deviceId, $deviceId]);
    $hit = $st->fetchColumn();
    $st->closeCursor();
    return $hit !== false && $hit !== null;
}

function ba_stack_master_row(PDO $db, int $masterId): ?array {
    if ($masterId < 1) {
        return null;
    }
    $st = $db->prepare('SELECT id, hostname, ip, kind, switch_stack, stack_role, department_id, site, building, idf_closet, rack, group_id FROM devices WHERE id=?');
    $st->execute([$masterId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    return $row ?: null;
}

function ba_stack_is_master_row(?array $row): bool {
    if (!$row) {
        return false;
    }
    return strtolower(trim((string)ba_col($row, 'kind', ''))) === 'switch'
        && (int)ba_col($row, 'switch_stack', 0) === 1
        && strtolower(trim((string)ba_col($row, 'stack_role', ''))) === 'master';
}

function ba_stack_master_in_scope(PDO $db, array $user, int $masterId): bool {
    if ($masterId < 1 || !function_exists('ba_alert_scope_sql')) {
        return false;
    }
    [$scopeSql, $scopeParams] = ba_alert_scope_sql($user);
    $st = $db->prepare('SELECT d.id FROM devices d WHERE d.id=?' . $scopeSql);
    $st->execute(array_merge([$masterId], $scopeParams));
    $hit = $st->fetchColumn();
    $st->closeCursor();
    return $hit !== false && $hit !== null;
}

/**
 * Master and member are separate inventory switches. Returns an error sentence, or empty when the save can continue.
 *
 * @param array<string,mixed> $post
 */
function ba_stack_role_error(PDO $db, array $user, int $deviceId, string $kind, ?int $stackFlag, int $currentMasterId, array $post): string {
    ba_ensure_topology_schema($db);
    $role = strtolower(trim((string)($post['stack_role'] ?? '')));
    $stacked = $kind === 'switch' && $stackFlag === 1;
    if ($stacked && $role !== 'master' && $role !== 'member') {
        return 'Choose Master or Member.';
    }
    $becomingMaster = $stacked && $role === 'master';
    if (!$becomingMaster && ba_stack_has_dependents($db, $deviceId)) {
        return 'This switch is the master for other switches. Clear those members first.';
    }
    if (!$stacked || $role === 'master') {
        return '';
    }
    $masterId = (int)($post['stack_master_id'] ?? 0);
    if ($masterId < 1) {
        return 'Choose the master switch for this member.';
    }
    if ($masterId === $deviceId) {
        return 'A stack member cannot be its own master.';
    }
    $memberNo = (int)($post['switch_member'] ?? 0);
    if ($memberNo < 1 || $memberNo > 8) {
        return 'The member number must be from 1 to 8.';
    }
    $master = ba_stack_master_row($db, $masterId);
    $allowed = ba_stack_is_master_row($master) && (ba_stack_master_in_scope($db, $user, $masterId) || $masterId === $currentMasterId);
    if (!$allowed) {
        return 'That switch is not a stack master.';
    }
    $dup = $db->prepare("SELECT id FROM devices WHERE stack_master_id=? AND id<>? AND switch_member=? AND LOWER(COALESCE(stack_role,''))='member'");
    $dup->execute([$masterId, $deviceId, $memberNo]);
    $taken = $dup->fetchColumn();
    $dup->closeCursor();
    if ($taken !== false && $taken !== null) {
        return 'Member ' . $memberNo . ' is already used on this stack.';
    }
    return '';
}

/** @param array<string,mixed> $post */
function ba_store_stack_role(PDO $db, int $deviceId, string $kind, ?int $stackFlag, array $post): void {
    ba_ensure_topology_schema($db);
    if ($kind !== 'switch' || $stackFlag !== 1) {
        $db->prepare('UPDATE devices SET switch_stack=?, stack_role=?, stack_master_id=?, switch_member=? WHERE id=?')
            ->execute([null, null, null, null, $deviceId]);
        return;
    }
    $role = strtolower(trim((string)($post['stack_role'] ?? '')));
    if ($role === 'master') {
        $db->prepare('UPDATE devices SET switch_stack=?, stack_role=?, stack_master_id=?, switch_member=? WHERE id=?')
            ->execute([1, 'master', null, null, $deviceId]);
        return;
    }
    $masterId = (int)($post['stack_master_id'] ?? 0);
    $memberNo = (int)($post['switch_member'] ?? 0);
    $db->prepare('UPDATE devices SET switch_stack=?, stack_role=?, stack_master_id=?, switch_member=? WHERE id=?')
        ->execute([1, 'member', $masterId > 0 ? $masterId : null, $memberNo > 0 ? $memberNo : null, $deviceId]);
}

/**
 * In-scope stack masters, plus the current master when it is outside that list.
 *
 * @return list<array{id:int,label:string,site:string,building:string,idf_closet:string,rack:string}>
 */
function ba_stack_master_choices(PDO $db, array $user, int $deviceId, int $currentMasterId): array {
    ba_ensure_topology_schema($db);
    [$scopeSql, $scopeParams] = function_exists('ba_alert_scope_sql') ? ba_alert_scope_sql($user) : ['', []];
    $sql = "SELECT d.id, d.hostname, d.ip, d.site, d.building, d.idf_closet, d.rack FROM devices d
            WHERE LOWER(COALESCE(d.kind,'ups'))='switch'
              AND COALESCE(d.switch_stack,0)=1
              AND LOWER(COALESCE(d.stack_role,''))='master'
              AND d.id<>?"
        . $scopeSql
        . ' ORDER BY d.hostname, d.id';
    $st = $db->prepare($sql);
    $st->execute(array_merge([$deviceId], $scopeParams));
    $rows = [];
    $seen = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $row) {
        $id = (int)ba_col($row, 'id', 0);
        if ($id < 1 || isset($seen[$id])) {
            continue;
        }
        $seen[$id] = true;
        $name = trim((string)ba_col($row, 'hostname', ''));
        if ($name === '') {
            $name = trim((string)ba_col($row, 'ip', ''));
        }
        if ($name === '') {
            $name = 'Switch';
        }
        $rows[] = [
            'id' => $id,
            'label' => $name,
            'site' => trim((string)ba_col($row, 'site', '')),
            'building' => trim((string)ba_col($row, 'building', '')),
            'idf_closet' => trim((string)ba_col($row, 'idf_closet', '')),
            'rack' => trim((string)ba_col($row, 'rack', '')),
        ];
    }
    $st->closeCursor();
    if ($currentMasterId > 0 && $currentMasterId !== $deviceId && !isset($seen[$currentMasterId])) {
        $rows[] = [
            'id' => $currentMasterId,
            'label' => 'Current master',
            'site' => '',
            'building' => '',
            'idf_closet' => '',
            'rack' => '',
        ];
    }
    return $rows;
}

/** Rack-line group. The master uses its own id. A member uses the master id. */
function ba_stack_line_key(array $device): int {
    if ((int)ba_col($device, 'switch_stack', 0) !== 1) {
        return 0;
    }
    $role = strtolower(trim((string)ba_col($device, 'stack_role', '')));
    if ($role === 'master') {
        $id = (int)ba_col($device, 'id', 0);
        return $id > 0 ? $id : 0;
    }
    if ($role === 'member') {
        $masterId = (int)ba_col($device, 'stack_master_id', 0);
        return $masterId > 0 ? $masterId : 0;
    }
    return 0;
}

/** Vertical center of a U span, measured from the top of the rack picture. */
function ba_stack_center_y(int $positionU, int $uHeight, int $units): float {
    $units = max(1, $units);
    $fromBottom = (($positionU - 1) + (max(1, $uHeight) / 2)) / $units * 100;
    return 100 - $fromBottom;
}

function ba_topology_norm_name(string $value): string {
    $text = strtolower(trim($value));
    if ($text === '') {
        return '';
    }
    $parts = explode('.', $text, 2);
    return $parts[0];
}

function ba_topology_error_text(string $code): string {
    $map = [
        'timeout' => 'This switch did not answer.',
        'auth' => 'The SNMPv3 user was rejected.',
        'view' => 'The SNMPv3 view does not include CDP.',
        'off' => 'CDP is turned off on this switch.',
        'empty' => 'CDP is on and this switch has no neighbors.',
        'no_switches' => 'Neighbors answered, and none of them are switches.',
        'credentials' => 'This switch has no SNMPv3 credentials.',
        'error' => 'The neighbor read did not finish.',
    ];
    return $map[$code] ?? '';
}

function ba_topology_label(string $hostname, string $snmpName, string $ip, string $fallback): string {
    foreach ([$hostname, $snmpName, $ip, $fallback] as $value) {
        $text = trim($value);
        if ($text !== '') {
            return $text;
        }
    }
    return 'Switch';
}

function ba_topology_stub_key(array $link): string {
    $name = ba_topology_norm_name((string)($link['neighbor_name'] ?? ''));
    if ($name !== '') {
        return 's:' . $name;
    }
    $ip = trim((string)($link['neighbor_ip'] ?? ''));
    if ($ip !== '') {
        return 's:ip:' . $ip;
    }
    return 's:row:' . (int)($link['device_id'] ?? 0) . ':' . (int)($link['local_ifindex'] ?? 0) . ':' . trim((string)($link['neighbor_port'] ?? ''));
}

function ba_topology_stack_port(string $port, bool $stack): string {
    $port = trim($port);
    if ($port === '' || !$stack) {
        return $port;
    }
    if (!preg_match('/^[A-Za-z][A-Za-z-]*\s*(\d+)\/(\d+)\/(\d+)$/', $port, $match)) {
        return $port;
    }
    $member = (int)$match[1];
    if ($member < 1 || $member > 16) {
        return $port;
    }
    return $port . ' on member ' . $member;
}

function ba_topology_port_text(array $link, bool $localStack = false, bool $remoteStack = false): string {
    $local = trim((string)($link['local_port'] ?? ''));
    if ($local === '') {
        $ifindex = (int)($link['local_ifindex'] ?? 0);
        $local = $ifindex > 0 ? ('if ' . $ifindex) : 'local';
    } else {
        $local = ba_topology_stack_port($local, $localStack);
    }
    $remote = trim((string)($link['neighbor_port'] ?? ''));
    if ($remote === '') {
        $remote = 'remote';
    } else {
        $remote = ba_topology_stack_port($remote, $remoteStack);
    }
    $text = $local . ' to ' . $remote;
    $note = trim((string)($link['if_note'] ?? ''));
    if ($note !== '') {
        $text .= ' (' . $note . ')';
    }
    return $text;
}

function ba_topology_digits(string $text): ?string {
    $text = trim($text);
    if ($text === '' || !ctype_digit($text)) {
        return null;
    }
    $text = ltrim($text, '0');
    if ($text === '') {
        $text = '0';
    }
    $limit = (string)PHP_INT_MAX;
    if (strlen($text) > strlen($limit)) {
        return null;
    }
    if (strlen($text) === strlen($limit) && strcmp($text, $limit) > 0) {
        return null;
    }
    return $text;
}

function ba_topology_bps_text(int $bps): string {
    if ($bps < 0) {
        return '';
    }
    if ($bps >= 1000000000) {
        $shown = rtrim(rtrim(number_format($bps / 1000000000, 1, '.', ''), '0'), '.');
        return $shown . ' Gbps';
    }
    if ($bps >= 1000000) {
        $shown = rtrim(rtrim(number_format($bps / 1000000, 1, '.', ''), '0'), '.');
        return $shown . ' Mbps';
    }
    if ($bps >= 1000) {
        return (string)intdiv($bps, 1000) . ' Kbps';
    }
    return (string)$bps . ' bps';
}

function ba_topology_speed_text(int $mbps): string {
    if ($mbps < 1) {
        return '';
    }
    if ($mbps % 1000 === 0) {
        return (string)intdiv($mbps, 1000) . ' Gbps';
    }
    if ($mbps > 1000) {
        $shown = rtrim(rtrim(number_format($mbps / 1000, 1, '.', ''), '0'), '.');
        return $shown . ' Gbps';
    }
    return (string)$mbps . ' Mbps';
}

function ba_topology_octet_bps(?string $prev, ?string $now, ?string $prevAt, ?string $readAt): ?int {
    $before = ba_topology_digits((string)$prev);
    $after = ba_topology_digits((string)$now);
    if ($before === null || $after === null) {
        return null;
    }
    if (strlen($after) < strlen($before) || (strlen($after) === strlen($before) && strcmp($after, $before) < 0)) {
        return null;
    }
    $delta = (int)$after - (int)$before;
    if ($delta < 0 || $delta > intdiv(PHP_INT_MAX, 8)) {
        return null;
    }
    $then = strtotime(trim((string)$prevAt) . ' UTC');
    $current = strtotime(trim((string)$readAt) . ' UTC');
    if ($then === false || $current === false) {
        return null;
    }
    $secs = $current - $then;
    if ($secs < 1) {
        return null;
    }
    return intdiv($delta * 8, $secs);
}

function ba_topology_if_note(array $stat): string {
    $bits = [];
    $oper = (int)ba_col($stat, 'oper_status', 0);
    if ($oper === 1) {
        $bits[] = 'up';
    } elseif ($oper === 2) {
        $bits[] = 'down';
    }
    $speed = ba_topology_speed_text((int)ba_col($stat, 'speed_mbps', 0));
    if ($speed !== '') {
        $bits[] = $speed;
    }
    $inBps = ba_topology_octet_bps(
        (string)ba_col($stat, 'prev_in_octets', ''),
        (string)ba_col($stat, 'in_octets', ''),
        (string)ba_col($stat, 'prev_read_at', ''),
        (string)ba_col($stat, 'read_at', '')
    );
    $outBps = ba_topology_octet_bps(
        (string)ba_col($stat, 'prev_out_octets', ''),
        (string)ba_col($stat, 'out_octets', ''),
        (string)ba_col($stat, 'prev_read_at', ''),
        (string)ba_col($stat, 'read_at', '')
    );
    if ($inBps !== null) {
        $bits[] = 'in ' . ba_topology_bps_text($inBps);
    }
    if ($outBps !== null) {
        $bits[] = 'out ' . ba_topology_bps_text($outBps);
    }
    return implode(', ', $bits);
}

function ba_topology_attach_if_notes(PDO $db, array $links): array {
    if ($links === []) {
        return $links;
    }
    $ids = [];
    foreach ($links as $link) {
        $id = (int)ba_col($link, 'device_id', 0);
        if ($id > 0) {
            $ids[$id] = $id;
        }
    }
    if ($ids === []) {
        return $links;
    }
    $idList = array_values($ids);
    $marks = implode(',', array_fill(0, count($idList), '?'));
    $st = $db->prepare(
        "SELECT device_id, if_index, if_name, oper_status, speed_mbps, in_octets, out_octets, prev_in_octets, prev_out_octets, prev_read_at, read_at
         FROM switch_if_stat WHERE device_id IN ($marks)"
    );
    $st->execute($idList);
    $map = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $key = (int)ba_col($row, 'device_id', 0) . ':' . (int)ba_col($row, 'if_index', 0);
        $map[$key] = $row;
    }
    $st->closeCursor();
    $out = [];
    foreach ($links as $link) {
        $key = (int)ba_col($link, 'device_id', 0) . ':' . (int)ba_col($link, 'local_ifindex', 0);
        if (isset($map[$key])) {
            $link['if_note'] = ba_topology_if_note($map[$key]);
        }
        $out[] = $link;
    }
    return $out;
}

function ba_render_switch_report(PDO $db, int $deviceId): void {
    if ($deviceId < 1) {
        return;
    }
    ba_ensure_topology_schema($db);
    $ent = $db->prepare('SELECT member_no, ent_name, serial, model, firmware FROM switch_entity WHERE device_id=? ORDER BY member_no, ent_name');
    $ent->execute([$deviceId]);
    $entities = $ent->fetchAll(PDO::FETCH_ASSOC);
    $ent->closeCursor();
    $ifs = $db->prepare(
        'SELECT if_index, if_name, oper_status, speed_mbps, in_octets, out_octets, prev_in_octets, prev_out_octets, prev_read_at, read_at
         FROM switch_if_stat WHERE device_id=? ORDER BY if_name, if_index'
    );
    $ifs->execute([$deviceId]);
    $ports = $ifs->fetchAll(PDO::FETCH_ASSOC);
    $ifs->closeCursor();
    if ($entities === [] && $ports === []) {
        return;
    }
    echo '<section class="ucard"><div class="ucard-head"><h3>Reported by the switch</h3></div><div class="ucard-body">';
    echo '<p class="muted">The neighbor read also asks the switch for its serial, its firmware, and the counters on each CDP link. A serial already stored is left as it is. Firmware is replaced when the switch reports one. The map glow is still not a traffic reading. A rate shows after two reads.</p>';
    if ($entities !== []) {
        echo '<table class="topo-switches"><thead><tr><th>Member</th><th>Model</th><th>Serial</th><th>Firmware</th></tr></thead><tbody>';
        foreach ($entities as $row) {
            $member = (int)ba_col($row, 'member_no', 0);
            $memberText = $member > 0 ? (string)$member : 'Chassis';
            $model = trim((string)ba_col($row, 'model', ''));
            $serial = trim((string)ba_col($row, 'serial', ''));
            $firmware = trim((string)ba_col($row, 'firmware', ''));
            echo '<tr><td>' . h($memberText) . '</td><td>' . h($model !== '' ? $model : '—') . '</td><td>' . h($serial !== '' ? $serial : '—') . '</td><td>' . h($firmware !== '' ? $firmware : '—') . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    if ($ports !== []) {
        echo '<p><strong>CDP interfaces</strong></p>';
        echo '<table class="topo-switches"><thead><tr><th>Port</th><th>Reading</th></tr></thead><tbody>';
        foreach ($ports as $row) {
            $name = trim((string)ba_col($row, 'if_name', ''));
            if ($name === '') {
                $name = 'if ' . (int)ba_col($row, 'if_index', 0);
            }
            $note = ba_topology_if_note($row);
            if ($note === '') {
                $note = 'No counter yet';
            }
            echo '<tr><td>' . h($name) . '</td><td>' . h($note) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
    echo '</div></section>';
}

/** @param array<int,array<string,mixed>> $switches @param array<int,array<string,mixed>> $links */
function ba_topology_build(array $switches, array $links): array {
    $byId = [];
    foreach ($switches as $switch) {
        $id = (int)($switch['id'] ?? 0);
        if ($id < 1) {
            continue;
        }
        $role = strtolower(trim((string)($switch['switch_role'] ?? ''))) === 'core' ? 'core' : 'edge';
        $byId[$id] = [
            'key' => 'd' . $id,
            'device_id' => $id,
            'label' => ba_topology_label(
                (string)($switch['hostname'] ?? ''),
                (string)($switch['snmp_name'] ?? ''),
                (string)($switch['ip'] ?? ''),
                'Switch'
            ),
            'role' => $role,
            'vrrp' => (int)($switch['vrrp'] ?? 0) === 1,
            'stack' => (int)($switch['stack'] ?? 0) === 1,
            'stub' => false,
        ];
    }
    $pairs = [];
    foreach ($links as $link) {
        $localId = (int)($link['device_id'] ?? 0);
        if (!isset($byId[$localId])) {
            continue;
        }
        $localKey = $byId[$localId]['key'];
        $neighborId = (int)($link['neighbor_device_id'] ?? 0);
        if ($neighborId > 0 && isset($byId[$neighborId])) {
            $farKey = $byId[$neighborId]['key'];
        } else {
            $farKey = ba_topology_stub_key($link);
            if (!isset($byId[$farKey])) {
                $byId[$farKey] = [
                    'key' => $farKey,
                    'device_id' => 0,
                    'label' => ba_topology_label(
                        (string)($link['neighbor_name'] ?? ''),
                        '',
                        (string)($link['neighbor_ip'] ?? ''),
                        'Uninventoried switch'
                    ),
                    'role' => 'edge',
                    'stub' => true,
                ];
            }
        }
        if ($farKey === $localKey) {
            continue;
        }
        $pairKey = strcmp($localKey, $farKey) < 0 ? ($localKey . '|' . $farKey) : ($farKey . '|' . $localKey);
        if (!isset($pairs[$pairKey])) {
            $pairs[$pairKey] = [
                'a' => strcmp($localKey, $farKey) < 0 ? $localKey : $farKey,
                'b' => strcmp($localKey, $farKey) < 0 ? $farKey : $localKey,
                'ports' => [],
                'platform' => '',
            ];
        }
        $remoteStack = $neighborId > 0 && isset($byId[$neighborId]) && !empty($byId[$neighborId]['stack']);
        $port = ba_topology_port_text($link, !empty($byId[$localId]['stack']), $remoteStack);
        if (!in_array($port, $pairs[$pairKey]['ports'], true)) {
            $pairs[$pairKey]['ports'][] = $port;
        }
        $platform = trim((string)($link['platform'] ?? ''));
        if ($pairs[$pairKey]['platform'] === '' && $platform !== '') {
            $pairs[$pairKey]['platform'] = $platform;
        }
    }
    $nodes = array_values($byId);
    usort($nodes, static function (array $a, array $b): int {
        return strcasecmp((string)$a['label'], (string)$b['label']);
    });
    return ['nodes' => $nodes, 'pairs' => array_values($pairs)];
}

/** Checked VRRP switches stay in label order and move to the left of their row. */
function ba_topology_vrrp_first(array $row): array {
    $pair = [];
    $rest = [];
    foreach ($row as $node) {
        if (!empty($node['vrrp'])) {
            $pair[] = $node;
        } else {
            $rest[] = $node;
        }
    }
    return array_merge($pair, $rest);
}

function ba_topology_role_label(string $role, bool $vrrp, bool $stack = false, bool $stub = false): string {
    if ($stub) {
        return 'Not in inventory';
    }
    $text = $role === 'core' ? 'Core' : 'Edge';
    if ($stack) {
        $text .= ' stack';
    }
    if ($vrrp) {
        $text .= ' VRRP';
    }
    return $text;
}

function ba_topology_clip(string $label, int $max = 18): string {
    if ($max < 4) {
        $max = 4;
    }
    if (strlen($label) <= $max) {
        return $label;
    }
    return substr($label, 0, $max - 1) . '...';
}

function ba_topology_px(float $n): string {
    $text = number_format($n, 1, '.', '');
    $text = rtrim($text, '0');
    return rtrim($text, '.');
}

/** @return array{0:float,1:float,2:float,3:float} */
function ba_topology_segment(float $x1, float $y1, float $r1, float $x2, float $y2, float $r2): array {
    $dx = $x2 - $x1;
    $dy = $y2 - $y1;
    $len = hypot($dx, $dy);
    if ($len < 1.0) {
        return [$x1, $y1, $x2, $y2];
    }
    $ux = $dx / $len;
    $uy = $dy / $len;
    return [$x1 + $ux * $r1, $y1 + $uy * $r1, $x2 - $ux * $r2, $y2 - $uy * $r2];
}

/**
 * Edge switches are dots on rings around the middle.
 * @param array<int,array<string,mixed>> $edges
 * @return list<array<string,mixed>>
 */
function ba_topology_place_ring(array $edges, float $cx, float $cy, float $minR, float $maxR): array {
    $count = count($edges);
    if ($count === 0) {
        return [];
    }
    if ($maxR < $minR) {
        $maxR = $minR;
    }
    $minPitch = 24.0;
    $gap = 40.0;
    $dotR = 10.0;
    $rings = [];
    $left = $count;
    $radius = $maxR;
    $guard = 0;
    while ($left > 0 && $guard < 16) {
        $guard++;
        $here = max($minR, $radius);
        $cap = max(8, (int)floor((2 * M_PI * $here) / $minPitch));
        $take = min($left, $cap);
        $rings[] = ['radius' => $here, 'take' => $take];
        $left -= $take;
        if ($left > 0 && ($radius - $gap) < $minR && $here <= $minR + 0.1) {
            $rings[count($rings) - 1]['take'] += $left;
            $left = 0;
            break;
        }
        $radius -= $gap;
    }
    $out = [];
    $index = 0;
    foreach ($rings as $ring) {
        $take = (int)$ring['take'];
        $rad = (float)$ring['radius'];
        for ($i = 0; $i < $take; $i++) {
            $angle = (-M_PI / 2) + (($i + 0.5) * (2 * M_PI / $take));
            $node = $edges[$index];
            $node['x'] = $cx + cos($angle) * $rad;
            $node['y'] = $cy + sin($angle) * $rad;
            $node['r'] = !empty($node['stub']) ? max(5.0, $dotR * 0.75) : $dotR;
            $node['dot'] = true;
            $out[] = $node;
            $index++;
        }
    }
    return $out;
}

/** @param array<int,array<string,mixed>> $nodes */
function ba_topology_place(array $nodes): array {
    $cores = [];
    $edges = [];
    foreach ($nodes as $node) {
        if (($node['role'] ?? '') === 'core' && empty($node['stub'])) {
            $cores[] = $node;
        } else {
            $edges[] = $node;
        }
    }
    $cores = ba_topology_vrrp_first($cores);
    $edges = ba_topology_vrrp_first($edges);
    $cx = 500.0;
    $cy = 500.0;
    $coreR = 32.0;
    $nCores = count($cores);
    $clear = 120.0;
    if ($nCores === 1) {
        $cores[0]['x'] = $cx;
        $cores[0]['y'] = $cy;
        $clear = 150.0;
    } elseif ($nCores === 2) {
        $spread = 110.0;
        $cores[0]['x'] = $cx - $spread;
        $cores[0]['y'] = $cy;
        $cores[1]['x'] = $cx + $spread;
        $cores[1]['y'] = $cy;
        $clear = $spread + $coreR + 58.0;
    } elseif ($nCores > 2) {
        $spread = min(150.0, 46.0 + ($nCores * 16.0));
        for ($i = 0; $i < $nCores; $i++) {
            $angle = (-M_PI / 2) + ($i * (2 * M_PI / $nCores));
            $cores[$i]['x'] = $cx + cos($angle) * $spread;
            $cores[$i]['y'] = $cy + sin($angle) * $spread;
        }
        $clear = $spread + $coreR + 52.0;
    }
    foreach ($cores as $i => $core) {
        $cores[$i]['r'] = $coreR;
        $cores[$i]['dot'] = false;
    }
    $outer = 452.0;
    $placedEdges = ba_topology_place_ring($edges, $cx, $cy, $clear, $outer);
    $radiusMin = 100;
    if ($placedEdges !== []) {
        $radiusMin = (int)max(48, min(92, (int)ceil(($clear + 12.0) / $outer * 100)));
    }
    return [
        'nodes' => array_merge($cores, $placedEdges),
        'width' => 1000,
        'height' => 1000,
        'show_center_note' => $nCores === 0,
        'edge_count' => count($placedEdges),
        'radius_min' => $radiusMin,
    ];
}

/** @param array<string,mixed> $layout @param array<int,array<string,mixed>> $pairs */
function ba_topology_svg(array $layout, array $pairs): string {
    $byKey = [];
    foreach ($layout['nodes'] as $node) {
        $byKey[$node['key']] = $node;
    }
    $html = '<svg class="topo-map" viewBox="0 0 1000 1000" preserveAspectRatio="xMidYMid meet" role="img" aria-label="Switch topology" data-cx="500" data-cy="500">';
    $lineIndex = 0;
    foreach ($pairs as $pair) {
        $a = $byKey[$pair['a']] ?? null;
        $b = $byKey[$pair['b']] ?? null;
        if ($a === null || $b === null) {
            continue;
        }
        [$x1, $y1, $x2, $y2] = ba_topology_segment(
            (float)$a['x'],
            (float)$a['y'],
            (float)($a['r'] ?? 8),
            (float)$b['x'],
            (float)$b['y'],
            (float)($b['r'] ?? 8)
        );
        $dim = !empty($a['stub']) || !empty($b['stub']);
        $lineClass = 'topo-line' . ($dim ? ' is-stub' : '');
        $flowClass = 'topo-flow' . ($dim ? ' is-stub' : '');
        $dur = [2.8, 3.6, 4.4][$lineIndex % 3];
        $delay = number_format(-(($lineIndex * 13) % 36) / 10, 1, '.', '');
        $d = 'M' . ba_topology_px($x1) . ' ' . ba_topology_px($y1) . ' L ' . ba_topology_px($x2) . ' ' . ba_topology_px($y2);
        $ends = ' data-a="' . h((string)$pair['a']) . '" data-b="' . h((string)$pair['b']) . '"';
        $html .= '<path class="' . $lineClass . '"' . $ends . ' d="' . $d . '"></path>';
        $html .= '<path class="' . $flowClass . '"' . $ends . ' d="' . $d . '" style="animation-duration:' . $dur . 's;animation-delay:' . $delay . 's"></path>';
        $lineIndex++;
    }
    $dotIndex = 0;
    foreach ($layout['nodes'] as $node) {
        if (empty($node['dot'])) {
            continue;
        }
        $html .= ba_topology_node_link($node);
        $delay = number_format(-(($dotIndex % 19) * 0.42), 2, '.', '');
        $cls = 'topo-dot' . (!empty($node['stub']) ? ' is-stub' : '');
        $role = ba_topology_role_label(
            (string)($node['role'] ?? ''),
            !empty($node['vrrp']),
            !empty($node['stack']),
            !empty($node['stub'])
        );
        $x = ba_topology_px((float)$node['x']);
        $y = ba_topology_px((float)$node['y']);
        $r = ba_topology_px((float)$node['r']);
        $html .= '<g class="topo-edge" data-k="' . h((string)$node['key']) . '" data-x="' . $x . '" data-y="' . $y . '" data-r="' . $r . '" transform="translate(' . $x . ' ' . $y . ')">';
        $html .= '<title>' . h((string)$node['label'] . ' · ' . $role) . '</title>';
        $html .= '<circle class="topo-hit" cx="0" cy="0" r="16"></circle>';
        $html .= '<circle class="' . $cls . '" cx="0" cy="0" r="' . $r . '" style="animation-delay:' . $delay . 's"></circle>';
        $html .= '</g>';
        $html .= ba_topology_node_link_end($node);
        $dotIndex++;
    }
    foreach ($layout['nodes'] as $node) {
        if (!empty($node['dot'])) {
            continue;
        }
        $x = (float)$node['x'];
        $y = (float)$node['y'];
        $r = (float)($node['r'] ?? 32);
        $role = ba_topology_role_label(
            (string)($node['role'] ?? ''),
            !empty($node['vrrp']),
            !empty($node['stack']),
            !empty($node['stub'])
        );
        $px = ba_topology_px($x);
        $py = ba_topology_px($y);
        $html .= ba_topology_node_link($node);
        $html .= '<g class="topo-hub" data-k="' . h((string)$node['key']) . '" data-x="' . $px . '" data-y="' . $py . '" data-r="' . ba_topology_px($r) . '" transform="translate(' . $px . ' ' . $py . ')">';
        $html .= '<title>' . h((string)$node['label'] . ' · ' . $role) . '</title>';
        $html .= '<circle class="topo-core-halo" cx="0" cy="0" r="' . ba_topology_px($r + 14) . '"></circle>';
        $html .= '<circle class="topo-core-node" cx="0" cy="0" r="' . ba_topology_px($r) . '"></circle>';
        $html .= '<text class="topo-label" x="0" y="' . ba_topology_px($r + 20) . '" text-anchor="middle">' . h(ba_topology_clip((string)$node['label'], 16)) . '</text>';
        $html .= '<text class="topo-role" x="0" y="' . ba_topology_px($r + 36) . '" text-anchor="middle">' . h($role) . '</text>';
        $html .= '</g>';
        $html .= ba_topology_node_link_end($node);
    }
    if (!empty($layout['show_center_note'])) {
        $html .= '<text class="topo-role" x="500" y="506" text-anchor="middle">No core switch is marked</text>';
    }
    $html .= '</svg>';
    return $html;
}

function ba_topology_radius_script(): void {
    echo <<<'HTML'
<script>
(function () {
  var svg = document.querySelector(".topo-map");
  var slider = document.getElementById("topo-radius");
  if (!svg || !slider) return;
  var cx = parseFloat(svg.getAttribute("data-cx")) || 500;
  var cy = parseFloat(svg.getAttribute("data-cy")) || 500;
  var store = "ba-topo-radius";
  function num(v) {
    var t = (Math.round(v * 10) / 10).toFixed(1);
    return t.slice(-2) === ".0" ? t.slice(0, -2) : t;
  }
  function segment(x1, y1, r1, x2, y2, r2) {
    var dx = x2 - x1;
    var dy = y2 - y1;
    var len = Math.sqrt(dx * dx + dy * dy);
    if (len < 1) return [x1, y1, x2, y2];
    return [x1 + dx / len * r1, y1 + dy / len * r1, x2 - dx / len * r2, y2 - dy / len * r2];
  }
  function apply(pct) {
    var scale = pct / 100;
    var pos = {};
    var edges = svg.querySelectorAll(".topo-edge");
    for (var i = 0; i < edges.length; i++) {
      var g = edges[i];
      var x = cx + (parseFloat(g.getAttribute("data-x")) - cx) * scale;
      var y = cy + (parseFloat(g.getAttribute("data-y")) - cy) * scale;
      pos[g.getAttribute("data-k")] = {x: x, y: y, r: parseFloat(g.getAttribute("data-r"))};
      g.setAttribute("transform", "translate(" + num(x) + " " + num(y) + ")");
    }
    var hubs = svg.querySelectorAll(".topo-hub");
    for (var h = 0; h < hubs.length; h++) {
      var hub = hubs[h];
      pos[hub.getAttribute("data-k")] = {
        x: parseFloat(hub.getAttribute("data-x")),
        y: parseFloat(hub.getAttribute("data-y")),
        r: parseFloat(hub.getAttribute("data-r"))
      };
    }
    var paths = svg.querySelectorAll(".topo-line, .topo-flow");
    for (var p = 0; p < paths.length; p++) {
      var path = paths[p];
      var a = pos[path.getAttribute("data-a")];
      var b = pos[path.getAttribute("data-b")];
      if (!a || !b) continue;
      var s = segment(a.x, a.y, a.r, b.x, b.y, b.r);
      path.setAttribute("d", "M" + num(s[0]) + " " + num(s[1]) + " L " + num(s[2]) + " " + num(s[3]));
    }
    slider.setAttribute("aria-valuenow", String(pct));
  }
  var min = parseInt(slider.min, 10);
  var max = parseInt(slider.max, 10);
  var stored = null;
  try { stored = window.localStorage.getItem(store); } catch (err) { stored = null; }
  var start = stored === null ? parseInt(slider.value, 10) : parseInt(stored, 10);
  if (isNaN(start)) start = 100;
  if (start < min) start = min;
  if (start > max) start = max;
  slider.value = String(start);
  apply(start);
  slider.addEventListener("input", function () {
    var pct = parseInt(slider.value, 10);
    apply(pct);
    try { window.localStorage.setItem(store, String(pct)); } catch (err) {}
  });
})();
</script>
HTML;
}

/** @param array<string,mixed> $node */
function ba_topology_node_link(array $node): string {
    $id = (int)($node['device_id'] ?? 0);
    if ($id < 1 || !empty($node['stub'])) {
        return '';
    }
    return '<a href="' . h(ba_href('/device?id=' . $id)) . '">';
}

/** @param array<string,mixed> $node */
function ba_topology_node_link_end(array $node): string {
    $id = (int)($node['device_id'] ?? 0);
    if ($id < 1 || !empty($node['stub'])) {
        return '';
    }
    return '</a>';
}

/** Excluded switches stay off the map even when a stored CDP row names them. Department scope does not apply. */
function ba_topology_excluded_ids(PDO $db): array
{
    $ids = [];
    $st = $db->query(
        "SELECT id FROM devices
         WHERE LOWER(COALESCE(kind,'ups')) = 'switch'
           AND COALESCE(topology_exclude, 0) = 1"
    );
    if ($st) {
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = (int)ba_col($row, 'id', 0);
            if ($id > 0) {
                $ids[$id] = true;
            }
        }
        $st->closeCursor();
    }
    return $ids;
}

/** @param array<int,array<string,mixed>> $links @param array<int,bool> $excluded */
function ba_topology_drop_excluded_links(array $links, array $excluded): array
{
    if ($excluded === [] || $links === []) {
        return $links;
    }
    $kept = [];
    foreach ($links as $link) {
        $local = (int)ba_col($link, 'device_id', 0);
        $neighbor = (int)ba_col($link, 'neighbor_device_id', 0);
        if (isset($excluded[$local]) || ($neighbor > 0 && isset($excluded[$neighbor]))) {
            continue;
        }
        $kept[] = $link;
    }
    return $kept;
}

function ba_topology_read_request(PDO $db, array $user): void {
    ba_ensure_topology_schema($db);
    $id = (int)($_POST['id'] ?? 0);
    $back = (string)($_POST['return'] ?? '') === 'device' ? 'device' : 'topology';
    $fail = static function (string $message) use ($back, $id): void {
        if ($back === 'device' && $id > 0) {
            header('Location: ' . ba_href('/device?id=' . $id . '&err=' . rawurlencode($message)));
        } else {
            header('Location: ' . ba_href('/topology?err=' . rawurlencode($message)));
        }
        exit;
    };
    if ((string)($_POST['act'] ?? '') !== 'read_neighbors' || $id < 1) {
        $fail('The neighbor read did not start.');
    }
    $st = $db->prepare('SELECT * FROM devices WHERE id=?');
    $st->execute([$id]);
    $device = $st->fetch(PDO::FETCH_ASSOC);
    $st->closeCursor();
    if (!$device || strtolower(trim((string)ba_col($device, 'kind', ''))) !== 'switch' || !ba_can_edit_device($user, $device)) {
        $fail('You cannot request a neighbor read for this switch.');
    }
    if ((int)ba_col($device, 'topology_exclude', 0) === 1) {
        $fail('This switch is excluded from the topology map.');
    }
    $have = $db->prepare('SELECT device_id FROM switch_walk WHERE device_id=?');
    $have->execute([$id]);
    $exists = (bool)$have->fetch();
    $have->closeCursor();
    if ($exists) {
        $db->prepare('UPDATE switch_walk SET requested=1 WHERE device_id=?')->execute([$id]);
    } else {
        $db->prepare('INSERT INTO switch_walk (device_id, requested) VALUES (?,1)')->execute([$id]);
    }
    ba_audit($db, 'cdp_read', 'device', (string)$id, 'requested');
    $message = 'Neighbor read requested. The collector runs it on its next pass.';
    if ($back === 'device') {
        header('Location: ' . ba_href('/device?id=' . $id . '&msg=' . rawurlencode($message)));
    } else {
        header('Location: ' . ba_href('/topology?msg=' . rawurlencode($message)));
    }
    exit;
}

function page_topology(PDO $db, array $user): void {
    ba_ensure_topology_schema($db);
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        ba_topology_read_request($db, $user);
        return;
    }
    [$scopeSql, $scopeParams] = ba_alert_scope_sql($user);
    $sql = "SELECT d.id, d.hostname, d.snmp_name, d.ip, d.switch_role, d.switch_vrrp, d.switch_stack, d.department_id,
                   w.error_class, w.last_success, w.last_attempt, w.requested
            FROM devices d
            LEFT JOIN switch_walk w ON w.device_id = d.id
            WHERE LOWER(COALESCE(d.kind,'ups')) = 'switch'
              AND LOWER(COALESCE(d.stack_role,'')) <> 'member'
              AND COALESCE(d.topology_exclude, 0) <> 1
              AND (d.decommissioned_at IS NULL OR d.decommissioned_at = '')"
        . $scopeSql
        . ' ORDER BY d.hostname, d.id';
    $st = $db->prepare($sql);
    $st->execute($scopeParams);
    $switchRows = $st->fetchAll(PDO::FETCH_ASSOC);
    $st->closeCursor();
    $switches = [];
    $ids = [];
    foreach ($switchRows as $row) {
        $id = (int)ba_col($row, 'id', 0);
        $ids[] = $id;
        $switches[] = [
            'id' => $id,
            'hostname' => (string)ba_col($row, 'hostname', ''),
            'snmp_name' => (string)ba_col($row, 'snmp_name', ''),
            'ip' => (string)ba_col($row, 'ip', ''),
            'switch_role' => (string)ba_col($row, 'switch_role', ''),
            'vrrp' => (int)ba_col($row, 'switch_vrrp', 0) === 1,
            'stack' => (int)ba_col($row, 'switch_stack', 0) === 1,
            'department_id' => ba_col($row, 'department_id'),
            'error_class' => (string)ba_col($row, 'error_class', ''),
            'last_success' => (string)ba_col($row, 'last_success', ''),
            'requested' => (int)ba_col($row, 'requested', 0),
            'row' => $row,
        ];
    }
    $links = [];
    if ($ids !== []) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $lst = $db->prepare(
            "SELECT device_id, local_ifindex, local_port, neighbor_device_id, neighbor_name, neighbor_ip, neighbor_port, platform
             FROM switch_links WHERE source='cdp' AND device_id IN ($marks)"
        );
        $lst->execute($ids);
        $links = $lst->fetchAll(PDO::FETCH_ASSOC);
        $lst->closeCursor();
        $links = ba_topology_drop_excluded_links($links, ba_topology_excluded_ids($db));
        $links = ba_topology_attach_if_notes($db, $links);
    }
    $built = ba_topology_build($switches, $links);
    $layout = ba_topology_place($built['nodes']);
    $anyRead = false;
    foreach ($switches as $switch) {
        if ($switch['last_success'] !== '') {
            $anyRead = true;
        }
    }
    ba_layout_start('Topology', 'topology');
    $msg = trim((string)($_GET['msg'] ?? ''));
    $err = trim((string)($_GET['err'] ?? ''));
    if ($msg !== '') {
        echo '<div class="flash ok">' . h($msg) . '</div>';
    }
    if ($err !== '') {
        echo '<div class="flash err">' . h($err) . '</div>';
    }
    echo '<h1>Topology</h1>';
    echo '<p class="muted">Core switches sit in the middle. Every other switch is a dot until you mark it as a core on the device. A VRRP pair sits together in the middle. A stack is one switch on this map. The master is the switch that is managed. GigabitEthernet2/0/20 is member 2. A switch marked Exclude from topology stays on the rack and stays off this map. Lines come from CDP. The moving glow is not a traffic reading. Each CDP link stores octet counters, and a rate shows after two reads. The Radius control sets how far the dots sit from the middle. The collector reads neighbors about every 30 minutes, and this read stays off the UPS poll.</p>';
    if ($switches === []) {
        echo '<p>No switches are marked for this map.</p>';
        ba_layout_end();
        return;
    }
    $minPct = (int)($layout['radius_min'] ?? 48);
    echo '<div class="topo-tools">';
    echo '<div class="topo-key">';
    echo '<span><i class="topo-swatch core"></i>Core</span>';
    echo '<span><i class="topo-swatch edge"></i>Edge</span>';
    echo '<span><i class="topo-swatch stub"></i>Not in inventory</span>';
    echo '</div>';
    if ((int)($layout['edge_count'] ?? 0) > 0) {
        echo '<label class="topo-radius-label" for="topo-radius">Radius';
        echo '<input id="topo-radius" type="range" min="' . $minPct . '" max="100" value="100">';
        echo '</label>';
    }
    echo '</div>';
    echo '<div class="topo-scroll">';
    echo ba_topology_svg($layout, $built['pairs']);
    echo '</div>';
    if ((int)($layout['edge_count'] ?? 0) > 0) {
        ba_topology_radius_script();
    }
    if ($built['pairs'] === [] && !$anyRead) {
        echo '<p>No switch neighbors have been read.</p>';
    }
    echo '<h2>Links</h2>';
    if ($built['pairs'] === []) {
        echo '<p class="muted">No CDP link is stored yet.</p>';
    } else {
        $labels = [];
        foreach ($layout['nodes'] as $node) {
            $labels[$node['key']] = (string)$node['label'];
        }
        echo '<ul class="topo-links">';
        foreach ($built['pairs'] as $pair) {
            $left = $labels[$pair['a']] ?? 'Switch';
            $right = $labels[$pair['b']] ?? 'Switch';
            echo '<li><strong>' . h($left) . '</strong> and <strong>' . h($right) . '</strong>';
            if ($pair['platform'] !== '') {
                echo ' <span class="muted">' . h((string)$pair['platform']) . '</span>';
            }
            echo '<ul>';
            foreach ($pair['ports'] as $port) {
                echo '<li>' . h((string)$port) . '</li>';
            }
            echo '</ul></li>';
        }
        echo '</ul>';
    }
    echo '<h2>Switches</h2>';
    echo '<table class="topo-switches"><thead><tr><th>Switch</th><th>Role</th><th>Last read</th><th></th></tr></thead><tbody>';
    foreach ($switches as $switch) {
        $label = ba_topology_label($switch['hostname'], $switch['snmp_name'], $switch['ip'], 'Switch');
        $role = ba_topology_role_label(
            strtolower($switch['switch_role']) === 'core' ? 'core' : 'edge',
            !empty($switch['vrrp']),
            !empty($switch['stack'])
        );
        if ($switch['requested'] === 1) {
            $status = 'A neighbor read is waiting for the collector.';
        } else {
            $errText = ba_topology_error_text($switch['error_class']);
            if ($errText !== '') {
                $status = $errText;
            } elseif ($switch['last_success'] !== '') {
                $status = 'Last read ' . $switch['last_success'] . ' UTC';
            } else {
                $status = 'No read yet';
            }
        }
        echo '<tr><td><a href="' . h(ba_href('/device?id=' . $switch['id'])) . '">' . h($label) . '</a></td>';
        echo '<td>' . h($role) . '</td><td>' . h($status) . '</td><td>';
        if (ba_can_edit_device($user, $switch['row'])) {
            echo '<form method="post" action="' . h(ba_href('/topology')) . '">';
            echo '<input type="hidden" name="act" value="read_neighbors">';
            echo '<input type="hidden" name="id" value="' . (int)$switch['id'] . '">';
            echo '<button class="btn" type="submit">Read neighbors</button></form>';
        }
        echo '</td></tr>';
    }
    echo '</tbody></table>';
    ba_layout_end();
}
