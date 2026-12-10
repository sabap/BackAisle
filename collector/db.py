from __future__ import annotations

import json
import os
import re
import sqlite3
from pathlib import Path

DB_PATH = Path(r"C:\inetpub\BackAisle\data\backaisle.db")
CONFIG_JSON = Path(r"C:\inetpub\BackAisle\config\collector.json")


def load_app_config() -> dict:
    root = Path(__file__).resolve().parent.parent
    paths = [
        Path(os.environ["BACKAISLE_COLLECTOR_JSON"]) if os.environ.get("BACKAISLE_COLLECTOR_JSON") else None,
        root / "storage" / "tmp" / "collector-runtime.json",
        Path(r"C:\ProgramData\BackAisle\collector.json"),
        root / "config" / "collector.json",
        CONFIG_JSON,
    ]
    for p in paths:
        if p is None or not p.is_file():
            continue
        try:
            data = json.loads(p.read_text(encoding="utf-8"))
            if isinstance(data, dict) and data:
                return data
        except Exception:
            continue
    return {"driver": "sqlite", "path": str(DB_PATH)}


def is_sqlsrv() -> bool:
    return (load_app_config().get("driver") or "sqlite").lower() in ("sqlsrv", "sqlserver")


def adapt_sql(sql: str) -> str:
    if not is_sqlsrv():
        return sql
    # Rewrite the offset form first. Replacing datetime('now') inside
    # datetime('now','-90 days') leaves invalid SQL and the purge never runs.
    sql = re.sub(
        r"datetime\(\s*'now'\s*,\s*'-\s*(\d+)\s*days?\s*'\)",
        lambda m: f"DATEADD(day, -{int(m.group(1))}, SYSUTCDATETIME())",
        sql,
        flags=re.I,
    )
    sql = re.sub(
        r"datetime\(\s*'now'\s*,\s*'-\s*(\d+)\s*hours?\s*'\)",
        lambda m: f"DATEADD(hour, -{int(m.group(1))}, SYSUTCDATETIME())",
        sql,
        flags=re.I,
    )
    sql = sql.replace("datetime('now')", "SYSUTCDATETIME()")
    sql = sql.replace("IFNULL(", "ISNULL(")
    sql = sql.replace("INSERT OR IGNORE INTO", "INSERT INTO")
    sql = sql.replace("INSERT OR REPLACE INTO", "INSERT INTO")
    m = re.search(r"^(.*)\s+LIMIT\s+(\d+)\s*$", sql, re.I | re.S)
    if m and re.match(r"\s*SELECT\s", m.group(1), re.I) and "SELECT TOP " not in m.group(1).upper():
        sql = re.sub(r"^\s*SELECT\s+", f"SELECT TOP {int(m.group(2))} ", m.group(1), count=1, flags=re.I)
    return sql

