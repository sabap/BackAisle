<?php
declare(strict_types=1);

function ba_latest_join(): string
{
    return ba_latest_join_sql(ba_db_driver());
}

/** SQLite keeps the correlated lookup. SQL Server uses OUTER APPLY so it can seek. */
function ba_latest_join_sql(string $driver): string
{
    $select = <<<SQL
SELECT d.*, p.comm_state, p.last_success, p.last_attempt, p.consecutive_failures, p.last_error, p.last_trap,
      s.output_status, s.battery_status, s.capacity_pct, s.runtime_min, s.load_pct, s.input_voltage, s.output_voltage,
      s.temp_f, s.humidity_pct, s.on_battery, s.sensor_present AS sample_sensor, s.ts AS sample_ts, s.power_w,
      c.temp_f AS climate_temp, c.humidity_pct AS climate_hum, c.sensor_present AS climate_sensor,
      g.name AS group_name, g.id AS gid
SQL;
    if ($driver === 'sqlsrv') {
        return $select . "\n" . <<<SQL
      FROM devices d
      LEFT JOIN groups g ON g.id = d.group_id
      LEFT JOIN poll_state p ON p.device_id = d.id
      OUTER APPLY (
        SELECT TOP 1 output_status, battery_status, capacity_pct, runtime_min, load_pct, input_voltage, output_voltage,
               temp_f, humidity_pct, on_battery, sensor_present, ts, power_w
        FROM samples
        WHERE device_id = d.id
        ORDER BY ts DESC
      ) s
      OUTER APPLY (
        SELECT TOP 1 temp_f, humidity_pct, sensor_present
        FROM samples
        WHERE device_id = d.id AND temp_f IS NOT NULL
        ORDER BY ts DESC
      ) c
SQL;
    }
    return $select . "\n" . <<<SQL
      FROM devices d
      LEFT JOIN groups g ON g.id = d.group_id
      LEFT JOIN poll_state p ON p.device_id = d.id
      LEFT JOIN samples s ON s.id = (
        SELECT id FROM samples WHERE device_id = d.id ORDER BY ts DESC LIMIT 1
      )
      LEFT JOIN samples c ON c.id = (
        SELECT id FROM samples WHERE device_id = d.id AND temp_f IS NOT NULL ORDER BY ts DESC LIMIT 1
      )
SQL;
}

function page_login(PDO $db): void {
    $err = '';
    $postedUser = '';
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $postedUser = trim($_POST['username'] ?? '');
        $p = $_POST['password'] ?? '';
        if (ba_login($db, $postedUser, $p)) {
            header('Location: /home.php');
            exit;
        }
        $err = 'Invalid username or password.';
    }
    $ldapOn = false;
    if (function_exists('ba_ldap_cfg')) {
        try {
            $ldapOn = !empty(ba_ldap_cfg($db)['enabled']);
        } catch (Throwable $e) {
            $ldapOn = false;
        }
    }
    ?>
<!doctype html>
<html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Sign in · BackAisle</title>
<link rel="icon" href="/assets/logo.svg?v=aisle1" type="image/svg+xml">
<link rel="icon" href="/assets/favicon-32.png?v=aisle1" type="image/png" sizes="32x32">
<link rel="apple-touch-icon" href="/assets/apple-touch-icon.png?v=aisle1">
<link rel="stylesheet" href="/assets/app.css?v=layout6"></head>
<body class="login-page">
<div class="login-card">
  <div class="login-brand">
    <img src="/assets/logo.svg?v=aisle1" width="64" height="64" alt="">
    <h1>BackAisle <small title="IDF Management">IDFM</small></h1>
  </div>
  <p class="subtitle">The aisle behind the racks.</p>
  <?php if ($err): ?><div class="flash err"><?= h($err) ?></div><?php endif; ?>
  <form method="post" class="stack" autocomplete="on">
    <label for="username">Username</label>
    <input id="username" name="username" autofocus autocomplete="username" value="<?= h($postedUser) ?>">
    <label for="password">Password</label>
    <input id="password" type="password" name="password" autocomplete="current-password">
    <button type="submit">Sign in</button>
  </form>
  <?php if ($ldapOn): ?><p class="login-note muted">Directory accounts sign in on this form.</p><?php endif; ?>
</div>
</body></html>
    <?php
}

function ba_cls_rank(string $cls): int {
    return ['st-batt' => 4, 'st-down' => 3, 'st-hot' => 2, 'st-warn' => 1, 'st-ok' => 0][$cls] ?? 0;
}

function ba_idf_summaries(PDO $db): array {
    $rows = ba_diag_call('latest_sample', static function () use ($db) {
        $st = $db->query(ba_latest_join() . ' WHERE '.ba_ups_only_sql());
        $rows = $st->fetchAll();
        $st->closeCursor();
        return $rows;
    });
    $by = [];
    $bump = static function (array &$slot, array $r) {
        $slot['ups']++;
        $cls = ba_worst($r);
        if ($cls === 'st-batt') $slot['batt']++;
        elseif ($cls === 'st-down') $slot['down']++;
        elseif ($cls === 'st-hot') $slot['hot']++;
        elseif ($cls === 'st-ok') $slot['ok']++;
        if (ba_cls_rank($cls) > ba_cls_rank($slot['worst'])) $slot['worst'] = $cls;
        $temp = ba_climate_temp($r);
        $hum = ba_climate_hum($r);
        if ($temp !== null && $temp !== '' && (float)$temp != 0.0) $slot['temps'][] = (float)$temp;
        if ($hum !== null && $hum !== '' && (float)$hum != 0.0) $slot['rhs'][] = (float)$hum;
        $pw = $r['power_w'] ?? null;
        if ($pw === null && $r['load_pct'] !== null) $pw = (float)$r['load_pct'] * 20.0;
        if ($pw !== null && $pw !== '') $slot['powers'][] = (float)$pw;
    };
    $blank = static function (int $gid, string $name, string $building, string $closet): array {
        return [
            'group_id' => $gid ?: null,
            'name' => $name,
            'building' => $building,
            'idf_closet' => $closet,
            'path' => '',
            'ups' => 0, 'ok' => 0, 'batt' => 0, 'down' => 0, 'hot' => 0,
            'racks' => 0, 'temps' => [], 'rhs' => [], 'powers' => [],
            'worst' => 'st-ok',
        ];
    };
    foreach ($rows as $r) {
        $gid = (int)($r['group_id'] ?? 0);
        $key = $gid ? 'g'.$gid : 'x:'.($r['building'] ?? '').'/'.($r['idf_closet'] ?? '');
        if (!isset($by[$key])) {
            $by[$key] = $blank($gid, (string)($r['group_name'] ?: ($r['idf_closet'] ?: 'Ungrouped')), (string)($r['building'] ?? ''), (string)($r['idf_closet'] ?? ''));
        }
        $bump($by[$key], $r);
    }
    $rackCounts = $db->query(
        'SELECT r.group_id, COUNT(*) AS n, MAX(g.name) AS name
         FROM racks r
         LEFT JOIN groups g ON g.id = r.group_id
         GROUP BY r.group_id'
    )->fetchAll();
    foreach ($rackCounts as $rk) {
        $gid = (int)$rk['group_id'];
        $key = 'g'.$gid;
        if (!isset($by[$key])) {
            $name = (string)($rk['name'] ?: 'Closet');
            $by[$key] = $blank($gid, $name, '', $name);
        }
        $by[$key]['racks'] = (int)$rk['n'];
    }
    $byId = [];
    foreach (ba_groups($db) as $g) {
        $byId[(int)$g['id']] = $g;
    }
    foreach ($by as &$slot) {
        $slot['path'] = $slot['group_id']
            ? ba_group_path_from_map($byId, (int)$slot['group_id'])
            : trim($slot['building'].' / '.$slot['idf_closet'], ' /');
        $slot['temp'] = $slot['temps'] ? array_sum($slot['temps']) / count($slot['temps']) : null;
        $slot['rh'] = $slot['rhs'] ? array_sum($slot['rhs']) / count($slot['rhs']) : null;
        $slot['power'] = $slot['powers'] ? array_sum($slot['powers']) : null;
        unset($slot['temps'], $slot['rhs'], $slot['powers']);
    }
    unset($slot);
    $list = array_values($by);
    usort($list, static function ($a, $b) {
        $d = ba_cls_rank($b['worst']) <=> ba_cls_rank($a['worst']);
        if ($d !== 0) return $d;
        return strcasecmp((string)$a['path'], (string)$b['path']);
    });
    return $list;
}

function page_dashboard(PDO $db): void {
    if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST' && ($_POST['act'] ?? '') === 'tech_mode') {
        ba_tech_set(($_POST['on'] ?? '') === '1');
        header('Location: ' . ba_safe_next((string)($_POST['next'] ?? '')));
        exit;
    }
    $q = trim($_GET['q'] ?? '');
    try {
        $idfs = ba_idf_summaries($db);
    } catch (Throwable $e) {
        @file_put_contents(BA_ROOT . '\\logs\\php-error.log', date('c') . ' dashboard idfs ' . $e->getMessage() . ' @ ' . $e->getFile() . ':' . $e->getLine() . "\n", FILE_APPEND);
        $idfs = [];
    }
    if ($q !== '') {
        $ql = strtolower($q);
        $idfs = array_values(array_filter($idfs, static function ($row) use ($ql) {
            $hay = strtolower($row['path'].' '.$row['name'].' '.$row['building'].' '.$row['idf_closet']);
            return str_contains($hay, $ql);
        }));
    }
    $open = 0;
    try {
        $open = (int)$db->query("SELECT COUNT(*) FROM alerts WHERE status='open'")->fetchColumn();
    } catch (Throwable $e) {
        $open = 0;
    }
    $nUps = 0; $ok = 0; $batt = 0; $hot = 0; $down = 0; $nRacks = 0;
    foreach ($idfs as $row) {
        $nUps += $row['ups'];
        $ok += $row['ok'];
        $batt += $row['batt'];
        $hot += $row['hot'];
        $down += $row['down'];
        $nRacks += $row['racks'];
    }
    ba_layout_start('Dashboard', 'dash');
    ?>
    <div class="dash-hero">
      <div>
        <h1>Campus IDFs</h1>
        <p class="muted">Power and climate across closets. Click an IDF to open its racks.</p>
      </div>
      <?php ba_tech_toggle(false); ?>
    </div>
    <div class="kpis dash-kpis">
      <div class="kpi"><span>IDFs</span><b><?= count($idfs) ?></b></div>
      <div class="kpi"><span>Racks</span><b><?= $nRacks ?></b></div>
      <div class="kpi"><span>UPS</span><b><?= $nUps ?></b></div>
      <div class="kpi ok"><span>Online</span><b><?= $ok ?></b></div>
      <div class="kpi crit"><span>On battery</span><b><?= $batt ?></b></div>
      <div class="kpi warn"><span>Hot closets</span><b><?= $hot ?></b></div>
      <div class="kpi crit"><span>Unreachable</span><b><?= $down ?></b></div>
      <div class="kpi warn"><span>Open alerts</span><b><?= $open ?></b></div>
    </div>
    <div class="dash-charts dash-charts-3">
      <section class="ucard dash-chart-card">
        <div class="ucard-head"><h3>Average power</h3><span class="muted">Watts · last days</span></div>
        <div class="ucard-body"><canvas id="dash-power" height="220"></canvas></div>
      </section>
      <section class="ucard dash-chart-card">
        <div class="ucard-head"><h3>Average temperature</h3><span class="muted">°F · closet sensors</span></div>
        <div class="ucard-body"><canvas id="dash-temp" height="220"></canvas></div>
      </section>
      <section class="ucard dash-chart-card">
        <div class="ucard-head"><h3>Average humidity</h3><span class="muted">% RH</span></div>
        <div class="ucard-body"><canvas id="dash-rh" height="220"></canvas></div>
      </section>
    </div>
    <div class="dash-charts">
      <section class="ucard">
        <div class="ucard-head"><h3>Hottest IDFs</h3></div>
        <div class="ucard-body" id="dash-hot"></div>
      </section>
      <section class="ucard">
        <div class="ucard-head"><h3>Highest power IDFs</h3></div>
        <div class="ucard-body" id="dash-pwr"></div>
      </section>
    </div>
    <section class="ucard">
      <div class="ucard-head">
        <h3>IDFs</h3>
        <form class="filters" method="get">
          <input name="q" value="<?= h($q) ?>" placeholder="search closet or building">
          <button class="btn">Filter</button>
        </form>
      </div>
      <div class="ucard-body">
    <table class="dash-idf-table">
      <thead>
        <tr>
          <th>State</th>
          <th>IDF</th>
          <th>Racks</th>
          <th>UPS</th>
          <th>Temp</th>
          <th>RH</th>
          <th>Power</th>
          <th>On batt</th>
          <th>Down</th>
        </tr>
      </thead>
      <tbody>
      <?php if (!$idfs): ?>
        <tr><td colspan="9" class="muted">No IDFs match.</td></tr>
      <?php endif; ?>
      <?php foreach ($idfs as $row):
          $href = $row['group_id'] ? ba_href('/idfs?group='.(int)$row['group_id']) : ba_href('/idfs');
          $st = $row['worst'] === 'st-ok' ? 'ok' : ($row['worst'] === 'st-batt' ? 'battery' : ($row['worst'] === 'st-down' ? 'down' : ($row['worst'] === 'st-hot' ? 'hot' : 'warn')));
      ?>
        <tr class="<?= h($row['worst']) ?>">
          <td class="pill"><?= h($st) ?></td>
          <td><a href="<?= h($href) ?>"><?= h($row['path'] ?: $row['name']) ?></a></td>
          <td><?= (int)$row['racks'] ?></td>
          <td><?= (int)$row['ups'] ?></td>
          <td><?= $row['temp'] === null ? '—' : h(ba_fmt($row['temp'], '°F')) ?></td>
          <td><?= $row['rh'] === null ? '—' : h(ba_fmt($row['rh'], '%', 0)) ?></td>
          <td><?= $row['power'] === null ? '—' : h(ba_fmt($row['power'], 'W', 0)) ?></td>
          <td><?= (int)$row['batt'] ?></td>
          <td><?= (int)$row['down'] ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
      </div>
    </section>
    <?php
    ba_layout_end();
}

function page_fleet(PDO $db): void {
    $q = trim($_GET['q'] ?? '');
    $filter = $_GET['f'] ?? '';
    $sql = ba_latest_join();
    $args = [];
    $w = [];
    if ($q !== '') {
        $w[] = '(d.hostname LIKE ? OR d.ip LIKE ? OR d.idf_closet LIKE ? OR d.building LIKE ? OR d.serial LIKE ?)';
        $like = "%$q%";
        $args = array_merge($args, [$like, $like, $like, $like, $like]);
    }
    if ($filter === 'battery') $w[] = 's.on_battery = 1';
    if ($filter === 'hot') $w[] = 's.temp_f IS NOT NULL AND s.temp_f >= 85';
    if ($filter === 'down') $w[] = "p.comm_state IN ('down','degraded')";
    if ($filter === 'sensor') $w[] = 'd.sensor_expected = 1 AND IFNULL(d.sensor_present,0) = 0';
    $w[] = ba_ups_only_sql();
    if ($w) $sql .= ' WHERE ' . implode(' AND ', $w);
    $sql .= ' ORDER BY d.building, d.idf_closet, d.hostname';
    $rows = ba_diag_call('latest_sample', static function () use ($db, $sql, $args) {
        $st = $db->prepare($sql);
        $st->execute($args);
        $rows = $st->fetchAll();
        $st->closeCursor();
        return $rows;
    });
    $open = (int)$db->query("SELECT COUNT(*) FROM alerts WHERE status='open'")->fetchColumn();
    $batt = 0; $hot = 0; $down = 0; $ok = 0;
    foreach ($rows as $r) {
        $cls = ba_worst($r);
        if ($cls === 'st-batt') $batt++;
        elseif ($cls === 'st-hot') $hot++;
        elseif ($cls === 'st-down') $down++;
        elseif ($cls === 'st-ok') $ok++;
    }
    ba_layout_start('UPS fleet', 'fleet');
    ?>
    <h1>UPS fleet</h1>
    <div class="kpis">
      <div class="kpi"><span>UPS units</span><b><?= count($rows) ?></b></div>
      <div class="kpi ok"><span>Online</span><b><?= $ok ?></b></div>
      <div class="kpi crit"><span>On battery</span><b><?= $batt ?></b></div>
      <div class="kpi warn"><span>Climate</span><b><?= $hot ?></b></div>
      <div class="kpi crit"><span>Unreachable</span><b><?= $down ?></b></div>
      <div class="kpi warn"><span>Open alerts</span><b><?= $open ?></b></div>
    </div>
    <?php ba_card_open('UPS units'); ?>
    <form class="filters" method="get">
      <input name="q" value="<?= h($q) ?>" placeholder="search closet, IP, serial">
      <select name="f" onchange="this.form.submit()">
        <option value="">all states</option>
        <option value="battery" <?= $filter==='battery'?'selected':'' ?>>on battery</option>
        <option value="hot" <?= $filter==='hot'?'selected':'' ?>>too hot</option>
        <option value="down" <?= $filter==='down'?'selected':'' ?>>not polled / down</option>
        <option value="sensor" <?= $filter==='sensor'?'selected':'' ?>>sensor missing</option>
      </select>
      <button class="btn">Filter</button>
    </form>
    <p class="muted">RMCARD is the management card firmware read over SNMP. A dash means that reading is not stored yet.</p>
    <table>
      <thead><tr><th>State</th><th>Group</th><th>Host</th><th>IP</th><th>RMCARD</th><th>UPS</th><th>Cap</th><th>Runtime</th><th>Load</th><th>Power</th><th>Temp</th><th>RH</th><th>Sensor</th><th>Last poll</th></tr></thead>
      <tbody>
      <?php foreach ($rows as $r): $cls = ba_worst($r); ?>
        <tr class="<?= $cls ?>">
          <td class="pill"><?= $cls === 'st-ok' ? 'ok' : ($cls === 'st-batt' ? 'battery' : ($cls === 'st-down' ? 'down' : ($cls === 'st-hot' ? 'hot' : 'warn'))) ?></td>
          <td><a href="/device.php?id=<?= (int)$r['id'] ?>"><?= h($r['group_name'] ?: ($r['building'] . ' / ' . $r['idf_closet'])) ?></a></td>
          <td><?= h($r['hostname']) ?></td>
          <td><?= h($r['ip']) ?></td>
          <td><?php
            $cardFw = trim((string)ba_col($r, 'agent_firmware', ''));
            echo $cardFw === '' ? '<span class="muted">—</span>' : h($cardFw);
          ?></td>
          <td><?= h(ba_output_text(isset($r['output_status']) ? (int)$r['output_status'] : null)) ?></td>
          <td><?= ba_fmt($r['capacity_pct'] ?? null, '%', 0) ?></td>
          <td><?= ba_fmt($r['runtime_min'] ?? null, 'min', 0) ?></td>
          <td><?= ba_fmt($r['load_pct'] ?? null, '%', 0) ?></td>
          <td><?= ba_fmt($r['power_w'] ?? null, 'W', 0) ?></td>
          <td><?php
            if (($r['sensor_present'] ?? $r['sample_sensor'] ?? 0) && $r['temp_f'] === null) echo '<span class="muted">no reading</span>';
            else echo h(ba_fmt($r['temp_f'] ?? null, '°F'));
          ?></td>
          <td><?php
            if (($r['sensor_present'] ?? $r['sample_sensor'] ?? 0) && $r['humidity_pct'] === null) echo '<span class="muted">no reading</span>';
            else echo h(ba_fmt($r['humidity_pct'] ?? null, '%', 0));
          ?></td>
          <td><?php
            $exp = (int)($r['sensor_expected'] ?? 0);
            $presRaw = $r['sensor_present'] ?? $r['sample_sensor'] ?? null;
            if ($presRaw === null || $presRaw === '') {
                echo $exp ? '<span class="muted">not seen yet</span>' : '<span class="muted">not expected</span>';
            } elseif ((int)$presRaw === 1) echo 'attached';
            elseif (!$exp) echo '<span class="muted">not expected</span>';
            else echo '<span class="pill warn">absent</span>';
          ?></td>
          <td class="muted"><?= h($r['last_success'] ?? 'never') ?></td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
    <?php
    ba_card_close();
    ba_layout_end();
}

function ba_row_lower(array $r): array
{
    $out = [];
    foreach ($r as $k => $v) {
        $out[strtolower((string)$k)] = $v;
    }
    return $out;
}

function ba_climate_num(mixed $v): ?float
{
    if ($v === null || $v === false || $v === '') {
        return null;
    }
    if (is_string($v) && trim($v) === '') {
        return null;
    }
    if (!is_numeric($v)) {
        return null;
    }
    $n = (float)$v;
    if ($n == 0.0) {
        return null;
    }
    return $n;
}

function ba_climate_temp(array $r)
{
    $r = ba_row_lower($r);
    $n = ba_climate_num($r['climate_temp'] ?? null);
    if ($n !== null) {
        return $n;
    }
    return ba_climate_num($r['temp_f'] ?? null);
}

function ba_climate_hum(array $r)
{
    $r = ba_row_lower($r);
    $n = ba_climate_num($r['climate_hum'] ?? null);
    if ($n !== null) {
        return $n;
    }
    return ba_climate_num($r['humidity_pct'] ?? null);
}

function ba_climate_measure(mixed $v, string $unit, int $dec = 1): string
{
    $n = ba_climate_num($v);
    if ($n === null) {
        return '<span class="muted">no reading</span>';
    }
    $s = $dec === 0 ? (string)(int)round($n) : number_format($n, $dec, '.', '');
    return h($s) . ' ' . h($unit);
}

function ba_climate_sensor_state(array $r): string
{
    if (ba_climate_temp($r) !== null && ba_climate_temp($r) !== '') {
        return 'present';
    }
    $pres = $r['sensor_present'] ?? null;
    if ($pres === null || $pres === '') {
        $pres = $r['climate_sensor'] ?? null;
    }
    if ($pres === null || $pres === '') {
        $pres = $r['sample_sensor'] ?? null;
    }
    if ($pres === null || $pres === '') {
        return 'unknown';
    }
    return ((int)$pres) === 1 ? 'present' : 'absent';
}

