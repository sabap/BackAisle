<?php
declare(strict_types=1);

function ba_group_norm(array $g): array {
    $n = [];
    foreach ($g as $k => $v) {
        $n[strtolower((string)$k)] = $v;
    }
    $n['id'] = (int)($n['id'] ?? 0);
    $raw = $n['parent_id'] ?? null;
    if ($raw === null || $raw === '' || $raw === false || (int)$raw === 0) {
        $n['parent_id'] = null;
    } else {
        $n['parent_id'] = (int)$raw;
    }
    return $n;
}

function ba_groups(PDO $db): array {
    $rows = $db->query('SELECT * FROM groups ORDER BY name')->fetchAll() ?: [];
    $out = [];
    foreach ($rows as $g) {
        if (is_array($g)) {
            $out[] = ba_group_norm($g);
        }
    }
    return $out;
}

function ba_group_children(array $groups, ?int $parent): array {
    $ids = [];
    foreach ($groups as $g) {
        $ids[(int)$g['id']] = true;
    }
    $out = [];
    foreach ($groups as $g) {
        $pid = $g['parent_id'] ?? null;
        if ($pid !== null && !isset($ids[(int)$pid])) {
            $pid = null;
        }
        if ($pid === $parent) {
            $out[] = $g;
        }
    }
    return $out;
}

function ba_group_options(array $groups, ?int $parent = null, string $prefix = '', ?int $skip = null, ?int $selected = null): string {
    $html = '';
    foreach (ba_group_children($groups, $parent) as $g) {
        if ($skip && (int)$g['id'] === $skip) continue;
        $sel = ($selected !== null && (int)$g['id'] === $selected) ? ' selected' : '';
        $html .= '<option value="'.(int)$g['id'].'"'.$sel.'>'.h($prefix.$g['name']).'</option>';
        $html .= ba_group_options($groups, (int)$g['id'], $prefix.'— ', $skip, $selected);
    }
    return $html;
}

function ba_group_descendant_ids(array $groups, int $root): array {
    $ids = [$root];
    $queue = [$root];
    while ($queue) {
        $cur = array_shift($queue);
        foreach (ba_group_children($groups, $cur) as $g) {
            $cid = (int)$g['id'];
            if (!in_array($cid, $ids, true)) {
                $ids[] = $cid;
                $queue[] = $cid;
            }
        }
    }
    return $ids;
}

function ba_group_path(PDO $db, ?int $id): string {
    if (!$id) return '—';
    $parts = [];
    $guard = 0;
    while ($id && $guard++ < 20) {
        $st = $db->prepare('SELECT id, parent_id, name FROM groups WHERE id=?');
        $st->execute([$id]);
        $g = $st->fetch();
        if (!$g) break;
        array_unshift($parts, $g['name']);
        $id = $g['parent_id'] ? (int)$g['parent_id'] : null;
    }
    return implode(' / ', $parts);
}

/** @param array<int, array<string, mixed>> $byId */
function ba_group_path_from_map(array $byId, ?int $id): string {
    if (!$id) {
        return '—';
    }
    $parts = [];
    $guard = 0;
    $cur = $id;
    while ($cur && $guard++ < 20) {
        if (!isset($byId[$cur])) {
            break;
        }
        array_unshift($parts, (string)$byId[$cur]['name']);
        $pid = $byId[$cur]['parent_id'] ?? null;
        $cur = $pid ? (int)$pid : 0;
    }
    return $parts ? implode(' / ', $parts) : '—';
}

/** @return array{job_id:int, message:string} */
function ba_queue_default_ups(PDO $db, array $user, array $post): array
{
    $ip = trim((string)($post['ip'] ?? ''));
    if (!filter_var($ip, FILTER_VALIDATE_IP)) {
        throw new RuntimeException('Bad IP');
    }
    $exist = $db->prepare('SELECT id FROM devices WHERE ip=?');
    $exist->execute([$ip]);
    $taken = (bool)$exist->fetch();
    $exist->closeCursor();
    if ($taken) {
        throw new RuntimeException('This address is already in inventory. Open that UPS and choose Apply config profile.');
    }
    $factoryPick = (string)($post['factory_pick'] ?? '') === '1';
    $vendor = ba_vendor_key((string)($post['vendor'] ?? ''));
    if ($factoryPick && $vendor !== '' && $vendor !== 'cyberpower') {
        throw new RuntimeException('Factory onboarding is available for CyberPower.');
    }
    $tid = (int)($post['template_id'] ?? 0);
    ba_add_template_guard($db, $tid, 'ups', $vendor);
    $rawGroup = $post['group_id'] ?? '';
    $gid = ($rawGroup === '' || $rawGroup === null) ? null : (int)$rawGroup;
    $sid = (int)($post['snmp_profile_id'] ?? 0);
    $postedHost = trim((string)($post['hostname'] ?? ''));
    if ($postedHost === '') {
        $postedHost = $ip;
    }
    $settings = ba_vendor_settings($db);
    $enforce = (int)$settings['enforce_firmware'] === 1;
    $battery = (int)$settings['set_battery_date'] === 1;
    $firmwareId = $enforce ? (int)$settings['firmware_id'] : 0;
    if ($factoryPick) {
        $apply = true;
        $configId = (int)($post['config_id'] ?? 0);
    } else {
        $apply = (int)$settings['apply_config'] === 1;
        $configId = $apply ? (int)$settings['config_template_id'] : 0;
    }
    if ($apply) {
        $chk = $db->prepare('SELECT id FROM config_templates WHERE id=?');
        $chk->execute([$configId]);
        $haveConfig = (bool)$chk->fetch();
        $chk->closeCursor();
        if ($configId < 1 || !$haveConfig) {
            throw new RuntimeException($factoryPick
                ? 'Choose a config profile.'
                : 'Choose a config profile on Power, Vendors before adding a default UPS');
        }
    }
    if ($enforce) {
        $chk = $db->prepare('SELECT id FROM firmware_images WHERE id=?');
        $chk->execute([$firmwareId]);
        $haveFirmware = (bool)$chk->fetch();
        $chk->closeCursor();
        if ($firmwareId < 1 || !$haveFirmware) {
            throw new RuntimeException('Choose an uploaded firmware version on Power, Vendors before adding a default UPS');
        }
    }
    $wid = ba_webcred_posted($db, $post['web_credential_id'] ?? '');
    ba_vendor_onboarding_login($db, $wid);
    $site = trim((string)($post['site'] ?? ''));
    if ($site === '') {
        $site = 'Hospital';
    }
    if (array_key_exists('sensor_expected', $post)) {
        $sensor = ((string)$post['sensor_expected'] === '1') ? 1 : 0;
    } else {
        $sensor = 1;
    }
    $db->prepare('INSERT INTO devices (ip, hostname, site, building, idf_closet, rack, circuit, load_notes, group_id, sensor_expected, is_simulated, enabled, va_rating, kind) VALUES (?,?,?,?,?,?,?,?,?,?,0,1,2000,?)')
        ->execute([
            $ip,
            $postedHost,
            $site,
            trim((string)($post['building'] ?? '')),
            trim((string)($post['idf_closet'] ?? '')),
            trim((string)($post['rack'] ?? '')),
            trim((string)($post['circuit'] ?? '')),
            trim((string)($post['load_notes'] ?? '')),
            $gid,
            $sensor,
            'ups',
        ]);
    $did = ba_last_id($db);
    if ($did > 0) {
        ba_pp_exec($db, 'UPDATE devices SET department_id=? WHERE id=?', [ba_device_department_choice($user), $did]);
        if ($tid > 0) {
            ba_apply_template($db, $did, $tid);
        }
        if ($sid > 0) {
            ba_pp_exec($db, 'UPDATE devices SET snmp_profile_id=? WHERE id=?', [$sid, $did]);
        }
        if ($wid !== null) {
            ba_pp_exec($db, 'UPDATE devices SET web_credential_id=? WHERE id=?', [$wid, $did]);
        }
    }
    $payload = [
        'device_id' => $did,
        'apply_config' => $apply ? 1 : 0,
        'config_id' => $configId,
        'enforce_firmware' => $enforce ? 1 : 0,
        'firmware_id' => $firmwareId,
        'set_battery_date' => $battery ? 1 : 0,
    ];
    $db->prepare("INSERT INTO write_jobs (kind,status,simulate,stop_on_error,created_by,payload_json) VALUES ('provision','queued',0,1,?,?)")
        ->execute([$user['username'], json_encode($payload)]);
    $jid = ba_last_id($db);
    $db->prepare("INSERT INTO write_job_targets (job_id,device_id,ip,hostname,status) VALUES (?,?,?,?,'queued')")
        ->execute([$jid, $did, $ip, $postedHost]);
    ba_audit($db, 'add_default_ups', 'device', (string)$did, $ip);
    if ($factoryPick) {
        $message = 'Factory UPS ' . $ip . ' queued. BackAisle signs in with the factory account and applies the selected profile. Minimum firmware and the battery date follow Power, Vendors. Job #' . $jid;
    } else {
        $message = 'Default UPS ' . $ip . ' queued. Onboarding follows the CyberPower settings on Power, Vendors. Job #' . $jid;
    }
    return [
        'job_id' => $jid,
        'message' => $message,
    ];
}