SCHEMA = """
PRAGMA journal_mode=WAL;
PRAGMA foreign_keys=ON;
CREATE TABLE IF NOT EXISTS users (
  id INTEGER PRIMARY KEY,
  username TEXT UNIQUE NOT NULL,
  password_hash TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('viewer','admin')),
  created_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS devices (
  id INTEGER PRIMARY KEY,
  ip TEXT NOT NULL,
  hostname TEXT,
  mac TEXT,
  model TEXT,
  serial TEXT,
  firmware TEXT,
  agent_firmware TEXT,
  snmp_name TEXT,
  site TEXT,
  building TEXT,
  idf_closet TEXT,
  rack TEXT,
  circuit TEXT,
  load_notes TEXT,
  install_date TEXT,
  last_battery_replacement TEXT,
  warranty_replace_by TEXT,
  sensor_expected INTEGER NOT NULL DEFAULT 1,
  sensor_present INTEGER,
  is_simulated INTEGER NOT NULL DEFAULT 0,
  enabled INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS poll_state (
  device_id INTEGER PRIMARY KEY,
  last_success TEXT,
  last_attempt TEXT,
  last_trap TEXT,
  consecutive_failures INTEGER NOT NULL DEFAULT 0,
  last_error TEXT,
  comm_state TEXT NOT NULL DEFAULT 'unknown',
  FOREIGN KEY (device_id) REFERENCES devices(id)
);
CREATE TABLE IF NOT EXISTS samples (
  id INTEGER PRIMARY KEY,
  device_id INTEGER NOT NULL,
  ts TEXT NOT NULL,
  output_status INTEGER,
  battery_status INTEGER,
  capacity_pct REAL,
  runtime_min REAL,
  load_pct REAL,
  input_voltage REAL,
  output_voltage REAL,
  temp_f REAL,
  humidity_pct REAL,
  on_battery INTEGER,
  sensor_present INTEGER,
  replace_battery INTEGER,
  FOREIGN KEY (device_id) REFERENCES devices(id)
);
CREATE INDEX IF NOT EXISTS ix_samples_dev_ts ON samples(device_id, ts);
CREATE INDEX IF NOT EXISTS ix_samples_climate ON samples(device_id, ts) WHERE temp_f IS NOT NULL;
CREATE TABLE IF NOT EXISTS samples_hourly (
  device_id INTEGER NOT NULL,
  hour_ts TEXT NOT NULL,
  capacity_avg REAL,
  runtime_avg REAL,
  load_avg REAL,
  input_voltage_avg REAL,
  temp_f_avg REAL,
  humidity_avg REAL,
  PRIMARY KEY (device_id, hour_ts)
);
CREATE TABLE IF NOT EXISTS events (
  id INTEGER PRIMARY KEY,
  device_id INTEGER,
  ts TEXT NOT NULL DEFAULT (datetime('now')),
  severity TEXT NOT NULL,
  code TEXT NOT NULL,
  message TEXT NOT NULL,
  details TEXT,
  source TEXT
);
CREATE INDEX IF NOT EXISTS ix_events_ts ON events(ts);
CREATE TABLE IF NOT EXISTS thresholds (
  id INTEGER PRIMARY KEY,
  scope TEXT NOT NULL,
  site TEXT,
  idf_closet TEXT,
  device_id INTEGER,
  on_battery_minutes INTEGER NOT NULL DEFAULT 5,
  capacity_low INTEGER NOT NULL DEFAULT 30,
  runtime_low_min INTEGER NOT NULL DEFAULT 15,
  temp_high_f REAL NOT NULL DEFAULT 85,
  temp_low_f REAL NOT NULL DEFAULT 50,
  humidity_high INTEGER NOT NULL DEFAULT 70,
  humidity_low INTEGER NOT NULL DEFAULT 20,
  poll_fail_count INTEGER NOT NULL DEFAULT 3
);
CREATE TABLE IF NOT EXISTS alerts (
  id INTEGER PRIMARY KEY,
  device_id INTEGER NOT NULL,
  code TEXT NOT NULL,
  severity TEXT NOT NULL,
  status TEXT NOT NULL,
  message TEXT NOT NULL,
  opened_at TEXT NOT NULL,
  acked_at TEXT,
  cleared_at TEXT
);
CREATE INDEX IF NOT EXISTS ix_alerts_open ON alerts(device_id, code, status);
CREATE TABLE IF NOT EXISTS audit_log (
  id INTEGER PRIMARY KEY,
  ts TEXT NOT NULL DEFAULT (datetime('now')),
  username TEXT,
  action TEXT NOT NULL,
  entity TEXT,
  entity_id TEXT,
  details TEXT
);
CREATE TABLE IF NOT EXISTS config_templates (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL,
  source_device_id INTEGER,
  source_ip TEXT,
  path TEXT NOT NULL,
  pulled_at TEXT NOT NULL,
  notes TEXT
);
CREATE TABLE IF NOT EXISTS firmware_images (
  id INTEGER PRIMARY KEY,
  version TEXT NOT NULL,
  fw_path TEXT NOT NULL,
  data_path TEXT NOT NULL,
  notes_path TEXT,
  source_name TEXT,
  uploaded_at TEXT NOT NULL,
  uploaded_by TEXT
);
CREATE TABLE IF NOT EXISTS power_vendors (
  code TEXT PRIMARY KEY,
  name TEXT NOT NULL,
  apply_config INTEGER NOT NULL DEFAULT 0,
  config_template_id INTEGER,
  enforce_firmware INTEGER NOT NULL DEFAULT 0,
  firmware_id INTEGER,
  set_battery_date INTEGER NOT NULL DEFAULT 0,
  updated_at TEXT,
  updated_by TEXT
);
CREATE TABLE IF NOT EXISTS write_jobs (
  id INTEGER PRIMARY KEY,
  kind TEXT NOT NULL,
  status TEXT NOT NULL,
  simulate INTEGER NOT NULL DEFAULT 0,
  stop_on_error INTEGER NOT NULL DEFAULT 1,
  confirm_phrase TEXT,
  created_by TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  started_at TEXT,
  ended_at TEXT,
  template_id INTEGER,
  firmware_id INTEGER,
  payload_json TEXT,
  error TEXT
);
CREATE TABLE IF NOT EXISTS write_job_targets (
  id INTEGER PRIMARY KEY,
  job_id INTEGER NOT NULL,
  device_id INTEGER NOT NULL,
  ip TEXT NOT NULL,
  hostname TEXT,
  status TEXT NOT NULL DEFAULT 'queued',
  step TEXT,
  started_at TEXT,
  ended_at TEXT,
  error TEXT,
  post_model TEXT,
  post_firmware TEXT,
  post_name TEXT,
  post_location TEXT,
  FOREIGN KEY (job_id) REFERENCES write_jobs(id)
);
CREATE TABLE IF NOT EXISTS write_job_steps (
  id INTEGER PRIMARY KEY,
  target_id INTEGER NOT NULL,
  seq INTEGER NOT NULL,
  name TEXT NOT NULL,
  status TEXT NOT NULL,
  detail TEXT,
  ts TEXT NOT NULL DEFAULT (datetime('now')),
  FOREIGN KEY (target_id) REFERENCES write_job_targets(id)
);
CREATE TABLE IF NOT EXISTS groups (
  id INTEGER PRIMARY KEY,
  parent_id INTEGER,
  name TEXT NOT NULL,
  alert_hold_sec INTEGER NOT NULL DEFAULT 180,
  notes TEXT,
  FOREIGN KEY (parent_id) REFERENCES groups(id)
);
CREATE TABLE IF NOT EXISTS racks (
  id INTEGER PRIMARY KEY,
  group_id INTEGER NOT NULL,
  name TEXT NOT NULL,
  u_height INTEGER NOT NULL DEFAULT 42,
  sort_order INTEGER NOT NULL DEFAULT 0,
  notes TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now')),
  FOREIGN KEY (group_id) REFERENCES groups(id)
);
CREATE INDEX IF NOT EXISTS ix_racks_group ON racks(group_id);
CREATE TABLE IF NOT EXISTS device_templates (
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
  is_active INTEGER NOT NULL DEFAULT 1,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  updated_at TEXT NOT NULL DEFAULT (datetime('now'))
);
CREATE TABLE IF NOT EXISTS snmp_profiles (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL,
  username TEXT NOT NULL,
  auth_proto TEXT NOT NULL DEFAULT 'SHA',
  priv_proto TEXT NOT NULL DEFAULT 'AES',
  cred_style TEXT NOT NULL DEFAULT 'authpriv',
  web_user TEXT,
  is_default INTEGER NOT NULL DEFAULT 0,
  notes TEXT
);
CREATE TABLE IF NOT EXISTS web_credentials (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL,
  username TEXT NOT NULL,
  notes TEXT
);
CREATE TABLE IF NOT EXISTS settings (
  k TEXT PRIMARY KEY,
  v TEXT
);
CREATE TABLE IF NOT EXISTS ldap_role_maps (
  id INTEGER PRIMARY KEY,
  group_token TEXT NOT NULL,
  role TEXT NOT NULL CHECK (role IN ('viewer','admin'))
);
CREATE TABLE IF NOT EXISTS pending_alerts (
  device_id INTEGER NOT NULL,
  code TEXT NOT NULL,
  first_seen TEXT NOT NULL,
  mailed_at TEXT,
  PRIMARY KEY (device_id, code)
);
CREATE TABLE IF NOT EXISTS group_alerts (
  id INTEGER PRIMARY KEY,
  group_id INTEGER NOT NULL,
  code TEXT NOT NULL,
  status TEXT NOT NULL,
  message TEXT NOT NULL,
  opened_at TEXT NOT NULL,
  cleared_at TEXT
);
CREATE TABLE IF NOT EXISTS certs (
  id INTEGER PRIMARY KEY,
  name TEXT NOT NULL,
  cn TEXT,
  key_path TEXT,
  csr_path TEXT,
  cert_path TEXT,
  created_at TEXT NOT NULL DEFAULT (datetime('now')),
  notes TEXT
);
"""