function ba_climate_has_reading(array $r): bool
{
    return ba_climate_temp($r) !== null || ba_climate_hum($r) !== null;
}

function ba_climate_flagged(array $r): bool
{
    $r = ba_row_lower($r);
    foreach (['sensor_present', 'sample_sensor', 'climate_sensor'] as $key) {
        if ((int)($r[$key] ?? 0) === 1) {
            return true;
        }
    }
    return false;
}

/** DMC-UPS-01 and DMC-UPS-02 are one IDF. idf_closet was stored as the UPS hostname. */
function ba_climate_group_key(array $r): string
{
    $r = ba_row_lower($r);
    $gid = (int)($r['group_id'] ?? 0);
    if ($gid < 1) {
        $gid = (int)($r['gid'] ?? 0);
    }
    $host = trim((string)($r['hostname'] ?? ''));
    if ($host === '') {
        $host = trim((string)($r['idf_closet'] ?? ''));
    }
    $stem = preg_replace('/[-_\s]*UPS[-_\s]*\d*$/i', '', $host);
    $stem = strtolower(trim((string)$stem, "-_ \t"));
    if ($stem !== '') {
        return 'h:' . $stem;
    }
    if ($gid > 0) {
        return 'g' . $gid;
    }
    return 'd:' . (int)($r['id'] ?? 0);
}

/** One row per IDF once any UPS in that IDF has an EnviroSensor reading. Until then each UPS stays listed. */
function ba_climate_closets(array $rows): array
{
    $groups = [];
    foreach ($rows as $r) {
        $r = ba_row_lower($r);
        $groups[ba_climate_group_key($r)][] = $r;
    }
    $out = [];
    foreach ($groups as $members) {
        $best = null;
        $bestScore = -1;
        $anyExpected = false;
        $anyKnown = false;
        $anyReading = false;
        $anyFlag = false;
        foreach ($members as $r) {
            if ((int)($r['sensor_expected'] ?? 0) === 1) {
                $anyExpected = true;
            }
            $state = ba_climate_sensor_state($r);
            if ($state !== 'unknown') {
                $anyKnown = true;
            }
            if (ba_climate_has_reading($r) || ba_climate_flagged($r)) {
                $anyReading = true;
                $anyFlag = true;
            }
            $score = 0;
            if ($state === 'present') {
                $score += 4;
            }
            if (ba_climate_temp($r) !== null && ba_climate_temp($r) !== '' && (float)ba_climate_temp($r) != 0.0) {
                $score += 2;
            }
            if (ba_climate_hum($r) !== null && ba_climate_hum($r) !== '' && (float)ba_climate_hum($r) != 0.0) {
                $score += 1;
            }
            if ($score > $bestScore) {
                $best = $r;
                $bestScore = $score;
            }
        }
        $pack = static function (array $row, int $count, bool $expected, bool $known, int $score, bool $collapsed) : array {
            return [
                'row' => $row,
                'count' => $count,
                'expected' => $expected,
                'known' => $known,
                'score' => $score,
                'collapsed' => $collapsed,
            ];
        };
        if (($anyReading || $anyFlag) && $best !== null) {
            $out[] = $pack($best, count($members), $anyExpected, $anyKnown, $bestScore, count($members) > 1);
            continue;
        }
        foreach ($members as $r) {
            $out[] = $pack($r, 1, (int)($r['sensor_expected'] ?? 0) === 1, ba_climate_sensor_state($r) !== 'unknown', 0, false);
        }
    }
    usort($out, static function (array $a, array $b): int {
        return ($b['score'] <=> $a['score']) ?: strcasecmp(
            (string)($a['row']['idf_closet'] ?? ''),
            (string)($b['row']['idf_closet'] ?? '')
        );
    });
    return $out;
}

function page_climate(PDO $db): void {
    $rows = ba_diag_call('latest_sample', static function () use ($db) {
        $st = $db->query(ba_latest_join() . ' WHERE '.ba_ups_only_sql()." ORDER BY d.building, d.idf_closet, d.hostname");
        $rows = $st->fetchAll();
        $st->closeCursor();
        return $rows;
    });
    $closets = ba_climate_closets($rows);
    ba_layout_start('Climate', 'climate');
    echo '<h1>Closet climate</h1><p class="muted">Grouped by IDF. When any UPS in that IDF reports an EnviroSensor, the other UPS in the same IDF drop off this list. Until then each UPS stays visible. Not every UPS has a probe.</p>';
    ba_card_open('Closet sensors');
    echo '<table><thead><tr><th>Closet</th><th>Sensor</th><th>Temp</th><th>RH</th><th>Host</th></tr></thead><tbody>';
    foreach ($closets as $c) {
        $r = $c['row'];
        $temp = ba_climate_temp($r);
        $hum = ba_climate_hum($r);
        $showReading = ba_climate_has_reading($r) || ba_climate_flagged($r);
        $hostName = trim((string)($r['hostname'] ?? ''));
        $stem = preg_replace('/[-_\s]*UPS[-_\s]*\d*$/i', '', $hostName);
        $stem = trim((string)$stem, "-_ \t");
        $building = trim((string)($r['building'] ?? ''));
        if (!empty($c['collapsed']) && $stem !== '') {
            $label = $building !== '' ? $building . ' / ' . $stem : $stem;
        } else {
            $label = trim($building . ' / ' . (string)($r['idf_closet'] ?? $hostName), ' /');
        }
        echo '<tr class="'.h(ba_worst($r)).'">';
        echo '<td><a href="/device.php?id='.(int)$r['id'].'">'.h($label).'</a></td>';
        if ($showReading) {
            echo '<td>attached</td>';
            echo '<td>'.ba_climate_measure($temp, '°F').'</td>';
            echo '<td>'.ba_climate_measure($hum, '%', 0).'</td>';
        } elseif (!$c['expected']) {
            echo '<td class="muted">not expected</td><td>—</td><td>—</td>';
        } elseif (!$c['known']) {
            echo '<td class="muted">not seen yet</td><td>—</td><td>—</td>';
        } else {
            echo '<td class="pill warn">absent</td><td>—</td><td>—</td>';
        }
        $host = (string)($r['hostname'] ?: $r['ip']);
        if (!empty($c['collapsed'])) {
            $host .= ' · sensor UPS, ' . (int)$c['count'] . ' in this IDF';
        }
        echo '<td><a href="/device.php?id='.(int)$r['id'].'">'.h($host).'</a></td></tr>';
    }
    if (!$closets) {
        echo '<tr><td colspan="5" class="muted">No UPS on the schedule.</td></tr>';
    }
    echo '</tbody></table>';
    ba_card_close();
    ba_layout_end();
}

function page_batteries(PDO $db): void {
    $rows = ba_diag_call('latest_sample', static function () use ($db) {
        $st = $db->query(ba_latest_join() . ' WHERE '.ba_ups_only_sql()." ORDER BY CASE WHEN s.capacity_pct IS NULL THEN 1 ELSE 0 END, s.capacity_pct ASC, d.last_battery_replacement");
        $rows = $st->fetchAll();
        $st->closeCursor();
        return $rows;
    });
    $missing = 0;
    foreach ($rows as $r) {
        if (trim((string)ba_col($r, 'last_battery_replacement', '')) === '') {
            $missing++;
        }
    }
    ba_layout_start('Batteries', 'batteries');
    echo '<h1>Battery fleet</h1>';
    ba_card_open('Batteries');
    if ($missing > 0) {
        $noun = $missing === 1 ? 'UPS has' : 'UPS have';
        echo '<p class="muted">' . $missing . ' ' . $noun . ' no battery replacement date. Set the date on the card, then poll, and it will show in this list.</p>';
    }
    echo '<table><thead><tr><th>Closet</th><th>Host</th><th>Cap</th><th>Runtime</th><th>Status</th><th>Last replaced</th><th>Replace-by</th></tr></thead><tbody>';
    foreach ($rows as $r) {
        echo '<tr class="'.h(ba_worst($r)).'">';
        echo '<td><a href="/device.php?id='.(int)$r['id'].'">'.h($r['idf_closet']).'</a></td>';
        echo '<td>'.h($r['hostname']).'</td>';
        echo '<td>'.h(ba_fmt($r['capacity_pct']??null,'%',0)).'</td>';
        echo '<td>'.h(ba_fmt($r['runtime_min']??null,'min',0)).'</td>';
        echo '<td>'.h(ba_output_text(isset($r['output_status'])?(int)$r['output_status']:null)).'</td>';
        $last = trim((string)ba_col($r, 'last_battery_replacement', ''));
        if ($last === '') {
            echo '<td class="pill warn">not set</td>';
        } else {
            echo '<td>'.h($last).'</td>';
        }
        $due = trim((string)ba_col($r, 'warranty_replace_by', ''));
        echo '<td>'.h($due !== '' ? $due : '—').'</td></tr>';
    }
    echo '</tbody></table>';
    ba_card_close();
    ba_layout_end();
}

function ba_alert_scope_sql(array $user): array
{
    $scope = ba_alert_scope_id($user);
    if ($scope === null) {
        return ['', []];
    }
    if ($scope < 1) {
        return [' AND 1=0', []];
    }
    return [' AND d.department_id=?', [$scope]];
}

function page_alerts(PDO $db, array $user): void {
    [$scopeSql, $scopeParams] = ba_alert_scope_sql($user);
    $owns = "device_id IN (SELECT id FROM devices d WHERE 1=1$scopeSql)";
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ba_editor($user, 'edit_alerts')) {
        $id = (int)($_POST['id'] ?? 0);
        $act = $_POST['act'] ?? '';
        if ($act === 'ack') {
            ba_pp_exec($db, "UPDATE alerts SET status='acked', acked_at=datetime('now') WHERE id=? AND status='open' AND $owns", array_merge([$id], $scopeParams));
            ba_audit($db, 'ack_alert', 'alert', (string)$id);
        }
        if ($act === 'ack_all') {
            $n = (int)ba_pp_exec($db, "SELECT COUNT(*) FROM alerts WHERE status='open' AND $owns", $scopeParams)->fetchColumn();
            ba_pp_exec($db, "UPDATE alerts SET status='acked', acked_at=datetime('now') WHERE status='open' AND $owns", $scopeParams);
            ba_audit($db, 'ack_all_alerts', 'alert', null, (string)$n);
        }
        if ($act === 'clear') {
            ba_pp_exec($db, "UPDATE alerts SET status='cleared', cleared_at=datetime('now') WHERE id=? AND $owns", array_merge([$id], $scopeParams));
            ba_audit($db, 'clear_alert', 'alert', (string)$id);
        }
        if ($act === 'clear_all') {
            $n = (int)ba_pp_exec($db, "SELECT COUNT(*) FROM alerts WHERE status IN ('open','acked') AND $owns", $scopeParams)->fetchColumn();
            ba_pp_exec($db, "UPDATE alerts SET status='cleared', cleared_at=datetime('now') WHERE status IN ('open','acked') AND $owns", $scopeParams);
            ba_audit($db, 'clear_all_alerts', 'alert', null, (string)$n);
        }
        header('Location: ' . ba_href('/alerts'));
        exit;
    }
    $rows = ba_pp_exec(
        $db,
        "SELECT a.*, d.hostname, d.ip, d.idf_closet, dep.name AS department_name
         FROM alerts a
         JOIN devices d ON d.id=a.device_id
         LEFT JOIN departments dep ON dep.id=d.department_id
         WHERE a.status IN ('open','acked')$scopeSql
         ORDER BY a.opened_at DESC",
        $scopeParams
    )->fetchAll();
    ba_layout_start('Alerts', 'alerts');
    echo '<h1>Alerts</h1>';
    echo '<p class="muted">Ack keeps an alert on this list. Clear takes it off.';
    if (ba_alert_scope_id($user) !== null) {
        echo ' This list is the devices your department owns.';
    }
    echo '</p>';
    $alertActions = '';
    if (ba_editor($user, 'edit_alerts') && $rows) {
        $clearConfirm = ba_alert_scope_id($user) !== null
            ? 'Clear every alert for devices your department owns?'
            : 'Clear every alert on this page?';
        $alertActions = '<form method="post" class="filters">';
        $alertActions .= '<button class="btn" name="act" value="ack_all">Ack all</button>';
        $alertActions .= '<button class="btn" name="act" value="clear_all" onclick="return confirm(\'' . $clearConfirm . '\')">Clear all</button>';
        $alertActions .= '</form>';
    }
    ba_card_open('Open alerts', $alertActions);
    if (!$rows) echo '<div class="empty">No open alerts.</div>';
    else {
        echo '<table><thead><tr><th>Opened</th><th>Sev</th><th>Closet</th><th>Department</th><th>Code</th><th>Message</th><th></th></tr></thead><tbody>';
        foreach ($rows as $r) {
            echo '<tr><td>'.h($r['opened_at']).'</td><td class="pill '.($r['severity']==='crit'?'batt':'warn').'">'.h($r['severity']).'</td>';
            echo '<td><a href="/device.php?id='.(int)$r['device_id'].'">'.h($r['idf_closet']).'</a></td>';
            echo '<td>'.h((string)ba_col($r, 'department_name', '') ?: '—').'</td>';
            echo '<td>'.h($r['code']).'</td><td>'.h($r['message']).'</td><td>';
            if (ba_editor($user, 'edit_alerts')) {
                echo '<form method="post" style="display:inline">';
                echo '<input type="hidden" name="id" value="'.(int)$r['id'].'">';
                if ($r['status']==='open') echo '<button name="act" value="ack">ack</button> ';
                echo '<button name="act" value="clear">clear</button></form>';
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
    }
    ba_card_close();
    ba_layout_end();
}

function ba_event_source_label(array $row): string {
    $source = strtolower(trim((string)($row['source'] ?? '')));
    if ($source === 'trap') {
        return 'Trap';
    }
    if ($source === 'poll') {
        return 'Poll';
    }
    $code = (string)($row['code'] ?? '');
    if ($code === 'snmp_trap') {
        return 'Trap';
    }
    if ($code === 'poll_timeout' || $code === 'poll_fail') {
        return 'Poll';
    }
    return '';
}

function ba_ensure_event_source(PDO $db): void {
    if (ba_db_driver() === 'sqlsrv') {
        ba_ensure_column($db, 'events', 'source', 'NVARCHAR(16) NULL');
    } else {
        ba_ensure_column($db, 'events', 'source', 'TEXT');
    }
}

function page_events(PDO $db): void {
    ba_ensure_event_source($db);
    $st = $db->query("SELECT e.*, d.hostname, d.idf_closet FROM events e LEFT JOIN devices d ON d.id=e.device_id ORDER BY e.id DESC LIMIT 300");
    ba_layout_start('Events', 'events');
    echo '<h1>Events</h1>';
    echo '<p class="muted">Source is Trap when the device sent a trap, and Poll when the collector read the device. A dash is an older row saved before this column.</p>';
    ba_card_open('Recent events');
    echo '<table><thead><tr><th>Time</th><th>Closet</th><th>Sev</th><th>Source</th><th>Code</th><th>Message</th></tr></thead><tbody>';
    foreach ($st as $r) {
        $origin = ba_event_source_label($r);
        $originClass = $origin === 'Trap' ? 'batt' : 'ok';
        echo '<tr><td>'.h($r['ts']).'</td><td>'.h($r['idf_closet'] ?: '—').'</td><td>'.h($r['severity']).'</td><td>';
        if ($origin === '') {
            echo '—';
        } else {
            echo '<span class="pill '.$originClass.'">'.h($origin).'</span>';
        }
        echo '</td><td>'.h($r['code']).'</td><td>'.h($r['message']).'</td></tr>';
    }
    echo '</tbody></table>';
    ba_card_close();
    ba_layout_end();
}

/* Strip LIKE wildcards so a lone percent sign cannot match every row. */
function ba_search_needle(string $raw): string
{
    $q = str_replace(['%', '_', "\0", "\r", "\n", "\t"], '', trim($raw));
    if (function_exists('mb_substr')) {
        $q = mb_substr($q, 0, 80);
    } elseif (strlen($q) > 80) {
        $q = substr($q, 0, 80);
    }
    return trim($q);
}

/** @return array{q:string,total:int,groups:list<array{label:string,href?:string,hits:list<array{title:string,subtitle:string,href:string}>}>} */
function ba_search_lookup(PDO $db, string $q): array
{
    $q = ba_search_needle($q);
    $out = ['q' => $q, 'total' => 0, 'groups' => []];
    if ($q === '') {
        return $out;
    }
    $like = '%' . $q . '%';
    $parts = [];
    $params = [];
    foreach (['hostname', 'ip', 'serial', 'mac', 'model', 'snmp_name', 'site', 'building', 'idf_closet', 'circuit', 'rack', 'manufacturer'] as $col) {
        $parts[] = 'd.' . $col . ' LIKE ?';
        $params[] = $like;
    }
    $idExact = ctype_digit($q) && strlen($q) <= 9;
    if ($idExact) {
        $parts[] = 'd.id=?';
        $params[] = (int)$q;
    }
    $sql = 'SELECT d.id, d.hostname, d.ip, d.serial, d.model, d.manufacturer, d.kind, d.building, d.idf_closet, d.decommissioned_at'
        . ' FROM devices d WHERE (' . implode(' OR ', $parts) . ') ORDER BY ';
    if ($idExact) {
        $sql .= 'CASE WHEN d.id=? THEN 0 WHEN d.hostname LIKE ? OR d.ip LIKE ? THEN 1 ELSE 2 END';
        $params[] = (int)$q;
        $params[] = $q;
        $params[] = $q;
    } else {
        $sql .= 'CASE WHEN d.hostname LIKE ? OR d.ip LIKE ? THEN 0 ELSE 1 END';
        $params[] = $q;
        $params[] = $q;
    }
    $sql .= ', d.hostname, d.ip LIMIT 8';
    $st = ba_pp_exec($db, $sql, $params);
    $deviceRows = $st->fetchAll();
    $st->closeCursor();

    $deviceHits = [];
    foreach ($deviceRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int)ba_col($row, 'id', 0);
        if ($id < 1) {
            continue;
        }
        $host = trim((string)ba_col($row, 'hostname', ''));
        $ip = trim((string)ba_col($row, 'ip', ''));
        $title = $host !== '' ? $host : ($ip !== '' ? $ip : ('Device ' . $id));
        $bits = [ba_kind_label((string)ba_col($row, 'kind', 'ups'))];
        if ($host !== '' && $ip !== '') {
            $bits[] = $ip;
        }
        $place = trim(trim((string)ba_col($row, 'building', '')) . ' / ' . trim((string)ba_col($row, 'idf_closet', '')), ' /');
        if ($place !== '') {
            $bits[] = $place;
        }
        $model = trim(trim((string)ba_col($row, 'manufacturer', '')) . ' ' . trim((string)ba_col($row, 'model', '')));
        if ($model !== '') {
            $bits[] = $model;
        }
        $serial = trim((string)ba_col($row, 'serial', ''));
        if ($serial !== '') {
            $bits[] = $serial;
        }
        if (trim((string)ba_col($row, 'decommissioned_at', '')) !== '') {
            $bits[] = 'decommissioned';
        }
        $deviceHits[] = [
            'title' => $title,
            'subtitle' => implode(' · ', $bits),
            'href' => ba_href('/device?id=' . $id),
        ];
    }
    if ($deviceHits) {
        $out['groups'][] = [
            'label' => 'Devices',
            'href' => ba_href('/devices?q=' . rawurlencode($q)),
            'hits' => $deviceHits,
        ];
    }

    $byId = [];
    foreach (ba_groups($db) as $g) {
        $byId[(int)$g['id']] = $g;
    }
    $matched = [];
    foreach ($byId as $id => $g) {
        $name = trim((string)($g['name'] ?? ''));
        if ($name === '') {
            continue;
        }
        $pos = function_exists('mb_stripos') ? mb_stripos($name, $q) : stripos($name, $q);
        if ($pos === false) {
            continue;
        }
        $exact = function_exists('mb_strtolower')
            ? mb_strtolower($name) === mb_strtolower($q)
            : strcasecmp($name, $q) === 0;
        $matched[] = ['rank' => $exact ? 0 : ($pos === 0 ? 1 : 2), 'name' => $name, 'id' => (int)$id];
    }
    usort($matched, static function (array $a, array $b): int {
        if ($a['rank'] !== $b['rank']) {
            return $a['rank'] <=> $b['rank'];
        }
        return strcasecmp($a['name'], $b['name']);
    });
    $idfHits = [];
    foreach (array_slice($matched, 0, 8) as $hit) {
        $path = ba_group_path_from_map($byId, $hit['id']);
        $idfHits[] = [
            'title' => $hit['name'],
            'subtitle' => ($path === '' || $path === '—' || $path === $hit['name']) ? 'Location' : $path,
            'href' => ba_href('/idfs?group=' . $hit['id']),
        ];
    }
    if ($idfHits) {
        $out['groups'][] = ['label' => 'IDFs', 'hits' => $idfHits];
    }

    $rst = ba_pp_exec(
        $db,
        'SELECT r.id, r.name, r.group_id, r.u_height FROM racks r WHERE r.name LIKE ?'
        . ' ORDER BY CASE WHEN r.name LIKE ? THEN 0 ELSE 1 END, r.name LIMIT 8',
        [$like, $q]
    );
    $rackRows = $rst->fetchAll();
    $rst->closeCursor();
    $rackHits = [];
    foreach ($rackRows as $row) {
        if (!is_array($row)) {
            continue;
        }
        $id = (int)ba_col($row, 'id', 0);
        if ($id < 1) {
            continue;
        }
        $name = trim((string)ba_col($row, 'name', ''));
        $gid = (int)ba_col($row, 'group_id', 0);
        $path = $gid > 0 ? ba_group_path_from_map($byId, $gid) : '';
        $bits = [];
        if ($path !== '' && $path !== '—') {
            $bits[] = $path;
        }
        $uh = (int)ba_col($row, 'u_height', 0);
        if ($uh > 0) {
            $bits[] = $uh . 'U';
        }
        $rackHits[] = [
            'title' => $name !== '' ? $name : ('Rack ' . $id),
            'subtitle' => $bits ? implode(' · ', $bits) : 'Rack',
            'href' => ba_href('/rack?id=' . $id),
        ];
    }
    if ($rackHits) {
        $out['groups'][] = ['label' => 'Racks', 'hits' => $rackHits];
    }

    $total = 0;
    foreach ($out['groups'] as $group) {
        $total += count($group['hits']);
    }
    $out['total'] = $total;
    return $out;
}

