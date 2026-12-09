"""Scheduled CDP read. One switch at a time, off the UPS poll path."""
from __future__ import annotations

import asyncio
from datetime import datetime, timezone
from pathlib import Path

INTERVAL_S = 30 * 60
LOG = Path(r"C:\inetpub\BackAisle\logs\collector.log")


def _now() -> str:
    return datetime.now(timezone.utc).strftime("%Y-%m-%d %H:%M:%S")


def _log(msg: str) -> None:
    line = _now() + " " + msg + "\n"
    try:
        LOG.parent.mkdir(parents=True, exist_ok=True)
        with LOG.open("a", encoding="utf-8") as handle:
            handle.write(line)
    except Exception:
        pass


def _cells(row) -> dict:
    if isinstance(row, dict):
        pairs = row.items()
    elif hasattr(row, "keys"):
        pairs = ((key, row[key]) for key in row.keys())
    else:
        return {}
    return {str(key).lower(): value for key, value in pairs}


def _stale(last: str, now_text: str) -> bool:
    if not str(last or "").strip():
        return True
    try:
        then = datetime.strptime(str(last)[:19], "%Y-%m-%d %H:%M:%S")
        current = datetime.strptime(now_text[:19], "%Y-%m-%d %H:%M:%S")
    except ValueError:
        return True
    return (current - then).total_seconds() >= INTERVAL_S


def _due(con, now_text: str) -> list[dict]:
    rows = con.execute(
        """SELECT d.id, d.ip, d.hostname, d.snmp_name, d.snmp_profile_id, d.enabled,
                  sp.username AS snmp_username, w.requested, w.last_attempt
           FROM devices d
           LEFT JOIN snmp_profiles sp ON sp.id = d.snmp_profile_id
           LEFT JOIN switch_walk w ON w.device_id = d.id
           WHERE d.enabled=1
             AND LOWER(COALESCE(d.kind,'ups'))='switch'
             AND LOWER(COALESCE(d.stack_role,''))<>'member'
             AND (d.decommissioned_at IS NULL OR d.decommissioned_at='')"""
    ).fetchall()
    due = []
    for row in rows:
        cells = _cells(row)
        requested = int(cells.get("requested") or 0) == 1
        if not requested and not _stale(str(cells.get("last_attempt") or ""), now_text):
            continue
        ip = str(cells.get("ip") or "").strip()
        if not ip and not requested:
            continue
        due.append(cells)
    return due


def _save_status(con, device_id: int, error, counts: dict | None, success: bool) -> None:
    ts = _now()
    existing = con.execute(
        "SELECT device_id, last_success FROM switch_walk WHERE device_id=?", (device_id,)
    ).fetchone()
    neighbor_count = None if counts is None else int(counts.get("neighbor_count") or 0)
    switch_count = None if counts is None else int(counts.get("switch_neighbor_count") or 0)
    if existing:
        cells = _cells(existing)
        last_success = ts if success else cells.get("last_success")
        if success:
            con.execute(
                """UPDATE switch_walk
                   SET requested=0, last_attempt=?, last_success=?, error_class=?,
                       neighbor_count=?, switch_count=?
                   WHERE device_id=?""",
                (ts, last_success, error, neighbor_count, switch_count, device_id),
            )
        else:
            con.execute(
                """UPDATE switch_walk
                   SET requested=0, last_attempt=?, error_class=?
                   WHERE device_id=?""",
                (ts, error, device_id),
            )
        return
    con.execute(
        """INSERT INTO switch_walk
           (device_id, requested, last_attempt, last_success, error_class, neighbor_count, switch_count)
           VALUES (?,?,?,?,?,?,?)""",
        (
            device_id,
            0,
            ts,
            ts if success else None,
            error,
            neighbor_count,
            switch_count,
        ),
    )


def _replace_links(con, device_id: int, links: list[dict]) -> None:
    ts = _now()
    con.execute(
        "DELETE FROM switch_links WHERE device_id=? AND source='cdp'",
        (device_id,),
    )
    for link in links:
        con.execute(
            """INSERT INTO switch_links
               (device_id, local_ifindex, local_port, neighbor_device_id, neighbor_name,
                neighbor_ip, neighbor_port, platform, capabilities, source, seen_at)
               VALUES (?,?,?,?,?,?,?,?,?,'cdp',?)""",
            (
                device_id,
                link.get("local_ifindex"),
                link.get("local_port") or None,
                link.get("neighbor_device_id"),
                link.get("neighbor_name") or None,
                link.get("neighbor_ip") or None,
                link.get("neighbor_port") or None,
                link.get("platform") or None,
                link.get("capabilities"),
                ts,
            ),
        )


def _finish(device_id: int, error, links, success: bool, counts=None) -> None:
    from db import connect

    con = connect()
    try:
        if success:
            _replace_links(con, device_id, links or [])
        _save_status(con, device_id, error, counts, success)
        if hasattr(con, "commit"):
            con.commit()
    finally:
        con.close()
    kept = 0 if counts is None else int(counts.get("switch_neighbor_count") or 0)
    _log(f"cdp device={device_id} error={error or 'ok'} switches={kept}")


def _read_one(device: dict, switches: list[dict]) -> None:
    from cdp_probe import _credentials, kept_links, read_cdp, tally

    device_id = int(device.get("id") or 0)
    try:
        profile_id = int(device.get("snmp_profile_id") or 0)
    except (TypeError, ValueError):
        profile_id = 0
    host, user, auth, priv = "", "", "", ""
    if profile_id > 0:
        host, user, auth, priv = _credentials(device)
    if not host or not user or not auth:
        _finish(device_id, "credentials", None, False)
        return
    raw = asyncio.run(read_cdp(host, user, auth, priv))
    if raw.get("cdp") != "on":
        _finish(device_id, raw.get("error") or raw.get("cdp") or "error", None, False)
        return
    links = kept_links(raw.get("neighbors") or [], switches, device_id)
    counts = tally(raw.get("neighbors") or [], switches, device_id)
    error = None
    if counts["neighbor_count"] == 0:
        error = "empty"
    elif counts["switch_neighbor_count"] == 0:
        error = "no_switches"
    _finish(device_id, error, links, True, counts)


def run_cdp_pass() -> None:
    from db import connect, ensure_cdp_schema
    from cdp_probe import _load_switches

    now_text = _now()
    con = connect()
    try:
        ensure_cdp_schema(con)
        if hasattr(con, "commit"):
            con.commit()
        switches = _load_switches(con)
        due = _due(con, now_text)
    finally:
        con.close()
    if not due:
        return
    _log(f"cdp pass due={len(due)}")
    for device in due:
        try:
            _read_one(device, switches)
        except Exception:
            device_id = int(device.get("id") or 0)
            try:
                _finish(device_id, "error", None, False)
            except Exception:
                _log(f"cdp device={device_id} error=error")
