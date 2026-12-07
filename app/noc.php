<?php
declare(strict_types=1);

/** Public IDF carousel for a wall display. No login. An optional token keeps the link private. */

function ba_noc_settings(PDO $db): array
{
    $sec = (int)ba_setting($db, 'noc_rotate_sec', '70');
    if ($sec < 15) {
        $sec = 15;
    }
    if ($sec > 240) {
        $sec = 240;
    }
    return [
        'rotate_sec' => $sec,
        'tilt_pct' => max(0, min(100, (int)ba_setting($db, 'noc_tilt_pct', '30'))),
        'zoom_pct' => max(0, min(100, (int)ba_setting($db, 'noc_zoom_pct', '64'))),
        'auto_rotate' => ba_setting($db, 'noc_auto_rotate', '1') !== '0',
        'token' => trim(ba_setting($db, 'noc_access_token', '')),
    ];
}

function ba_noc_save(PDO $db): void
{
    $sec = (int)($_POST['noc_rotate_sec'] ?? 70);
    if ($sec < 15) {
        $sec = 15;
    }
    if ($sec > 240) {
        $sec = 240;
    }
    $tilt = max(0, min(100, (int)($_POST['noc_tilt_pct'] ?? 30)));
    $zoom = max(0, min(100, (int)($_POST['noc_zoom_pct'] ?? 64)));
    if (!empty($_POST['noc_token_regenerate'])) {
        $token = bin2hex(random_bytes(16));
    } else {
        $token = trim((string)($_POST['noc_access_token'] ?? ''));
        if (preg_match('/[\x00-\x1F]/', $token) || strlen($token) > 128) {
            throw new RuntimeException('The display token is not valid.');
        }
    }
    ba_set_setting($db, 'noc_rotate_sec', (string)$sec);
    ba_set_setting($db, 'noc_tilt_pct', (string)$tilt);
    ba_set_setting($db, 'noc_zoom_pct', (string)$zoom);
    ba_set_setting($db, 'noc_auto_rotate', isset($_POST['noc_auto_rotate']) ? '1' : '0');
    ba_set_setting($db, 'noc_access_token', $token);
    ba_audit(
        $db,
        'noc_save',
        'settings',
        null,
        'rotate=' . $sec . ' tilt=' . $tilt . ' zoom=' . $zoom . ' token=' . ($token !== '' ? 'set' : 'empty')
    );
}

function ba_noc_absolute_url(string $token): string
{
    $https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (string)($_SERVER['SERVER_PORT'] ?? '') === '443';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'localhost');
    if (!preg_match('/^[A-Za-z0-9._:-]{1,253}$/', $host)) {
        $host = 'localhost';
    }
    $path = ba_href('/noc');
    if ($token !== '') {
        $path .= (str_contains($path, '?') ? '&' : '?') . 'token=' . rawurlencode($token);
    }
    return ($https ? 'https' : 'http') . '://' . $host . $path;
}

function ba_noc_token_ok(PDO $db): bool
{
    $need = ba_noc_settings($db)['token'];
    if ($need === '') {
        return true;
    }
    $got = (string)($_GET['token'] ?? $_SERVER['HTTP_X_NOC_TOKEN'] ?? '');
    return $got !== '' && hash_equals($need, $got);
}

function ba_noc_deny(bool $json): void
{
    http_response_code(403);
    if ($json) {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'This display link is not valid.']);
        return;
    }
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>NOC</title></head>';
    echo '<body style="margin:0;background:#05080f;color:#e2e8f0;font-family:Segoe UI,sans-serif;padding:2.5rem">';
    echo '<h1>This display link is not valid.</h1>';
    echo '<p>Open the address from Admin, NOC wall.</p></body></html>';
}