function page_api_search(PDO $db): void
{
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    $q = ba_search_needle((string)($_GET['q'] ?? ''));
    echo json_encode(ba_search_lookup($db, $q), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
}

/** Inventory heading for a stack member that has no hostname and no address. */
function ba_stack_member_label(array $row): string
{
    if (strtolower(trim((string)ba_col($row, 'stack_role', ''))) !== 'member') {
        return '';
    }
    $n = (int)ba_col($row, 'switch_member', 0);
    return ($n >= 1 && $n <= 8) ? ('Member ' . $n) : 'Member';
}

/**
 * Add a switch that belongs to a stack. Location comes from the master.
 * Address, hostname, credentials, and sensor expected stay empty.
 *
 * @param array<string,mixed> $post
 * @return array{id:int,error:string,template_error:string,used_template:bool}
 */
function ba_add_stack_member(PDO $db, array $user, array $post): array
{
    $fail = static function (string $msg): array {
        return ['id' => 0, 'error' => $msg, 'template_error' => '', 'used_template' => false];
    };
    $kind = ba_kind_allowed((string)($post['kind'] ?? 'ups'), 'ups');
    if ($kind !== 'switch') {
        return $fail('A stack member is a switch.');
    }
    try {
        ba_add_template_guard($db, (int)($post['template_id'] ?? 0), $kind, '');
    } catch (Throwable $e) {
        return $fail($e->getMessage());
    }
    $stackPost = [
        'stack_role' => 'member',
        'stack_master_id' => (int)($post['stack_master_id'] ?? 0),
        'switch_member' => (int)($post['switch_member'] ?? 0),
    ];
    $stackErr = function_exists('ba_stack_role_error')
        ? ba_stack_role_error($db, $user, 0, 'switch', 1, 0, $stackPost)
        : 'Choose the master switch for this member.';
    if ($stackErr !== '') {
        return $fail($stackErr);
    }
    $master = function_exists('ba_stack_master_row') ? ba_stack_master_row($db, (int)$stackPost['stack_master_id']) : null;
    if (!$master) {
        return $fail('That switch is not a stack master.');
    }
    $db->prepare("INSERT INTO devices (ip, hostname, site, building, idf_closet, rack, circuit, load_notes, sensor_expected, is_simulated, enabled, kind) VALUES (?,?,?,?,?,?,?,?,?,0,1,?)")
        ->execute([
            '',
            '',
            trim((string)ba_col($master, 'site', '')),
            trim((string)ba_col($master, 'building', '')),
            trim((string)ba_col($master, 'idf_closet', '')),
            trim((string)ba_col($master, 'rack', '')),
            trim((string)($post['circuit'] ?? '')),
            '',
            0,
            'switch',
        ]);
    $newId = ba_last_id($db);
    if ($newId < 1) {
        return $fail('The stack member was not added.');
    }
    ba_pp_exec($db, 'UPDATE devices SET department_id=? WHERE id=?', [ba_device_department_choice($user), $newId]);
    $gid = (int)ba_col($master, 'group_id', 0);
    if ($gid > 0) {
        ba_pp_exec($db, 'UPDATE devices SET group_id=? WHERE id=?', [$gid, $newId]);
    }
    ba_store_stack_role($db, $newId, 'switch', 1, $stackPost);
    $usedTemplate = false;
    $tid = (int)($post['template_id'] ?? 0);
    if ($tid > 0) {
        try {
            ba_apply_template($db, $newId, $tid);
            $usedTemplate = true;
        } catch (Throwable $e) {
            return ['id' => $newId, 'error' => '', 'template_error' => $e->getMessage(), 'used_template' => false];
        }
    }
    ba_pp_exec($db, 'UPDATE devices SET snmp_profile_id=?, web_credential_id=?, sensor_expected=? WHERE id=?', [null, null, 0, $newId]);
    return ['id' => $newId, 'error' => '', 'template_error' => '', 'used_template' => $usedTemplate];
}

function ba_add_device_modal(PDO $db, array $user, bool $canEdit, bool $canFactory): void
{
    if (!$canEdit && !$canFactory) {
        return;
    }
    $factoryOnly = $canFactory && !$canEdit;
    $kinds = $canEdit
        ? ['ups' => 'UPS', 'switch' => 'Switch', 'router' => 'Router', 'patch_panel' => 'Patch panel', 'other' => 'Other']
        : ['ups' => 'UPS'];
    $vendors = $factoryOnly
        ? [['key' => 'cyberpower', 'label' => 'CyberPower']]
        : ba_ups_vendor_choices($db);
    $profileSt = $db->query('SELECT id, name FROM config_templates ORDER BY name');
    $profiles = $profileSt ? $profileSt->fetchAll() : [];
    if ($profileSt) {
        $profileSt->closeCursor();
    }
    ba_users_modal_open('modal-add-device', 'Add device', false, '', true, 'add-device-modal');
    echo '<form method="post" class="stack" action="' . h(ba_href('/devices')) . '" data-can-factory="' . ($canFactory ? '1' : '0') . '" data-factory-only="' . ($factoryOnly ? '1' : '0') . '">';
    echo '<input type="hidden" name="act" value="add">';
    echo '<input type="hidden" name="factory_pick" value="0">';
    echo '<input type="hidden" name="kind" value="">';
    echo '<input type="hidden" name="vendor" value="">';
    echo '<div data-add-step="kind">';
    echo '<p class="muted">Choose what you are adding.</p>';
    echo '<div class="kind-picks" role="group" aria-label="Device kind">';
    foreach ($kinds as $key => $label) {
        echo '<button type="button" class="btn" data-add-kind="' . h($key) . '">' . h($label) . '</button>';
    }
    echo '</div></div>';
    echo '<fieldset data-add-step="vendor" hidden disabled>';
    echo '<button type="button" class="btn" data-add-back="kind">Back</button>';
    echo '<p class="muted">Choose the UPS vendor. The template list shows models from that vendor.</p>';
    echo '<div class="kind-picks" role="group" aria-label="UPS vendor">';
    foreach ($vendors as $vendor) {
        echo '<button type="button" class="btn" data-add-vendor="' . h((string)$vendor['key']) . '">' . h((string)$vendor['label']) . '</button>';
    }
    echo '</div></fieldset>';
    echo '<fieldset data-add-step="fields" hidden disabled>';
    echo '<button type="button" class="btn" data-add-back="fields">Back</button>';
    echo '<p class="add-device-crumb" data-add-crumb></p>';
    if ($canFactory) {
        echo '<div data-add-factory hidden>';
        echo '<label class="switch"><input type="checkbox" id="add-factory" value="1"' . ($factoryOnly ? ' checked disabled' : '') . '>';
        echo '<span class="switch-ui"></span><span class="switch-label">Factory defaulted</span></label>';
        echo '<p class="muted">Turn this on for a card that is still on the factory account. BackAisle signs in with that factory account, then writes the Web/SSH/FTP login you choose.</p>';
        echo '<div data-add-config hidden>';
        echo '<label for="add-config-id">Config profile</label><select id="add-config-id" name="config_id" disabled>';
        echo '<option value="">Choose a profile</option>';
        foreach ($profiles as $profile) {
            echo '<option value="' . (int)$profile['id'] . '">' . h((string)$profile['name']) . '</option>';
        }
        echo '</select>';
        if (!$profiles) {
            echo '<p class="muted">No config profile is stored yet. Create one before adding a factory-default UPS.</p>';
        }
        echo '<p class="muted">BackAisle writes this profile after the factory sign-in. The card keeps its own address and name. Minimum firmware and the battery date still follow Power, Vendors.</p>';
        echo '</div></div>';
    }
    if ($canEdit) {
        $masters = function_exists('ba_stack_master_choices') ? ba_stack_master_choices($db, $user, 0, 0) : [];
        echo '<fieldset data-add-stack-wrap hidden disabled>';
        echo '<label><input type="checkbox" name="add_stack_member" value="1" data-add-stack> Stack member</label>';
        echo '<p class="muted">Check this to add a stack member without entering the managed switch again. Choose the master and a member number from 1 to 8. Site, building, IDF closet, and rack label come from that master. IP, hostname, SNMPv3 credentials, the web login, and sensor expected are hidden. A template can still set the model and the height. Credentials on that template are not copied onto the member. Leave this off to add a switch the usual way.</p>';
        echo '<fieldset data-add-member-fields hidden disabled>';
        echo '<label for="add-stack-master">Master switch</label><select id="add-stack-master" name="stack_master_id">';
        echo '<option value="">(choose a master)</option>';
        foreach ($masters as $choice) {
            $cid = (int)($choice['id'] ?? 0);
            if ($cid < 1) {
                continue;
            }
            echo '<option value="' . $cid . '"'
                . ' data-site="' . h((string)($choice['site'] ?? '')) . '"'
                . ' data-building="' . h((string)($choice['building'] ?? '')) . '"'
                . ' data-idf="' . h((string)($choice['idf_closet'] ?? '')) . '"'
                . ' data-rack="' . h((string)($choice['rack'] ?? '')) . '">'
                . h((string)($choice['label'] ?? 'Switch')) . '</option>';
        }
        echo '</select>';
        if (!$masters) {
            echo '<p class="muted">No stack master is stored yet. Open the managed switch and mark it as Master before using this shortcut.</p>';
        }
        echo '<label for="add-member-no">Member number</label><input id="add-member-no" name="switch_member" type="number" min="1" max="8">';
        echo '</fieldset></fieldset>';
    }
    echo '<label for="add-template-id">Template</label><select id="add-template-id" name="template_id">' . ba_template_options($db) . '</select>';
    echo '<p class="muted" data-add-no-template hidden>No template is stored for this vendor yet. You can enter this unit by hand.</p>';
    echo '<p class="muted">Pick a template when this hardware is already in the catalog. It fills the model, the height, the outlets, and the model profile.</p>';
    echo '<div data-add-managed>';
    echo '<p class="muted">A credential choice here overrides the template.</p>';
    if (ba_editor($user, 'edit_snmp')) {
        echo '<label for="add-snmp-id">SNMPv3 credentials</label><select id="add-snmp-id" name="snmp_profile_id"><option value="">(from the template, or the site default)</option>';
        $snmpSt = $db->query('SELECT id, name FROM snmp_profiles ORDER BY name');
        $snmpRows = $snmpSt ? $snmpSt->fetchAll() : [];
        if ($snmpSt) {
            $snmpSt->closeCursor();
        }
        foreach ($snmpRows as $sp) {
            echo '<option value="' . (int)$sp['id'] . '">' . h((string)$sp['name']) . '</option>';
        }
        echo '</select>';
    }
    echo '<label for="add-web-id" data-add-cred-label>Web/SSH/FTP login</label>';
    echo '<select id="add-web-id" name="web_credential_id"><option value="">(site default)</option>' . ba_webcred_options($db, null) . '</select>';
    echo '<p class="muted" data-add-cred-off>The username and password BackAisle uses for SSH, the web card, and FTP. SNMPv3 credentials stay separate. Site default uses UPS_WEB_USER when that is set.</p>';
    echo '<p class="muted" data-add-cred-on hidden>This login is written onto the card. The first connection uses the factory account. Choose a login that is not the factory account. Site default uses UPS_WEB_USER when that is set.</p>';
    echo '<label for="add-ip">IP</label><input id="add-ip" name="ip" placeholder="IP" required>';
    echo '<label for="add-host">Hostname</label><input id="add-host" name="hostname" placeholder="hostname">';
    echo '</div>';
    echo '<label for="add-site">Site</label><input id="add-site" name="site" value="Hospital" placeholder="site">';
    echo '<label for="add-building">Building</label><input id="add-building" name="building" placeholder="building">';
    echo '<label for="add-closet">IDF / closet</label><input id="add-closet" name="idf_closet" placeholder="IDF/closet">';
    echo '<label for="add-rack">Rack label</label><input id="add-rack" name="rack" placeholder="rack label">';
    echo '<p class="muted" data-add-place-note hidden>Filled from the master.</p>';
    echo '<label for="add-circuit">Circuit</label><input id="add-circuit" name="circuit" placeholder="circuit">';
    ba_department_field($db, $user, null);
    echo '<div data-add-managed>';
    echo '<input type="hidden" name="sensor_expected" value="0">';
    echo '<label class="muted"><input type="checkbox" name="sensor_expected" value="1" checked data-add-sensor> sensor expected</label>';
    echo '</div>';
    echo '<button data-add-submit>Add device</button>';
    echo '<p class="muted">Leave the template empty to enter this unit by hand. You can save it as a template afterward. Model, serial, and firmware fill in on the next poll.</p>';
    echo '</fieldset></form>';
    echo <<<'JS'
<script>
(function () {
  var modal = document.getElementById('modal-add-device');
  if (!modal) return;
  var form = modal.querySelector('form');
  var kindStep = modal.querySelector('[data-add-step="kind"]');
  var vendorStep = modal.querySelector('[data-add-step="vendor"]');
  var fieldStep = modal.querySelector('[data-add-step="fields"]');
  var kindInput = form.querySelector('[name="kind"]');
  var vendorInput = form.querySelector('[name="vendor"]');
  var actInput = form.querySelector('[name="act"]');
  var factoryPick = form.querySelector('[name="factory_pick"]');
  var factoryBox = form.querySelector('#add-factory');
  var factoryWrap = form.querySelector('[data-add-factory]');
  var configWrap = form.querySelector('[data-add-config]');
  var configSelect = form.querySelector('#add-config-id');
  var templateSelect = form.querySelector('#add-template-id');
  var credOff = form.querySelector('[data-add-cred-off]');
  var credOn = form.querySelector('[data-add-cred-on]');
  var credLabel = form.querySelector('[data-add-cred-label]');
  var crumb = form.querySelector('[data-add-crumb]');
  var submit = form.querySelector('[data-add-submit]');
  var sensor = form.querySelector('[data-add-sensor]');
  var emptyNote = form.querySelector('[data-add-no-template]');
  var stackWrap = form.querySelector('[data-add-stack-wrap]');
  var stackBox = form.querySelector('[data-add-stack]');
  var memberFields = form.querySelector('[data-add-member-fields]');
  var masterSelect = form.querySelector('#add-stack-master');
  var placeNote = form.querySelector('[data-add-place-note]');
  var managed = form.querySelectorAll('[data-add-managed]');
  var canFactory = form.getAttribute('data-can-factory') === '1';
  var factoryOnly = form.getAttribute('data-factory-only') === '1';

  function vendorKey(text) {
    return String(text || '').toLowerCase().replace(/[^a-z0-9]+/g, '');
  }
  function show(step) {
    [kindStep, vendorStep, fieldStep].forEach(function (el) {
      if (!el) return;
      var on = el.getAttribute('data-add-step') === step;
      el.hidden = !on;
      if (el.tagName === 'FIELDSET') el.disabled = !on;
    });
  }
  var templateMaster = templateSelect ? Array.prototype.map.call(templateSelect.options, function (opt) {
    return opt.cloneNode(true);
  }) : [];
  function filterTemplates() {
    if (!templateSelect) return;
    var kind = kindInput.value;
    var vendor = vendorInput.value;
    var current = templateSelect.value;
    var visible = 0;
    templateSelect.innerHTML = '';
    templateMaster.forEach(function (src) {
      var opt = src.cloneNode(true);
      if (opt.value) {
        var okKind = !kind || opt.getAttribute('data-kind') === kind;
        var okVendor = !(kind === 'ups' && vendor) || vendorKey(opt.getAttribute('data-mfr') || '') === vendor;
        if (!okKind || !okVendor) return;
        visible++;
      }
      templateSelect.appendChild(opt);
    });
    templateSelect.value = current;
    if (templateSelect.value !== current) templateSelect.value = '';
    if (emptyNote) emptyNote.hidden = !(kind === 'ups' && vendor && visible === 0);
  }
  function paintFactory() {
    var cyber = kindInput.value === 'ups' && vendorInput.value === 'cyberpower' && canFactory;
    var on = cyber && factoryBox && factoryBox.checked;
    if (factoryOnly && factoryBox) factoryBox.checked = true;
    if (factoryOnly) on = cyber;
    if (factoryWrap) factoryWrap.hidden = !cyber;
    if (configWrap) configWrap.hidden = !on;
    if (configSelect) {
      configSelect.disabled = !on;
      configSelect.required = !!on;
    }
    if (factoryPick) factoryPick.value = on ? '1' : '0';
    if (actInput) actInput.value = on ? 'add_default' : 'add';
    if (credOff) credOff.hidden = !!on;
    if (credOn) credOn.hidden = !on;
    if (credLabel) credLabel.textContent = on ? 'Web/SSH/FTP login to apply' : 'Web/SSH/FTP login';
    if (submit) submit.textContent = on ? 'Add factory UPS' : 'Add device';
    if (sensor) {
      var router = kindInput.value === 'router';
      if (router) sensor.checked = false;
      sensor.disabled = router;
    }
    paintStack();
  }
  function fillFromMaster() {
    if (!masterSelect) return;
    var opt = masterSelect.options[masterSelect.selectedIndex];
    if (!opt || !opt.value) return;
    function put(id, attr) {
      var input = document.getElementById(id);
      if (!input) return;
      input.value = opt.getAttribute(attr) || '';
    }
    put('add-site', 'data-site');
    put('add-building', 'data-building');
    put('add-closet', 'data-idf');
    put('add-rack', 'data-rack');
  }
  function paintStack() {
    var isSwitch = kindInput.value === 'switch';
    var on = isSwitch && stackBox && stackBox.checked;
    if (!isSwitch && stackBox) stackBox.checked = false;
    if (stackWrap) {
      stackWrap.hidden = !isSwitch;
      stackWrap.disabled = !isSwitch;
    }
    if (memberFields) {
      memberFields.hidden = !on;
      memberFields.disabled = !on;
    }
    if (masterSelect) masterSelect.required = on;
    var memberNo = document.getElementById('add-member-no');
    if (memberNo) memberNo.required = on;
    managed.forEach(function (el) {
      el.hidden = on;
      el.querySelectorAll('input, select, textarea').forEach(function (ctrl) {
        if (ctrl.type === 'hidden') return;
        if (on) ctrl.disabled = true;
        else if (!ctrl.hasAttribute('data-add-sensor')) ctrl.disabled = false;
      });
    });
    if (sensor && !on && kindInput.value !== 'router') sensor.disabled = false;
    var ip = document.getElementById('add-ip');
    if (ip) ip.required = !on;
    ['add-site', 'add-building', 'add-closet', 'add-rack'].forEach(function (id) {
      var input = document.getElementById(id);
      if (input) input.readOnly = on;
    });
    if (placeNote) placeNote.hidden = !on;
    if (submit && on) submit.textContent = 'Add stack member';
    else if (submit && actInput && actInput.value !== 'add_default') submit.textContent = 'Add device';
    if (on) fillFromMaster();
  }
  function resetWizard() {
    form.reset();
    kindInput.value = '';
    vendorInput.value = '';
    if (factoryBox) factoryBox.checked = factoryOnly;
    if (crumb) crumb.textContent = '';
    filterTemplates();
    paintFactory();
    show('kind');
  }
  form.querySelectorAll('[data-add-kind]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      kindInput.value = btn.getAttribute('data-add-kind') || '';
      vendorInput.value = '';
      if (factoryBox && !factoryOnly) factoryBox.checked = false;
      if (kindInput.value === 'ups') {
        show('vendor');
        var first = vendorStep.querySelector('button[data-add-vendor]');
        if (first) first.focus();
        return;
      }
      if (crumb) crumb.textContent = btn.textContent || '';
      filterTemplates();
      paintFactory();
      show('fields');
      if (stackBox && stackBox.checked && masterSelect) masterSelect.focus();
      else {
        var ip = form.querySelector('#add-ip');
        if (ip) ip.focus();
      }
    });
  });
  form.querySelectorAll('[data-add-vendor]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      vendorInput.value = btn.getAttribute('data-add-vendor') || '';
      if (crumb) crumb.textContent = 'UPS · ' + (btn.textContent || '');
      if (factoryBox && !factoryOnly) factoryBox.checked = false;
      filterTemplates();
      paintFactory();
      show('fields');
      var ip = form.querySelector('#add-ip');
      if (ip) ip.focus();
    });
  });
  form.querySelectorAll('[data-add-back]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      if (btn.getAttribute('data-add-back') === 'kind' || kindInput.value !== 'ups') {
        kindInput.value = '';
        vendorInput.value = '';
        show('kind');
        var first = kindStep.querySelector('button');
        if (first) first.focus();
        return;
      }
      vendorInput.value = '';
      show('vendor');
    });
  });
  if (factoryBox) factoryBox.addEventListener('change', paintFactory);
  if (stackBox) stackBox.addEventListener('change', function () {
    paintStack();
    if (stackBox.checked && masterSelect) masterSelect.focus();
  });
  if (masterSelect) masterSelect.addEventListener('change', fillFromMaster);
  document.addEventListener('click', function (ev) {
    var opener = ev.target.closest ? ev.target.closest('[data-open-modal="modal-add-device"]') : null;
    if (!opener) return;
    resetWizard();
    setTimeout(function () {
      var live = kindStep.querySelector('button');
      if (live) live.focus();
    }, 0);
  });
})();
</script>
JS;
    ba_users_modal_close();
}