class _Row(dict):
    def __getitem__(self, key):
        if isinstance(key, int):
            return list(self.values())[key]
        return super().__getitem__(key)


class SqlSrvConn:
    def __init__(self, raw):
        self.raw = raw

    def execute(self, sql, params=()):
        cur = self.raw.cursor()
        cur.execute(adapt_sql(sql), params or ())
        return SqlSrvCursor(cur)

    def executescript(self, sql):
        return self

    def commit(self):
        self.raw.commit()

    def close(self):
        self.raw.close()


class SqlSrvCursor:
    def __init__(self, cur):
        self.cur = cur

    def fetchone(self):
        row = self.cur.fetchone()
        if row is None:
            return None
        cols = [c[0] for c in (self.cur.description or [])]
        return _Row(zip(cols, row))

    def fetchall(self):
        cols = [c[0] for c in (self.cur.description or [])]
        return [_Row(zip(cols, r)) for r in self.cur.fetchall()]

    def __iter__(self):
        return iter(self.fetchall())

    def fetchcolumn(self):
        row = self.fetchone()
        if row is None:
            return None
        return list(row.values())[0]


def last_id(con) -> int:
    if hasattr(con, "last_insert_id") and con.last_insert_id is not None:
        return int(con.last_insert_id)
    if is_sqlsrv():
        row = con.execute("SELECT SCOPE_IDENTITY()").fetchone()
        return int(list(row.values())[0] if isinstance(row, dict) else row[0])
    return int(con.execute("SELECT last_insert_rowid()").fetchone()[0])


