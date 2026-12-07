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
    $boxW = 168;
    $boxH = 64;
    $gap = 36;
    $placeRow = static function (array $row, int $y) use ($boxW, $gap): array {
        $out = [];
        $i = 0;
        foreach ($row as $node) {
            $node['x'] = 24 + $i * ($boxW + $gap);
            $node['y'] = $y;
            $out[] = $node;
            $i++;
        }
        return $out;
    };
    $coreY = 28;
    $edgeY = $cores !== [] ? 210 : 28;
    $placed = array_merge($placeRow($cores, $coreY), $placeRow($edges, $edgeY));
    $count = max(count($cores), count($edges), 1);
    $width = 48 + ($count * $boxW) + (($count - 1) * $gap);
    $height = ($cores !== [] && $edges !== []) ? 320 : 140;
    return [
        'nodes' => $placed,
        'width' => $width,
        'height' => $height,
        'box_w' => $boxW,
        'box_h' => $boxH,
    ];
}

function ba_topology_clip(string $label): string {
    if (strlen($label) <= 18) {
        return $label;
    }
    return substr($label, 0, 17) . '...';
}

/** @param array<string,mixed> $layout @param array<int,array<string,mixed>> $pairs */
function ba_topology_svg(array $layout, array $pairs): string {
    $byKey = [];
    foreach ($layout['nodes'] as $node) {
        $byKey[$node['key']] = $node;
    }
    $boxW = (int)$layout['box_w'];
    $boxH = (int)$layout['box_h'];
    $svgW = (int)$layout['width'];
    $svgH = (int)$layout['height'];
    $html = '<svg class="topo-map" width="' . $svgW . '" height="' . $svgH . '" style="width:' . $svgW . 'px;height:' . $svgH . 'px;max-width:none" viewBox="0 0 ' . $svgW . ' ' . $svgH . '" role="img" aria-label="Switch topology">';
    foreach ($pairs as $pair) {
        $a = $byKey[$pair['a']] ?? null;
        $b = $byKey[$pair['b']] ?? null;
        if ($a === null || $b === null) {
            continue;
        }
        $x1 = (int)$a['x'] + (int)($boxW / 2);
        $y1 = (int)$a['y'] + (int)($boxH / 2);
        $x2 = (int)$b['x'] + (int)($boxW / 2);
        $y2 = (int)$b['y'] + (int)($boxH / 2);
        if ((int)$a['y'] === (int)$b['y']) {
            $bend = (($a['role'] ?? '') === 'core' && ($b['role'] ?? '') === 'core') ? -52 : 52;
            $cx = (int)(($x1 + $x2) / 2);
            $cy = (int)(($y1 + $y2) / 2) + $bend;
            $html .= '<path class="topo-line" d="M' . $x1 . ' ' . $y1 . ' Q ' . $cx . ' ' . $cy . ' ' . $x2 . ' ' . $y2 . '"></path>';
        } else {
            $html .= '<path class="topo-line" d="M' . $x1 . ' ' . $y1 . ' L ' . $x2 . ' ' . $y2 . '"></path>';
        }
    }
    foreach ($layout['nodes'] as $node) {
        $x = (int)$node['x'];
        $y = (int)$node['y'];
        $cls = !empty($node['stub']) ? 'topo-node topo-stub' : 'topo-node' . (($node['role'] ?? '') === 'core' ? ' topo-core' : '');
        $role = ba_topology_role_label(
            (string)($node['role'] ?? ''),
            !empty($node['vrrp']),
            !empty($node['stack']),
            !empty($node['stub'])
        );
        $label = ba_topology_clip((string)$node['label']);
        $html .= '<g class="topo-box">';
        $html .= '<title>' . h((string)$node['label']) . '</title>';
        $html .= '<rect class="' . $cls . '" x="' . $x . '" y="' . $y . '" width="' . $boxW . '" height="' . $boxH . '" rx="8"></rect>';
        $html .= '<text class="topo-label" x="' . ($x + 12) . '" y="' . ($y + 28) . '">' . h($label) . '</text>';
        $html .= '<text class="topo-role" x="' . ($x + 12) . '" y="' . ($y + 48) . '">' . h($role) . '</text>';
        $html .= '</g>';
    }
    $html .= '</svg>';
    return $html;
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
    echo '<p class="muted">Core switches sit on the top row. Every other switch is an edge until you mark it as a core on the device. A VRRP pair sits together at the left of its row. A switch stack stays one switch. GigabitEthernet2/0/20 is member 2. Lines come from CDP. The collector reads neighbors about every 30 minutes, and this read stays off the UPS poll.</p>';
    if ($switches === []) {
        echo '<p>No switches are marked for this map.</p>';
        ba_layout_end();
        return;
    }
    echo '<div class="topo-scroll">';
    echo ba_topology_svg($layout, $built['pairs']);
    echo '</div>';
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
