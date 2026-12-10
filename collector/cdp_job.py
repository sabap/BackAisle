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
             AND COALESCE(d.topology_exclude,0)<>1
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


def _field(current: str, new: str, limit: int, fill_only: bool) -> str:
    text = str(new or "").strip()[:limit]
    if not text:
        return ""
    stored = str(current or "").strip()
    if fill_only and stored:
        return ""
    if stored == text:
        return ""
    return text


def _load_stack(con, device_id: int) -> list[dict]:
    rows = con.execute(
        """SELECT id, serial, firmware, model, switch_member, stack_role
           FROM devices
           WHERE id=? OR (stack_master_id=? AND LOWER(COALESCE(stack_role,''))='member')""",
        (device_id, device_id),
    ).fetchall()
    return [_cells(row) for row in rows]


def _write_identity(con, device_id: int, current: dict, pack: dict) -> None:
    serial = _field(str(current.get("serial") or ""), str(pack.get("serial") or ""), 128, True)
    firmware = _field(str(current.get("firmware") or ""), str(pack.get("firmware") or ""), 64, False)
    model = _field(str(current.get("model") or ""), str(pack.get("model") or ""), 128, True)
    sets = []
    args = []
    if serial:
        sets.append("serial=?")
        args.append(serial)
    if firmware:
        sets.append("firmware=?")
        args.append(firmware)
    if model:
        sets.append("model=?")
        args.append(model)
    if not sets:
        return
    args.append(int(current.get("id") or device_id))
    con.execute("UPDATE devices SET " + ", ".join(sets) + " WHERE id=?", tuple(args))


def _save_identity(con, device_id: int, facts: dict) -> int:
    from switch_facts import assign_identity

    chassis = list(facts.get("chassis") or [])
    descr = str(facts.get("descr_firmware") or "")
    if not chassis and not descr:
        return 0
    devices = _load_stack(con, device_id)
    by_id = {}
    members = set()
    for row in devices:
        by_id[int(row.get("id") or 0)] = row
        if str(row.get("stack_role") or "").strip().lower() != "member":
            continue
        try:
            number = int(row.get("switch_member") or 0)
        except (TypeError, ValueError):
            number = 0
        if number > 0:
            members.add(number)
    assigned = assign_identity(chassis, members, descr)
    rows = assigned["rows"]
    if rows:
        con.execute("DELETE FROM switch_entity WHERE device_id=?", (device_id,))
        ts = _now()
        for row in rows:
            con.execute(
                """INSERT INTO switch_entity
                   (device_id, member_no, ent_name, serial, model, firmware, read_at)
                   VALUES (?,?,?,?,?,?,?)""",
                (
                    device_id,
                    int(row.get("member_no") or 0) or None,
                    row.get("name") or None,
                    row.get("serial") or None,
                    row.get("model") or None,
                    row.get("firmware") or None,
                    ts,
                ),
            )
    if device_id in by_id:
        _write_identity(con, device_id, by_id[device_id], assigned["polled"])
    for number, pack in assigned["members"].items():
        for row in devices:
            try:
                member_no = int(row.get("switch_member") or 0)
            except (TypeError, ValueError):
                member_no = 0
            if member_no == int(number) and str(row.get("stack_role") or "").strip().lower() == "member":
                _write_identity(con, int(row.get("id") or 0), row, pack)
    return len(rows)