/** @return array{idfs:list<array<string,mixed>>,power:list<array<string,mixed>>,temp:list<array<string,mixed>>,humid:list<array<string,mixed>>} */
function ba_noc_scene(PDO $db, bool $withHtml): array
{
    $settings = ba_noc_settings($db);
    $series = ba_dashboard_series($db, false);
    $racks = [];
    $st = $db->query('SELECT * FROM racks ORDER BY sort_order, name, id');
    if ($st !== false) {
        foreach ($st->fetchAll() ?: [] as $row) {
            if (is_array($row)) {
                $racks[] = array_change_key_case($row, CASE_LOWER);
            }
        }
        $st->closeCursor();
    }
    $racksById = [];
    $racksByGroup = [];
    foreach ($racks as $rack) {
        $rid = (int)($rack['id'] ?? 0);
        $gid = (int)($rack['group_id'] ?? 0);
        if ($rid < 1 || $gid < 1) {
            continue;
        }
        $racksById[$rid] = $rack;
        $racksByGroup[$gid][] = $rack;
    }
    $devices = ba_diag_call('latest_sample', static function () use ($db) {
        $sql = ba_latest_join() . " WHERE (d.decommissioned_at IS NULL OR d.decommissioned_at='')";
        $q = $db->query($sql);
        $found = $q !== false ? ($q->fetchAll() ?: []) : [];
        if ($q !== false) {
            $q->closeCursor();
        }
        $out = [];
        foreach ($found as $row) {
            if (is_array($row)) {
                $out[] = ba_row_lower($row);
            }
        }
        return $out;
    });
    $pics = [];
    $pq = $db->query(
        "SELECT d.id, t.front_picture AS tpl_front, t.rear_picture AS tpl_rear
         FROM devices d
         LEFT JOIN device_templates t ON t.id = d.template_id
         WHERE (d.decommissioned_at IS NULL OR d.decommissioned_at='')"
    );
    if ($pq !== false) {
        foreach ($pq->fetchAll() ?: [] as $row) {
            if (!is_array($row)) {
                continue;
            }
            $row = array_change_key_case($row, CASE_LOWER);
            $pics[(int)$row['id']] = $row;
        }
        $pq->closeCursor();
    }
    $alerts = [];
    $aq = $db->query(
        "SELECT d.id AS device_id, d.group_id, d.rack_id, a.severity
         FROM alerts a
         INNER JOIN devices d ON d.id = a.device_id
         WHERE a.status IN ('open','acked')
           AND (d.decommissioned_at IS NULL OR d.decommissioned_at='')"
    );
    if ($aq !== false) {
        foreach ($aq->fetchAll() ?: [] as $row) {
            if (is_array($row)) {
                $alerts[] = array_change_key_case($row, CASE_LOWER);
            }
        }
        $aq->closeCursor();
    }
    $groups = ba_groups($db);
    $byId = [];
    foreach ($groups as $g) {
        $byId[(int)$g['id']] = $g;
    }
    if (function_exists('ba_attach_stack_members')) {
        $devices = ba_attach_stack_members($db, $devices);
    }
    $byGroup = [];
    foreach ($devices as $device) {
        $rackId = (int)($device['rack_id'] ?? 0);
        $gid = $rackId > 0 && isset($racksById[$rackId])
            ? (int)($racksById[$rackId]['group_id'] ?? 0)
            : (int)($device['group_id'] ?? 0);
        if ($gid < 1) {
            continue;
        }
        $id = (int)($device['id'] ?? 0);
        if ($id > 0 && isset($pics[$id])) {
            $device['tpl_front'] = $pics[$id]['tpl_front'] ?? '';
            $device['tpl_rear'] = $pics[$id]['tpl_rear'] ?? '';
        }
        if (!isset($device['sensor_present']) && isset($device['sample_sensor'])) {
            $device['sensor_present'] = $device['sample_sensor'];
        }
        $byGroup[$gid][] = $device;
    }
    $alarmByGroup = [];
    foreach ($alerts as $alert) {
        $rackId = (int)($alert['rack_id'] ?? 0);
        $gid = $rackId > 0 && isset($racksById[$rackId])
            ? (int)($racksById[$rackId]['group_id'] ?? 0)
            : (int)($alert['group_id'] ?? 0);
        if ($gid < 1) {
            continue;
        }
        $sev = strtolower(trim((string)($alert['severity'] ?? '')));
        $level = '';
        if ($sev === 'crit' || $sev === 'critical') {
            $level = 'crit';
        } elseif ($sev === 'warn' || $sev === 'warning') {
            $level = 'warn';
        }
        if ($level === '') {
            continue;
        }
        if ($level === 'crit' || ($alarmByGroup[$gid] ?? '') !== 'crit') {
            $alarmByGroup[$gid] = $level;
        }
    }
    $gidSet = [];
    foreach (array_keys($racksByGroup) as $gid) {
        $gidSet[(int)$gid] = true;
    }
    foreach (array_keys($byGroup) as $gid) {
        $gidSet[(int)$gid] = true;
    }
    $idfs = [];
    foreach (array_keys($gidSet) as $gid) {
        $groupRacks = $racksByGroup[$gid] ?? [];
        $name = trim((string)($byId[$gid]['name'] ?? ''));
        if ($name === '') {
            $name = 'IDF';
        }
        $path = ba_group_path_from_map($byId, (int)$gid);
        $temp = null;
        $tempTs = '';
        foreach ($byGroup[$gid] ?? [] as $device) {
            $reading = ba_climate_temp($device);
            if ($reading === null) {
                continue;
            }
            $ts = trim((string)($device['sample_ts'] ?? ''));
            if ($temp === null || $ts >= $tempTs) {
                $temp = $reading;
                $tempTs = $ts;
            }
        }
        $units = 0;
        foreach ($byGroup[$gid] ?? [] as $device) {
            if ((int)($device['rack_id'] ?? 0) > 0) {
                $units++;
            }
        }
        $card = [
            'id' => (int)$gid,
            'name' => $name,
            'path' => ($path !== '' && $path !== '—' && $path !== $name) ? $path : '',
            'temp' => $temp === null ? '' : ba_fmt($temp, '°F'),
            'alarm' => $alarmByGroup[$gid] ?? 'ok',
            'racks' => count($groupRacks),
            'units' => $units,
        ];
        if ($withHtml && $groupRacks) {
            $devs = $byGroup[$gid] ?? [];
            $byRack = [];
            foreach ($devs as $device) {
                $rackId = (int)($device['rack_id'] ?? 0);
                if ($rackId > 0) {
                    $byRack[$rackId][] = $device;
                }
            }
            ob_start();
            echo '<div class="idf-row-strip noc-strip">';
            foreach ($groupRacks as $rack) {
                $rid = (int)($rack['id'] ?? 0);
                echo '<div class="idf-row-cab noc-cab">';
                if (count($groupRacks) > 1) {
                    echo '<div class="noc-rack-name">' . h((string)($rack['name'] ?? 'Rack')) . '</div>';
                }
                ba_render_elevation($rack, $byRack[$rid] ?? [], 'front', true, false, 0, false);
                echo '</div>';
            }
            echo '</div>';
            $card['html'] = (string)ob_get_clean();
        } elseif ($withHtml) {
            $card['html'] = '<p class="noc-unplaced">No racks in this closet.</p>';
        }
        $idfs[] = $card;
    }
    usort($idfs, static function (array $a, array $b): int {
        return strcasecmp((string)$a['name'], (string)$b['name']);
    });
    return [
        'settings' => $settings,
        'idfs' => $idfs,
        'alerts' => ba_noc_recent_alerts($db, $racksById, $byId),
        'power' => $series['power'],
        'temp' => $series['temp'],
        'humid' => $series['humid'],
    ];
}