class PhpPdoCursor:
    def __init__(self, rows: list):
        self._rows = [_Row(r) if not isinstance(r, _Row) else r for r in rows]
        self._i = 0

    def fetchone(self):
        if self._i >= len(self._rows):
            return None
        row = self._rows[self._i]
        self._i += 1
        return row

    def fetchall(self):
        rest = self._rows[self._i :]
        self._i = len(self._rows)
        return rest

    def __iter__(self):
        return iter(self.fetchall())


class PhpPdoConn:
    """SQL via PHP PDO (same stack as the website). Used when pyodbc HY000s under IIS."""

    def __init__(self, proc, stdin, stdout):
        self.proc = proc
        self.stdin = stdin
        self.stdout = stdout
        self.last_insert_id = None
        self.last_rowcount = 0

    def _rpc(self, op: str, sql: str = "", params=()):
        req = json.dumps({"op": op, "sql": sql, "params": list(params or ())}, default=str) + "\n"
        self.stdin.write(req)
        self.stdin.flush()
        line = self.stdout.readline()
        if not line:
            raise RuntimeError("PHP SQL bridge closed")
        data = json.loads(line)
        if not data.get("ok"):
            raise RuntimeError(str(data.get("error") or "PHP SQL bridge error"))
        if data.get("id") is not None:
            try:
                self.last_insert_id = int(data["id"])
            except (TypeError, ValueError):
                self.last_insert_id = None
        try:
            self.last_rowcount = int(data.get("rowcount") or 0)
        except (TypeError, ValueError):
            self.last_rowcount = 0
        return data

    def execute(self, sql, params=()):
        data = self._rpc("query", adapt_sql(sql), params)
        rows = data.get("rows") or []
        return PhpPdoCursor(rows)

    def executescript(self, sql):
        return self

    def commit(self):
        return None

    def close(self):
        try:
            self._rpc("quit")
        except Exception:
            pass
        try:
            self.stdin.close()
        except Exception:
            pass
        try:
            self.proc.kill()
        except Exception:
            pass


def _php_bridge_cmd() -> list[str] | None:
    root = Path(__file__).resolve().parent.parent
    php = os.environ.get("BACKAISLE_PHP_CLI") or r"C:\PHP\php.exe"
    ini = os.environ.get("BACKAISLE_PHP_INI") or str(root / "php.ini")
    bridge = root / "collector" / "sql_bridge.php"
    if not Path(php).is_file() or not bridge.is_file():
        return None
    cmd = [php]
    if Path(ini).is_file():
        cmd.extend(["-c", ini])
    cmd.extend(["-d", "display_errors=0", str(bridge)])
    return cmd


def _connect_php_bridge() -> PhpPdoConn:
    import subprocess

    cmd = _php_bridge_cmd()
    if not cmd:
        raise RuntimeError("PHP CLI sql_bridge.php not available")
    proc = subprocess.Popen(
        cmd,
        stdin=subprocess.PIPE,
        stdout=subprocess.PIPE,
        stderr=subprocess.PIPE,
        text=True,
        encoding="utf-8",
        errors="replace",
    )
    hello = proc.stdout.readline() if proc.stdout else ""
    try:
        data = json.loads(hello)
    except Exception:
        err = ""
        try:
            err = proc.stderr.read(2000) if proc.stderr else ""
        except Exception:
            pass
        proc.kill()
        raise RuntimeError("PHP SQL bridge did not start: " + (hello or err or "empty"))
    if not data.get("ok"):
        proc.kill()
        raise RuntimeError("PHP SQL bridge: " + str(data.get("error")))
    return PhpPdoConn(proc, proc.stdin, proc.stdout)


def _odbc_quote(value: str, always: bool = False) -> str:
    """Quote an ODBC connection-string value. Brace only when required (spaces, ; { } =)."""
    s = str(value)
    if always or any(c in s for c in ";={}[]") or s != s.strip():
        return "{" + s.replace("}", "}}") + "}"
    return s


def _sqlsrv_connect_raw(pyodbc_mod, dsn: str):
    # autocommit in connect() yields empty HY000 on some Windows Driver 17/18 builds
    raw = pyodbc_mod.connect(dsn, timeout=8)
    try:
        raw.autocommit = True
    except Exception:
        pass
    return raw