function page_devices(PDO $db, array $user): void {
    $canEditDevices = ba_can_edit_device($user, null);
    $canAssign = ba_can($user, 'edit_devices_all');
    $canDefaultUps = ba_editor($user, 'edit_org');
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = (string)($_POST['act'] ?? 'add');
        if ($act === 'card_settings') {
            try {
                $queued = ba_queue_card_settings($db, $user);
                if (ba_card_settings_wants_json()) {
                    $jobId = (int)$queued['job_id'];
                    ba_card_settings_json([
                        'ok' => true,
                        'job_id' => $jobId,
                        'message' => (string)$queued['message'],
                        'job_url' => ba_href('/writes/job?id=' . $jobId),
                    ]);
                }
                header('Location: ' . ba_href('/devices?job=' . (int)$queued['job_id'] . '&msg=' . rawurlencode($queued['message'])));
            } catch (Throwable $e) {
                ba_audit($db, 'card_settings_rejected', 'write_job', null, $e->getMessage());
                if (ba_card_settings_wants_json()) {
                    ba_card_settings_json(['ok' => false, 'message' => $e->getMessage()], 400);
                }
                header('Location: ' . ba_href('/devices?bad=1&msg=' . rawurlencode($e->getMessage())));
            }
            exit;
        }
        if ($act === 'assign_department') {
            if (!$canAssign) {
                http_response_code(403);
                echo 'Not allowed';
                return;
            }
            $choice = ba_device_department_choice($user);
            if ($choice !== null) {
                $exists = ba_access_exec($db, 'SELECT id FROM departments WHERE id=? AND is_active=1', [$choice])->fetch();
                if (!$exists) {
                    $choice = null;
                }
            }
            $ids = $_POST['device_ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            $n = 0;
            foreach ($ids as $rawId) {
                $did = (int)$rawId;
                if ($did < 1) {
                    continue;
                }
                ba_pp_exec($db, 'UPDATE devices SET department_id=? WHERE id=?', [$choice, $did]);
                $n++;
            }
            ba_audit($db, 'assign_department', 'device', null, 'n='.$n);
            header('Location: ' . ba_href('/devices?msg=' . rawurlencode($n > 0 ? 'Assigned '.$n.' devices' : 'Select at least one device')));
            exit;
        }
        if ($act === 'apply_template') {
            if (!$canAssign) {
                http_response_code(403);
                echo 'Not allowed';
                return;
            }
            $ids = $_POST['device_ids'] ?? [];
            if (!is_array($ids)) {
                $ids = [];
            }
            $picked = [];
            foreach ($ids as $rawId) {
                $did = (int)$rawId;
                if ($did > 0) {
                    $picked[$did] = $did;
                }
            }
            $tid = (int)($_POST['template_id'] ?? 0);
            if (!$picked) {
                header('Location: ' . ba_href('/devices?msg=' . rawurlencode('Select at least one device')));
                exit;
            }
            if ($tid < 1) {
                header('Location: ' . ba_href('/devices?msg=' . rawurlencode('Choose a template')));
                exit;
            }
            $ok = 0;
            $failed = [];
            foreach ($picked as $did) {
                try {
                    ba_apply_template($db, $did, $tid);
                    $ok++;
                } catch (Throwable $e) {
                    $failed[] = $e->getMessage();
                }
            }
            ba_audit($db, 'apply_template', 'device', (string)$tid, 'n='.$ok.' fail='.count($failed));
            if ($ok > 0) {
                $msg = 'Applied the template to '.$ok.($ok === 1 ? ' device' : ' devices');
            } else {
                $msg = 'The template was not applied';
            }
            if ($failed) {
                $msg .= '. '.$failed[0];
                if (count($failed) > 1) {
                    $msg .= ' ('.count($failed).' devices could not be updated)';
                }
            }
            header('Location: ' . ba_href('/devices?msg=' . rawurlencode($msg)));
            exit;
        }
        if ($act === 'add_default') {
            if (!$canDefaultUps) {
                http_response_code(403);
                echo 'Not allowed';
                return;
            }
            try {
                $queued = ba_queue_default_ups($db, $user, $_POST);
                $jobId = (int)$queued['job_id'];
                header('Location: ' . ba_href('/devices?job=' . $jobId . '&job_kind=provision&msg=' . rawurlencode((string)$queued['message'])));
            } catch (Throwable $e) {
                header('Location: ' . ba_href('/devices?bad=1&msg=' . rawurlencode($e->getMessage())));
            }
            exit;
        }
        if ($act === 'pull_config') {
            if (!ba_editor($user, 'edit_writes')) {
                http_response_code(403);
                echo 'Not allowed';
                return;
            }
            try {
                $queued = ba_queue_config_profiles($db, $user, (array)($_POST['device_ids'] ?? []), (string)($_POST['template_name'] ?? ''));
                $jobId = (int)$queued['job_id'];
                header('Location: ' . ba_href('/devices?job=' . $jobId . '&job_kind=pull&msg=' . rawurlencode((string)$queued['message'])));
            } catch (Throwable $e) {
                header('Location: ' . ba_href('/devices?bad=1&msg=' . rawurlencode($e->getMessage())));
            }
            exit;
        }
        if ($act === 'apply_config') {
            if (!ba_editor($user, 'edit_writes') && !ba_editor($user, 'edit_org')) {
                http_response_code(403);
                echo 'Not allowed';
                return;
            }
            try {
                $queued = ba_queue_apply_config(
                    $db,
                    $user,
                    (array)($_POST['device_ids'] ?? []),
                    (int)($_POST['config_id'] ?? 0),
                    isset($_POST['factory_login']),
                    (string)($_POST['confirm'] ?? '')
                );
                $jobId = (int)$queued['job_id'];
                header('Location: ' . ba_href('/devices?job=' . $jobId . '&job_kind=apply&msg=' . rawurlencode((string)$queued['message'])));
            } catch (Throwable $e) {
                header('Location: ' . ba_href('/devices?bad=1&msg=' . rawurlencode($e->getMessage())));
            }
            exit;
        }
        if ($canEditDevices && $act === 'add') {
            if ((string)($_POST['add_stack_member'] ?? '') === '1') {
                $made = ba_add_stack_member($db, $user, $_POST);
                if ($made['error'] !== '') {
                    header('Location: ' . ba_href('/devices?bad=1&msg=' . rawurlencode($made['error'])));
                    exit;
                }
                $newId = (int)$made['id'];
                if ($made['template_error'] !== '') {
                    header('Location: ' . ba_href('/device?id=' . $newId . '&err=' . rawurlencode($made['template_error'])));
                    exit;
                }
                ba_audit($db, 'add_device', 'device', (string)$newId);
                $offer = empty($made['used_template']) && ba_editor($user, 'edit_templates');
                header('Location: ' . ba_href('/device?id=' . $newId . ($offer ? '&save_as=1' : '')));
                exit;
            }
            $ip = trim($_POST['ip'] ?? '');
            if (filter_var($ip, FILTER_VALIDATE_IP)) {
                $kind = ba_kind_allowed((string)($_POST['kind'] ?? 'ups'), 'ups');
                try {
                    ba_add_template_guard($db, (int)($_POST['template_id'] ?? 0), $kind, ba_vendor_key((string)($_POST['vendor'] ?? '')));
                } catch (Throwable $e) {
                    header('Location: ' . ba_href('/devices?bad=1&msg=' . rawurlencode($e->getMessage())));
                    exit;
                }
                $sensor = ($kind === 'router') ? 0 : (((string)($_POST['sensor_expected'] ?? '0') === '1') ? 1 : 0);
                $db->prepare("INSERT INTO devices (ip, hostname, site, building, idf_closet, rack, circuit, load_notes, sensor_expected, is_simulated, enabled, kind) VALUES (?,?,?,?,?,?,?,?,?,0,1,?)")
                    ->execute([
                        $ip, trim($_POST['hostname'] ?? ''), trim($_POST['site'] ?? 'Hospital'),
                        trim($_POST['building'] ?? ''), trim($_POST['idf_closet'] ?? ''),
                        trim($_POST['rack'] ?? ''), trim($_POST['circuit'] ?? ''),
                        trim($_POST['load_notes'] ?? ''), $sensor,
                        $kind,
                    ]);
                $newId = ba_last_id($db);
                $usedTemplate = false;
                if ($newId > 0) {
                    ba_pp_exec($db, 'UPDATE devices SET department_id=? WHERE id=?', [ba_device_department_choice($user), $newId]);
                    $tid = (int)($_POST['template_id'] ?? 0);
                    if ($tid > 0) {
                        try {
                            ba_apply_template($db, $newId, $tid);
                            $usedTemplate = true;
                        } catch (Throwable $e) {
                            header('Location: ' . ba_href('/device?id=' . $newId . '&err=' . rawurlencode($e->getMessage())));
                            exit;
                        }
                    }
                    if (ba_editor($user, 'edit_snmp')) {
                        $cred = trim((string)($_POST['snmp_profile_id'] ?? ''));
                        if ($cred !== '') {
                            $db->prepare('UPDATE devices SET snmp_profile_id=? WHERE id=?')->execute([(int)$cred, $newId]);
                        }
                    }
                    $loginRaw = trim((string)($_POST['web_credential_id'] ?? ''));
                    if ($loginRaw !== '') {
                        $wid = ba_webcred_posted($db, $loginRaw);
                        if ($wid !== null) {
                            ba_pp_exec($db, 'UPDATE devices SET web_credential_id=? WHERE id=?', [$wid, $newId]);
                        }
                    }
                }
                ba_audit($db, 'add_device', 'device', $ip);
                if ($newId > 0) {
                    $offer = !$usedTemplate && ba_editor($user, 'edit_templates');
                    header('Location: ' . ba_href('/device?id=' . $newId . ($offer ? '&save_as=1' : '')));
                    exit;
                }
            }
            header('Location: ' . ba_href('/devices'));
            exit;
        }
    }
    $showRetired = isset($_GET['retired']);
    $filterDept = (int)($_GET['dept'] ?? 0);
    $filterKind = strtolower(trim((string)($_GET['kind'] ?? '')));
    if (!in_array($filterKind, ['ups', 'switch', 'router', 'patch_panel', 'other'], true)) {
        $filterKind = '';
    }
    $q = ba_search_needle((string)($_GET['q'] ?? ''));
    $listSql = 'SELECT d.*, t.manufacturer AS template_manufacturer FROM devices d LEFT JOIN device_templates t ON t.id=d.template_id WHERE 1=1';
    $listParams = [];
    if (!$showRetired) {
        $listSql .= ' AND d.decommissioned_at IS NULL';
    }
    if ($filterDept > 0) {
        $listSql .= ' AND d.department_id=?';
        $listParams[] = $filterDept;
    }
    if ($filterKind === 'ups') {
        $listSql .= ' AND ' . ba_ups_only_sql();
    } elseif ($filterKind !== '') {
        $listSql .= ' AND d.kind=?';
        $listParams[] = $filterKind;
    }
    if ($q !== '') {
        $like = '%' . $q . '%';
        $searchParts = [];
        foreach (['hostname', 'ip', 'serial', 'mac', 'model', 'snmp_name', 'site', 'building', 'idf_closet', 'circuit', 'rack', 'manufacturer'] as $col) {
            $searchParts[] = 'd.' . $col . ' LIKE ?';
            $listParams[] = $like;
        }
        if (ctype_digit($q) && strlen($q) <= 9) {
            $searchParts[] = 'd.id=?';
            $listParams[] = (int)$q;
        }
        $listSql .= ' AND (' . implode(' OR ', $searchParts) . ')';
    }
    $listSql .= ' ORDER BY d.is_simulated, d.building, d.idf_closet';
    $rows = ba_diag_call('device_list', static function () use ($db, $listSql, $listParams) {
        $listSt = ba_pp_exec($db, $listSql, $listParams);
        $rows = $listSt->fetchAll();
        $listSt->closeCursor();
        return $rows;
    });
    ba_layout_start('Inventory', 'devices');
    echo '<h1>Inventory</h1>';
    if (!empty($_GET['job'])) {
        $jobId = (int)$_GET['job'];
        $jobKind = (string)($_GET['job_kind'] ?? '');
        $jobLabel = $jobKind === 'provision' ? 'Provision job' : ($jobKind === 'pull' ? 'Config profile job' : ($jobKind === 'apply' ? 'Config apply job' : 'Card settings job'));
        echo '<div class="flash ok"><a href="'.h(ba_href('/writes/job?id='.$jobId)).'">'.h($jobLabel).' '.$jobId.'</a>';
        if (!empty($_GET['msg'])) {
            echo ' · '.h((string)$_GET['msg']);
        }
        echo '</div>';
    } elseif (!empty($_GET['msg'])) {
        $msgClass = !empty($_GET['bad']) ? 'err' : 'ok';
        echo '<div class="flash '.$msgClass.'">'.h((string)$_GET['msg']).'</div>';
    }
    echo '<p class="muted">The owning department is responsible for a device. Department Admins in that department can edit it, add devices for it, and decommission it. Alerts for it go to that department.</p>';
    $deptNames = [];
    foreach ($db->query('SELECT id, name, is_active FROM departments ORDER BY name') as $dep) {
        $deptNames[(int)ba_col($dep, 'id')] = (string)ba_col($dep, 'name');
    }
    $canCard = ba_card_settings_available($db, $user);
    $canProfile = ba_editor($user, 'edit_writes');
    $canApply = $canProfile || $canDefaultUps;
    $showPick = $canAssign || $canCard || $canProfile || $canApply;
    $keep = [];
    if ($filterDept > 0) {
        $keep['dept'] = (string)$filterDept;
    }
    if ($q !== '') {
        $keep['q'] = $q;
    }
    if ($filterKind !== '') {
        $keep['kind'] = $filterKind;
    }
    $withRetired = $keep;
    $withRetired['retired'] = '1';
    $hideHref = ba_href('/devices' . ($keep ? '?' . http_build_query($keep) : ''));
    $showHref = ba_href('/devices?' . http_build_query($withRetired));
    $head = '<form method="get" action="'.h(ba_href('/devices')).'" class="filters">';
    if ($showRetired) {
        $head .= '<input type="hidden" name="retired" value="1">';
    }
    $head .= '<input type="search" name="q" value="'.h($q).'" placeholder="Host, IP, serial, closet" aria-label="Search inventory" autocomplete="off">';
    $head .= '<select name="dept" aria-label="Department"><option value="">All departments</option>';
    foreach ($deptNames as $id => $name) {
        $head .= '<option value="'.$id.'"'.($filterDept === $id ? ' selected' : '').'>'.h($name).'</option>';
    }
    $head .= '</select><select name="kind" aria-label="Kind"><option value="">All kinds</option>';
    foreach (['ups' => 'UPS', 'switch' => 'Switch', 'router' => 'Router', 'patch_panel' => 'Patch panel', 'other' => 'Other'] as $kindKey => $kindLabel) {
        $head .= '<option value="'.$kindKey.'"'.($filterKind === $kindKey ? ' selected' : '').'>'.h($kindLabel).'</option>';
    }
    $head .= '</select><button>Filter</button>';
    if ($showRetired) {
        $head .= '<a href="'.h($hideHref).'">Hide decommissioned</a>';
    } else {
        $head .= '<a href="'.h($showHref).'">Show decommissioned</a>';
    }
    $head .= '</form>';
    if ($canAssign) {
        $head .= '<button type="button" class="btn" data-open-modal="modal-apply-template">Apply template</button>';
        $head .= '<button type="button" class="btn" data-open-modal="modal-assign-department">Assign department</button>';
    }
    if ($canCard) {
        $head .= '<button type="button" class="btn" data-open-modal="modal-card-settings">Card settings</button>';
    }
    if ($canProfile) {
        $head .= '<button type="button" class="btn" data-open-modal="modal-pull-config">Create config profile</button>';
    }
    if ($canApply) {
        $head .= '<button type="button" class="btn" data-open-modal="modal-apply-config">Apply config profile</button>';
    }
    if ($canEditDevices || $canDefaultUps) {
        $head .= '<button type="button" class="btn" data-open-modal="modal-add-device">Add device</button>';
    }
    ba_card_open('Devices', $head, 'inventory');
    echo '<table><thead><tr>';
    if ($showPick) {
        echo '<th><input type="checkbox" data-device-select-all aria-label="Select all" title="Select all"></th>';
    }
    echo '<th>Kind</th><th>IP</th><th>Host</th><th>Model</th><th>Template</th><th>Serial</th><th>Department</th><th>Closet</th><th>Rack / U</th></tr></thead><tbody>';
    $tplNames = [];
    foreach ($db->query('SELECT id, manufacturer, model FROM device_templates') as $t) {
        $tplNames[(int)$t['id']] = trim(($t['manufacturer'] ? $t['manufacturer'].' ' : '').$t['model']);
    }
    foreach ($rows as $r) {
        $u = $r['position_u'] ? ('U'.(int)$r['position_u']) : '';
        $retired = trim((string)ba_col($r, 'decommissioned_at', '')) !== '';
        echo '<tr>';
        if ($showPick) {
            $pickThis = $canAssign || ($canCard && ba_device_is_cyberpower($r) && ba_can_edit_device($user, $r)) || (($canProfile || $canApply) && ba_device_can_pull_config($r));
            echo '<td>';
            if ($pickThis) {
                echo '<input type="checkbox" name="device_ids[]" value="'.(int)$r['id'].'">';
            }
            echo '</td>';
        }
        echo '<td>'.h(ba_kind_label($r['kind'] ?? 'ups')).($retired ? ' <span class="muted">decommissioned</span>' : '').'</td>';
        $hostCell = trim((string)$r['hostname']);
        if ($hostCell === '') {
            $hostCell = ba_stack_member_label($r);
        }
        echo '<td><a href="/device.php?id='.(int)$r['id'].'">'.h($r['ip'] ?: '—').'</a></td><td>'.h($hostCell).'</td><td>'.h($r['model']).'</td>';
        echo '<td>';
        if (!empty($r['template_id']) && isset($tplNames[(int)$r['template_id']])) {
            echo '<a href="'.h(ba_href('/templates?id='.(int)$r['template_id'])).'">'.h($tplNames[(int)$r['template_id']]).'</a>';
        } else echo '—';
        echo '</td><td>'.h($r['serial']).'</td><td>'.h($deptNames[(int)ba_col($r, 'department_id')] ?? '—').'</td><td>'.h($r['building'].' / '.$r['idf_closet']).'</td>';
        echo '<td>';
        if (!empty($r['rack_id'])) echo '<a href="'.h(ba_href('/rack?id='.(int)$r['rack_id'])).'">'.h(($r['rack'] ?: 'rack').' '.$u).'</a>';
        elseif ((int)ba_col($r, 'on_floor', 0) === 1) {
            $floorGid = (int)ba_col($r, 'group_id', 0);
            if ($floorGid > 0) echo '<a href="'.h(ba_href('/idfs?group='.$floorGid)).'">Floor</a>';
            else echo 'Floor';
        }
        else echo h($r['rack'] ?: '—');
        echo '</td></tr>';
    }
    if (!$rows) {
        $empty = $q !== '' ? 'No devices match this search.' : 'No devices in this list.';
        echo '<tr><td colspan="'.($showPick ? 10 : 9).'" class="muted">'.h($empty).'</td></tr>';
    }
    echo '</tbody></table>';
    if ($showPick) {
        echo <<<'JS'
<script>
(function () {
  var boxes = document.querySelectorAll('input[name="device_ids[]"]');
  var masters = document.querySelectorAll('[data-device-select-all]');
  function paint(checked, mixed) {
    masters.forEach(function (master) {
      master.checked = checked;
      master.indeterminate = mixed;
    });
  }
  function sync() {
    var n = 0;
    boxes.forEach(function (box) { if (box.checked) n++; });
    paint(boxes.length > 0 && n === boxes.length, n > 0 && n < boxes.length);
  }
  masters.forEach(function (master) {
    master.addEventListener('change', function () {
      var on = master.checked;
      boxes.forEach(function (box) { box.checked = on; });
      paint(on, false);
    });
  });
  boxes.forEach(function (box) { box.addEventListener('change', sync); });
  document.addEventListener('submit', function (ev) {
    var form = ev.target;
    if (!form || !form.getAttribute || form.getAttribute('data-copy-devices') !== '1') return;
    form.querySelectorAll('input[data-picked-device="1"]').forEach(function (node) { node.remove(); });
    var count = 0;
    boxes.forEach(function (box) {
      if (!box.checked) return;
      var hidden = document.createElement('input');
      hidden.type = 'hidden';
      hidden.name = 'device_ids[]';
      hidden.value = box.value;
      hidden.setAttribute('data-picked-device', '1');
      form.appendChild(hidden);
      count++;
    });
    var need = form.querySelector('[data-need-devices]');
    if (!count) {
      ev.preventDefault();
      if (need) need.hidden = false;
      return;
    }
    if (need) need.hidden = true;
  });
  document.addEventListener('click', function (ev) {
    var opener = ev.target.closest ? ev.target.closest('[data-open-modal]') : null;
    if (!opener) return;
    var modal = document.getElementById(opener.getAttribute('data-open-modal') || '');
    if (!modal) return;
    var need = modal.querySelector('[data-need-devices]');
    if (!need) return;
    var n = 0;
    boxes.forEach(function (box) { if (box.checked) n++; });
    need.hidden = n > 0;
  });
})();
</script>
JS;
    }
    ba_card_close();
    if ($canAssign) {
        ba_users_modal_open('modal-apply-template', 'Apply template', false);
        echo '<form method="post" class="stack" data-copy-devices="1">';
        echo '<input type="hidden" name="act" value="apply_template">';
        echo '<p class="muted" data-need-devices hidden>Select at least one device in the list.</p>';
        echo '<label for="apply-template-id">Template</label><select id="apply-template-id" name="template_id">'.ba_template_options($db).'</select>';
        echo '<p class="muted">Apply template sets the model, height, outlets, credentials, and model profile on the checked devices. When the template has no credentials or model profile, those stay as they are on each device.</p>';
        echo '<button>Apply template</button></form>';
        ba_users_modal_close();
        ba_users_modal_open('modal-assign-department', 'Assign department', false);
        echo '<form method="post" class="stack" data-copy-devices="1">';
        echo '<input type="hidden" name="act" value="assign_department">';
        echo '<p class="muted" data-need-devices hidden>Select at least one device in the list.</p>';
        echo '<label for="assign-department-id">Department</label><select id="assign-department-id" name="department_id"><option value="">(no department)</option>';
        foreach ($db->query('SELECT id, name FROM departments WHERE is_active=1 ORDER BY name') as $dep) {
            echo '<option value="'.(int)ba_col($dep, 'id').'">'.h((string)ba_col($dep, 'name')).'</option>';
        }
        echo '</select>';
        echo '<p class="muted">The owning department receives alerts for these devices and can edit them.</p>';
        echo '<button>Assign department</button></form>';
        ba_users_modal_close();
    }
    if ($canProfile) {
        ba_users_modal_open('modal-pull-config', 'Create config profile', false);
        echo '<form method="post" class="stack" data-copy-devices="1" action="'.h(ba_href('/devices')).'">';
        echo '<input type="hidden" name="act" value="pull_config">';
        echo '<p class="muted" data-need-devices hidden>Select at least one UPS in the list.</p>';
        echo '<label for="pull-profile-name">Profile name</label><input id="pull-profile-name" name="template_name" maxlength="128" autocomplete="off">';
        echo '<p class="muted">Reads the saved configuration from each checked UPS and stores a config profile. The file stays outside the website. When one UPS is checked, the profile uses the name above. Leave that name blank to use the hostname. When several UPS units are checked, each profile uses that UPS hostname. A switch, router, or patch panel is not a UPS card.</p>';
        echo '<button>Create config profile</button></form>';
        ba_users_modal_close();
    }
    if ($canApply) {
        ba_apply_config_modal($db, ba_href('/devices'), true);
    }
    if ($canCard) {
        ba_card_settings_modal(true);
    }
    if ($canEditDevices || $canDefaultUps) {
        ba_add_device_modal($db, $user, $canEditDevices, $canDefaultUps);
    }
    ba_layout_end();
}

