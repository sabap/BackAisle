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
        ba_ensure_column($db, 'devices', 'switch_stack', 'INT NULL');
        ba_ensure_column($db, 'devices', 'switch_member', 'INT NULL');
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
        return;
    }
    ba_ensure_column($db, 'devices', 'switch_role', 'TEXT');
    ba_ensure_column($db, 'devices', 'switch_vrrp', 'INTEGER');
    ba_ensure_column($db, 'devices', 'switch_stack', 'INTEGER');
    ba_ensure_column($db, 'devices', 'switch_member', 'INTEGER');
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
}

/** @param list<int> $ids @return array<int,list<array<string,mixed>>> */
function ba_stack_members_map(PDO $db, array $ids): array {
    ba_ensure_topology_schema($db);
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), static fn (int $id): bool => $id > 0)));
    if ($ids === []) {
        return [];
    }
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare(
        "SELECT id, device_id, member_no, position_u, u_height FROM switch_stack_members WHERE device_id IN ($marks) ORDER BY member_no, id"
    );
    $st->execute($ids);
    $map = [];
    foreach ($st->fetchAll() ?: [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $row = array_change_key_case($row, CASE_LOWER);
        $map[(int)$row['device_id']][] = $row;
    }
    $st->closeCursor();
    return $map;
}

/** @param list<array<string,mixed>> $devices @return list<array<string,mixed>> */
function ba_attach_stack_members(PDO $db, array $devices): array {
    $ids = [];
    foreach ($devices as $device) {
        $ids[] = (int)($device['id'] ?? 0);
    }
    $map = ba_stack_members_map($db, $ids);
    foreach ($devices as $index => $device) {
        $devices[$index]['stack_members'] = $map[(int)($device['id'] ?? 0)] ?? [];
    }
    return $devices;
}

/** @return list<array<string,mixed>> */
function ba_stack_members_for_device(PDO $db, int $deviceId): array {
    $map = ba_stack_members_map($db, [$deviceId]);
    return $map[$deviceId] ?? [];
}

/**
 * Extra rack positions for a stack. The switch itself stays at its own Bottom U.
 * Returns an error sentence, or an empty string when the rows can be saved.
 *
 * @param array<string,mixed> $post
 */
function ba_stack_member_error(PDO $db, int $deviceId, string $kind, ?int $stackFlag, ?int $rackId, ?int $pos, int $uh, string $face, array $post): string {
    if ($kind !== 'switch' || $stackFlag !== 1) {
        return '';
    }
    $primaryNo = (int)($post['switch_member'] ?? 1);
    if ($primaryNo < 1 || $primaryNo > 8) {
        return 'The member number for this switch must be from 1 to 8.';
    }
    $numbers = [$primaryNo];
    $extras = [];
    $postedU = $post['stack_u'] ?? [];
    $postedH = $post['stack_h'] ?? [];
    $postedNo = $post['stack_no'] ?? [];
    if (!is_array($postedU) || !is_array($postedH) || !is_array($postedNo)) {
        return 'The stack members could not be read.';
    }
    $count = max(count($postedU), count($postedH), count($postedNo));
    for ($i = 0; $i < $count; $i++) {
        $uText = trim((string)($postedU[$i] ?? ''));
        if ($uText === '') {
            continue;
        }
        $memberU = (int)$uText;
        $memberH = (int)($postedH[$i] ?? 1);
        if ($memberH < 1) {
            $memberH = 1;
        }
        $memberNo = (int)($postedNo[$i] ?? 0);
        if ($memberNo < 1 || $memberNo > 8) {
            return 'Each stack member number must be from 1 to 8.';
        }
        if (in_array($memberNo, $numbers, true)) {
            return 'Use each stack member number once.';
        }
        $numbers[] = $memberNo;
        $extras[] = ['member_no' => $memberNo, 'position_u' => $memberU, 'u_height' => min(60, $memberH)];
    }
    if ($extras === []) {
        return '';
    }
    if ($rackId === null || $rackId < 1 || $pos === null || $pos < 1) {
        return 'Place this switch in a rack before adding the other stack members.';
    }
    $rackSt = $db->prepare('SELECT u_height FROM racks WHERE id=?');
    $rackSt->execute([$rackId]);
    $rackUnits = (int)$rackSt->fetchColumn();
    $rackSt->closeCursor();
    if ($rackUnits < 1) {
        return 'Choose a network rack before adding the other stack members.';
    }
    $spans = [['position_u' => $pos, 'u_height' => $uh, 'member_no' => $primaryNo]];
    foreach ($extras as $extra) {
        $top = $extra['position_u'] + $extra['u_height'] - 1;
        if ($extra['position_u'] < 1 || $top > $rackUnits) {
            return 'Stack member ' . $extra['member_no'] . ' does not fit this rack.';
        }
        foreach ($spans as $span) {
            if (ba_u_ranges_overlap($extra['position_u'], $extra['u_height'], (int)$span['position_u'], (int)$span['u_height'])) {
                return 'Stack member ' . $extra['member_no'] . ' overlaps member ' . $span['member_no'] . '.';
            }
        }
        $spans[] = $extra;
    }
    $occupants = function_exists('ba_rack_devices') ? ba_rack_devices($db, $rackId) : [];
    $slotFace = $face;
    foreach ($occupants as $other) {
        if ((int)($other['id'] ?? 0) === $deviceId) {
            continue;
        }
        if (!function_exists('ba_faces_overlap') || !ba_faces_overlap($slotFace, ba_device_slot_face($other))) {
            continue;
        }
        $otherSpans = [];
        if (($other['position_u'] ?? null) !== null && $other['position_u'] !== '') {
            $otherSpans[] = [(int)$other['position_u'], max(1, (int)($other['u_height'] ?? 1))];
        }
        foreach ($other['stack_members'] ?? [] as $member) {
            $otherSpans[] = [(int)$member['position_u'], max(1, (int)($member['u_height'] ?? 1))];
        }
        foreach ($extras as $extra) {
            foreach ($otherSpans as $span) {
                if (ba_u_ranges_overlap($extra['position_u'], $extra['u_height'], $span[0], $span[1])) {
                    return 'Stack member ' . $extra['member_no'] . ' overlaps another unit in the rack.';
                }
            }
        }
    }
    return '';
}