def connect(path: Path | None = None):
    cfg = load_app_config()
    if (cfg.get("driver") or "sqlite").lower() in ("sqlsrv", "sqlserver"):
        try:
            return _connect_php_bridge()
        except Exception:
            pass
        import pyodbc

        host = str(cfg.get("host") or "localhost").strip() or "localhost"
        port = int(cfg.get("port") or 1433)
        dbn = str(cfg.get("database") or "BackAisle")
        user = str(cfg.get("username") or "")
        pwd = str(cfg.get("password") or "")
        enc_cfg = "yes" if cfg.get("encrypt") else "no"
        trust_cfg = "yes" if cfg.get("trust_server_certificate") else "no"
        configured_drv = str(cfg.get("odbc_driver") or "ODBC Driver 18 for SQL Server")

        installed = []
        try:
            installed = list(pyodbc.drivers())
        except Exception:
            pass
        php_server = host if ("\\" in host or "," in host or port == 1433) else f"{host},{port}"
        tcp_server = host if ("," in host or "\\" in host) else f"tcp:{host},{port}"

        drivers_try = [configured_drv]
        for extra in ("ODBC Driver 18 for SQL Server", "ODBC Driver 17 for SQL Server", "SQL Server"):
            if extra not in drivers_try and (not installed or extra in installed):
                drivers_try.append(extra)

        pwd_vals = []
        if user:
            pwd_vals.append(_odbc_quote(pwd, True))
            if pwd and pwd != _odbc_quote(pwd, True):
                pwd_vals.append(pwd)
        else:
            pwd_vals = [None]

        attempts = []
        for drv in drivers_try:
            legacy = drv == "SQL Server"
            encs = [("no", "yes")] if legacy else [(enc_cfg, trust_cfg), ("yes", "yes"), ("no", "yes")]
            servers = [php_server]
            if not legacy:
                servers.append(tcp_server)
                if host.lower() in ("localhost", "127.0.0.1", "(local)", "."):
                    servers.append(f"tcp:127.0.0.1,{port}")
            for server in servers:
                for enc, trust in encs:
                    attempts.append((drv, server, enc, trust, legacy))

        seen = set()
        errors = []
        for drv, server, enc, trust, legacy in attempts:
            key = (drv, server, enc, trust)
            if key in seen:
                continue
            seen.add(key)
            if installed and drv not in installed:
                continue
            for pwd_val in pwd_vals:
                parts = [
                    f"DRIVER={_odbc_quote(drv, True)}",
                    f"SERVER={server}",
                    f"DATABASE={_odbc_quote(dbn)}",
                ]
                if not legacy:
                    parts.extend([
                        f"Encrypt={enc}",
                        f"TrustServerCertificate={trust}",
                        "LoginTimeout=8",
                    ])
                    if user:
                        parts.append("Trusted_Connection=no")
                        parts.append("Authentication=SqlPassword")
                if user:
                    parts.append(f"UID={_odbc_quote(user)}")
                    parts.append(f"PWD={pwd_val}")
                else:
                    parts.append("Trusted_Connection=yes")
                dsn = ";".join(parts)
                try:
                    raw = _sqlsrv_connect_raw(pyodbc, dsn)
                    return SqlSrvConn(raw)
                except Exception as e:
                    errors.append("%s server=%s enc=%s: %s" % (drv, server, enc if not legacy else "n/a", e))
                    if "Authentication=SqlPassword" in dsn and user:
                        parts = [p for p in parts if not p.startswith("Authentication=")]
                        try:
                            raw = _sqlsrv_connect_raw(pyodbc, ";".join(parts))
                            return SqlSrvConn(raw)
                        except Exception as e2:
                            errors.append("%s server=%s enc=%s (no Auth=): %s" % (drv, server, enc, e2))
        raise RuntimeError(
            "SQL Server connect failed (PHP PDO bridge then pyodbc). Last errors: %s. Drivers installed: %s."
            % (errors[-8:] if errors else ["no attempt"], installed)
        )
    p = Path(cfg.get("path") or path or DB_PATH)
    p.parent.mkdir(parents=True, exist_ok=True)
    con = sqlite3.connect(str(p), timeout=30)
    con.row_factory = sqlite3.Row
    con.execute("PRAGMA journal_mode=WAL")
    con.execute("PRAGMA foreign_keys=ON")
    return con


def _add_col(con: sqlite3.Connection, table: str, col: str, spec: str) -> None:
    have = {r[1] for r in con.execute(f"PRAGMA table_info({table})")}
    if col not in have:
        con.execute(f"ALTER TABLE {table} ADD COLUMN {col} {spec}")