function ba_render_device_face(string $caption, string $src, string $empty, bool $side = false): void
{
    $emptyClass = $src === '' ? ' is-empty' : '';
    $sideClass = ($side && $src !== '') ? ' is-side' : '';
    $alt = ($side && $src !== '') ? $caption . ', side standing' : $caption;
    echo '<figure class="dev-face"><figcaption>' . h($caption) . '</figcaption>';
    echo '<div class="dev-shot' . $emptyClass . $sideClass . '">';
    if ($src !== '') {
        echo '<a href="' . h($src) . '" target="_blank" rel="noopener"><img src="' . h($src) . '" alt="' . h($alt) . '"></a>';
    } else {
        echo '<span class="dev-empty">' . h($empty) . '</span>';
    }
    echo '</div></figure>';
}

function ba_render_device_stage(array $r, array $faces, string $deptName): void
{
    $worst = ba_worst($r);
    $pill = [
        'st-ok' => 'ok',
        'st-batt' => 'batt',
        'st-warn' => 'warn',
        'st-hot' => 'hot',
        'st-down' => 'down',
    ][$worst] ?? 'ok';
    $title = trim((string)ba_col($r, 'hostname', ''));
    if ($title === '') {
        $title = trim((string)ba_col($r, 'ip', ''));
    }
    if ($title === '') {
        $title = ba_stack_member_label($r);
    }
    $bits = [];
    foreach (['site', 'building', 'idf_closet'] as $key) {
        $part = trim((string)ba_col($r, $key, ''));
        if ($part !== '') {
            $bits[] = $part;
        }
    }
    $locText = $bits !== [] ? implode(' / ', $bits) : 'Closet not set';
    $groupName = trim((string)ba_col($r, 'group_name', ''));
    $retiredAt = trim((string)ba_col($r, 'decommissioned_at', ''));
    $hasTpl = trim((string)($faces['template'] ?? '')) !== '' || (int)ba_col($r, 'template_id', 0) > 0;
    $frontEmpty = $hasTpl ? 'No front picture yet.' : 'No template yet.';
    $rearEmpty = $hasTpl ? 'No rear picture yet.' : 'No template yet.';
    $facts = [];
    $add = static function (string $label, mixed $value, bool $always = false) use (&$facts): void {
        $text = trim((string)$value);
        if ($text === '') {
            if (!$always) {
                return;
            }
            $text = '—';
        }
        $facts[] = [$label, $text];
    };
    $add('IP', ba_col($r, 'ip', ''), true);
    $add('Model', ba_col($r, 'model', ''), true);
    $add('Serial', ba_col($r, 'serial', ''), true);
    $add('Invoice number', ba_col($r, 'invoice_number', ''));
    $add('PO number', ba_col($r, 'po_number', ''));
    $add('Warranty expiration', ba_col($r, 'warranty_expires', ''));
    $add('Purchased from', ba_col($r, 'purchased_from', ''));
    $add('MAC', ba_col($r, 'mac', ''), true);
    $kindFacts = strtolower(trim((string)ba_col($r, 'kind', 'ups')));
    if ($kindFacts === '' || $kindFacts === 'ups') {
        $add('UPS firmware', ba_col($r, 'firmware', ''), true);
        $add('RMCARD', ba_col($r, 'agent_firmware', ''), true);
    } else {
        $add('Firmware', ba_col($r, 'firmware', ''), true);
    }
    $add('SNMP name', ba_col($r, 'snmp_name', ''), true);
    $comm = trim((string)ba_col($r, 'comm_state', ''));
    $add('Comm', $comm !== '' ? $comm : 'unknown', true);
    $lastOk = trim((string)ba_col($r, 'last_success', ''));
    $add('Last success', $lastOk !== '' ? $lastOk : 'never', true);
    $add('Department', $deptName !== '' ? $deptName : 'none', true);
    $add('Circuit', ba_col($r, 'circuit', ''));
    if ($groupName !== '') {
        $add('Group', $groupName);
    }
    $add('Manufacturer', ba_col($r, 'manufacturer', ''));
    $add('Install', ba_col($r, 'install_date', ''));
    $add('Last battery', ba_col($r, 'last_battery_replacement', ''));
    $add('Replace by', ba_col($r, 'warranty_replace_by', ''));
    $humShow = ba_col($r, 'climate_hum');
    if ($humShow === null || $humShow === '') {
        $humShow = ba_col($r, 'humidity_pct');
    }
    if ($humShow !== null && $humShow !== '') {
        $add('Humidity', ba_fmt($humShow, '%', 0));
    }
    $outV = ba_col($r, 'output_voltage');
    if ($outV !== null && $outV !== '') {
        $add('Output', ba_fmt($outV, 'V'));
    }
    $power = ba_col($r, 'power_w');
    if ($power !== null && $power !== '') {
        $add('Power', ba_fmt($power, 'W', 0));
    }
    $fails = (int)ba_col($r, 'consecutive_failures', 0);
    if ($fails > 0) {
        $add('Failed polls', (string)$fails);
    }
    $out = ba_output_text(isset($r['output_status']) ? (int)$r['output_status'] : null);
    $kindNow = strtolower(trim((string)ba_col($r, 'kind', 'ups')));
    if ($kindNow === '') {
        $kindNow = 'ups';
    }
    $isUps = $kindNow === 'ups';
    if (!$isUps && $comm !== 'ok') {
        $pill = $comm === 'down' ? 'down' : 'warn';
        $worst = $comm === 'down' ? 'st-down' : 'st-warn';
    }
    $onFloor = (int)ba_col($r, 'on_floor', 0) === 1 && (int)ba_col($r, 'rack_id', 0) < 1;
    $sideStand = function_exists('ba_picture_side_stand') && ba_picture_side_stand($r, $faces);
    echo '<section class="dev-stage ' . h($worst) . '">';
    echo '<div class="dev-faces">';
    ba_render_device_face('Front', (string)($faces['front'] ?? ''), $frontEmpty, $sideStand);
    ba_render_device_face('Rear', (string)($faces['rear'] ?? ''), $rearEmpty, $sideStand);
    $tplLabel = trim((string)($faces['template'] ?? ''));
    if ($tplLabel !== '') {
        $mountShown = strtolower(trim((string)($faces['mount_form'] ?? '')));
        $pose = $sideStand ? ' · side standing' : (($onFloor && $mountShown === 'pedestal') ? ' · pedestal' : ($onFloor ? ' · upright' : ''));
        echo '<p class="dev-tpl">Template · ' . h($tplLabel) . h($pose) . '</p>';
    } elseif ($sideStand) {
        echo '<p class="dev-tpl">Side standing</p>';
    }
    echo '</div><div class="dev-summary">';
    echo '<div class="dev-kicker">';
    echo '<span class="pill ' . h($pill) . '">' . h(ba_kind_label($kindNow)) . '</span>';
    if ($isUps) {
        echo '<span class="pill ' . h($pill) . '">' . h($out) . '</span>';
    } else {
        echo '<span class="pill ' . h($pill) . '">' . h($comm !== '' ? $comm : 'unknown') . '</span>';
    }
    if ($retiredAt !== '') {
        echo '<span class="pill down">Decommissioned</span>';
    } elseif (!(int)ba_col($r, 'enabled', 1)) {
        echo '<span class="pill down">Polling off</span>';
    }
    echo '</div>';
    echo '<h1>' . h($title) . '</h1>';
    echo '<p class="dev-where">' . h($locText);
    $rackId = (int)ba_col($r, 'rack_id', 0);
    if ($rackId > 0) {
        echo ' · <a href="' . h(ba_href('/rack?id=' . $rackId)) . '">rack ' . h((string)ba_col($r, 'rack', '')) . ' U' . (int)ba_col($r, 'position_u', 0) . '</a>';
    } elseif ($onFloor) {
        $floorGid = (int)ba_col($r, 'group_id', 0);
        if ($floorGid > 0) {
            echo ' · <a href="' . h(ba_href('/idfs?group=' . $floorGid)) . '">on the floor</a>';
        } else {
            echo ' · on the floor';
        }
    }
    echo '</p>';
    if ($retiredAt !== '') {
        echo '<p class="dev-retired">Decommissioned ' . h($retiredAt) . '. Polling is off. The record is kept.</p>';
    }
    echo '<div class="dev-meters">';
    if (!$isUps) {
        echo '<div class="dev-meter"><span>Comm</span><b>' . h($comm !== '' ? $comm : 'unknown') . '</b></div>';
        echo '<div class="dev-meter"><span>Last success</span><b>' . h($lastOk !== '' ? $lastOk : 'never') . '</b></div>';
        echo '</div>';
    } else {
    echo '<div class="dev-meter"><span>UPS</span><b>' . h($out) . '</b></div>';
    echo '<div class="dev-meter"><span>Capacity</span><b>' . h(ba_fmt($r['capacity_pct'] ?? null, '%', 0)) . '</b></div>';
    echo '<div class="dev-meter"><span>Runtime</span><b>' . h(ba_fmt($r['runtime_min'] ?? null, 'min', 0)) . '</b></div>';
    echo '<div class="dev-meter"><span>Load</span><b>' . h(ba_fmt($r['load_pct'] ?? null, '%', 0)) . '</b></div>';
    echo '<div class="dev-meter"><span>Input</span><b>' . h(ba_fmt($r['input_voltage'] ?? null, 'V')) . '</b></div>';
    echo '<div class="dev-meter"><span>Temp</span><b>';
    $presRaw = $r['sensor_present'] ?? $r['sample_sensor'] ?? null;
    $pres = ($presRaw === null || $presRaw === '') ? null : (int)$presRaw;
    $tempShow = (isset($r['climate_temp']) && $r['climate_temp'] !== null && $r['climate_temp'] !== '') ? $r['climate_temp'] : ($r['temp_f'] ?? null);
    if ($pres === 1 && ($tempShow === null || $tempShow === '')) {
        echo 'n/a';
    } elseif ($pres === 0 && $r['sensor_expected']) {
        echo 'absent';
    } elseif ($pres === null && $r['sensor_expected']) {
        echo '—';
    } else {
        echo h(ba_fmt($tempShow, '°F'));
    }
    echo '</b></div></div>';
    }
    echo '<dl class="dev-facts">';
    foreach ($facts as $fact) {
        echo '<div><dt>' . h($fact[0]) . '</dt><dd title="' . h($fact[1]) . '">' . h($fact[1]) . '</dd></div>';
    }
    echo '</dl></div></section>';
}

