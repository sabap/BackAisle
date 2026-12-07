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

function ba_topology_port_text(array $link): string {
    $local = trim((string)($link['local_port'] ?? ''));
    if ($local === '') {
        $ifindex = (int)($link['local_ifindex'] ?? 0);
        $local = $ifindex > 0 ? ('if ' . $ifindex) : 'local';
    }
    $remote = trim((string)($link['neighbor_port'] ?? ''));
    if ($remote === '') {
        $remote = 'remote';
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
        $port = ba_topology_port_text($link);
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
    $html = '<svg class="topo-map" width="' . (int)$layout['width'] . '" height="' . (int)$layout['height'] . '" viewBox="0 0 ' . (int)$layout['width'] . ' ' . (int)$layout['height'] . '" role="img" aria-label="Switch topology">';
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
        $role = !empty($node['stub']) ? 'Not in inventory' : (($node['role'] ?? '') === 'core' ? 'Core' : 'Edge');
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
    $sql = "SELECT d.id, d.hostname, d.snmp_name, d.ip, d.switch_role, d.department_id,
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
    echo '<p class="muted">Core switches sit on the top row. Every other switch is an edge until you mark it as a core on the device. Lines come from CDP. The collector reads neighbors about every 30 minutes, and this read stays off the UPS poll.</p>';
    if ($switches === []) {
        echo '<p>No switches are marked for this map.</p>';
        ba_layout_end();
        return;
    }
    echo ba_topology_svg($layout, $built['pairs']);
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
        $role = strtolower($switch['switch_role']) === 'core' ? 'Core' : 'Edge';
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