def ensure_cdp_schema(con) -> None:
    """Link rows and the core flag. Safe to run on every collector start."""
    if is_sqlsrv():
        statements = (
            "IF COL_LENGTH('devices','switch_role') IS NULL ALTER TABLE devices ADD switch_role NVARCHAR(16) NULL",
            "IF COL_LENGTH('devices','switch_vrrp') IS NULL ALTER TABLE devices ADD switch_vrrp INT NULL",
            "IF COL_LENGTH('devices','topology_exclude') IS NULL ALTER TABLE devices ADD topology_exclude INT NULL",
            "IF COL_LENGTH('devices','switch_stack') IS NULL ALTER TABLE devices ADD switch_stack INT NULL",
            "IF COL_LENGTH('devices','switch_member') IS NULL ALTER TABLE devices ADD switch_member INT NULL",
            "IF COL_LENGTH('devices','stack_role') IS NULL ALTER TABLE devices ADD stack_role NVARCHAR(16) NULL",
            "IF COL_LENGTH('devices','stack_master_id') IS NULL ALTER TABLE devices ADD stack_master_id INT NULL",
            "IF OBJECT_ID('dbo.switch_stack_members','U') IS NULL CREATE TABLE switch_stack_members ("
            "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, member_no INT NOT NULL, "
            "position_u INT NOT NULL, u_height INT NOT NULL)",
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_stack_members_device' AND object_id=OBJECT_ID(N'switch_stack_members')) "
            "CREATE INDEX ix_switch_stack_members_device ON switch_stack_members(device_id)",
            "IF OBJECT_ID('dbo.switch_links','U') IS NULL CREATE TABLE switch_links ("
            "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, local_ifindex INT NULL, "
            "local_port NVARCHAR(128) NULL, neighbor_device_id INT NULL, neighbor_name NVARCHAR(255) NULL, "
            "neighbor_ip NVARCHAR(64) NULL, neighbor_port NVARCHAR(128) NULL, platform NVARCHAR(128) NULL, "
            "capabilities INT NULL, source NVARCHAR(16) NOT NULL CONSTRAINT DF_switch_links_source DEFAULT 'cdp', "
            "seen_at NVARCHAR(32) NOT NULL)",
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_links_device' AND object_id=OBJECT_ID(N'switch_links')) "
            "CREATE INDEX ix_switch_links_device ON switch_links(device_id)",
            "IF OBJECT_ID('dbo.switch_walk','U') IS NULL CREATE TABLE switch_walk ("
            "device_id INT NOT NULL PRIMARY KEY, requested INT NOT NULL CONSTRAINT DF_switch_walk_req DEFAULT 0, "
            "last_attempt NVARCHAR(32) NULL, last_success NVARCHAR(32) NULL, error_class NVARCHAR(32) NULL, "
            "neighbor_count INT NULL, switch_count INT NULL)",
            "IF OBJECT_ID('dbo.switch_entity','U') IS NULL CREATE TABLE switch_entity ("
            "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, member_no INT NULL, "
            "ent_name NVARCHAR(128) NULL, serial NVARCHAR(128) NULL, model NVARCHAR(128) NULL, "
            "firmware NVARCHAR(64) NULL, read_at NVARCHAR(32) NOT NULL)",
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_entity_device' AND object_id=OBJECT_ID(N'switch_entity')) "
            "CREATE INDEX ix_switch_entity_device ON switch_entity(device_id)",
            "IF OBJECT_ID('dbo.switch_if_stat','U') IS NULL CREATE TABLE switch_if_stat ("
            "device_id INT NOT NULL, if_index INT NOT NULL, if_name NVARCHAR(128) NULL, oper_status INT NULL, "
            "speed_mbps INT NULL, in_octets NVARCHAR(32) NULL, out_octets NVARCHAR(32) NULL, "
            "prev_in_octets NVARCHAR(32) NULL, prev_out_octets NVARCHAR(32) NULL, prev_read_at NVARCHAR(32) NULL, "
            "read_at NVARCHAR(32) NOT NULL, CONSTRAINT PK_switch_if_stat PRIMARY KEY (device_id, if_index))",
            "IF OBJECT_ID('dbo.switch_if_samples','U') IS NULL CREATE TABLE switch_if_samples ("
            "id INT IDENTITY(1,1) PRIMARY KEY, device_id INT NOT NULL, if_index INT NOT NULL, "
            "if_name NVARCHAR(128) NULL, oper_status INT NULL, speed_mbps INT NULL, "
            "in_octets NVARCHAR(32) NULL, out_octets NVARCHAR(32) NULL, read_at NVARCHAR(32) NOT NULL)",
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_switch_if_samples_device' AND object_id=OBJECT_ID(N'switch_if_samples')) "
            "CREATE INDEX ix_switch_if_samples_device ON switch_if_samples(device_id, read_at)",
        )
        for stmt in statements:
            try:
                con.execute(stmt)
            except Exception:
                pass
        return
    _add_col(con, "devices", "switch_role", "TEXT")
    _add_col(con, "devices", "switch_vrrp", "INTEGER")
    _add_col(con, "devices", "topology_exclude", "INTEGER")
    _add_col(con, "devices", "switch_stack", "INTEGER")
    _add_col(con, "devices", "switch_member", "INTEGER")
    _add_col(con, "devices", "stack_role", "TEXT")
    _add_col(con, "devices", "stack_master_id", "INTEGER")
    con.execute(
        """CREATE TABLE IF NOT EXISTS switch_stack_members (
            id INTEGER PRIMARY KEY,
            device_id INTEGER NOT NULL,
            member_no INTEGER NOT NULL,
            position_u INTEGER NOT NULL,
            u_height INTEGER NOT NULL
        )"""
    )
    con.execute("CREATE INDEX IF NOT EXISTS ix_switch_stack_members_device ON switch_stack_members(device_id)")
    con.execute(
        """CREATE TABLE IF NOT EXISTS switch_links (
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
        )"""
    )
    con.execute("CREATE INDEX IF NOT EXISTS ix_switch_links_device ON switch_links(device_id)")
    con.execute(
        """CREATE TABLE IF NOT EXISTS switch_walk (
            device_id INTEGER PRIMARY KEY,
            requested INTEGER NOT NULL DEFAULT 0,
            last_attempt TEXT,
            last_success TEXT,
            error_class TEXT,
            neighbor_count INTEGER,
            switch_count INTEGER
        )"""
    )
    con.execute(
        """CREATE TABLE IF NOT EXISTS switch_entity (
            id INTEGER PRIMARY KEY,
            device_id INTEGER NOT NULL,
            member_no INTEGER,
            ent_name TEXT,
            serial TEXT,
            model TEXT,
            firmware TEXT,
            read_at TEXT NOT NULL
        )"""
    )
    con.execute("CREATE INDEX IF NOT EXISTS ix_switch_entity_device ON switch_entity(device_id)")
    con.execute(
        """CREATE TABLE IF NOT EXISTS switch_if_stat (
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
        )"""
    )
    con.execute(
        """CREATE TABLE IF NOT EXISTS switch_if_samples (
            id INTEGER PRIMARY KEY,
            device_id INTEGER NOT NULL,
            if_index INTEGER NOT NULL,
            if_name TEXT,
            oper_status INTEGER,
            speed_mbps INTEGER,
            in_octets TEXT,
            out_octets TEXT,
            read_at TEXT NOT NULL
        )"""
    )
    con.execute("CREATE INDEX IF NOT EXISTS ix_switch_if_samples_device ON switch_if_samples(device_id, read_at)")