function page_device(PDO $db, array $user): void {
    if (function_exists('ba_ensure_topology_schema')) {
        ba_ensure_topology_schema($db);
    }
    ba_ensure_model_schema($db);
    if (function_exists('ba_ensure_parts_schema')) {
        ba_ensure_parts_schema($db);
    }
    $id = (int)($_GET['id'] ?? 0);
    $r = ba_diag_call('latest_sample', static function () use ($db, $id) {
        $st = $db->prepare(ba_latest_join() . ' WHERE d.id=?');
        $st->execute([$id]);
        $row = $st->fetch();
        $st->closeCursor();
        return $row;
    });
    if (!$r) { http_response_code(404); echo 'not found'; return; }
    $r = ba_card_attach_template_mfr($db, $r);
    $canEditThis = ba_can_edit_device($user, $r);
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['act'] ?? '') === 'card_settings') {
        try {
            if (!$canEditThis || !ba_device_is_cyberpower($r)) {
                throw new RuntimeException('Card settings are only for a CyberPower card you can edit');
            }
            $_POST['device_ids'] = [$id];
            $queued = ba_queue_card_settings($db, $user);
            if (ba_card_settings_wants_json()) {
                $jobId = (int)$queued['job_id'];
                ba_card_settings_json([
                    'ok' => true,
                    'job_id' => $jobId,
                    'message' => (string)$queued['message'],
                    'job_url' => ba_href('/writes/job?id=' . $jobId),
                ]);
            }
            header('Location: ' . ba_href('/device?id='.$id.'&job='.(int)$queued['job_id'].'&msg='.rawurlencode((string)$queued['message'])));
        } catch (Throwable $e) {
            ba_audit($db, 'card_settings_rejected', 'write_job', (string)$id, $e->getMessage());
            if (ba_card_settings_wants_json()) {
                ba_card_settings_json(['ok' => false, 'message' => $e->getMessage()], 400);
            }
            header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode($e->getMessage())));
        }
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['act'] ?? '') === 'pull_config') {
        try {
            if (!ba_editor($user, 'edit_writes')) {
                throw new RuntimeException('Not allowed');
            }
            $queued = ba_queue_config_profiles($db, $user, [$id], (string)($_POST['template_name'] ?? ''));
            header('Location: ' . ba_href('/device?id='.$id.'&job='.(int)$queued['job_id'].'&job_kind=pull&msg='.rawurlencode((string)$queued['message'])));
        } catch (Throwable $e) {
            header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode($e->getMessage())));
        }
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && (string)($_POST['act'] ?? '') === 'apply_config') {
        try {
            if (!ba_editor($user, 'edit_writes') && !ba_editor($user, 'edit_org')) {
                throw new RuntimeException('Not allowed');
            }
            $queued = ba_queue_apply_config(
                $db,
                $user,
                [$id],
                (int)($_POST['config_id'] ?? 0),
                isset($_POST['factory_login']),
                (string)($_POST['confirm'] ?? '')
            );
            header('Location: ' . ba_href('/device?id='.$id.'&job='.(int)$queued['job_id'].'&job_kind=apply&msg='.rawurlencode((string)$queued['message'])));
        } catch (Throwable $e) {
            header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode($e->getMessage())));
        }
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($canEditThis || (isset($_POST['save_owner']) && ba_can($user, 'edit_devices_all')))) {
        if ($canEditThis && function_exists('ba_parts_device_act') && ba_parts_device_act((string)($_POST['act'] ?? ''))) {
            ba_parts_handle_device($db, $id, $r);
            exit;
        }
        if (isset($_POST['decommission']) && $canEditThis) {
            ba_pp_exec($db, 'UPDATE devices SET enabled=0, decommissioned_at=? WHERE id=?', [gmdate('Y-m-d H:i:s'), $id]);
            ba_audit($db, 'decommission_device', 'device', (string)$id);
            header('Location: ' . ba_href('/device?id='.$id));
            exit;
        }
        if (isset($_POST['recommission']) && $canEditThis) {
            ba_pp_exec($db, 'UPDATE devices SET enabled=1, decommissioned_at=NULL WHERE id=?', [$id]);
            ba_audit($db, 'recommission_device', 'device', (string)$id);
            header('Location: ' . ba_href('/device?id='.$id));
            exit;
        }
        if (isset($_POST['save_as_template']) && $canEditThis && ba_editor($user, 'edit_templates')) {
            try {
                $createProfile = ba_editor($user, 'edit_snmp') && isset($_POST['create_model']);
                $created = false;
                $tid = ba_save_device_as_template(
                    $db,
                    $r,
                    (string)($_POST['manufacturer'] ?? ''),
                    (string)($_POST['model'] ?? ''),
                    (int)($_POST['u_height'] ?? 1),
                    $createProfile,
                    $created,
                    ba_mount_form_value($_POST['mount_form'] ?? '')
                );
                ba_audit($db, 'add_template', 'device_template', (string)$tid, 'device=' . $id);
                $savedFlag = $created ? 'model' : ($createProfile ? 'linked' : '1');
                header('Location: ' . ba_href('/device?id=' . $id . '&saved=' . $savedFlag));
                exit;
            } catch (Throwable $e) {
                header('Location: ' . ba_href('/device?id=' . $id . '&save_as=1&err=' . rawurlencode($e->getMessage())));
                exit;
            }
        }
        if (isset($_POST['create_model_profile']) && $canEditThis && ba_editor($user, 'edit_snmp')) {
            try {
                $pid = ba_create_model_profile(
                    $db,
                    (string)($_POST['profile_name'] ?? ''),
                    (string)($_POST['profile_vendor'] ?? ''),
                    (string)($_POST['profile_match'] ?? '')
                );
                $db->prepare('UPDATE devices SET model_profile_id=? WHERE id=?')->execute([$pid, $id]);
                ba_audit($db, 'add_model_profile', 'model_profile', (string)$pid, 'device=' . $id);
                header('Location: ' . ba_href('/models?id=' . $pid));
                exit;
            } catch (Throwable $e) {
                header('Location: ' . ba_href('/device?id=' . $id . '&err=' . rawurlencode($e->getMessage())));
                exit;
            }
        }
        if (isset($_POST['save_owner']) && ba_can($user, 'edit_devices_all')) {
            ba_pp_exec($db, 'UPDATE devices SET department_id=? WHERE id=?', [ba_device_department_choice($user), $id]);
            ba_audit($db, 'assign_department', 'device', (string)$id);
            header('Location: ' . ba_href('/device?id='.$id));
            exit;
        }
        if (isset($_POST['save'])) {
            $newIp = trim($_POST['ip'] ?? $r['ip']);
            if (!filter_var($newIp, FILTER_VALIDATE_IP)) {
                $newIp = $r['ip'];
            }
            $gid = $_POST['group_id'] === '' ? null : (int)$_POST['group_id'];
            if (ba_editor($user, 'edit_snmp')) {
                $sid = $_POST['snmp_profile_id'] === '' ? null : (int)$_POST['snmp_profile_id'];
            } else {
                $curSid = ba_col($r, 'snmp_profile_id');
                $sid = ($curSid === null || $curSid === '') ? null : (int)$curSid;
            }
            $wid = ba_webcred_posted($db, $_POST['web_credential_id'] ?? '');
            $kind = ba_kind_allowed((string)($_POST['kind'] ?? ($r['kind'] ?? 'ups')), 'ups');
            $placement = (string)($_POST['placement'] ?? '');
            if (!in_array($placement, ['rack', 'floor', 'none'], true)) {
                $placement = ((int)ba_col($r, 'on_floor', 0) === 1 && (int)ba_col($r, 'rack_id', 0) < 1) ? 'floor' : (((int)ba_col($r, 'rack_id', 0) > 0) ? 'rack' : 'none');
            }
            $rid = ($_POST['rack_id'] ?? '') === '' ? null : (int)$_POST['rack_id'];
            $pos = ($_POST['position_u'] ?? '') === '' ? null : (int)$_POST['position_u'];
            $uh = max(1, min(60, (int)($_POST['u_height'] ?? 1)));
            $face = $_POST['face'] ?? 'both';
            if (!in_array($face, ['front', 'rear', 'both'], true)) $face = 'both';
            $tid = ($_POST['template_id'] ?? '') === '' ? null : (int)$_POST['template_id'];
            $onFloorSave = 0;
            $rackText = trim($_POST['rack'] ?? '');
            if ($placement === 'floor') {
                if ($kind !== 'ups') {
                    header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode('Only a UPS can stand on the closet floor.')));
                    exit;
                }
                if (!$gid) {
                    header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode('Choose the closet group before placing this UPS on the floor.')));
                    exit;
                }
                $rid = null;
                $pos = null;
                $rackText = '';
                $onFloorSave = 1;
            } elseif ($placement === 'none') {
                $rid = null;
                $pos = null;
                $onFloorSave = 0;
            } else {
                $onFloorSave = 0;
                if (!$rid) {
                    header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode('Choose a network rack, or set placement to Not placed.')));
                    exit;
                }
            }
            $switchRole = ($kind === 'switch' && (string)($_POST['switch_role'] ?? '') === 'core') ? 'core' : null;
            $switchVrrp = ($kind === 'switch' && (string)($_POST['switch_vrrp'] ?? '') === '1') ? 1 : null;
            $switchStack = ($kind === 'switch' && (string)($_POST['switch_stack'] ?? '') === '1') ? 1 : null;
            $stackErr = ba_stack_role_error(
                $db,
                $user,
                (int)$id,
                $kind,
                $switchStack,
                (int)ba_col($r, 'stack_master_id', 0),
                $_POST
            );
            if ($stackErr !== '') {
                header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode($stackErr)));
                exit;
            }
            $db->prepare("UPDATE devices SET ip=?, hostname=?, site=?, building=?, idf_closet=?, rack=?, circuit=?, load_notes=?, install_date=?, last_battery_replacement=?, warranty_replace_by=?, sensor_expected=?, enabled=?, group_id=?, snmp_profile_id=?, web_credential_id=?, kind=?, rack_id=?, position_u=?, u_height=?, face=?, template_id=?, on_floor=? WHERE id=?")
                ->execute([
                    $newIp, trim($_POST['hostname']??''), trim($_POST['site']??''), trim($_POST['building']??''),
                    trim($_POST['idf_closet']??''), $rackText, trim($_POST['circuit']??''),
                    trim($_POST['load_notes']??''), $_POST['install_date']?:null, $_POST['last_battery_replacement']?:null,
                    $_POST['warranty_replace_by']?:null, isset($_POST['sensor_expected'])?1:0, isset($_POST['enabled'])?1:0,
                    $gid, $sid, $wid, $kind, $rid, $pos, $uh, $face, $tid, $onFloorSave, $id,
                ]);
            $db->prepare('UPDATE devices SET switch_role=?, switch_vrrp=? WHERE id=?')->execute([$switchRole, $switchVrrp, $id]);
            ba_store_stack_role($db, (int)$id, $kind, $switchStack, $_POST);
            $mpRaw = trim((string)($_POST['model_profile_id'] ?? ''));
            $mpid = $mpRaw === '' ? null : (int)$mpRaw;
            if ($mpid !== null && $mpid < 1) {
                $mpid = null;
            }
            $db->prepare('UPDATE devices SET model_profile_id=? WHERE id=?')->execute([$mpid, $id]);
            ba_pp_exec($db, 'UPDATE devices SET department_id=? WHERE id=?', [ba_device_department_choice($user), $id]);
            $enabledNow = isset($_POST['enabled']) ? 1 : 0;
            $decom = null;
            if (!$enabledNow) {
                $existing = trim((string)ba_col($r, 'decommissioned_at', ''));
                $decom = $existing !== '' ? $existing : null;
            }
            ba_pp_exec($db, 'UPDATE devices SET decommissioned_at=? WHERE id=?', [$decom, $id]);
            ba_audit($db, 'update_device', 'device', (string)$id, $newIp !== $r['ip'] ? 'ip '.$r['ip'].' -> '.$newIp : null);
            if (function_exists('ba_switch_apply_network_module')) {
                $freshSt = $db->prepare('SELECT * FROM devices WHERE id=?');
                $freshSt->execute([$id]);
                $fresh = $freshSt->fetch() ?: $r;
                $freshSt->closeCursor();
                $moduleErr = ba_switch_apply_network_module($db, (int)$id, is_array($fresh) ? $fresh : $r, (string)($_POST['network_module_id'] ?? ''));
                if ($moduleErr !== '') {
                    header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode($moduleErr)));
                    exit;
                }
            }
        }
        if (isset($_POST['apply_template'])) {
            try {
                $tid = (int)($_POST['template_id'] ?? 0);
                if ($tid < 1) throw new RuntimeException('Choose a template');
                ba_apply_template($db, $id, $tid);
                ba_audit($db, 'apply_template', 'device', (string)$id, (string)$tid);
            } catch (Throwable $e) {
                header('Location: ' . ba_href('/device?id='.$id.'&err='.rawurlencode($e->getMessage())));
                exit;
            }
            header('Location: ' . ba_href('/device?id='.$id));
            exit;
        }
        if (isset($_POST['thresh'])) {
            $db->prepare("DELETE FROM thresholds WHERE scope='device' AND device_id=?")->execute([$id]);
            $db->prepare("INSERT INTO thresholds (scope, device_id, on_battery_minutes, capacity_low, runtime_low_min, temp_high_f, temp_low_f, humidity_high, humidity_low, poll_fail_count) VALUES ('device',?,?,?,?,?,?,?,?,?)")
                ->execute([$id, (int)$_POST['on_battery_minutes'], (int)$_POST['capacity_low'], (int)$_POST['runtime_low_min'],
                    (float)$_POST['temp_high_f'], (float)$_POST['temp_low_f'], (int)$_POST['humidity_high'], (int)$_POST['humidity_low'], (int)$_POST['poll_fail_count']]);
            ba_audit($db, 'update_thresholds', 'device', (string)$id, json_encode($_POST));
        }
        header('Location: ' . ba_href('/device?id='.$id));
        exit;
    }
    $th = $db->prepare("SELECT * FROM thresholds WHERE (scope='device' AND device_id=?) OR scope='global' ORDER BY CASE scope WHEN 'device' THEN 1 ELSE 0 END DESC LIMIT 1");
    $th->execute([$id]);
    $thr = $th->fetch() ?: [];
    $th->closeCursor();
    $faces = ba_device_faces($db, $r);
    $deptName = '';
    $deptId = (int)ba_col($r, 'department_id', 0);
    if ($deptId > 0) {
        $dst = $db->prepare('SELECT name FROM departments WHERE id=?');
        $dst->execute([$deptId]);
        $deptName = trim((string)($dst->fetchColumn() ?: ''));
        $dst->closeCursor();
    }
    $pageTitle = trim((string)($r['hostname'] ?: $r['ip']));
    if ($pageTitle === '') {
        $pageTitle = ba_stack_member_label($r);
    }
    ba_layout_start($pageTitle, 'devices');
    if (!empty($_GET['err'])) echo '<div class="flash err">'.h((string)$_GET['err']).'</div>';
    if (!empty($_GET['job'])) {
        $jobId = (int)$_GET['job'];
        $jobKind = (string)($_GET['job_kind'] ?? '');
        $jobLabel = $jobKind === 'pull' ? 'Config profile job' : ($jobKind === 'apply' ? 'Config apply job' : 'Card settings job');
        echo '<div class="flash ok"><a href="'.h(ba_href('/writes/job?id='.$jobId)).'">'.h($jobLabel).' '.$jobId.'</a> is queued.';
        if (!empty($_GET['msg'])) {
            echo ' '.h((string)$_GET['msg']);
        }
        echo ' Writes shows Success or Fail when it finishes.</div>';
    }
    if (!empty($_GET['saved'])) {
        $savedText = 'Template saved. The next unit of this hardware can use it.';
        if ((string)$_GET['saved'] === 'model') {
            $savedText .= ' The model profile has no extra fields yet. Add those on Models.';
        } elseif ((string)$_GET['saved'] === 'linked') {
            $savedText .= ' It uses the model profile that already matches this model.';
        }
        echo '<div class="flash">'.h($savedText).'</div>';
    }
    $notice = (string)($_GET['notice'] ?? '');
    $imageErr = trim((string)($_GET['image'] ?? ''));
    $imageOk = $imageErr === '' ? ' The device image was updated.' : '';
    if ($notice === 'part') {
        echo '<div class="flash ok">Component saved.' . $imageOk . '</div>';
    } elseif ($notice === 'removed') {
        echo '<div class="flash ok">Component removed.' . $imageOk . '</div>';
    } elseif ($notice === 'image') {
        echo '<div class="flash ok">Device image updated.</div>';
    } elseif ($notice === 'chassis') {
        echo '<div class="flash ok">Chassis record saved.</div>';
    } elseif ($notice === 'kit') {
        $filled = (int)($_GET['parts'] ?? 0);
        if ($filled > 0) {
            $word = $filled === 1 ? 'part' : 'parts';
            echo '<div class="flash ok">Installed '.$filled.' template '.$word.'. Bays that already had a part were left alone.' . $imageOk . '</div>';
        } else {
            echo '<div class="flash">No empty bay was filled. The template kit is empty, or every bay already has a part.</div>';
        }
    }
    if ($imageErr !== '') {
        echo '<div class="flash err">' . h($imageErr) . '</div>';
    }
    ?>
    <?php
    ba_render_device_stage($r, $faces, $deptName);
    $kindPage = strtolower(trim((string)ba_col($r, 'kind', 'ups')));
    if ($kindPage === '') {
        $kindPage = 'ups';
    }
    if ($kindPage === 'switch' && function_exists('ba_render_switch_chassis')) {
        ba_render_switch_chassis($db, $user, $r, $canEditThis);
    }
    $canMakeProfile = $canEditThis && ba_editor($user, 'edit_snmp');
    ba_render_device_readings($db, $r, '');
    if ($kindPage === 'ups'):
    ?>
    <section class="ucard dev-history">
      <div class="ucard-head"><h3>History</h3></div>
      <div class="ucard-body">
    <div id="device-charts" data-id="<?= $id ?>" class="charts">
      <div><div class="legend">Capacity %</div><canvas data-series="capacity" data-color="#3ddc97"></canvas></div>
      <div><div class="legend">Runtime min</div><canvas data-series="runtime" data-color="#5b9fd4"></canvas></div>
      <div><div class="legend">Load %</div><canvas data-series="load" data-color="#f5c542"></canvas></div>
      <div><div class="legend">Input V</div><canvas data-series="vin" data-color="#d7e0ea"></canvas></div>
      <div><div class="legend">Temp °F</div><canvas data-series="temp" data-color="#ff7a45"></canvas></div>
      <div><div class="legend">Humidity %</div><canvas data-series="rh" data-color="#9fd"></canvas></div>
    </div>
      </div>
    </section>
    <?php endif; ?>
    <?php ba_device_owner_card($db, $user, $r); ?>
    <?php if ($canEditThis): ?>
    <div class="dev-settings-head" id="device-settings">
      <h2>Settings</h2>
      <?php if (ba_device_is_cyberpower($r)): ?>
        <button type="button" class="btn" data-open-modal="modal-card-settings">Card settings</button>
      <?php endif; ?>
      <?php if (ba_device_can_pull_config($r) && (ba_editor($user, 'edit_writes') || ba_editor($user, 'edit_org'))): ?>
        <?php if (ba_editor($user, 'edit_writes')): ?>
        <button type="button" class="btn" data-open-modal="modal-pull-config">Create config profile</button>
        <?php endif; ?>
        <button type="button" class="btn" data-open-modal="modal-apply-config">Apply config profile</button>
      <?php endif; ?>
    </div>
    <div class="card-board">
      <form method="post" class="ucard stack">
        <div class="ucard-head"><h3>Inventory</h3></div>
        <div class="ucard-body">
        <label>IP</label><input name="ip" value="<?= h($r['ip']) ?>">
        <label>Hostname</label><input name="hostname" value="<?= h($r['hostname']) ?>">
        <label>Group</label>
        <select name="group_id"><option value="">(none)</option><?php
          foreach ($db->query('SELECT * FROM groups ORDER BY name') as $g) {
              $sel = ((int)$r['group_id'] === (int)$g['id']) ? ' selected' : '';
              echo '<option value="'.(int)$g['id'].'"'.$sel.'>'.h($g['name']).'</option>';
          }
        ?></select>
        <label>SNMPv3 credentials</label>
        <select name="snmp_profile_id"<?= ba_editor($user, 'edit_snmp') ? '' : ' disabled' ?>><option value="">(secrets.env default)</option><?php
          foreach ($db->query('SELECT id,name FROM snmp_profiles') as $p) {
              $sel = ((int)$r['snmp_profile_id'] === (int)$p['id']) ? ' selected' : '';
              echo '<option value="'.(int)$p['id'].'"'.$sel.'>'.h($p['name']).'</option>';
          }
        ?></select>
        <label>Web/SSH/FTP login</label>
        <select name="web_credential_id"><option value="">(site default)</option><?php
          $curWeb = ba_col($r, 'web_credential_id');
          $curWebId = ($curWeb === null || $curWeb === '') ? null : (int)$curWeb;
          echo ba_webcred_options($db, $curWebId);
        ?></select>
        <p class="muted">The username and password BackAisle uses for SSH, the web card, and FTP. SNMPv3 credentials stay separate. Site default uses UPS_WEB_USER when that is set.</p>
        <label>Model profile</label>
        <select name="model_profile_id"><option value="">(automatic)</option><?php
          $curMp = (int)ba_col($r, 'model_profile_id', 0);
          foreach (ba_model_profiles($db) as $mp) {
              $sel = ($curMp === (int)$mp['id']) ? ' selected' : '';
              echo '<option value="'.(int)$mp['id'].'"'.$sel.'>'.h((string)$mp['name']).'</option>';
          }
        ?></select>
        <p class="muted">Automatic uses the model name, then the only profile on the site. A field shows on this device only after the card returns it.</p>
        <?php if ($canMakeProfile): ?>
        <p><a class="btn" href="<?= h(ba_href('/device?id=' . $id . '&new_profile=1')) ?>">Create model profile</a></p>
        <?php endif; ?>
        <label>Site</label><input name="site" value="<?= h($r['site']) ?>">
        <label>Building</label><input name="building" value="<?= h($r['building']) ?>">
        <label>IDF / closet</label><input name="idf_closet" value="<?= h($r['idf_closet']) ?>">
        <?php ba_department_field($db, $user, (int)ba_col($r, 'department_id') ?: null); ?>
        <label>Device template</label>
        <div class="filters">
          <select name="template_id"><?= ba_template_options($db, isset($r['template_id']) ? (int)$r['template_id'] : null) ?></select>
          <button name="apply_template" value="1">Apply template</button>
        </div>
        <p class="muted">Apply copies manufacturer, model, kind, U height, face, ports, VA, credentials, and the model profile from the template. Installed parts stay as they are. Primary form stays on the template and decides whether floor pictures turn.</p>
        <label>Kind</label><select name="kind" id="device-kind"><?= ba_kind_options($r['kind'] ?? 'ups') ?></select>
        <div id="switch-role-field"<?= strtolower(trim((string)($r['kind'] ?? ''))) === 'switch' ? '' : ' hidden' ?>>
          <label><input type="checkbox" name="switch_role" value="core"<?= strtolower(trim((string)ba_col($r, 'switch_role', ''))) === 'core' ? ' checked' : '' ?>> Core switch</label>
          <p class="muted">Core switches sit in the middle of the topology map. Leave this off for an edge switch. <a href="<?= h(ba_href('/topology')) ?>">Open the topology map</a>.</p>
          <label><input type="checkbox" name="switch_vrrp" value="1"<?= (int)ba_col($r, 'switch_vrrp', 0) === 1 ? ' checked' : '' ?>> VRRP pair</label>
          <p class="muted">Check this on both switches in the pair. They sit together in the middle of the topology map. Mark both as core switches to keep the pair in the middle.</p>
          <label><input type="checkbox" name="switch_stack" value="1"<?= (int)ba_col($r, 'switch_stack', 0) === 1 ? ' checked' : '' ?>> Part of a stack</label>
          <p class="muted">Check this when the switch is one of a stack. Choose Master for the switch that is managed. Choose Member for each other switch, then pick that master and the member number. Each switch stays its own inventory row. The rack picture draws a green line through the switches in the stack. Leave this off for a switch that is not stacked.</p>
          <div id="switch-stack-fields"<?= (int)ba_col($r, 'switch_stack', 0) === 1 ? '' : ' hidden' ?>>
            <?php
              $stackRoleNow = strtolower(trim((string)ba_col($r, 'stack_role', '')));
              if ($stackRoleNow !== 'master' && $stackRoleNow !== 'member') {
                  $stackRoleNow = '';
              }
              $stackMasterNow = (int)ba_col($r, 'stack_master_id', 0);
              $memberNoNow = (int)ba_col($r, 'switch_member', 0);
              $memberNoValue = ($memberNoNow >= 1 && $memberNoNow <= 8) ? (string)$memberNoNow : '';
              $masterChoices = function_exists('ba_stack_master_choices') ? ba_stack_master_choices($db, $user, (int)$id, $stackMasterNow) : [];
            ?>
            <label><input type="radio" name="stack_role" value="master"<?= $stackRoleNow === 'master' ? ' checked' : '' ?>> Master</label>
            <label><input type="radio" name="stack_role" value="member"<?= $stackRoleNow === 'member' ? ' checked' : '' ?>> Member</label>
            <div id="switch-member-fields"<?= $stackRoleNow === 'member' ? '' : ' hidden' ?>>
              <label>Master switch</label>
              <select name="stack_master_id">
                <option value="">(choose a master)</option>
                <?php foreach ($masterChoices as $choice):
                    $choiceId = (int)($choice['id'] ?? 0);
                    $sel = $choiceId === $stackMasterNow ? ' selected' : '';
                ?>
                <option value="<?= $choiceId ?>"<?= $sel ?>><?= h((string)($choice['label'] ?? 'Switch')) ?></option>
                <?php endforeach; ?>
              </select>
              <label>Member number</label>
              <input type="number" name="switch_member" min="1" max="8" value="<?= h($memberNoValue) ?>">
              <p class="muted">A member is its own asset. Leave the address empty when the master is the switch you manage. The topology map shows the master.</p>
            </div>
          </div>
          <label>Network module</label>
          <select name="network_module_id">
            <option value="">(none)</option>
            <?php
              $moduleNow = function_exists('ba_switch_network_module_id') ? ba_switch_network_module_id($db, (int)$id) : 0;
              $moduleOptions = function_exists('ba_switch_network_module_options') ? ba_switch_network_module_options($db, $moduleNow) : [];
              foreach ($moduleOptions as $opt):
                  $optId = (int)($opt['id'] ?? 0);
                  if ($optId < 1) {
                      continue;
                  }
                  $vendor = trim((string)($opt['vendor'] ?? ''));
                  $modName = trim((string)($opt['name'] ?? ''));
                  $modModel = trim((string)($opt['model'] ?? ''));
                  $bits = [];
                  if ($vendor !== '') {
                      $bits[] = $vendor;
                  }
                  $bits[] = $modName !== '' ? $modName : ($modModel !== '' ? $modModel : 'Network module');
                  if ($modModel !== '' && $modModel !== $modName) {
                      $bits[] = $modModel;
                  }
                  $sel = $optId === $moduleNow ? ' selected' : '';
            ?>
            <option value="<?= $optId ?>"<?= $sel ?>><?= h(implode(' ', $bits)) ?></option>
            <?php endforeach; ?>
          </select>
          <p class="muted">The picture is drawn on the rack. Leave this empty when this switch has no network module. The switch template needs a network module bay, and the module needs a picture.</p>
        </div>
        <?php
          $placementNow = 'none';
          if ((int)ba_col($r, 'on_floor', 0) === 1 && (int)($r['rack_id'] ?? 0) < 1) $placementNow = 'floor';
          elseif ((int)($r['rack_id'] ?? 0) > 0) $placementNow = 'rack';
        ?>
        <label>Placement</label>
        <select name="placement" id="device-placement">
          <option value="rack"<?= $placementNow === 'rack' ? ' selected' : '' ?>>In a network rack</option>
          <option value="floor"<?= $placementNow === 'floor' ? ' selected' : '' ?>>On the closet floor</option>
          <option value="none"<?= $placementNow === 'none' ? ' selected' : '' ?>>Not placed</option>
        </select>
        <p class="muted" id="placement-floor-note">A rackmount UPS on the floor stands on its side, and the front and rear pictures turn 90 degrees. A pedestal UPS stays upright. Set that on the device template. The Group above is the closet.</p>
        <div id="placement-rack-fields">
        <label>Network rack</label>
        <select name="rack_id"><option value="">(choose a rack)</option><?php
          foreach ($db->query('SELECT r.id, r.name, g.name AS gname FROM racks r JOIN groups g ON g.id=r.group_id ORDER BY g.name, r.sort_order, r.name') as $rk) {
              $sel = ((int)($r['rack_id'] ?? 0) === (int)$rk['id']) ? ' selected' : '';
              echo '<option value="'.(int)$rk['id'].'"'.$sel.'>'.h($rk['gname'].' / '.$rk['name']).'</option>';
          }
        ?></select>
        <label>Bottom U</label><input type="number" name="position_u" min="1" value="<?= h((string)($r['position_u'] ?? '')) ?>">
        <label>Face</label><select name="face"><?php
          foreach (['both'=>'both (full depth)','front'=>'front','rear'=>'rear'] as $fv=>$fl) {
              $sel = (($r['face'] ?? 'both') === $fv) ? ' selected' : '';
              echo '<option value="'.$fv.'"'.$sel.'>'.$fl.'</option>';
          }
        ?></select>
        <label>Rack label (text)</label><input name="rack" value="<?= h($r['rack']) ?>">
        </div>
        <label>Height (U)</label><input type="number" name="u_height" min="1" max="60" value="<?= h((string)($r['u_height'] ?? 1)) ?>">
        <script>
        (function () {
          var sel = document.getElementById("device-placement");
          var rack = document.getElementById("placement-rack-fields");
          var note = document.getElementById("placement-floor-note");
          var kind = document.getElementById("device-kind");
          var role = document.getElementById("switch-role-field");
          var stackBox = document.querySelector("#switch-role-field input[name=switch_stack]");
          var stackFields = document.getElementById("switch-stack-fields");
          var memberFields = document.getElementById("switch-member-fields");
          var roleRadios = document.querySelectorAll("#switch-stack-fields input[name=stack_role]");
          if (!sel || !rack || !note) return;
          function paint() {
            var ups = !kind || kind.value === "ups";
            var floorOpt = sel.querySelector("option[value=floor]");
            if (floorOpt) floorOpt.disabled = !ups;
            if (!ups && sel.value === "floor") sel.value = "none";
            rack.hidden = sel.value !== "rack";
            note.hidden = sel.value !== "floor";
            if (role) role.hidden = !kind || kind.value !== "switch";
            if (stackFields) stackFields.hidden = !stackBox || !stackBox.checked || (role && role.hidden);
            var memberOn = false;
            for (var i = 0; i < roleRadios.length; i++) {
              if (roleRadios[i].value === "member" && roleRadios[i].checked) memberOn = true;
            }
            if (memberFields) memberFields.hidden = !memberOn || (stackFields && stackFields.hidden);
          }
          sel.addEventListener("change", paint);
          if (kind) kind.addEventListener("change", paint);
          if (stackBox) stackBox.addEventListener("change", paint);
          for (var r = 0; r < roleRadios.length; r++) roleRadios[r].addEventListener("change", paint);
          paint();
        })();
        </script>
        <label>Circuit</label><input name="circuit" value="<?= h($r['circuit']) ?>">
        <label>Load notes</label><textarea name="load_notes"><?= h($r['load_notes']) ?></textarea>
        <label>Install</label><input type="date" name="install_date" value="<?= h($r['install_date']) ?>">
        <label>Last battery replacement</label><input type="date" name="last_battery_replacement" value="<?= h($r['last_battery_replacement']) ?>">
        <label>Warranty / replace-by</label><input type="date" name="warranty_replace_by" value="<?= h($r['warranty_replace_by']) ?>">
        <label><input type="checkbox" name="sensor_expected" <?= $r['sensor_expected']?'checked':'' ?>> sensor expected</label>
        <label><input type="checkbox" name="enabled" <?= $r['enabled']?'checked':'' ?>> enabled</label>
        <button name="save" value="1">Save</button>
        </div>
      </form>
      <form method="post" class="ucard stack">
        <div class="ucard-head"><h3>Thresholds (this device)</h3></div>
        <div class="ucard-body">
        <label>On battery longer than (min)</label><input name="on_battery_minutes" type="number" value="<?= h((string)($thr['on_battery_minutes']??5)) ?>">
        <label>Capacity below %</label><input name="capacity_low" type="number" value="<?= h((string)($thr['capacity_low']??30)) ?>">
        <label>Runtime below (min)</label><input name="runtime_low_min" type="number" value="<?= h((string)($thr['runtime_low_min']??15)) ?>">
        <label>Temp high °F</label><input name="temp_high_f" type="number" step="0.1" value="<?= h((string)($thr['temp_high_f']??85)) ?>">
        <label>Temp low °F</label><input name="temp_low_f" type="number" step="0.1" value="<?= h((string)($thr['temp_low_f']??50)) ?>">
        <label>Humidity high %</label><input name="humidity_high" type="number" value="<?= h((string)($thr['humidity_high']??70)) ?>">
        <label>Humidity low %</label><input name="humidity_low" type="number" value="<?= h((string)($thr['humidity_low']??20)) ?>">
        <label>Poll failures</label><input name="poll_fail_count" type="number" value="<?= h((string)($thr['poll_fail_count']??3)) ?>">
        <button name="thresh" value="1">Save thresholds</button>
        <p class="muted">Tighten a threshold against the live reading to fire an alert on the next poll.</p>
        </div>
      </form>
    </div>
    <?php endif;
    $offerSave = isset($_GET['save_as']) && $canEditThis && ba_editor($user, 'edit_templates') && (int)ba_col($r, 'template_id', 0) < 1;
    if ($offerSave) {
        $kindNow = (string)($r['kind'] ?? 'ups');
        $uhNow = (int)($r['u_height'] ?? 0);
        if ($uhNow < 1) {
            $uhNow = $kindNow === 'ups' ? 2 : 1;
        }
        ba_users_modal_open('modal-save-template', 'Save a template for the next one?', true, ba_href('/device?id=' . $id));
        echo '<form method="post" class="stack">';
        echo '<input type="hidden" name="save_as_template" value="1">';
        if (!empty($_GET['err'])) {
            echo '<div class="flash">' . h((string)$_GET['err']) . '</div>';
        }
        echo '<p class="muted">This device is already saved. A template lets the next unit of the same hardware be one choice. Close, or Not now, leaves the device without a template.</p>';
        echo '<label>Manufacturer</label><input name="manufacturer" value="' . h(trim((string)ba_col($r, 'manufacturer', ''))) . '" placeholder="CyberPower, APC, Cisco">';
        echo '<label>Model</label><input name="model" required autofocus value="' . h(trim((string)ba_col($r, 'model', ''))) . '">';
        echo '<label>Height (U)</label><input type="number" name="u_height" min="1" max="60" value="' . $uhNow . '">';
        echo '<label>Primary form</label><select name="mount_form">';
        echo '<option value="rackmount" selected>Rackmount</option><option value="pedestal">Pedestal</option></select>';
        echo '<p class="muted">Rackmount on the closet floor turns the front and rear pictures 90 degrees. Pedestal stays upright.</p>';
        if (ba_editor($user, 'edit_snmp')) {
            echo '<label><input type="checkbox" name="create_model"> Also create a model profile</label>';
            echo '<p class="muted">The profile uses this model name as its match. If a profile already matches this exact name, that profile is used instead of a second one. A new profile means a UPS with a blank model no longer uses the only profile on the site. Summary readings stay either way.</p>';
        }
        echo '<button>Save template</button> <a href="' . h(ba_href('/device?id=' . $id)) . '">Not now</a></form>';
        ba_users_modal_close();
    }
    if ($canMakeProfile) {
        $modelName = trim((string)ba_col($r, 'model', ''));
        $vendorName = trim((string)ba_col($r, 'manufacturer', ''));
        $hostName = trim((string)(($r['hostname'] ?? '') !== '' ? $r['hostname'] : $r['ip']));
        $suggest = $modelName !== '' ? $modelName : trim($vendorName . ' ' . $hostName);
        ba_users_modal_open('modal-new-model', 'Create model profile', isset($_GET['new_profile']), ba_href('/device?id=' . $id));
        echo '<form method="post" class="stack">';
        echo '<input type="hidden" name="create_model_profile" value="1">';
        echo '<label>Name</label><input name="profile_name" value="' . h($suggest) . '" required>';
        echo '<label>Vendor</label><input name="profile_vendor" value="' . h($vendorName) . '">';
        echo '<label>Match model</label><input name="profile_match" value="' . h($modelName) . '">';
        echo '<p class="muted">This device is assigned to the new profile. Other units use it when their model name contains the match text. Use the full model name. A short match such as PR also selects other units of that family. Adding a profile means a UPS with a blank model no longer uses the only profile on the site. Summary readings stay on the device page. The next page is where you add OIDs.</p>';
        echo '<button>Create model profile</button></form>';
        ba_users_modal_close();
    }
    if ($canEditThis && ba_device_is_cyberpower($r)) {
        ba_card_settings_modal(false, $id);
    }
    $canApplyThis = ba_device_can_pull_config($r) && (ba_editor($user, 'edit_writes') || ba_editor($user, 'edit_org'));
    if (ba_editor($user, 'edit_writes') && ba_device_can_pull_config($r)) {
        $profileName = trim((string)($r['hostname'] ?? ''));
        if ($profileName === '') {
            $profileName = trim((string)($r['ip'] ?? ''));
        }
        ba_users_modal_open('modal-pull-config', 'Create config profile', false);
        echo '<form method="post" class="stack" action="'.h(ba_href('/device?id='.$id)).'">';
        echo '<input type="hidden" name="act" value="pull_config">';
        echo '<label for="device-profile-name">Profile name</label><input id="device-profile-name" name="template_name" maxlength="128" value="'.h($profileName).'" required>';
        echo '<p class="muted">Reads the saved configuration from this card and stores a config profile. The file stays outside the website. The name has to be different from every other profile. The profile appears on Organization, Config profiles when the job succeeds.</p>';
        echo '<button>Create config profile</button></form>';
        ba_users_modal_close();
    }
    if ($canApplyThis) {
        ba_apply_config_modal($db, ba_href('/device?id=' . $id), false, $id);
    }
    ba_layout_end();
}