/** The device Bottom U must not land on another switch's stack member. */
function ba_member_slot_error(PDO $db, int $deviceId, int $rackId, int $pos, int $uh, string $face): string {
    if ($rackId < 1 || $pos < 1 || !function_exists('ba_rack_devices') || !function_exists('ba_faces_overlap')) {
        return '';
    }
    $occupants = ba_rack_devices($db, $rackId);
    foreach ($occupants as $other) {
        if ((int)($other['id'] ?? 0) === $deviceId) {
            continue;
        }
        if (!ba_faces_overlap($face, ba_device_slot_face($other))) {
            continue;
        }
        foreach ($other['stack_members'] ?? [] as $member) {
            if (!is_array($member)) {
                continue;
            }
            $memberU = (int)($member['position_u'] ?? 0);
            if ($memberU < 1) {
                continue;
            }
            if (ba_u_ranges_overlap($pos, $uh, $memberU, max(1, (int)($member['u_height'] ?? 1)))) {
                return 'That position overlaps stack member ' . (int)($member['member_no'] ?? 0) . '.';
            }
        }
    }
    return '';
}

/** @param array<string,mixed> $post */
function ba_store_stack_members(PDO $db, int $deviceId, string $kind, ?int $stackFlag, array $post): void {
    ba_ensure_topology_schema($db);
    $db->prepare('DELETE FROM switch_stack_members WHERE device_id=?')->execute([$deviceId]);
    if ($kind !== 'switch' || $stackFlag !== 1) {
        $db->prepare('UPDATE devices SET switch_member=? WHERE id=?')->execute([null, $deviceId]);
        return;
    }
    $primaryNo = (int)($post['switch_member'] ?? 1);
    if ($primaryNo < 1 || $primaryNo > 8) {
        $primaryNo = 1;
    }
    $db->prepare('UPDATE devices SET switch_member=? WHERE id=?')->execute([$primaryNo, $deviceId]);
    $postedU = $post['stack_u'] ?? [];
    $postedH = $post['stack_h'] ?? [];
    $postedNo = $post['stack_no'] ?? [];
    if (!is_array($postedU) || !is_array($postedH) || !is_array($postedNo)) {
        return;
    }
    $count = max(count($postedU), count($postedH), count($postedNo));
    $ins = $db->prepare('INSERT INTO switch_stack_members (device_id, member_no, position_u, u_height) VALUES (?,?,?,?)');
    for ($i = 0; $i < $count; $i++) {
        $uText = trim((string)($postedU[$i] ?? ''));
        if ($uText === '') {
            continue;
        }
        $memberH = (int)($postedH[$i] ?? 1);
        if ($memberH < 1) {
            $memberH = 1;
        }
        $ins->execute([$deviceId, (int)$postedNo[$i], (int)$uText, min(60, $memberH)]);
    }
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
    return $local . ' to ' . $remote;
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
    echo '<p class="muted">Core switches sit in the middle. Every other switch is a dot until you mark it as a core on the device. A VRRP pair sits together in the middle. A switch stack stays one switch. GigabitEthernet2/0/20 is member 2. Lines come from CDP. The moving glow is not a traffic reading. The Radius control sets how far the dots sit from the middle. The collector reads neighbors about every 30 minutes, and this read stays off the UPS poll.</p>';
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