/** @param array<int,array<string,mixed>> $racksById @param array<int,array<string,mixed>> $byId @return list<array<string,mixed>> */
function ba_noc_recent_alerts(PDO $db, array $racksById, array $byId): array
{
    $cutoff = gmdate('Y-m-d H:i:s', time() - 120);
    $sql = "SELECT a.id, a.code, a.severity, a.status, a.message, a.opened_at, a.cleared_at,
                   d.group_id, d.rack_id, d.idf_closet
            FROM alerts a
            INNER JOIN devices d ON d.id = a.device_id
            WHERE (d.decommissioned_at IS NULL OR d.decommissioned_at='')
              AND (
                a.status IN ('open','acked')
                OR (a.status = 'cleared' AND a.cleared_at >= ?)
              )
            ORDER BY a.id DESC
            LIMIT 10";
    $st = $db->prepare($sql);
    if ($st === false) {
        return [];
    }
    $st->execute([$cutoff]);
    $rows = $st->fetchAll() ?: [];
    $st->closeCursor();
    $out = [];
    foreach ($rows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $row = array_change_key_case($row, CASE_LOWER);
        $sev = strtolower(trim((string)($row['severity'] ?? '')));
        if ($sev === 'critical') {
            $sev = 'crit';
        } elseif ($sev === 'warning') {
            $sev = 'warn';
        } elseif ($sev !== 'crit' && $sev !== 'warn') {
            $sev = 'info';
        }
        $status = strtolower(trim((string)($row['status'] ?? '')));
        if ($status !== 'open' && $status !== 'acked' && $status !== 'cleared') {
            $status = 'open';
        }
        $cleared = $status === 'cleared';
        $rackId = (int)($row['rack_id'] ?? 0);
        $gid = $rackId > 0 && isset($racksById[$rackId])
            ? (int)($racksById[$rackId]['group_id'] ?? 0)
            : (int)($row['group_id'] ?? 0);
        $title = trim((string)($byId[$gid]['name'] ?? ''));
        if ($title === '') {
            $title = trim((string)($row['idf_closet'] ?? ''));
        }
        if ($title === '') {
            $title = 'Alert';
        }
        $message = trim((string)preg_replace('/\s+/', ' ', (string)($row['message'] ?? '')));
        if (strlen($message) > 180) {
            $message = substr($message, 0, 180);
        }
        $out[] = [
            'id' => (int)($row['id'] ?? 0),
            'severity' => $sev,
            'status' => $status,
            'label' => $cleared ? 'Cleared' : ($status === 'acked' ? 'Acked' : 'Active'),
            'cleared' => $cleared,
            'title' => $title,
            'message' => $message,
            'opened' => trim((string)($row['opened_at'] ?? '')),
            'cleared_at' => trim((string)($row['cleared_at'] ?? '')),
        ];
    }
    return $out;
}