function page_admin(PDO $db, array $user): void {
    ba_require_admin();
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['diag_verbose_save'])) {
        $on = isset($_POST['diag_verbose']) ? '1' : '0';
        ba_set_setting($db, 'diag_verbose', $on);
        ba_audit($db, 'diag_verbose', 'settings', null, $on === '1' ? 'on' : 'off');
        header('Location: ' . ba_href('/admin#support'));
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['noc_save'])) {
        try {
            ba_noc_save($db);
            $_SESSION['ba_flash'] = 'NOC wall settings saved.';
            $_SESSION['ba_flash_type'] = 'ok';
        } catch (Throwable $e) {
            $_SESSION['ba_flash'] = $e->getMessage();
            $_SESSION['ba_flash_type'] = 'err';
        }
        header('Location: ' . ba_href('/admin#noc'));
        exit;
    }
    $updMsg = '';
    $updFlash = 'ok';
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['updates_save'])) {
        BackAisleUpdate::saveConfig([
            'enabled' => isset($_POST['updates_enabled']),
            'auto_check' => isset($_POST['updates_auto_check']),
            'check_interval_hours' => (int)($_POST['check_interval_hours'] ?? 24),
            'ssl_verify' => isset($_POST['updates_ssl_verify']),
            'backup_keep_count' => (int)($_POST['backup_keep_count'] ?? BackAisleBackup::HISTORY_KEEP),
        ]);
        ba_audit($db, 'updates_save', 'system', null);
        header('Location: ' . ba_href('/admin#updates'));
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_check'])) {
        try {
            $updStatus = BackAisleUpdate::checkForUpdate(true);
            ba_audit($db, 'update_check', 'system', $updStatus['latest'] ?? null, $updStatus['error'] ?? ($updStatus['source'] ?? ''));
            if (!empty($updStatus['update_available'])) {
                $updMsg = 'Update available: v' . ($updStatus['latest'] ?? '?')
                    . ' (you have v' . ($updStatus['current'] ?? '?') . ').';
                $updFlash = 'ok';
            } elseif (!empty($updStatus['ok'])) {
                $updMsg = 'You are on the latest version (v' . ($updStatus['current'] ?? '?') . ').';
                $updFlash = 'ok';
            } else {
                $updMsg = (string)($updStatus['error'] ?? 'Update check failed.');
                $updFlash = 'err';
            }
        } catch (Throwable $e) {
            $updMsg = $e->getMessage();
            $updStatus = ['ok' => false, 'error' => $e->getMessage()];
            $updFlash = 'err';
        }
        $_SESSION['ba_flash'] = $updMsg;
        $_SESSION['ba_flash_type'] = $updFlash;
        $_SESSION['ba_upd'] = $updStatus;
        header('Location: /admin.php?checked=1');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_apply'])) {
        @ini_set('max_execution_time', '600');
        @set_time_limit(600);
        @ignore_user_abort(true);
        try {
            $res = BackAisleUpdate::applyUpdate(trim((string)($_POST['target_version'] ?? '')) ?: null);
            ba_audit($db, 'update_apply', 'system', $res['version'] ?? null, $res['message'] ?? '');
            $_SESSION['ba_flash'] = $res['message'] ?? 'Updated.';
            $_SESSION['ba_flash_type'] = 'ok';
            $_SESSION['ba_upd'] = [
                'ok' => true,
                'current' => $res['version'] ?? ba_version(),
                'latest' => $res['version'] ?? ba_version(),
                'update_available' => false,
            ];
        } catch (Throwable $e) {
            ba_audit($db, 'update_apply_fail', 'system', null, $e->getMessage());
            $_SESSION['ba_flash'] = $e->getMessage();
            $_SESSION['ba_flash_type'] = 'err';
            $_SESSION['ba_upd'] = ['ok' => false, 'error' => $e->getMessage()];
        }
        header('Location: /admin.php?updated=1');
        exit;
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['update_backup_now'])) {
        try {
            $b = BackAisleUpdate::createRecoveryBackup();
            ba_audit($db, 'update_backup_now', 'system', null, basename($b['site_package']));
            $updMsg = 'Recovery backup created: '.basename($b['site_package']).' and '.basename($b['code_zip']).'.'
                . (string)($b['prune_note'] ?? '');
            $updFlash = 'ok';
        } catch (Throwable $e) {
            $updMsg = $e->getMessage();
            $updFlash = 'err';
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['install_ca'])) {
        try {
            $res = BackAisleUpdate::installCaBundle();
            $updMsg = (string)($res['message'] ?? ('CA bundle installed: ' . ($res['path'] ?? '')));
            $updFlash = 'ok';
        } catch (Throwable $e) {
            $updMsg = $e->getMessage();
            $updFlash = 'err';
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['export_site_backup'])) {
        try {
            $path = BackAisleBackup::export([
                'include_audit' => isset($_POST['include_audit']),
                'include_readings' => isset($_POST['include_readings']),
                'encrypt' => isset($_POST['encrypt_backup']),
                'password' => (string)($_POST['backup_password'] ?? ''),
            ]);
            ba_audit($db, 'export_site_backup', 'system', null, basename($path));
            $updMsg = 'Site package written: '.basename($path).' ('.BackAisleBackup::formatBytes((int)filesize($path)).').'
                . BackAisleBackup::pruneSummary(BackAisleBackup::lastPrune());
            $updFlash = 'ok';
        } catch (Throwable $e) {
            $updMsg = $e->getMessage();
            $updFlash = 'err';
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['restore_site_backup'])) {
        try {
            $name = (string)($_POST['restore_file'] ?? '');
            $path = BackAisleBackup::safeFile($name);
            if (!$path && !empty($_FILES['restore_upload']['tmp_name'])) {
                $orig = basename((string)($_FILES['restore_upload']['name'] ?? 'upload.zip'));
                $dest = BackAisleBackup::backupDir() . DIRECTORY_SEPARATOR . preg_replace('/[^A-Za-z0-9._-]/', '_', $orig);
                if (!move_uploaded_file($_FILES['restore_upload']['tmp_name'], $dest)) {
                    throw new RuntimeException('Upload failed');
                }
                $path = $dest;
            }
            if (!$path) throw new RuntimeException('Choose a site package to restore.');
            $res = BackAisleBackup::restoreLive($path, [
                'password' => (string)($_POST['restore_password'] ?? ''),
                'create_pre_backup' => isset($_POST['create_pre_backup']),
            ]);
            ba_audit($db, 'restore_site_backup', 'system', null, basename($path));
            $updMsg = $res['message'];
            $updFlash = 'ok';
        } catch (Throwable $e) {
            $updMsg = $e->getMessage();
            $updFlash = 'err';
        }
    }
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['global_thresh'])) {
        $db->prepare("UPDATE thresholds SET on_battery_minutes=?, capacity_low=?, runtime_low_min=?, temp_high_f=?, temp_low_f=?, humidity_high=?, humidity_low=?, poll_fail_count=? WHERE scope='global'")
            ->execute([(int)$_POST['on_battery_minutes'], (int)$_POST['capacity_low'], (int)$_POST['runtime_low_min'],
                (float)$_POST['temp_high_f'], (float)$_POST['temp_low_f'], (int)$_POST['humidity_high'], (int)$_POST['humidity_low'], (int)$_POST['poll_fail_count']]);
        ba_audit($db, 'update_global_thresholds', 'thresholds', 'global');
        header('Location: ' . ba_href('/admin'));
        exit;
    }
    $thr = $db->query("SELECT * FROM thresholds WHERE scope='global'")->fetch() ?: [];
    $audit = $db->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 80')->fetchAll();
    if (!empty($_SESSION['ba_flash'])) {
        $updMsg = (string)$_SESSION['ba_flash'];
        unset($_SESSION['ba_flash']);
    }
    if (!empty($_SESSION['ba_flash_type'])) {
        $updFlash = (string)$_SESSION['ba_flash_type'];
        unset($_SESSION['ba_flash_type']);
    }
    if (!empty($_SESSION['ba_upd']) && is_array($_SESSION['ba_upd'])) {
        $updStatus = $_SESSION['ba_upd'];
        unset($_SESSION['ba_upd']);
    }
    $updCfg = BackAisleUpdate::config();
    if (!isset($updStatus)) {
        $updStatus = $updCfg['auto_check'] ? BackAisleUpdate::checkForUpdate(false) : BackAisleUpdate::cachedStatus();
    }
    $packages = [];
    try { $packages = BackAisleBackup::listPackages(); } catch (Throwable $e) { $packages = []; }
    $caStatus = BackAisleUpdate::caBundleStatus();
    ba_layout_start('Admin', 'admin');
    if ($updMsg) {
        $flashCls = 'flash';
        if (in_array($updFlash, ['ok', 'info', 'err'], true)) {
            $flashCls .= ' ' . $updFlash;
        }
        echo '<div class="'.$flashCls.'">'.h($updMsg).'</div>';
    }
    ?>
    <h1>Admin</h1>
    <?php
      $hostSnap = ba_host_snapshot();
      $memPct = null;
      if ($hostSnap['mem_total']) {
          $memPct = (1 - ((float)$hostSnap['mem_free'] / (float)$hostSnap['mem_total'])) * 100;
      }
      $cpuWarn = $hostSnap['cpu_pct'] !== null && (int)$hostSnap['cpu_pct'] >= 90;
      $memWarn = $memPct !== null && $memPct >= 90;
    ?>
    <section class="ucard" id="server">
      <div class="ucard-head">
        <h3>Server</h3>
        <span class="muted">Read when this page opened</span>
      </div>
      <div class="ucard-body">
        <div class="kpis">
          <div class="kpi"><span>PHP</span><b><?= h((string)$hostSnap['php']) ?></b></div>
          <div class="kpi"><span>Operating system</span><b><?= h((string)$hostSnap['os']) ?></b></div>
          <div class="kpi"><span>Computer</span><b><?= h((string)$hostSnap['host']) ?></b></div>
          <div class="kpi <?= $cpuWarn ? 'warn' : '' ?>"><span>Processor</span><b><?= $hostSnap['cpu_pct'] === null ? 'n/a' : h((string)$hostSnap['cpu_pct'].'%') ?></b></div>
          <div class="kpi <?= $memWarn ? 'warn' : '' ?>"><span>Memory in use</span><b><?= $memPct === null ? 'n/a' : h(number_format($memPct, 0).'%') ?></b></div>
          <div class="kpi"><span>Up since boot</span><b><?= $hostSnap['uptime'] === null ? 'n/a' : h(ba_host_age((int)$hostSnap['uptime'])) ?></b></div>
          <div class="kpi"><span>BackAisle</span><b><?= h((string)$hostSnap['app']) ?></b></div>
          <div class="kpi"><span>Database</span><b><?= h((string)$hostSnap['db']) ?></b></div>
        </div>
        <?php if ($hostSnap['mem_total']): ?>
          <p class="muted">Physical memory free <?= h(ba_host_bytes((float)$hostSnap['mem_free'])) ?> of <?= h(ba_host_bytes((float)$hostSnap['mem_total'])) ?><?php if ($hostSnap['cpu_count']): ?>. Processor load is the average across <?= (int)$hostSnap['cpu_count'] ?> <?= (int)$hostSnap['cpu_count'] === 1 ? 'processor' : 'processors' ?><?php endif; ?>.</p>
        <?php elseif ($hostSnap['cpu_pct'] === null): ?>
          <p class="muted">Processor and memory could not be read.</p>
        <?php endif; ?>
        <?php if ($hostSnap['disks']): ?>
        <table>
          <thead><tr><th>Disk</th><th>Label</th><th>Used</th><th>Free</th><th>Size</th><th>Used %</th></tr></thead>
          <tbody>
          <?php foreach ($hostSnap['disks'] as $disk):
              $used = (float)$disk['total'] - (float)$disk['free'];
              $usedPct = $disk['total'] > 0 ? ($used / (float)$disk['total']) * 100 : 0;
              $diskWarn = ((float)$disk['free'] / (float)$disk['total']) < 0.10 || (float)$disk['free'] < 2 * 1073741824;
              $isSite = $hostSnap['site_drive'] !== '' && strtoupper((string)$disk['letter']) === $hostSnap['site_drive'];
          ?>
            <tr class="<?= $diskWarn ? 'st-warn' : '' ?>">
              <td><?= h((string)$disk['letter']) ?><?= $isSite ? ' site' : '' ?></td>
              <td><?= h((string)($disk['label'] !== '' ? $disk['label'] : '—')) ?></td>
              <td><?= h(ba_host_bytes($used)) ?></td>
              <td><?= h(ba_host_bytes((float)$disk['free'])) ?></td>
              <td><?= h(ba_host_bytes((float)$disk['total'])) ?></td>
              <td><?= h(number_format($usedPct, 0)) ?>%</td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
        <?php endif; ?>
        <p class="muted">PHP process <?= h(ba_host_bytes((float)$hostSnap['php_used'])) ?> of <?= h((string)$hostSnap['php_limit']) ?> (<?= h((string)$hostSnap['sapi']) ?>).<?php if ($hostSnap['ini'] !== ''): ?> Ini <?= h((string)$hostSnap['ini']) ?>.<?php endif; ?></p>
      </div>
    </section>
    <?php ba_diag_admin_section($db); ?>
    <?php
      $nocCfg = ba_noc_settings($db);
      $nocUrl = ba_noc_absolute_url((string)$nocCfg['token']);
    ?>
    <section class="ucard" id="noc">
      <div class="ucard-head">
        <h3>NOC wall</h3>
        <div class="head-actions">
          <a class="btn" href="<?= h($nocUrl) ?>" target="_blank" rel="noopener">Open NOC wall</a>
          <button type="button" class="btn" id="noc-copy">Copy link</button>
        </div>
      </div>
      <div class="ucard-body">
        <p class="muted">The wall does not ask for a login. Open the address below on a display, including a UniFi Connect Display Pro.</p>
        <p class="muted" style="word-break:break-all">Address: <code id="noc-url"><?= h($nocUrl) ?></code></p>
        <p class="muted">Each closet is the front of its racks. The number above the closet is the newest temperature sample. A warning lights yellow. A critical alarm lights red. The graphs match the Dashboard.</p>
        <p class="muted">The preview follows the sliders before you save. The display uses the saved speed, angle, and zoom on its next refresh. A new closet, rack, or unit loads the wall again.</p>
        <div class="noc-admin-split">
        <form method="post" action="<?= h(ba_href('/admin')) ?>" class="stack" id="noc-form">
          <label class="switch">
            <input type="checkbox" name="noc_auto_rotate" value="1" <?= $nocCfg['auto_rotate'] ? 'checked' : '' ?>>
            <span class="switch-ui" aria-hidden="true"></span>
            <span class="switch-label">Turn the carousel</span>
          </label>
          <p class="muted">When this is off, the closets stay at the current angle.</p>
          <label for="noc_rotate_sec">Seconds for one full turn <output id="noc_rotate_out"><?= (int)$nocCfg['rotate_sec'] ?></output></label>
          <input id="noc_rotate_sec" name="noc_rotate_sec" type="range" min="15" max="240" step="1" value="<?= (int)$nocCfg['rotate_sec'] ?>" style="width:100%">
          <label for="noc_tilt_pct">Viewing angle <output id="noc_tilt_out"><?= (int)$nocCfg['tilt_pct'] ?></output></label>
          <input id="noc_tilt_pct" name="noc_tilt_pct" type="range" min="0" max="100" step="1" value="<?= (int)$nocCfg['tilt_pct'] ?>" style="width:100%">
          <p class="muted">0 faces the closets straight on. 100 tips the carousel back.</p>
          <label for="noc_zoom_pct">Zoom <output id="noc_zoom_out"><?= (int)$nocCfg['zoom_pct'] ?></output></label>
          <input id="noc_zoom_pct" name="noc_zoom_pct" type="range" min="0" max="100" step="1" value="<?= (int)$nocCfg['zoom_pct'] ?>" style="width:100%">
          <p class="muted">0 is farther away. 100 is closer.</p>
          <label for="noc_access_token">Display token</label>
          <input id="noc_access_token" name="noc_access_token" type="text" value="<?= h((string)$nocCfg['token']) ?>" maxlength="128" autocomplete="off" spellcheck="false">
          <p class="muted">Leave the token empty when anyone who can reach the address may view the wall. Set a token when the link should stay private.</p>
          <label><input type="checkbox" name="noc_token_regenerate" value="1"> Generate a new token on save. The previous link stops working.</label>
          <button name="noc_save" value="1">Save NOC wall</button>
        </form>
        <div class="noc-admin-preview">
          <p class="muted">Preview. Save NOC wall to keep this view on the display.</p>
          <div class="noc-admin-frame" id="nocPreviewFrame">
            <iframe id="nocPreview" title="NOC wall preview" src="<?= h($nocUrl) ?>" loading="lazy" tabindex="-1"></iframe>
          </div>
        </div>
        </div>
      </div>
    </section>
    <style>
      .noc-admin-split { display:grid; grid-template-columns:minmax(18rem,26rem) minmax(0,1fr); gap:1.25rem; align-items:start; }
      .noc-admin-split > form.stack { max-width:none; }
      .noc-admin-preview { min-width:0; }
      .noc-admin-frame { position:relative; width:100%; max-width:960px; aspect-ratio:16/9; overflow:hidden; border-radius:10px; border:1px solid var(--line); background:#05080f; }
      .noc-admin-frame iframe { position:absolute; left:0; top:0; width:1920px; height:1080px; border:0; transform-origin:0 0; pointer-events:none; }
      @media (max-width:980px) { .noc-admin-split { grid-template-columns:1fr; } }
    </style>
    <script>
    (function () {
      function bind(id, outId) {
        var el = document.getElementById(id);
        var out = document.getElementById(outId);
        if (!el || !out) return;
        el.addEventListener('input', function () { out.textContent = el.value; });
      }
      bind('noc_rotate_sec', 'noc_rotate_out');
      bind('noc_tilt_pct', 'noc_tilt_out');
      bind('noc_zoom_pct', 'noc_zoom_out');
      var frame = document.getElementById('nocPreview');
      var box = document.getElementById('nocPreviewFrame');
      function previewPayload() {
        var rotate = document.getElementById('noc_rotate_sec');
        var tilt = document.getElementById('noc_tilt_pct');
        var zoom = document.getElementById('noc_zoom_pct');
        var form = document.getElementById('noc-form');
        var spin = form ? form.querySelector('input[name="noc_auto_rotate"]') : null;
        return {
          type: 'backaisle-noc-preview',
          autoRotate: !!(spin && spin.checked),
          rotateSec: rotate ? Number(rotate.value) : 70,
          tiltPct: tilt ? Number(tilt.value) : 30,
          zoomPct: zoom ? Number(zoom.value) : 64
        };
      }
      function sendPreview() {
        if (!frame || !frame.contentWindow) return;
        frame.contentWindow.postMessage(previewPayload(), window.location.origin);
      }
      function fitPreview() {
        if (!box || !frame) return;
        var w = box.clientWidth || 0;
        if (w < 40) return;
        var scale = w / 1920;
        frame.style.transform = 'scale(' + scale + ')';
        box.style.height = Math.round(1080 * scale) + 'px';
      }
      ['noc_rotate_sec', 'noc_tilt_pct', 'noc_zoom_pct'].forEach(function (id) {
        var el = document.getElementById(id);
        if (el) el.addEventListener('input', sendPreview);
      });
      var form = document.getElementById('noc-form');
      var spin = form ? form.querySelector('input[name="noc_auto_rotate"]') : null;
      if (spin) spin.addEventListener('change', sendPreview);
      window.addEventListener('message', function (ev) {
        if (ev.origin !== window.location.origin) return;
        if (!ev.data || ev.data.type !== 'backaisle-noc-preview-ready') return;
        if (!frame || ev.source !== frame.contentWindow) return;
        sendPreview();
      });
      if (frame) frame.addEventListener('load', function () { fitPreview(); sendPreview(); });
      window.addEventListener('resize', fitPreview);
      if (window.ResizeObserver && box) new ResizeObserver(fitPreview).observe(box);
      fitPreview();
      var copy = document.getElementById('noc-copy');
      var url = document.getElementById('noc-url');
      if (!copy || !url) return;
      copy.addEventListener('click', function () {
        var text = url.textContent || '';
        if (!navigator.clipboard || !navigator.clipboard.writeText) return;
        navigator.clipboard.writeText(text).then(function () { copy.textContent = 'Copied'; });
      });
    })();
    </script>
      <form method="post" class="ucard stack">
        <div class="ucard-head"><h3>Default thresholds</h3></div>
        <div class="ucard-body">
        <label>On battery minutes</label><input name="on_battery_minutes" type="number" value="<?= h((string)($thr['on_battery_minutes']??5)) ?>">
        <label>Capacity low %</label><input name="capacity_low" type="number" value="<?= h((string)($thr['capacity_low']??30)) ?>">
        <label>Runtime low min</label><input name="runtime_low_min" type="number" value="<?= h((string)($thr['runtime_low_min']??15)) ?>">
        <label>Temp high / low °F</label>
        <input name="temp_high_f" type="number" step="0.1" value="<?= h((string)($thr['temp_high_f']??85)) ?>">
        <input name="temp_low_f" type="number" step="0.1" value="<?= h((string)($thr['temp_low_f']??50)) ?>">
        <label>Humidity high / low</label>
        <input name="humidity_high" type="number" value="<?= h((string)($thr['humidity_high']??70)) ?>">
        <input name="humidity_low" type="number" value="<?= h((string)($thr['humidity_low']??20)) ?>">
        <label>Poll fail count</label><input name="poll_fail_count" type="number" value="<?= h((string)($thr['poll_fail_count']??3)) ?>">
        <button name="global_thresh" value="1">Save defaults</button>
        </div>
      </form>
    <?php
      $caOk = !empty($caStatus['found']);
      $canApply = $updStatus
          && empty($updStatus['error'])
          && !empty($updStatus['latest'])
          && version_compare((string)$updStatus['latest'], (string)($updStatus['current'] ?? ba_version()), '>');
    ?>
    <section class="ucard" id="updates">
      <div class="ucard-head">
        <h3>Updates <span class="muted">v<?= h(ba_version()) ?></span></h3>
        <div class="head-actions">
          <form method="post" action="/admin.php" <?= $caOk ? 'onsubmit="return false;"' : '' ?>>
            <button type="submit" class="btn" name="install_ca" value="1" <?= $caOk ? 'disabled' : '' ?>>Install CA certificates</button>
          </form>
          <form method="post" action="/admin.php"><button type="submit" class="btn" name="update_check" value="1">Check for updates</button></form>
          <form method="post" action="/admin.php" onsubmit="return confirm('Create a recovery backup now? Writes a full site package and an application-files zip. Does not apply an update.');">
            <button type="submit" class="btn" name="update_backup_now" value="1">Create recovery backup</button>
          </form>
          <?php if ($canApply): ?>
            <form method="post" action="/admin.php" onsubmit="return confirm('Backup this install and update to v<?= h((string)$updStatus['latest']) ?>? The site may be briefly unavailable.');">
              <input type="hidden" name="target_version" value="<?= h((string)$updStatus['latest']) ?>">
              <button type="submit" class="btn" name="update_apply" value="1">Update to v<?= h((string)$updStatus['latest']) ?></button>
            </form>
          <?php endif; ?>
        </div>
      </div>
      <div class="ucard-body">
      <p class="muted">Same flow as ColdAisle: Check for updates, then Update. If GitHub is blocked,
        jsDelivr is used. If the PHP curl extension is off, Check uses Windows curl.exe (same as the
        overlay). Keep <code>extension=curl</code> and <code>extension=openssl</code> in the site
        <code>php.ini</code> (FastCGI <code>-c</code>), not only the global CLI ini.</p>
      <?php if ($updStatus): ?>
        <?php if (!empty($updStatus['update_available'])): ?>
          <div class="flash info">Update available: v<?= h((string)$updStatus['latest']) ?> (you have v<?= h((string)$updStatus['current']) ?>)
            · <a href="<?= h((string)($updStatus['notes_url'] ?? BackAisleUpdate::changelogUrl())) ?>" target="_blank" rel="noopener">Release notes</a>
            <?php if (!empty($updStatus['notes'])): ?><pre class="update-notes"><?= h((string)$updStatus['notes']) ?></pre><?php endif; ?>
          </div>
        <?php elseif (!empty($updStatus['ok'])): ?>
          <div class="flash ok">Up to date (v<?= h((string)$updStatus['current']) ?>).
            <?php if (!empty($updStatus['latest'])): ?> Latest: v<?= h((string)$updStatus['latest']) ?>.<?php endif; ?>
            <?php if (!empty($updStatus['source'])): ?> Source: <?= h((string)$updStatus['source']) ?>.<?php endif; ?>
            <?php if (!empty($updStatus['checked_at'])): ?> Last check: <?= h((string)$updStatus['checked_at']) ?><?= !empty($updStatus['cached']) ? ' (cached)' : '' ?><?php endif; ?>
          </div>
        <?php else: ?>
          <div class="flash"><?= h((string)($updStatus['error'] ?? 'Could not check for updates.')) ?></div>
        <?php endif; ?>
      <?php endif; ?>
      <form method="post" action="/admin.php" class="stack" style="max-width:none">
        <label><input type="checkbox" name="updates_enabled" value="1" <?= !empty($updCfg['enabled'])?'checked':'' ?>> Enable update checks</label>
        <label><input type="checkbox" name="updates_auto_check" value="1" <?= !empty($updCfg['auto_check'])?'checked':'' ?>> Auto-check when opening Admin</label>
        <label>Check interval (hours)</label>
        <input type="number" min="1" max="168" name="check_interval_hours" value="<?= (int)$updCfg['check_interval_hours'] ?>">
        <label>Backups to keep</label>
        <input type="number" min="1" max="50" name="backup_keep_count" value="<?= (int)($updCfg['backup_keep_count'] ?? BackAisleBackup::HISTORY_KEEP) ?>">
        <p class="muted">Each update keeps this many site packages and this many application-file backups. Older files in those two groups are removed. The newest file in each group stays.</p>
        <label><input type="checkbox" name="updates_ssl_verify" value="1" <?= !empty($updCfg['ssl_verify'])?'checked':'' ?>> Verify TLS certificates when contacting GitHub (recommended)</label>
        <p class="muted">Requires a CA certificate list. Status:
          <?php if (!empty($caStatus['found'])): ?>
            OK <code><?= h((string)$caStatus['path']) ?></code>
          <?php else: ?>
            Missing — use <strong>Install CA certificates</strong> in the header (keeps verify enabled).
          <?php endif; ?>
        </p>
        <button name="updates_save" value="1">Save update settings</button>
      </form>
      <p class="muted">PHP zip: <?= extension_loaded('zip') ? 'loaded' : 'missing' ?>. IIS app pool needs Modify on the site folder. Restore inventory from the site package below — the <code>backup_</code> zip is files only.</p>
      </div>
    </section>

    <section class="ucard" id="backup">
      <div class="ucard-head">
        <h3>Site backup &amp; migration</h3>
        <button type="button" class="btn" data-open-modal="modal-restore">Restore package</button>
      </div>
      <div class="ucard-body">
      <p class="muted">Export a portable package of this site (SQLite database, secrets, template pictures).
        Restore on this running site below. Packages do not include IIS bindings or PHP itself.
        Encrypted packages use AES-256-GCM (<code>.baisle</code>); the password is not stored.</p>
      <form method="post" class="stack" style="max-width:none">
        <label><input type="checkbox" name="include_audit" value="1" checked> Include audit log</label>
        <label><input type="checkbox" name="include_readings" value="1" checked> Include sample / event history</label>
        <label><input type="checkbox" name="encrypt_backup" value="1"> Encrypt backup with a password</label>
        <label>Password (if encrypting)</label><input type="password" name="backup_password" autocomplete="new-password">
        <button name="export_site_backup" value="1">Download site backup</button>
      </form>
      <h3>Files on disk</h3>
      <table>
        <thead><tr><th>File</th><th>Kind</th><th>Size</th><th>When</th><th></th></tr></thead>
        <tbody>
        <?php if (!$packages): ?>
          <tr><td colspan="5" class="muted">No packages yet — create a recovery backup or site backup above.</td></tr>
        <?php endif; ?>
        <?php foreach ($packages as $p): ?>
          <tr>
            <td><code><?= h($p['name']) ?></code></td>
            <td><?= h($p['kind']) ?></td>
            <td><?= h(BackAisleBackup::formatBytes($p['bytes'])) ?></td>
            <td><?= h(date('Y-m-d H:i', $p['mtime'])) ?></td>
            <td><a href="<?= h(ba_href('/admin/backup-download?file='.rawurlencode($p['name']))) ?>">download</a></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
      </div>
    </section>
    <?php
      ba_users_modal_open('modal-restore', 'Restore on this site', false, '', true);
      echo '<form method="post" enctype="multipart/form-data" class="stack" onsubmit="return confirm(\'Restore this package onto the running site? A pre-restore backup is created if checked.\');">';
      echo '<label>Existing package</label><select name="restore_file"><option value="">(upload below)</option>';
      foreach ($packages as $p) {
          if ($p['kind'] !== 'site') {
              continue;
          }
          echo '<option value="' . h($p['name']) . '">' . h($p['name']) . ' · ' . h(BackAisleBackup::formatBytes($p['bytes'])) . '</option>';
      }
      echo '</select>';
      echo '<label>Or upload</label><input type="file" name="restore_upload" accept=".zip,.baisle">';
      echo '<label>Password (encrypted packages)</label><input type="password" name="restore_password" autocomplete="off">';
      echo '<label><input type="checkbox" name="create_pre_backup" value="1" checked> Create a pre-restore backup first</label>';
      echo '<button name="restore_site_backup" value="1">Restore site package</button></form>';
      ba_users_modal_close();
    ?>
    <section class="ucard">
      <div class="ucard-head"><h3>Audit</h3></div>
      <div class="ucard-body">
      <table><thead><tr><th>Time</th><th>User</th><th>Action</th><th>Entity</th><th>Details</th></tr></thead><tbody>
      <?php foreach ($audit as $a) echo '<tr><td>'.h($a['ts']).'</td><td>'.h($a['username']).'</td><td>'.h($a['action']).'</td><td>'.h($a['entity'].' '.$a['entity_id']).'</td><td>'.h($a['details']).'</td></tr>'; ?>
      </tbody></table>
      </div>
    </section>
    <?php
    ba_layout_end();
}