def init_db(con=None):
    own = con is None
    con = con or connect()
    if is_sqlsrv():
        for stmt in (
            "IF COL_LENGTH('samples','power_w') IS NULL ALTER TABLE samples ADD power_w FLOAT NULL",
            "IF COL_LENGTH('samples_hourly','power_avg') IS NULL ALTER TABLE samples_hourly ADD power_avg FLOAT NULL",
            "IF OBJECT_ID('dbo.web_credentials','U') IS NULL CREATE TABLE web_credentials (id INT IDENTITY(1,1) PRIMARY KEY, name NVARCHAR(128) NOT NULL, username NVARCHAR(128) NOT NULL, notes NVARCHAR(MAX) NULL)",
            "IF COL_LENGTH('devices','web_credential_id') IS NULL ALTER TABLE devices ADD web_credential_id INT NULL",
            "IF COL_LENGTH('devices','agent_firmware') IS NULL ALTER TABLE devices ADD agent_firmware NVARCHAR(64) NULL",
            "IF COL_LENGTH('events','source') IS NULL ALTER TABLE events ADD source NVARCHAR(16) NULL",
            "IF COL_LENGTH('snmp_profiles','cred_style') IS NULL ALTER TABLE snmp_profiles ADD cred_style NVARCHAR(16) NOT NULL CONSTRAINT DF_snmp_profiles_cred_style DEFAULT 'authpriv'",
            "IF COL_LENGTH('firmware_images','notes_path') IS NULL ALTER TABLE firmware_images ADD notes_path NVARCHAR(512) NULL",
            "IF COL_LENGTH('firmware_images','source_name') IS NULL ALTER TABLE firmware_images ADD source_name NVARCHAR(255) NULL",
            "IF OBJECT_ID('dbo.power_vendors','U') IS NULL CREATE TABLE power_vendors (code NVARCHAR(32) NOT NULL PRIMARY KEY, name NVARCHAR(64) NOT NULL, apply_config INT NOT NULL DEFAULT 0, config_template_id INT NULL, enforce_firmware INT NOT NULL DEFAULT 0, firmware_id INT NULL, set_battery_date INT NOT NULL DEFAULT 0, updated_at NVARCHAR(32) NULL, updated_by NVARCHAR(128) NULL)",
            "IF NOT EXISTS (SELECT 1 FROM power_vendors WHERE code='cyberpower') INSERT INTO power_vendors (code, name, apply_config, enforce_firmware, set_battery_date) VALUES ('cyberpower','CyberPower',0,0,0)",
            "UPDATE events SET source='trap' WHERE source IS NULL AND code='snmp_trap'",
            "UPDATE events SET source='poll' WHERE source IS NULL AND code IN ('poll_timeout','poll_fail')",
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_samples_dev_ts' AND object_id=OBJECT_ID(N'samples')) CREATE INDEX ix_samples_dev_ts ON samples(device_id, ts)",
            "IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name=N'ix_samples_climate' AND object_id=OBJECT_ID(N'samples')) CREATE INDEX ix_samples_climate ON samples(device_id, ts) WHERE temp_f IS NOT NULL",
        ):
            try:
                con.execute(stmt)
            except Exception:
                pass
        ensure_cdp_schema(con)
        if own:
            return con
        return con
    con.executescript(SCHEMA)
    _add_col(con, "devices", "group_id", "INTEGER")
    _add_col(con, "devices", "snmp_profile_id", "INTEGER")
    _add_col(con, "devices", "web_credential_id", "INTEGER")
    _add_col(con, "devices", "va_rating", "REAL")
    _add_col(con, "devices", "kind", "TEXT NOT NULL DEFAULT 'ups'")
    _add_col(con, "devices", "rack_id", "INTEGER")
    _add_col(con, "devices", "position_u", "INTEGER")
    _add_col(con, "devices", "u_height", "INTEGER NOT NULL DEFAULT 1")
    _add_col(con, "devices", "face", "TEXT NOT NULL DEFAULT 'both'")
    _add_col(con, "devices", "port_count", "INTEGER")
    _add_col(con, "devices", "manufacturer", "TEXT")
    _add_col(con, "devices", "template_id", "INTEGER")
    _add_col(con, "devices", "agent_firmware", "TEXT")
    ensure_cdp_schema(con)
    _add_col(con, "samples", "power_w", "REAL")
    _add_col(con, "samples_hourly", "power_avg", "REAL")
    _add_col(con, "events", "source", "TEXT")
    _add_col(con, "snmp_profiles", "cred_style", "TEXT DEFAULT 'authpriv'")
    con.execute("UPDATE events SET source='trap' WHERE source IS NULL AND code='snmp_trap'")
    con.execute("UPDATE events SET source='poll' WHERE source IS NULL AND code IN ('poll_timeout','poll_fail')")
    _add_col(con, "users", "source", "TEXT NOT NULL DEFAULT 'local'")
    _add_col(con, "users", "display_name", "TEXT")
    _add_col(con, "config_templates", "is_default", "INTEGER NOT NULL DEFAULT 0")
    _add_col(con, "firmware_images", "notes_path", "TEXT")
    _add_col(con, "firmware_images", "source_name", "TEXT")
    con.execute(
        "INSERT INTO power_vendors (code, name, apply_config, enforce_firmware, set_battery_date) "
        "SELECT 'cyberpower', 'CyberPower', 0, 0, 0 WHERE NOT EXISTS "
        "(SELECT 1 FROM power_vendors WHERE code='cyberpower')"
    )
    row = con.execute("SELECT COUNT(*) AS n FROM thresholds").fetchone()
    if row["n"] == 0:
        con.execute(
            """INSERT INTO thresholds (scope, on_battery_minutes, capacity_low, runtime_low_min,
               temp_high_f, temp_low_f, humidity_high, humidity_low, poll_fail_count)
               VALUES ('global', 5, 30, 15, 85, 50, 70, 20, 3)"""
        )
    if con.execute("SELECT COUNT(*) n FROM settings WHERE k='alert_hold_sec'").fetchone()["n"] == 0:
        con.execute("INSERT INTO settings (k,v) VALUES ('alert_hold_sec','180')")
    if con.execute("SELECT COUNT(*) n FROM snmp_profiles").fetchone()["n"] == 0:
        con.execute(
            "INSERT INTO snmp_profiles (name, username, auth_proto, priv_proto, web_user, is_default, notes) "
            "VALUES ('Default SNMPv3','snmpv3user','SHA','AES','',1,'from secrets.env')"
        )
        con.execute(
            "INSERT INTO snmp_profiles (name, username, auth_proto, priv_proto, web_user, is_default, notes) "
            "VALUES ('Factory default','cyber','SHA','AES','cyber',0,'SNMPv3 user cyber. Web login is the factory SSH account, stored in web_user.')"
        )
    if con.execute("SELECT COUNT(*) n FROM groups").fetchone()["n"] == 0:
        con.execute("INSERT INTO groups (parent_id, name) VALUES (NULL,'Hospital')")
        hid = last_id(con)
        for (b, c) in con.execute("SELECT DISTINCT building, idf_closet FROM devices WHERE building IS NOT NULL").fetchall():
            if not c:
                continue
            exist = con.execute("SELECT id FROM groups WHERE parent_id=? AND name=?", (hid, b or "Campus")).fetchone()
            if exist:
                bid = exist["id"]
            else:
                con.execute("INSERT INTO groups (parent_id, name) VALUES (?,?)", (hid, b or "Campus"))
                bid = last_id(con)
            closet = con.execute("SELECT id FROM groups WHERE parent_id=? AND name=?", (bid, c)).fetchone()
            if closet:
                gid = closet["id"]
            else:
                con.execute("INSERT INTO groups (parent_id, name) VALUES (?,?)", (bid, c))
                gid = last_id(con)
            con.execute("UPDATE devices SET group_id=? WHERE building=? AND idf_closet=?", (gid, b, c))
    con.commit()
    if own:
        return con
    return con