function ba_noc_public_payload(array $scene): array
{
    $settings = $scene['settings'];
    unset($settings['token']);
    $idfs = [];
    foreach ($scene['idfs'] as $idf) {
        $idfs[] = [
            'id' => (int)$idf['id'],
            'temp' => (string)$idf['temp'],
            'alarm' => (string)$idf['alarm'],
            'racks' => (int)$idf['racks'],
            'units' => (int)($idf['units'] ?? 0),
        ];
    }
    return [
        'ok' => true,
        'auto_rotate' => (bool)$settings['auto_rotate'],
        'rotate_sec' => (int)$settings['rotate_sec'],
        'tilt_pct' => (int)$settings['tilt_pct'],
        'zoom_pct' => (int)$settings['zoom_pct'],
        'idfs' => $idfs,
        'alerts' => $scene['alerts'] ?? [],
        'power' => $scene['power'],
        'temp' => $scene['temp'],
        'humid' => $scene['humid'],
    ];
}

function ba_noc_release_session(): void
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
}

function ba_noc_public_headers(): void
{
    header('Cache-Control: no-store, no-cache, must-revalidate');
    header('Pragma: no-cache');
    header('X-Robots-Tag: noindex, nofollow');
}

function page_api_noc(PDO $db): void
{
    ba_noc_release_session();
    ba_noc_public_headers();
    if (!ba_noc_token_ok($db)) {
        ba_noc_deny(true);
        return;
    }
    header('Content-Type: application/json; charset=utf-8');
    try {
        echo json_encode(ba_noc_public_payload(ba_noc_scene($db, false)));
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'error' => 'The NOC wall could not read the closets.']);
    }
}