function ba_chart_num(mixed $v, bool $zeroMissing = false): ?float
{
    if ($v === null || $v === false || $v === '') {
        return null;
    }
    if (is_string($v) && trim($v) === '') {
        return null;
    }
    if (!is_numeric($v)) {
        return null;
    }
    $n = (float)$v;
    if ($zeroMissing && $n == 0.0) {
        return null;
    }
    return $n;
}

function page_api_series(PDO $db): void {
    $id = (int)($_GET['id'] ?? 0);
    $st = $db->prepare("SELECT ts, capacity_pct, runtime_min, load_pct, input_voltage, temp_f, humidity_pct FROM samples WHERE device_id=? ORDER BY ts DESC LIMIT 720");
    $st->execute([$id]);
    $rows = array_reverse($st->fetchAll());
    $pack = function (string $k, bool $zeroMissing = false) use ($rows) {
        $out = [];
        foreach ($rows as $r) $out[] = ['t' => $r['ts'], 'v' => ba_chart_num($r[$k] ?? null, $zeroMissing)];
        return $out;
    };
    header('Content-Type: application/json');
    echo json_encode([
        'capacity' => $pack('capacity_pct'),
        'runtime' => $pack('runtime_min'),
        'load' => $pack('load_pct'),
        'vin' => $pack('input_voltage'),
        'temp' => $pack('temp_f', true),
        'rh' => $pack('humidity_pct', true),
    ]);
}

function ba_dashboard_series(PDO $db, bool $withRanks = true): array {
    $power = [];
    $temp = [];
    $humid = [];
    $hourSql = "SELECT hour_ts, AVG(power_avg) pw,
            AVG(CASE WHEN temp_f_avg IS NULL OR temp_f_avg = 0 THEN NULL ELSE temp_f_avg END) tf,
            AVG(CASE WHEN humidity_avg IS NULL OR humidity_avg = 0 THEN NULL ELSE humidity_avg END) rh
            FROM samples_hourly WHERE hour_ts >= datetime('now','-7 days') GROUP BY hour_ts ORDER BY hour_ts";
    $hourRows = ba_diag_call('chart_hourly', static function () use ($db, $hourSql) {
        $st = $db->query($hourSql);
        $found = $st->fetchAll();
        $st->closeCursor();
        return $found;
    });
    foreach ($hourRows as $r) {
        $power[] = ['t' => $r['hour_ts'], 'v' => ba_chart_num($r['pw'] ?? null)];
        $temp[] = ['t' => $r['hour_ts'], 'v' => ba_chart_num($r['tf'] ?? null, true)];
        $humid[] = ['t' => $r['hour_ts'], 'v' => ba_chart_num($r['rh'] ?? null, true)];
    }
    $powerHas = false;
    foreach ($power as $pt) { if ($pt['v'] !== null) { $powerHas = true; break; } }
    if (!$power || !$powerHas) {
        $power = [];
        $temp = [];
        $humid = [];
        $sampleRows = ba_diag_call('chart_samples', static function () use ($db) {
            $st = $db->query("SELECT strftime('%Y-%m-%d %H:00:00', ts) h, AVG(power_w) pw, AVG(NULLIF(temp_f, 0)) tf, AVG(NULLIF(humidity_pct, 0)) rh FROM samples WHERE ts >= datetime('now','-2 days') GROUP BY h ORDER BY h");
            $found = $st->fetchAll();
            $st->closeCursor();
            return $found;
        });
        foreach ($sampleRows as $r) {
            $power[] = ['t' => $r['h'], 'v' => ba_chart_num($r['pw'] ?? null)];
            $temp[] = ['t' => $r['h'], 'v' => ba_chart_num($r['tf'] ?? null, true)];
            $humid[] = ['t' => $r['h'], 'v' => ba_chart_num($r['rh'] ?? null, true)];
        }
    }
    $hottest = [];
    $powerTop = [];
    if ($withRanks) {
        [$hottest, $powerTop] = ba_dashboard_ranks($db);
    }
    return ['power' => $power, 'temp' => $temp, 'humid' => $humid, 'hottest' => $hottest, 'power_top' => $powerTop];
}

function page_api_dashboard(PDO $db): void {
    header('Content-Type: application/json');
    echo json_encode(ba_dashboard_series($db));
}

/** Top IDFs by temperature and watts. Built in PHP so a missing group_id or SQL Server column case cannot blank the cards. */
function ba_dashboard_ranks(PDO $db): array
{
    $rows = [];
    try {
        $rows = ba_diag_call('latest_sample', static function () use ($db) {
            $st = $db->query(ba_latest_join() . ' WHERE ' . ba_ups_only_sql());
            $found = $st->fetchAll();
            $st->closeCursor();
            return $found ?: [];
        });
    } catch (Throwable $e) {
        return [[], []];
    }
    $by = [];
    foreach ($rows as $r) {
        $r = ba_row_lower($r);
        $key = ba_climate_group_key($r);
        if (!isset($by[$key])) {
            $host = trim((string)($r['hostname'] ?? ''));
            $stem = preg_replace('/[-_\s]*UPS[-_\s]*\d*$/i', '', $host);
            $stem = trim((string)$stem, "-_ \t");
            $name = $stem !== '' ? $stem : trim((string)($r['group_name'] ?: ($r['idf_closet'] ?: $host)));
            $by[$key] = [
                'id' => (int)($r['group_id'] ?? 0),
                'name' => $name !== '' ? $name : 'IDF',
                'temps' => [],
                'powers' => [],
            ];
        }
        $temp = ba_climate_temp($r);
        if ($temp !== null) {
            $by[$key]['temps'][] = $temp;
        }
        $watts = ba_chart_num($r['power_w'] ?? null);
        if ($watts === null && is_numeric($r['load_pct'] ?? null)) {
            $watts = (float)$r['load_pct'] * 20.0;
        }
        if ($watts !== null) {
            $by[$key]['powers'][] = $watts;
        }
    }
    $hot = [];
    $pwr = [];
    foreach ($by as $slot) {
        if ($slot['temps']) {
            $hot[] = [
                'id' => $slot['id'],
                'name' => $slot['name'],
                't' => round(array_sum($slot['temps']) / count($slot['temps']), 1),
            ];
        }
        if ($slot['powers']) {
            $pwr[] = [
                'id' => $slot['id'],
                'name' => $slot['name'],
                'w' => round(array_sum($slot['powers']), 1),
            ];
        }
    }
    usort($hot, static fn (array $a, array $b): int => $b['t'] <=> $a['t']);
    usort($pwr, static fn (array $a, array $b): int => $b['w'] <=> $a['w']);
    return [array_slice($hot, 0, 5), array_slice($pwr, 0, 5)];
}

function page_api_health(PDO $db): void {
    header('Content-Type: application/json');
    $n = (int)$db->query('SELECT COUNT(*) FROM devices')->fetchColumn();
    echo json_encode(['ok' => true, 'version' => ba_version(), 'devices' => $n]);
}