def _save_interfaces(con, device_id: int, interfaces: list[dict]) -> int:
    from datetime import timedelta

    ts = _now()
    kept = 0
    for row in interfaces:
        try:
            ifindex = int(row.get("ifindex") or 0)
        except (TypeError, ValueError):
            ifindex = 0
        if ifindex < 1:
            continue
        name = str(row.get("name") or "").strip()[:128]
        incoming = str(row.get("in_octets") or "").strip()
        outgoing = str(row.get("out_octets") or "").strip()
        if incoming and not incoming.isdigit():
            incoming = ""
        if outgoing and not outgoing.isdigit():
            outgoing = ""
        speed = row.get("speed_mbps")
        oper = row.get("oper")
        fresh = bool(incoming and outgoing)
        existing = con.execute(
            "SELECT in_octets, out_octets, read_at, if_name, oper_status, speed_mbps FROM switch_if_stat WHERE device_id=? AND if_index=?",
            (device_id, ifindex),
        ).fetchone()
        if existing:
            cells = _cells(existing)
            if not name:
                name = str(cells.get("if_name") or "")
            if oper in (None, ""):
                oper = cells.get("oper_status")
            if speed in (None, ""):
                speed = cells.get("speed_mbps")
            if fresh:
                con.execute(
                    """UPDATE switch_if_stat
                       SET if_name=?, oper_status=?, speed_mbps=?, in_octets=?, out_octets=?,
                           prev_in_octets=?, prev_out_octets=?, prev_read_at=?, read_at=?
                       WHERE device_id=? AND if_index=?""",
                    (
                        name or None, oper, speed, incoming, outgoing,
                        cells.get("in_octets"), cells.get("out_octets"), cells.get("read_at"),
                        ts, device_id, ifindex,
                    ),
                )
            else:
                con.execute(
                    """UPDATE switch_if_stat
                       SET if_name=?, oper_status=?, speed_mbps=?
                       WHERE device_id=? AND if_index=?""",
                    (name or None, oper, speed, device_id, ifindex),
                )
        else:
            con.execute(
                """INSERT INTO switch_if_stat
                   (device_id, if_index, if_name, oper_status, speed_mbps, in_octets, out_octets, read_at)
                   VALUES (?,?,?,?,?,?,?,?)""",
                (device_id, ifindex, name or None, oper, speed, incoming or None, outgoing or None, ts),
            )
        if fresh:
            con.execute(
                """INSERT INTO switch_if_samples
                   (device_id, if_index, if_name, oper_status, speed_mbps, in_octets, out_octets, read_at)
                   VALUES (?,?,?,?,?,?,?,?)""",
                (device_id, ifindex, name or None, oper, speed, incoming, outgoing, ts),
            )
        kept += 1
    cutoff = (datetime.now(timezone.utc) - timedelta(days=2)).strftime("%Y-%m-%d %H:%M:%S")
    con.execute(
        "DELETE FROM switch_if_samples WHERE device_id=? AND read_at < ?",
        (device_id, cutoff),
    )
    return kept


def _finish(device_id: int, error, links, success: bool, counts=None, facts=None) -> None:
    from db import connect

    chassis_n = 0
    if_n = 0
    con = connect()
    try:
        if success:
            _replace_links(con, device_id, links or [])
            try:
                chassis_n = _save_identity(con, device_id, facts or {})
                if_n = _save_interfaces(con, device_id, list((facts or {}).get("interfaces") or []))
            except Exception:
                _log(f"cdp device={device_id} facts=miss")
        _save_status(con, device_id, error, counts, success)
        if hasattr(con, "commit"):
            con.commit()
    finally:
        con.close()
    kept = 0 if counts is None else int(counts.get("switch_neighbor_count") or 0)
    _log(f"cdp device={device_id} error={error or 'ok'} switches={kept} chassis={chassis_n} ifs={if_n}")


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
    facts = {"descr_firmware": "", "chassis": [], "interfaces": []}
    try:
        from switch_facts import apply_if_names, cdp_ifindexes, read_switch_facts

        facts = asyncio.run(read_switch_facts(host, user, auth, priv, cdp_ifindexes(links)))
        apply_if_names(links, facts.get("interfaces") or [])
    except Exception:
        _log(f"cdp device={device_id} facts=miss")
        facts = {"descr_firmware": "", "chassis": [], "interfaces": []}
    error = None
    if counts["neighbor_count"] == 0:
        error = "empty"
    elif counts["switch_neighbor_count"] == 0:
        error = "no_switches"
    _finish(device_id, error, links, True, counts, facts)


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