function page_org(PDO $db, array $user): void {
    ba_require_perm('edit_org');
    $tab = $_POST['tab'] ?? $_GET['tab'] ?? 'groups';
    $msg = '';
    $groups = ba_groups($db);

    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $act = $_POST['act'] ?? '';
        try {
            if ($act === 'add_group' || $act === 'add_idf') {
                $name = trim((string)($_POST['name'] ?? ''));
                if ($name === '') {
                    throw new RuntimeException('Name is required');
                }
                $rawParent = trim((string)($_POST['parent_id'] ?? ''));
                $parent = ($rawParent === '' || (int)$rawParent === 0) ? null : (int)$rawParent;
                if ($act === 'add_idf' && $parent === null) {
                    throw new RuntimeException('An IDF has to sit under a campus or building');
                }
                if ($parent !== null) {
                    $chk = $db->prepare('SELECT id FROM groups WHERE id=?');
                    $chk->execute([$parent]);
                    $found = $chk->fetchAll();
                    if (!$found) {
                        throw new RuntimeException('Pick a location that already exists');
                    }
                }
                $hold = (int)($_POST['alert_hold_sec'] ?? 180);
                if ($hold < 0) {
                    $hold = 0;
                }
                $db->prepare('INSERT INTO groups (parent_id, name, alert_hold_sec, notes) VALUES (?,?,?,?)')
                    ->execute([$parent, $name, $hold, trim((string)($_POST['notes'] ?? ''))]);
                ba_audit($db, $act, 'group', $name);
                $msg = $act === 'add_idf' ? 'IDF created' : 'Group created';
            } elseif ($act === 'save_group') {
                $id = (int)($_POST['id'] ?? 0);
                $name = trim((string)($_POST['name'] ?? ''));
                $parent = ($_POST['parent_id'] ?? '') === '' ? null : (int)$_POST['parent_id'];
                if ($id < 1 || $name === '') {
                    throw new RuntimeException('Name and group are required');
                }
                if ($parent === $id) {
                    throw new RuntimeException('A location cannot be its own parent');
                }
                if ($parent !== null) {
                    $all = ba_groups($db);
                    $desc = ba_group_descendant_ids($all, $id);
                    if (in_array($parent, $desc, true)) {
                        throw new RuntimeException('That parent is inside this location');
                    }
                }
                $db->prepare('UPDATE groups SET name=?, parent_id=?, alert_hold_sec=? WHERE id=?')
                    ->execute([$name, $parent, (int)($_POST['alert_hold_sec'] ?? 180), $id]);
                ba_audit($db, 'save_group', 'group', (string)$id, $name);
                $msg = 'Location updated';
            } elseif ($act === 'del_group') {
                $id = (int)$_POST['id'];
                $kids = $db->prepare('SELECT COUNT(*) n FROM groups WHERE parent_id=?');
                $kids->execute([$id]);
                if ((int)$kids->fetch()['n'] > 0) throw new RuntimeException('Remove subgroups first');
                $rk = $db->prepare('SELECT COUNT(*) n FROM racks WHERE group_id=?');
                $rk->execute([$id]);
                if ((int)$rk->fetch()['n'] > 0) throw new RuntimeException('Remove racks in this closet first');
                $db->prepare('UPDATE devices SET group_id=NULL WHERE group_id=?')->execute([$id]);
                $db->prepare('DELETE FROM groups WHERE id=?')->execute([$id]);
                $msg = 'Group removed';
            } elseif ($act === 'move_device') {
                $db->prepare('UPDATE devices SET group_id=? WHERE id=?')->execute([
                    $_POST['group_id'] === '' ? null : (int)$_POST['group_id'],
                    (int)$_POST['device_id'],
                ]);
                ba_audit($db, 'move_device', 'device', (string)$_POST['device_id'], 'group '.($_POST['group_id'] ?? ''));
                $msg = 'Unit moved';
            } elseif ($act === 'add_snmp' || $act === 'save_snmp') {
                ba_ensure_snmp_schema($db);
                $ownTx = !$db->inTransaction();
                if ($ownTx) {
                    $db->beginTransaction();
                }
                try {
                $id = $act === 'save_snmp' ? (int)($_POST['id'] ?? 0) : 0;
                if ($act === 'save_snmp' && $id < 1) {
                    throw new RuntimeException('Missing SNMPv3 credentials');
                }
                $prev = null;
                if ($id > 0) {
                    $st = $db->prepare('SELECT * FROM snmp_profiles WHERE id=?');
                    $st->execute([$id]);
                    $prev = $st->fetch() ?: null;
                    if (!$prev) {
                        throw new RuntimeException('Missing SNMPv3 credentials');
                    }
                }
                $name = trim((string)($_POST['name'] ?? ''));
                $userName = trim((string)($_POST['username'] ?? ''));
                if ($name === '' || $userName === '') {
                    throw new RuntimeException('Name and username are required');
                }
                if (strlen($name) > 128 || strlen($userName) > 128) {
                    throw new RuntimeException('Name or username is too long');
                }
                $style = strtolower(trim((string)($_POST['cred_style'] ?? 'authpriv')));
                $style = $style === 'password' ? 'password' : 'authpriv';
                if (array_key_exists('notes', $_POST)) {
                    $notes = trim((string)$_POST['notes']);
                } else {
                    $notes = $prev ? trim((string)($prev['notes'] ?? '')) : '';
                }
                if ($style === 'password') {
                    $authProto = 'SHA';
                    $privProto = 'AES';
                    $webUser = $prev ? trim((string)($prev['web_user'] ?? '')) : '';
                    $pw = (string)($_POST['snmp_password'] ?? '');
                    if (strlen($pw) > 128) {
                        throw new RuntimeException('Password is too long');
                    }
                    $was = $prev ? ba_snmp_cred_style($prev) : '';
                    if ($pw === '' && ($was !== 'password' || !ba_snmp_has_secret($id))) {
                        throw new RuntimeException('Password is required');
                    }
                } else {
                    $authProto = (($_POST['auth_proto'] ?? 'SHA') === 'MD5') ? 'MD5' : 'SHA';
                    $privProto = (($_POST['priv_proto'] ?? 'AES') === 'DES') ? 'DES' : 'AES';
                    $webUser = trim((string)($_POST['web_user'] ?? ''));
                    $pw = '';
                }
                if ($id < 1) {
                    $db->prepare('INSERT INTO snmp_profiles (name, username, auth_proto, priv_proto, cred_style, web_user, notes) VALUES (?,?,?,?,?,?,?)')
                        ->execute([$name, $userName, $authProto, $privProto, $style, $webUser, $notes]);
                    $id = ba_last_id($db);
                    if ($id < 1) {
                        throw new RuntimeException('Could not save SNMPv3 credentials');
                    }
                    ba_audit($db, 'add_snmp_profile', 'snmp_profile', (string)$id);
                    $msg = 'SNMPv3 credentials saved (secrets outside web root)';
                } else {
                    $db->prepare('UPDATE snmp_profiles SET name=?, username=?, auth_proto=?, priv_proto=?, cred_style=?, web_user=?, notes=? WHERE id=?')
                        ->execute([$name, $userName, $authProto, $privProto, $style, $webUser, $notes, $id]);
                    ba_audit($db, 'edit_snmp_profile', 'snmp_profile', (string)$id);
                    $msg = 'SNMPv3 credentials updated';
                }
                if ($style === 'password') {
                    ba_snmp_store_secret($id, $pw, $pw, null, 'password');
                } else {
                    $auth = (string)($_POST['auth_pass'] ?? '');
                    $priv = (string)($_POST['priv_pass'] ?? '');
                    $web = (string)($_POST['web_pass'] ?? '');
                    $leavingPassword = $prev && ba_snmp_cred_style($prev) === 'password';
                    if ($auth !== '' || $priv !== '' || $web !== '' || $leavingPassword) {
                        ba_snmp_store_secret($id, $auth, $priv !== '' ? $priv : $auth, $web !== '' ? $web : null, 'authpriv');
                    }
                }
                if ($ownTx) {
                    $db->commit();
                }
                } catch (Throwable $snmpSaveError) {
                    if ($ownTx && $db->inTransaction()) {
                        $db->rollBack();
                    }
                    throw $snmpSaveError;
                }
            } elseif ($act === 'bulk_snmp') {
                $sid = (int)($_POST['snmp_profile_id'] ?? 0);
                $gid = ($_POST['group_id'] ?? '') === '' ? null : (int)$_POST['group_id'];
                $scope = $gid ? 'group' : 'all';
                $n = ba_assign_snmp_profile($db, $sid, $scope, [], $gid);
                ba_audit($db, 'bulk_snmp', 'snmp_profile', (string)$sid, 'devices='.$n);
                $msg = 'Assigned SNMPv3 credentials to '.(int)$n.' UPS';
            } elseif ($act === 'add_login') {
                $name = ba_webcred_text((string)($_POST['name'] ?? ''), 'Name', 128);
                $username = ba_webcred_text((string)($_POST['username'] ?? ''), 'Username', 128);
                $password = ba_webcred_password((string)($_POST['password'] ?? ''), true);
                $notes = trim((string)($_POST['notes'] ?? ''));
                if (strlen($notes) > 500) {
                    throw new RuntimeException('Notes are too long');
                }
                $dup = $db->prepare('SELECT id FROM web_credentials WHERE name=?');
                $dup->execute([$name]);
                if ($dup->fetch()) {
                    throw new RuntimeException('That name is already used');
                }
                $db->prepare('INSERT INTO web_credentials (name, username, notes) VALUES (?,?,?)')
                    ->execute([$name, $username, $notes]);
                $id = ba_last_id($db);
                ba_webcred_store($id, $password);
                ba_audit($db, 'add_web_credential', 'web_credential', (string)$id, $name);
                $msg = 'Web/SSH/FTP login saved';
            } elseif ($act === 'save_login') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id < 1) {
                    throw new RuntimeException('Missing Web/SSH/FTP login');
                }
                $name = ba_webcred_text((string)($_POST['name'] ?? ''), 'Name', 128);
                $username = ba_webcred_text((string)($_POST['username'] ?? ''), 'Username', 128);
                $password = ba_webcred_password((string)($_POST['password'] ?? ''), false);
                $notes = trim((string)($_POST['notes'] ?? ''));
                if (strlen($notes) > 500) {
                    throw new RuntimeException('Notes are too long');
                }
                $dup = $db->prepare('SELECT id FROM web_credentials WHERE name=? AND id<>?');
                $dup->execute([$name, $id]);
                if ($dup->fetch()) {
                    throw new RuntimeException('That name is already used');
                }
                $cur = $db->prepare('SELECT id FROM web_credentials WHERE id=?');
                $cur->execute([$id]);
                if (!$cur->fetch()) {
                    throw new RuntimeException('Missing Web/SSH/FTP login');
                }
                if ($password === '' && !ba_webcred_has_secret($id)) {
                    throw new RuntimeException('Password is required');
                }
                $db->prepare('UPDATE web_credentials SET name=?, username=?, notes=? WHERE id=?')
                    ->execute([$name, $username, $notes, $id]);
                if ($password !== '') {
                    ba_webcred_store($id, $password);
                }
                ba_audit($db, 'edit_web_credential', 'web_credential', (string)$id, $name);
                $msg = 'Web/SSH/FTP login updated';
            } elseif ($act === 'del_login') {
                $id = (int)($_POST['id'] ?? 0);
                if ($id < 1) {
                    throw new RuntimeException('Missing Web/SSH/FTP login');
                }
                $db->exec('UPDATE devices SET web_credential_id=NULL WHERE web_credential_id=' . $id);
                $db->prepare('DELETE FROM web_credentials WHERE id=?')->execute([$id]);
                ba_webcred_forget($id);
                ba_audit($db, 'del_web_credential', 'web_credential', (string)$id);
                $msg = 'Web/SSH/FTP login removed';
            } elseif ($act === 'bulk_login') {
                $cid = (int)($_POST['web_credential_id'] ?? 0);
                $gid = ($_POST['group_id'] ?? '') === '' ? null : (int)$_POST['group_id'];
                $n = ba_assign_web_credential($db, $cid, $gid);
                ba_audit($db, 'bulk_web_credential', 'web_credential', (string)$cid, 'devices='.$n);
                $msg = 'Assigned Web/SSH/FTP login to '.(int)$n.' devices';
            } elseif ($act === 'import_pp') {
                if (empty($_FILES['zip']['tmp_name'])) throw new RuntimeException('Choose a profile.zip');
                $dest = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pp_'.bin2hex(random_bytes(4)).'.zip';
                if (!move_uploaded_file($_FILES['zip']['tmp_name'], $dest)) throw new RuntimeException('upload failed');
                try {
                    $stats = ba_import_powerpanel_zip($db, $dest);
                } finally {
                    @unlink($dest);
                }
                $msg = 'Imported ' . json_encode($stats);
                ba_audit($db, 'import_powerpanel', 'import', null, $msg);
            } elseif ($act === 'add_default') {
                $queued = ba_queue_default_ups($db, $user, $_POST);
                $msg = $queued['message'];
            } elseif ($act === 'ldap_save') {
                ba_save_ldap_settings($db, $_POST);
                if (isset($_POST['alert_hold_sec'])) {
                    ba_set_setting($db, 'alert_hold_sec', (string)(int)$_POST['alert_hold_sec']);
                }
                ba_audit($db, 'ldap_save', 'ldap', null);
                $msg = 'LDAPS settings saved';
            } elseif ($act === 'save_smtp' || $act === 'smtp_test') {
                $msg = ba_notify_org_post($db, $act, $_POST);
            } elseif ($act === 'ldap_hold') {
                ba_set_setting($db, 'alert_hold_sec', (string)(int)($_POST['alert_hold_sec'] ?? 180));
                ba_audit($db, 'ldap_hold', 'settings', null);
                $msg = 'Alert hold saved';
            } elseif ($act === 'ldap_map') {
                $db->prepare('INSERT INTO ldap_role_maps (group_token, role) VALUES (?,?)')
                    ->execute([trim($_POST['group_token']), $_POST['role'] === 'admin' ? 'admin' : 'viewer']);
                $msg = 'Role map added';
            } elseif ($act === 'ldap_map_del') {
                $db->prepare('DELETE FROM ldap_role_maps WHERE id=?')->execute([(int)$_POST['id']]);
                $msg = 'Map removed';
            } elseif ($act === 'csr') {
                $cn = trim($_POST['cn'] ?? '');
                if ($cn === '') throw new RuntimeException('CN required');
                $dir = 'C:\\ProgramData\\BackAisle\\certs';
                if (!is_dir($dir)) mkdir($dir, 0770, true);
                $safe = preg_replace('/[^A-Za-z0-9._-]/', '_', $cn);
                $py = ba_python();
                $code = rtrim(<<<'PY'
import sys
from pathlib import Path
from cryptography.hazmat.primitives import serialization, hashes
from cryptography.hazmat.primitives.asymmetric import rsa
from cryptography import x509
from cryptography.x509.oid import NameOID
import datetime
cn, d = sys.argv[1], Path(sys.argv[2])
key = rsa.generate_private_key(public_exponent=65537, key_size=2048)
key_path = d / (cn.replace("*","_") + ".key")
csr_path = d / (cn.replace("*","_") + ".csr")
key_path.write_bytes(key.private_bytes(serialization.Encoding.PEM, serialization.PrivateFormat.TraditionalOpenSSL, serialization.NoEncryption()))
csr = x509.CertificateSigningRequestBuilder().subject_name(x509.Name([
    x509.NameAttribute(NameOID.COMMON_NAME, cn)
])).sign(key, hashes.SHA256())
csr_path.write_bytes(csr.public_bytes(serialization.Encoding.PEM))
print(key_path)
print(csr_path)
PY);
                $out = [];
                exec(escapeshellarg($py).' -c '.escapeshellarg($code).' '.escapeshellarg($cn).' '.escapeshellarg($dir), $out, $rc);
                if ($rc !== 0 || count($out) < 2) throw new RuntimeException('CSR failed: '.implode("\n", $out));
                $db->prepare('INSERT INTO certs (name, cn, key_path, csr_path, notes) VALUES (?,?,?,?,?)')
                    ->execute([$cn, $cn, $out[0], $out[1], 'AD PKI CSR']);
                ba_audit($db, 'csr', 'cert', $cn);
                $msg = 'Key + CSR written under ProgramData\\BackAisle\\certs (not web-accessible)';
            } elseif ($act === 'cert_upload') {
                $id = (int)$_POST['cert_id'];
                if (empty($_FILES['cert']['tmp_name'])) throw new RuntimeException('Choose .crt / .pem / .p12 / .pkcs12');
                $dir = 'C:\\ProgramData\\BackAisle\\certs';
                $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $_FILES['cert']['name']);
                $dest = $dir.DIRECTORY_SEPARATOR.$name;
                move_uploaded_file($_FILES['cert']['tmp_name'], $dest);
                $db->prepare('UPDATE certs SET cert_path=? WHERE id=?')->execute([$dest, $id]);
                $msg = 'Certificate stored (not served by IIS)';
            } elseif ($act === 'push_cert') {
                $cid = (int)$_POST['cert_id'];
                $ids = array_map('intval', (array)($_POST['targets'] ?? []));
                if (!$ids) throw new RuntimeException('Select targets');
                $sim = isset($_POST['simulate']);
                $db->prepare("INSERT INTO write_jobs (kind,status,simulate,stop_on_error,created_by,payload_json) VALUES ('push_cert', 'queued', ?, 1, ?, ?)")
                    ->execute([$sim ? 1 : 0, $user['username'], json_encode(['cert_id'=>$cid])]);
                $jid = ba_last_id($db);
                $ins = $db->prepare("INSERT INTO write_job_targets (job_id, device_id, ip, hostname, status) VALUES (?,?,?,?,'queued')");
                foreach ($ids as $did) {
                    $d = $db->query('SELECT id,ip,hostname FROM devices WHERE id='.(int)$did)->fetch();
                    if ($d) $ins->execute([$jid, $d['id'], $d['ip'], $d['hostname']]);
                }
                $msg = "Cert job #$jid queued".($sim ? ' (simulate)' : '');
            } elseif ($act === 'mark_default_cfg') {
                $db->exec('UPDATE config_templates SET is_default=0');
                $db->prepare('UPDATE config_templates SET is_default=1 WHERE id=?')->execute([(int)$_POST['id']]);
                $msg = 'Default config profile set';
            } elseif ($act === 'rename_config') {
                $cfgId = (int)($_POST['id'] ?? 0);
                $newName = ba_rename_config_profile($db, $cfgId, (string)($_POST['name'] ?? ''));
                ba_audit($db, 'rename_config', 'config_template', (string)$cfgId, $newName);
                $msg = 'Config profile renamed';
            } elseif ($act === 'install_vendor_ca') {
                $actor = ba_user() ?? [];
                if (($actor['role'] ?? '') !== 'admin' && !ba_can($actor, 'manage_settings')) {
                    throw new RuntimeException('An administrator installs CA certificates from Admin, Updates.');
                }
                $res = BackAisleUpdate::installCaBundle();
                ba_audit($db, 'install_ca', 'system', null, 'vendor');
                $msg = (string)($res['message'] ?? 'CA certificates installed.');
                $msg .= ' Run Test again.';
                $tab = 'integrations';
            } elseif ($act === 'add_vendor' || $act === 'save_vendor' || $act === 'del_vendor' || $act === 'test_vendor' || $act === 'sync_vendor') {
                $msg = ba_vendor_handle($db, $act);
                $tab = 'integrations';
            }
        } catch (Throwable $e) {
            $msg = 'Error: '.$e->getMessage();
        }
        $groups = ba_groups($db);
    }

    if ($tab === 'ldap') {
        $tab = 'groups';
    }
    ba_layout_start('Organization', 'org');
    if ($msg) echo '<div class="flash">'.h($msg).'</div>';
    echo '<h1>Organization</h1>';
    $tabs = ['groups'=>'Groups','snmp'=>'SNMPv3 credentials','login'=>'Web/SSH/FTP','configs'=>'Config profiles','import'=>'PowerPanel import','certs'=>'SSL/TLS certs','mail'=>'Mail','integrations'=>'Vendor integrations'];
    echo '<nav class="page-tabs">';
    foreach ($tabs as $k=>$lab) {
        echo '<a class="'.($tab===$k?'on':'').'" href="'.h(ba_href('/org?tab='.$k)).'">'.h($lab).'</a>';
    }
    echo '</nav>';

    if ($tab === 'groups') {
        $groupActions = '<button type="button" class="btn" data-open-modal="modal-add-group">Add Group</button>';
        $groupActions .= '<button type="button" class="btn" data-open-modal="modal-add-idf">Add IDF</button>';
        $groupActions .= '<button type="button" class="btn" data-open-modal="modal-move-unit">Move a unit</button>';
        $groupActions .= '<button type="button" class="btn" data-open-modal="modal-alert-hold">Alert hold</button>';
        ba_card_open('IDF tree', $groupActions, 'groups');
        echo '<p class="muted">Add Group creates a campus, site, or building. Add IDF creates a closet under one of those. The IDFs page only shows this tree. Edit a location to rename it, move it, or change how long a repeated problem waits before it alerts.</p>';
        echo '<div class="org-tree">';
        $editId = (str_starts_with($msg, 'Error') && ($_POST['act'] ?? '') === 'save_group') ? (int)($_POST['id'] ?? 0) : 0;
        $walk = function ($parent) use (&$walk, $groups, $db, $editId) {
            foreach (ba_group_children($groups, $parent) as $g) {
                $id = (int)$g['id'];
                $n = $db->prepare('SELECT COUNT(*) FROM devices WHERE group_id=?');
                $n->execute([$id]);
                $units = (int)$n->fetchColumn();
                $n->closeCursor();
                $kids = ba_group_children($groups, $id);
                $childCount = count($kids);
                $meta = $units.' unit'.($units === 1 ? '' : 's');
                if ($childCount) {
                    $meta .= ' · '.$childCount.' below';
                }
                $editOpen = $editId === $id;
                $name = (string)$g['name'];
                echo '<div class="org-node">';
                echo '<div class="org-node-row">';
                if ($childCount) {
                    echo '<button type="button" class="org-twist" data-org-toggle aria-expanded="true" aria-label="Collapse '.h($name).'"><span class="loc-chev" aria-hidden="true"></span></button>';
                } else {
                    echo '<span class="org-twist-spacer" aria-hidden="true"></span>';
                }
                echo '<span class="org-node-name">'.h($name).'</span>';
                echo '<span class="org-node-meta">'.h($meta).'</span>';
                echo '<a class="org-view" href="'.h(ba_href('/idfs?group='.$id)).'">View</a>';
                echo '<button type="button" class="org-edit" data-org-edit aria-expanded="'.($editOpen ? 'true' : 'false').'">'.($editOpen ? 'Close' : 'Edit').'</button>';
                echo '</div>';
                echo '<div class="org-node-edit"'.($editOpen ? '' : ' hidden').'>';
                echo '<form id="org-save-'.$id.'" method="post">';
                echo '<input type="hidden" name="act" value="save_group"><input type="hidden" name="id" value="'.$id.'">';
                echo '<div class="org-fields">';
                echo '<label for="org-name-'.$id.'">Name</label>';
                echo '<input id="org-name-'.$id.'" name="name" value="'.h($name).'" required>';
                $topSel = empty($g['parent_id']) ? ' selected' : '';
                echo '<label for="org-parent-'.$id.'">Parent</label><div>';
                echo '<select id="org-parent-'.$id.'" name="parent_id"><option value=""'.$topSel.'>(top level)</option>'.ba_group_options($groups, null, '', $id, $g['parent_id'] ?? null).'</select>';
                echo '<p class="hint">The location above this one. Top level is a campus or site that does not sit inside anything else. A location cannot be moved under itself.</p></div>';
                echo '<label for="org-hold-'.$id.'">Alert hold</label><div>';
                echo '<span class="org-hold"><input id="org-hold-'.$id.'" type="number" min="0" name="alert_hold_sec" value="'.(int)($g['alert_hold_sec'] ?? 180).'"><span class="muted">seconds</span></span>';
                echo '<p class="hint">How long a repeated problem waits before devices in this location open an alert. This replaces the site default from the Alert hold button.</p></div>';
                echo '</div></form>';
                $confirm = json_encode('Remove '.$name.'? Locations under it, and racks in it, have to be removed first. Devices stay in inventory.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG);
                echo '<form id="org-del-'.$id.'" method="post" onsubmit="return confirm('.h($confirm).')">';
                echo '<input type="hidden" name="act" value="del_group"><input type="hidden" name="id" value="'.$id.'">';
                echo '</form>';
                echo '<div class="org-node-actions">';
                echo '<button type="submit" form="org-save-'.$id.'">Save</button>';
                echo '<button type="submit" class="btn-quiet" form="org-del-'.$id.'">Remove</button>';
                echo '</div></div>';
                if ($childCount) {
                    echo '<div class="org-node-kids">';
                    $walk($id);
                    echo '</div>';
                }
                echo '</div>';
            }
        };
        if (!$groups) {
            echo '<p class="empty">No locations yet. Add Group creates a campus or site. Add IDF puts a closet under a group.</p>';
        }
        $walk(null);
        echo '</div>';
        echo <<<'JS'
<script>
(function () {
  function child(node, className) {
    var list = node.children;
    for (var i = 0; i < list.length; i++) {
      if (list[i].classList.contains(className)) return list[i];
    }
    return null;
  }
  document.querySelectorAll('[data-org-toggle]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var node = btn.closest('.org-node');
      var kids = node ? child(node, 'org-node-kids') : null;
      if (!kids) return;
      var open = kids.hasAttribute('hidden');
      if (open) kids.removeAttribute('hidden');
      else kids.setAttribute('hidden', '');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      var name = node.querySelector('.org-node-name');
      btn.setAttribute('aria-label', (open ? 'Collapse ' : 'Expand ') + (name ? name.textContent : 'location'));
    });
  });
  document.querySelectorAll('[data-org-edit]').forEach(function (btn) {
    btn.addEventListener('click', function () {
      var node = btn.closest('.org-node');
      var panel = node ? child(node, 'org-node-edit') : null;
      if (!panel) return;
      var open = panel.hasAttribute('hidden');
      if (open) panel.removeAttribute('hidden');
      else panel.setAttribute('hidden', '');
      btn.setAttribute('aria-expanded', open ? 'true' : 'false');
      btn.textContent = open ? 'Close' : 'Edit';
      if (open) {
        var field = panel.querySelector('input[name="name"]');
        if (field) field.focus();
      }
    });
  });
})();
</script>
JS;
        ba_card_close();
        ba_users_modal_open('modal-add-group', 'Add Group', false);
        echo '<form method="post" class="stack">';
        echo '<label>Name</label><input name="name" required>';
        echo '<label>Parent</label><select name="parent_id"><option value="">(top level)</option>'.ba_group_options($groups).'</select>';
        echo '<p class="muted">Top level starts a campus or site. Choose a parent to add a building under a campus.</p>';
        echo '<label>Alert hold (seconds)</label><input type="number" min="0" name="alert_hold_sec" value="180">';
        echo '<p class="muted">How long a repeated problem waits before devices here open an alert.</p>';
        echo '<input type="hidden" name="act" value="add_group"><button>Create</button></form>';
        ba_users_modal_close();
        ba_users_modal_open('modal-add-idf', 'Add IDF', false);
        if (!$groups) {
            echo '<p class="muted">Add a group first. An IDF sits under a campus or building.</p>';
        } else {
            echo '<form method="post" class="stack">';
            echo '<label>Name</label><input name="name" required>';
            echo '<label>Parent</label><select name="parent_id" required>'.ba_group_options($groups).'</select>';
            echo '<p class="muted">The campus or building this closet sits under.</p>';
            echo '<label>Alert hold (seconds)</label><input type="number" min="0" name="alert_hold_sec" value="180">';
            echo '<p class="muted">How long a repeated problem waits before devices here open an alert.</p>';
            echo '<input type="hidden" name="act" value="add_idf"><button>Create</button></form>';
        }
        ba_users_modal_close();
        ba_users_modal_open('modal-move-unit', 'Move a unit', false, '', true);
        echo '<form method="post" class="stack">';
        echo '<label>Device</label><select name="device_id">';
        $groupById = [];
        foreach ($groups as $g) {
            $groupById[(int)$g['id']] = $g;
        }
        $deviceRows = $db->query('SELECT id, hostname, ip, group_id FROM devices ORDER BY hostname')->fetchAll() ?: [];
        foreach ($deviceRows as $d) {
            $gid = !empty($d['group_id']) ? (int)$d['group_id'] : null;
            $label = ($d['hostname'] ?: $d['ip']).' — '.ba_group_path_from_map($groupById, $gid);
            echo '<option value="'.(int)$d['id'].'">'.h($label).'</option>';
        }
        echo '</select><label>Group</label><select name="group_id"><option value="">(none)</option>'.ba_group_options($groups).'</select>';
        echo '<input type="hidden" name="act" value="move_device"><button>Move</button></form>';
        ba_users_modal_close();
        ba_users_modal_open('modal-alert-hold', 'Alert hold', false);
        echo '<form method="post" class="stack">';
        echo '<p class="muted">How long a repeated reading waits before it becomes its own alert.</p>';
        echo '<label>Seconds</label><input type="number" name="alert_hold_sec" value="'.h(ba_setting($db,'alert_hold_sec','180')).'">';
        echo '<input type="hidden" name="act" value="ldap_hold"><button>Save alert hold</button></form>';
        ba_users_modal_close();
    }

    if ($tab === 'snmp') {
        $editId = (int)($_GET['edit'] ?? $_POST['id'] ?? 0);
        $edit = null;
        if ($editId > 0) {
            $st = $db->prepare('SELECT * FROM snmp_profiles WHERE id=?');
            $st->execute([$editId]);
            $edit = $st->fetch() ?: null;
        }
        $snmpActions = '<button type="button" class="btn" data-open-modal="modal-snmp-profile">' . ($edit ? 'Edit credentials' : 'New credentials') . '</button>';
        $snmpActions .= '<button type="button" class="btn" data-open-modal="modal-snmp-bulk">Bulk assign</button>';
        ba_card_open('SNMPv3 credentials', $snmpActions);
        echo '<table><thead><tr><th>Name</th><th>User</th><th>Auth</th><th>Priv</th><th>Web</th><th></th></tr></thead><tbody>';
        foreach ($db->query('SELECT * FROM snmp_profiles ORDER BY name') as $p) {
            if (ba_snmp_cred_style($p) === 'password') {
                $authShow = 'Password';
                $privShow = 'SHA + AES';
            } else {
                $authShow = (string)$p['auth_proto'];
                $privShow = (string)$p['priv_proto'];
            }
            echo '<tr><td>'.h($p['name']).($p['is_default']?' <span class="muted">default</span>':'').'</td><td>'.h($p['username']).'</td><td>'.h($authShow).'</td><td>'.h($privShow).'</td><td>'.h($p['web_user']).'</td>';
            echo '<td><a href="/org.php?tab=snmp&edit='.(int)$p['id'].'">edit</a></td></tr>';
        }
        echo '</tbody></table>';
        echo '<p class="muted">Password is one username and one password. Polls use that password as both the SHA authentication key and the AES privacy key. Those profiles are not written to a UPS card.</p>';
        ba_card_close();
        ba_users_modal_open('modal-snmp-profile', $edit ? 'Edit SNMPv3 credentials' : 'New SNMPv3 credentials', (bool)$edit, $edit ? ba_href('/org?tab=snmp') : '');
        echo '<form method="post" action="/org.php?tab=snmp" class="stack" id="snmp-cred-form">';
        if ($edit) {
            echo '<input type="hidden" name="act" value="save_snmp"><input type="hidden" name="id" value="'.(int)$edit['id'].'">';
        } else {
            echo '<input type="hidden" name="act" value="add_snmp">';
        }
        echo '<input type="hidden" name="tab" value="snmp">';
        $styleNow = $edit ? ba_snmp_cred_style($edit) : 'authpriv';
        echo '<label>Name</label><input name="name" required value="'.h($edit['name'] ?? '').'">';
        echo '<label>Username</label><input name="username" required value="'.h($edit['username'] ?? '').'">';
        echo '<label>Sign-in</label><select name="cred_style">';
        echo '<option value="authpriv"'.($styleNow === 'authpriv' ? ' selected' : '').'>Auth and Priv</option>';
        echo '<option value="password"'.($styleNow === 'password' ? ' selected' : '').'>Username and password</option>';
        echo '</select>';
        $authHidden = $styleNow === 'password' ? ' hidden' : '';
        $passHidden = $styleNow === 'password' ? '' : ' hidden';
        echo '<div data-snmp-style="authpriv"'.$authHidden.'>';
        $ap = $edit['auth_proto'] ?? 'SHA';
        $pp = $edit['priv_proto'] ?? 'AES';
        echo '<label>Auth / Priv</label><select name="auth_proto"><option'.($ap==='SHA'?' selected':'').'>SHA</option><option'.($ap==='MD5'?' selected':'').'>MD5</option></select>';
        echo '<select name="priv_proto"><option'.($pp==='AES'?' selected':'').'>AES</option><option'.($pp==='DES'?' selected':'').'>DES</option></select>';
        echo '<label>Auth passphrase'.($edit?' (blank = keep)':'').'</label><input type="password" name="auth_pass" autocomplete="new-password">';
        echo '<label>Priv passphrase'.($edit?' (blank = keep)':'').'</label><input type="password" name="priv_pass" autocomplete="new-password">';
        echo '<label>Web user (optional)</label><input name="web_user" value="'.h($edit['web_user'] ?? '').'" placeholder="Infrastructure or cyber">';
        echo '<label>Web password'.($edit?' (blank = keep)':'').'</label><input type="password" name="web_pass" autocomplete="new-password">';
        echo '</div>';
        echo '<div data-snmp-style="password"'.$passHidden.'>';
        $pwLabel = $edit ? 'Password (blank = keep)' : 'Password';
        echo '<label>'.h($pwLabel).'</label><input type="password" name="snmp_password" autocomplete="new-password">';
        echo '<p class="muted">One password. Polls send it as both the SHA authentication key and the AES privacy key. This profile is not written to a UPS card.</p>';
        echo '</div>';
        echo '<button>'.($edit ? 'Save changes' : 'Save credentials').'</button>';
        echo '<p class="muted">Secrets go to C:\\ProgramData\\BackAisle\\snmp_profiles.json and are never shown again.</p></form>';
        echo '<script>(function(){var form=document.getElementById("snmp-cred-form");if(!form)return;var sel=form.querySelector("[name=cred_style]");function paint(){var mode=sel?sel.value:"authpriv";form.querySelectorAll("[data-snmp-style]").forEach(function(el){el.hidden=el.getAttribute("data-snmp-style")!==mode;});}if(sel)sel.addEventListener("change",paint);paint();})();</script>';
        ba_users_modal_close();
        ba_users_modal_open('modal-snmp-bulk', 'Bulk assign SNMPv3 credentials', false);
        echo '<form method="post" action="/org.php?tab=snmp" class="stack">';
        echo '<input type="hidden" name="act" value="bulk_snmp"><input type="hidden" name="tab" value="snmp">';
        echo '<p class="muted">Sets the SNMPv3 credentials on the UPS records. A device template can apply the same credentials when that template is applied. Card slots stay as they are.</p>';
        echo '<label>Credentials</label><select name="snmp_profile_id" required><option value="">choose</option>';
        foreach (ba_snmp_card_profiles($db) as $p) {
            echo '<option value="'.(int)$p['id'].'">'.h($p['name']).'</option>';
        }
        echo '</select><label>Location</label><select name="group_id"><option value="">All UPS</option>'.ba_group_options($groups).'</select>';
        echo '<button>Assign</button></form>';
        ba_users_modal_close();
    }

    if ($tab === 'login') {
        $editId = (int)($_GET['edit'] ?? 0);
        if (($_POST['act'] ?? '') === 'save_login') {
            $editId = (int)($_POST['id'] ?? 0);
        }
        $edit = null;
        if ($editId > 0) {
            $st = $db->prepare('SELECT * FROM web_credentials WHERE id=?');
            $st->execute([$editId]);
            $edit = $st->fetch() ?: null;
        }
        $loginActions = '<button type="button" class="btn" data-open-modal="modal-web-login">' . ($edit ? 'Edit login' : 'New login') . '</button>';
        $loginActions .= '<button type="button" class="btn" data-open-modal="modal-web-bulk">Bulk assign</button>';
        ba_card_open('Web/SSH/FTP logins', $loginActions);
        echo '<p class="muted">These are the usernames and passwords BackAisle uses to sign in. They are not SNMPv3 users, and saving one does not change the account on the card. Assign a login to a device, or leave the device on the site default.</p>';
        echo '<table><thead><tr><th>Name</th><th>Username</th><th>Password</th><th>Notes</th><th></th></tr></thead><tbody>';
        $anyLogin = false;
        foreach ($db->query('SELECT * FROM web_credentials ORDER BY name') as $p) {
            $anyLogin = true;
            $pid = (int)$p['id'];
            $set = ba_webcred_has_secret($pid) ? 'stored' : 'missing';
            echo '<tr><td>'.h($p['name']).'</td><td>'.h($p['username']).'</td><td>'.h($set).'</td><td>'.h($p['notes']).'</td>';
            echo '<td><a href="/org.php?tab=login&edit='.$pid.'">edit</a> ';
            $confirm = json_encode('Remove '.$p['name'].'? Devices that used it return to the site login.', JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_TAG);
            echo '<form method="post" action="/org.php?tab=login" style="display:inline" onsubmit="return confirm('.h($confirm).')">';
            echo '<input type="hidden" name="act" value="del_login"><input type="hidden" name="tab" value="login"><input type="hidden" name="id" value="'.$pid.'">';
            echo '<button class="btn-quiet">Remove</button></form></td></tr>';
        }
        if (!$anyLogin) {
            echo '<tr><td colspan="5" class="muted">No Web/SSH/FTP logins yet.</td></tr>';
        }
        echo '</tbody></table>';
        ba_card_close();
        ba_users_modal_open('modal-web-login', $edit ? 'Edit Web/SSH/FTP login' : 'New Web/SSH/FTP login', (bool)$edit, $edit ? ba_href('/org?tab=login') : '');
        echo '<form method="post" action="/org.php?tab=login" class="stack">';
        if ($edit) {
            echo '<input type="hidden" name="act" value="save_login"><input type="hidden" name="id" value="'.(int)$edit['id'].'">';
        } else {
            echo '<input type="hidden" name="act" value="add_login">';
        }
        echo '<input type="hidden" name="tab" value="login">';
        echo '<label>Name</label><input name="name" required value="'.h($edit['name'] ?? '').'">';
        echo '<label>Username</label><input name="username" required maxlength="128" value="'.h($edit['username'] ?? '').'" autocomplete="off">';
        $passLabel = $edit ? 'Password (blank = keep)' : 'Password';
        echo '<label>'.h($passLabel).'</label><input type="password" name="password" maxlength="128" autocomplete="new-password">';
        if ($edit) {
            $has = ba_webcred_has_secret((int)$edit['id']) ? 'A password is already stored.' : 'No password is stored yet.';
            echo '<p class="muted">'.h($has).'</p>';
        }
        echo '<label>Notes</label><input name="notes" maxlength="500" value="'.h($edit['notes'] ?? '').'">';
        echo '<button>'.($edit ? 'Save changes' : 'Save login').'</button>';
        echo '<p class="muted">The password goes to C:\\ProgramData\\BackAisle\\web_credentials.json and is never shown again. CyberPower administrator passwords are 4 to 63 characters. This does not change SNMPv3 users.</p></form>';
        ba_users_modal_close();
        ba_users_modal_open('modal-web-bulk', 'Bulk assign Web/SSH/FTP login', false);
        echo '<form method="post" action="/org.php?tab=login" class="stack">';
        echo '<input type="hidden" name="act" value="bulk_login"><input type="hidden" name="tab" value="login">';
        echo '<p class="muted">Sets which login BackAisle uses on those devices. The account on the card stays as it is. Card slots and SNMPv3 users stay as they are.</p>';
        echo '<label>Login</label><select name="web_credential_id" required><option value="">choose</option>';
        foreach ($db->query('SELECT id, name, username FROM web_credentials ORDER BY name') as $p) {
            echo '<option value="'.(int)$p['id'].'">'.h($p['name'].' ('.$p['username'].')').'</option>';
        }
        echo '</select><label>Location</label><select name="group_id"><option value="">All devices</option>'.ba_group_options($groups).'</select>';
        echo '<button>Assign</button></form>';
        ba_users_modal_close();
    }

    if ($tab === 'configs') {
        $renameOpen = str_starts_with($msg, 'Error') && (($_POST['act'] ?? '') === 'rename_config');
        $renameId = $renameOpen ? (int)($_POST['id'] ?? 0) : 0;
        $renameName = $renameOpen ? (string)($_POST['name'] ?? '') : '';
        ba_card_open('Config profiles');
        echo '<p class="muted">Pulled RMCARD YYYY_MM_DD_HHMM.txt files. Create one from a UPS device page, or check UPS rows on Inventory and choose Create config profile. Rename a profile here. The saved file stays where it is. Apply one to a UPS that is already in inventory from that device page, or from the same Inventory checkboxes. Add a factory-default UPS from Inventory when the address is not already there.</p><table><thead><tr><th>Name</th><th>Source</th><th>When</th><th></th></tr></thead><tbody>';
        foreach ($db->query('SELECT * FROM config_templates ORDER BY id DESC') as $t) {
            echo '<tr><td>'.h($t['name']).($t['is_default']?' <span class="muted">default</span>':'').'</td><td>'.h($t['source_ip']).'</td><td>'.h($t['pulled_at']).'</td><td class="cfg-actions">';
            echo '<a href="'.h(ba_href('/writes/template?id='.(int)$t['id'])).'">preview</a> ';
            echo '<button type="button" class="btn" data-open-modal="modal-rename-config" data-config-id="'.(int)$t['id'].'" data-config-name="'.h((string)$t['name']).'">Rename</button> ';
            echo '<form method="post" action="'.h(ba_href('/org?tab=configs')).'"><input type="hidden" name="act" value="mark_default_cfg"><input type="hidden" name="tab" value="configs"><input type="hidden" name="id" value="'.(int)$t['id'].'"><button>set default</button></form></td></tr>';
        }
        echo '</tbody></table>';
        ba_card_close();
        ba_users_modal_open('modal-rename-config', 'Rename config profile', $renameOpen);
        echo '<form method="post" action="'.h(ba_href('/org?tab=configs')).'" class="stack">';
        echo '<input type="hidden" name="act" value="rename_config"><input type="hidden" name="tab" value="configs">';
        echo '<input type="hidden" name="id" id="rename-config-id" value="'.$renameId.'">';
        echo '<label for="rename-config-name">Profile name</label>';
        echo '<input id="rename-config-name" name="name" maxlength="128" required value="'.h($renameName).'">';
        echo '<p class="muted">This changes the name on Organization. The saved file stays where it is. The name has to be different from every other profile.</p>';
        echo '<button>Save name</button></form>';
        ba_users_modal_close();
        echo <<<'JS'
<script>
document.addEventListener('click', function (ev) {
  var btn = ev.target.closest ? ev.target.closest('[data-config-id]') : null;
  if (!btn) return;
  var id = document.getElementById('rename-config-id');
  var name = document.getElementById('rename-config-name');
  if (!id || !name) return;
  id.value = btn.getAttribute('data-config-id') || '';
  name.value = btn.getAttribute('data-config-name') || '';
});
</script>
JS;
    }

    if ($tab === 'import') {
        ba_card_open('Import PowerPanel site');
        echo '<form method="post" action="/org.php?tab=import" enctype="multipart/form-data" class="stack">';
        echo '<p class="muted">Upload the same PowerPanel <code>profile.zip</code> again to rebuild the tree. Campuses stay at the top. Each IDF is moved back under its campus, and each UPS is pointed at that IDF. Existing IPs are not duplicated.</p>';
        echo '<input type="file" name="zip" accept=".zip" required>';
        echo '<input type="hidden" name="tab" value="import">';
        echo '<input type="hidden" name="act" value="import_pp"><button>Import</button></form>';
        ba_card_close();
    }

    if ($tab === 'certs') {
        ba_card_open('Stored material', '<button type="button" class="btn" data-open-modal="modal-csr">Generate CSR</button><button type="button" class="btn" data-open-modal="modal-push-cert">Mass push cert</button>');
        echo '<table><thead><tr><th>Name</th><th>CSR</th><th>Cert</th></tr></thead><tbody>';
        foreach ($db->query('SELECT * FROM certs ORDER BY id DESC') as $c) {
            echo '<tr><td>'.h($c['name']).'</td><td>'.($c['csr_path']?'yes':'—').'</td><td>'.($c['cert_path']?'yes':'—').'</td></tr>';
        }
        echo '</tbody></table>';
        echo '<form method="post" enctype="multipart/form-data" class="stack"><label>Attach signed cert to</label><select name="cert_id">';
        foreach ($db->query('SELECT id,name FROM certs') as $c) echo '<option value="'.(int)$c['id'].'">'.h($c['name']).'</option>';
        echo '</select><input type="file" name="cert" accept=".crt,.pem,.cer,.p12,.pfx,.pkcs12,.pksc12">';
        echo '<input type="hidden" name="act" value="cert_upload"><button>Store cert</button></form>';
        ba_card_close();
        ba_users_modal_open('modal-csr', 'Generate key + CSR', false);
        echo '<form method="post" class="stack">';
        echo '<p class="muted">For your internal AD PKI. Key stays in ProgramData; download CSR and sign it, then upload the .crt/.pem/.p12.</p>';
        echo '<label>CN (hostname or IP)</label><input name="cn" placeholder="rmcard.example.org" required>';
        echo '<input type="hidden" name="act" value="csr"><button>Generate</button></form>';
        ba_users_modal_close();
        ba_users_modal_open('modal-push-cert', 'Mass push to RMCARD web SSL', false, '', true);
        echo '<form method="post" class="stack">';
        echo '<p class="muted">Default is simulate. Live push attempts the card HTTPS certificate upload; one card at a time. Confirm on the job log.</p>';
        echo '<select name="cert_id">';
        foreach ($db->query('SELECT id,name FROM certs') as $c) echo '<option value="'.(int)$c['id'].'">'.h($c['name']).'</option>';
        echo '</select>';
        foreach ($db->query("SELECT id,hostname,ip FROM devices WHERE enabled=1 AND is_simulated=0") as $d) {
            echo '<label><input type="checkbox" name="targets[]" value="'.(int)$d['id'].'">'.h($d['hostname'].' '.$d['ip']).'</label>';
        }
        echo '<label><input type="checkbox" name="simulate" checked> simulate</label>';
        echo '<input type="hidden" name="act" value="push_cert"><button>Queue cert job</button></form>';
        ba_users_modal_close();
    }

    if ($tab === 'mail') {
        ba_notify_org_mail($db);
    }

    if ($tab === 'integrations') {
        ba_vendor_org_section($db, $msg);
    }

    ba_layout_end();
}