function page_noc(PDO $db): void
{
    ba_noc_release_session();
    ba_noc_public_headers();
    if (!ba_noc_token_ok($db)) {
        ba_noc_deny(false);
        return;
    }
    try {
        $scene = ba_noc_scene($db, true);
    } catch (Throwable $e) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><title>NOC</title></head>';
        echo '<body style="margin:0;background:#05080f;color:#e2e8f0;font-family:Segoe UI,sans-serif;padding:2.5rem">';
        echo '<h1>The NOC wall could not read the closets.</h1></body></html>';
        return;
    }
    $settings = $scene['settings'];
    $token = (string)($_GET['token'] ?? '');
    $api = ba_href('/api/noc');
    if ($settings['token'] !== '' && $token !== '') {
        $api .= '?token=' . rawurlencode($token);
    }
    $boot = ba_noc_public_payload($scene);
    $org = trim((string)(ba_config()['org_name'] ?? ''));
    if ($org === '') {
        $org = 'BackAisle';
    }
    $version = function_exists('ba_version') ? ba_version() : '';
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">';
    echo '<meta name="viewport" content="width=device-width, initial-scale=1">';
    echo '<meta name="robots" content="noindex,nofollow">';
    echo '<title>' . h($org) . ' NOC</title>';
    echo '<link rel="icon" href="/assets/logo.svg?v=aisle1" type="image/svg+xml">';
    echo '<meta name="theme-color" content="#05080f">';
    echo '<link rel="stylesheet" href="/assets/app.css?v=layout23">';
    echo '<link rel="stylesheet" href="/assets/noc.css?v=noc9">';
    echo '</head><body class="noc-wall">';
    echo '<header class="noc-top"><div><h1>' . h($org) . ' <span>NOC</span></h1>';
    echo '<p>IDF carousel</p></div><div class="noc-clock" id="nocClock">—</div></header>';
    echo '<main class="noc-stage"><div class="noc-view" id="nocStage">';
    if (!$scene['idfs']) {
        echo '<p class="noc-empty">No IDFs with racks yet.</p>';
    } else {
        echo '<div class="noc-ring" id="nocRing">';
        $i = 0;
        foreach ($scene['idfs'] as $idf) {
            $alarm = (string)$idf['alarm'];
            if ($alarm !== 'warn' && $alarm !== 'crit') {
                $alarm = 'ok';
            }
            echo '<div class="noc-slot alarm-' . h($alarm) . '" data-idf="' . (int)$idf['id'] . '" data-racks="' . (int)$idf['racks'] . '" data-units="' . (int)$idf['units'] . '" style="--i:' . $i . '">';
            echo '<article class="noc-plate">';
            echo '<div class="noc-head"><div class="noc-temp" data-temp>' . h((string)$idf['temp'] !== '' ? (string)$idf['temp'] : 'No reading') . '</div>';
            echo '<h2>' . h((string)$idf['name']) . '</h2>';
            if ((string)$idf['path'] !== '') {
                echo '<p class="noc-path">' . h((string)$idf['path']) . '</p>';
            }
            echo '</div><div class="noc-racks">' . (string)($idf['html'] ?? '') . '</div></article></div>';
            $i++;
        }
        echo '</div>';
    }
    echo '</div>';
    echo '<aside class="noc-alerts" id="nocAlerts" aria-label="Recent alerts" hidden>';
    echo '<div class="noc-alerts-head"><span>Alerts</span><b id="nocAlertsCount"></b></div>';
    echo '<div class="noc-alerts-list" id="nocAlertsList"></div></aside>';
    echo '</main>';
    echo '<section class="noc-graphs" aria-label="Dashboard graphs">';
    echo '<div class="noc-graph"><h3>Power</h3><canvas id="noc-power"></canvas></div>';
    echo '<div class="noc-graph"><h3>Temperature</h3><canvas id="noc-temp"></canvas></div>';
    echo '<div class="noc-graph"><h3>Humidity</h3><canvas id="noc-rh"></canvas></div>';
    echo '</section>';
    echo '<footer class="noc-foot"><span id="nocStatus">Live</span><span id="nocUpdated">Last update: —</span>';
    echo '<span>BackAisle' . ($version !== '' ? ' v' . h($version) : '') . '</span></footer>';
    echo '<script>window.BackAisleNoc=' . json_encode([
        'apiUrl' => $api,
        'pollMs' => 20000,
        'autoRotate' => (bool)$boot['auto_rotate'],
        'rotateSec' => (int)$boot['rotate_sec'],
        'tiltPct' => (int)$boot['tilt_pct'],
        'zoomPct' => (int)$boot['zoom_pct'],
        'idfs' => $boot['idfs'],
        'power' => $boot['power'],
        'temp' => $boot['temp'],
        'humid' => $boot['humid'],
        'alerts' => $boot['alerts'],
    ], JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) . ';</script>';
    echo '<script src="/assets/noc.js?v=noc14"></script></body></html>';
}