function page_battery_report(PDO $db): void {
    $rows = $db->query("SELECT d.*, g.name AS group_name FROM devices d LEFT JOIN groups g ON g.id=d.group_id WHERE ".ba_ups_only_sql()." ORDER BY CASE WHEN d.warranty_replace_by IS NULL OR d.warranty_replace_by='' THEN 1 ELSE 0 END, d.warranty_replace_by, d.last_battery_replacement")->fetchAll();
    ba_layout_start('Battery replacement', 'battery');
    echo '<h1>Battery replacement report</h1>';
    echo '<p class="muted">Uses last replacement date and warranty/replace-by. If replace-by is empty, due is last replacement + 4 years (typical VRLA).</p>';
    ba_card_open('Due batteries');
    echo '<table><thead><tr><th>Due</th><th>Host</th><th>IP</th><th>Group</th><th>Last replaced</th><th>Replace-by</th><th>Age (days)</th></tr></thead><tbody>';
    $today = new DateTime('today');
    foreach ($rows as $r) {
        $last = $r['last_battery_replacement'] ?: null;
        $due = $r['warranty_replace_by'] ?: null;
        if (!$due && $last) {
            try { $due = (new DateTime($last))->modify('+4 years')->format('Y-m-d'); } catch (Throwable $e) { $due = null; }
        }
        $age = '—';
        if ($last) {
            try { $age = (string)$today->diff(new DateTime($last))->days; } catch (Throwable $e) {}
        }
        $cls = '';
        if ($due) {
            try {
                $dd = new DateTime($due);
                if ($dd <= $today) $cls = 'st-batt';
                elseif ($dd <= (clone $today)->modify('+90 days')) $cls = 'st-warn';
            } catch (Throwable $e) {}
        }
        echo '<tr class="'.$cls.'"><td>'.h($due ?: '—').'</td><td><a href="'.h(ba_href('/device?id='.(int)$r['id'])).'">'.h($r['hostname']).'</a></td><td>'.h($r['ip']).'</td><td>'.h($r['group_name'] ?: '—').'</td><td>'.h($last ?: '—').'</td><td>'.h($r['warranty_replace_by'] ?: '—').'</td><td>'.h($age).'</td></tr>';
    }
    echo '</tbody></table>';
    ba_card_close();
    ba_layout_end();
}
