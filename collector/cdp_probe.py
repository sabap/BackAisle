"""Read-only CDP proof for one switch. Prints counts. Does not poll the fleet."""
from __future__ import annotations

import argparse
import asyncio
import json
import sys
from pathlib import Path

sys.path.insert(0, str(Path(__file__).resolve().parent))

# CISCO-CDP-MIB. Column numbers are the cdpCacheEntry positions.
CDP_RUN = "1.3.6.1.4.1.9.9.23.1.3.1.0"
CACHE = "1.3.6.1.4.1.9.9.23.1.2.1.1"
COLUMNS = (3, 4, 6, 7, 8, 9, 17, 19, 20)
IF_NAME = "1.3.6.1.4.1.9.9.23.1.1.1.1.6"
# Cisco documents the capability word as an OR of these values, not RFC BITS order.
# Switch is 0x08. A phone is 0x80 and does not set the switch bit.
SWITCH_BIT = 0x08
ROW_CAP = 400
WALK_BUDGET_S = 45.0
BULK_REPS = 15

RESULT_KEYS = (
    "device_id",
    "cdp",
    "neighbor_count",
    "switch_neighbor_count",
    "matched_count",
    "unmatched_count",
    "truncated",
    "error",
)


def oid_parts(text: str) -> tuple:
    return tuple(int(p) for p in str(text).strip(".").split(".") if p.isdigit())


def oid_text(identity) -> str:
    text = str(identity).strip().lstrip(".")
    if "::" in text:
        text = text.split("::", 1)[-1]
    parts = []
    for piece in text.replace(" ", "").split("."):
        if piece.isdigit():
            parts.append(piece)
        else:
            return ""
    return ".".join(parts)


def oid_under(oid: str, prefix: str) -> bool:
    left = oid_parts(oid)
    right = oid_parts(prefix)
    return len(left) > len(right) and left[: len(right)] == right


def caps_value(raw: bytes) -> int:
    if not raw:
        return 0
    return int.from_bytes(raw[:4], "big")


def is_switch_caps(value: int) -> bool:
    return bool(value & SWITCH_BIT)


def norm_name(value) -> str:
    text = str(value or "").strip().lower()
    if not text:
        return ""
    return text.split(".", 1)[0]


def norm_ip(value) -> str:
    text = str(value or "").strip()
    parts = text.split(".")
    if len(parts) != 4:
        return ""
    nums = []
    for part in parts:
        if not part.isdigit():
            return ""
        num = int(part)
        if num > 255:
            return ""
        nums.append(str(num))
    return ".".join(nums)


def ipv4_from_octets(raw: bytes, addr_type) -> str:
    try:
        kind = int(addr_type)
    except (TypeError, ValueError):
        kind = 0
    if kind != 1 or len(raw) != 4:
        return ""
    return ".".join(str(b) for b in raw)


def classify_cdp(number) -> str:
    if number == 1:
        return "on"
    if number == 2:
        return "off"
    return "view"


def _switch_indexes(switches: list[dict]) -> tuple[dict, dict]:
    by_ip: dict[str, int] = {}
    by_name: dict[str, int] = {}
    for sw in switches:
        ip = norm_ip(sw.get("ip"))
        if ip and ip not in by_ip:
            by_ip[ip] = int(sw["id"])
        for field in ("hostname", "snmp_name"):
            key = norm_name(sw.get(field))
            if key and key not in by_name:
                by_name[key] = int(sw["id"])
    return by_ip, by_name


def _match_switch(nb: dict, by_ip: dict, by_name: dict):
    hit = None
    for ip in (nb.get("mgmt_ip"), nb.get("cache_ip")):
        ip = norm_ip(ip)
        if ip and ip in by_ip:
            hit = by_ip[ip]
            break
    if hit is None:
        for name in (nb.get("sys_name"), nb.get("device_id")):
            key = norm_name(name)
            if key and key in by_name:
                hit = by_name[key]
                break
    return hit


def tally(neighbors: list[dict], switches: list[dict], local_id: int) -> dict:
    by_ip, by_name = _switch_indexes(switches)
    matched = 0
    unmatched = 0
    for nb in neighbors:
        hit = _match_switch(nb, by_ip, by_name)
        if hit == local_id:
            continue
        keep = is_switch_caps(int(nb.get("caps") or 0)) or hit is not None
        if not keep:
            continue
        if hit is not None:
            matched += 1
        else:
            unmatched += 1
    return {
        "neighbor_count": len(neighbors),
        "switch_neighbor_count": matched + unmatched,
        "matched_count": matched,
        "unmatched_count": unmatched,
    }


def kept_links(neighbors: list[dict], switches: list[dict], local_id: int) -> list[dict]:
    """Switch neighbors only. Phones, hosts, and the switch itself are left out."""
    by_ip, by_name = _switch_indexes(switches)
    rows = []
    for nb in neighbors:
        hit = _match_switch(nb, by_ip, by_name)
        if hit == local_id:
            continue
        if not is_switch_caps(int(nb.get("caps") or 0)) and hit is None:
            continue
        name = str(nb.get("sys_name") or nb.get("device_id") or "").strip()
        ip = norm_ip(nb.get("mgmt_ip")) or norm_ip(nb.get("cache_ip"))
        ifindex = int(nb.get("ifindex") or 0)
        rows.append(
            {
                "local_ifindex": ifindex if ifindex > 0 else None,
                "local_port": str(nb.get("local_port") or "").strip()[:128],
                "neighbor_device_id": None if hit is None else int(hit),
                "neighbor_name": name[:255],
                "neighbor_ip": ip[:64],
                "neighbor_port": str(nb.get("remote_port") or "").strip()[:128],
                "platform": str(nb.get("platform") or "").strip()[:128],
                "capabilities": int(nb.get("caps") or 0),
            }
        )
    return rows


def result(device_id, cdp: str, error, counts=None, truncated: bool = False) -> dict:
    counts = counts or {}
    return {
        "device_id": device_id,
        "cdp": cdp,
        "neighbor_count": int(counts.get("neighbor_count") or 0),
        "switch_neighbor_count": int(counts.get("switch_neighbor_count") or 0),
        "matched_count": int(counts.get("matched_count") or 0),
        "unmatched_count": int(counts.get("unmatched_count") or 0),
        "truncated": bool(truncated),
        "error": error,
    }


def _cells(row) -> dict:
    if isinstance(row, dict):
        pairs = row.items()
    elif hasattr(row, "keys"):
        pairs = ((k, row[k]) for k in row.keys())
    else:
        return {}
    return {str(k).lower(): v for k, v in pairs}


def _ended(val) -> bool:
    name = val.__class__.__name__
    pretty = val.prettyPrint() if hasattr(val, "prettyPrint") else ""
    return name in ("EndOfMibView", "NoSuchObject", "NoSuchInstance") or pretty in (
        "endOfMibView",
        "noSuchObject",
        "noSuchInstance",
    )


def _octets(val) -> bytes:
    if not hasattr(val, "asOctets"):
        return b""
    raw = val.asOctets()
    if isinstance(raw, str):
        raw = raw.encode("latin1", "replace")
    return bytes(raw)


def _number(val):
    if val is None or _ended(val):
        return None
    text = val.prettyPrint() if hasattr(val, "prettyPrint") else str(val)
    token = ""
    for ch in str(text):
        if ch.isdigit() or (ch == "-" and not token):
            token += ch
        elif token:
            break
    if not token or token == "-":
        return None
    try:
        return int(token)
    except ValueError:
        return None


def _text(val) -> str:
    if val is None or _ended(val):
        return ""
    raw = _octets(val)
    if raw and all(b in (9, 10, 13) or 32 <= b < 127 for b in raw):
        return raw.decode("ascii").strip()
    if not hasattr(val, "prettyPrint"):
        return ""
    pretty = val.prettyPrint().strip()
    if pretty.lower() in ("", "nosuchobject", "nosuchinstance", "endofmibview"):
        return ""
    if pretty.lower().startswith("0x"):
        return ""
    return pretty


def _error_class(exc) -> str:
    text = str(exc).lower().replace(" ", "")
    if "timeout" in text or "timedout" in text:
        return "timeout"
    if "unknownusername" in text or "wrongdigest" in text or "decryption" in text:
        return "auth"
    return "error"


def _load_device(con, device_id: int):
    row = con.execute("SELECT * FROM devices WHERE id=?", (device_id,)).fetchone()
    if not row:
        return None
    return _cells(row)


def _load_switches(con) -> list[dict]:
    rows = con.execute(
        "SELECT id, ip, hostname, snmp_name, kind, decommissioned_at FROM devices"
    ).fetchall()
    switches = []
    for row in rows:
        cells = _cells(row)
        if str(cells.get("kind") or "").strip().lower() != "switch":
            continue
        if str(cells.get("decommissioned_at") or "").strip():
            continue
        switches.append(
            {
                "id": int(cells.get("id") or 0),
                "ip": cells.get("ip") or "",
                "hostname": cells.get("hostname") or "",
                "snmp_name": cells.get("snmp_name") or "",
            }
        )
    return switches


def _credentials(device: dict) -> tuple[str, str, str, str]:
    from profiles import get_secret
    from secrets import load_secrets

    secrets = load_secrets()
    profile_id = device.get("snmp_profile_id")
    try:
        profile_id = int(profile_id) if profile_id not in (None, "") else None
    except (TypeError, ValueError):
        profile_id = None
    cred = get_secret(profile_id)
    user = str(device.get("snmp_username") or "").strip()
    if not user:
        user = str(cred.get("user") or "").strip()
    if not user:
        from db import connect

        con = connect()
        try:
            prof = con.execute(
                "SELECT username FROM snmp_profiles WHERE id=?", (profile_id,)
            ).fetchone()
        finally:
            con.close()
        if prof:
            user = str(_cells(prof).get("username") or "").strip()
    if str(cred.get("style") or "") == "password":
        auth = str(cred.get("auth_pass") or "")
        priv = str(cred.get("priv_pass") or auth)
    else:
        if not user:
            user = str(secrets.get("SNMPV3_USER") or "").strip()
        auth = str(cred.get("auth_pass") or secrets.get("SNMPV3_AUTH_PASS") or "")
        priv = str(cred.get("priv_pass") or secrets.get("SNMPV3_PRIV_PASS") or "")
    host = str(device.get("ip") or "").strip()
    return host, user, auth, priv


async def _get_one(engine, creds, target, ctx, oid: str):
    from pysnmp.hlapi.v3arch.asyncio import ObjectIdentity, ObjectType, get_cmd

    err_ind, err_stat, _err_idx, var_binds = await get_cmd(
        engine, creds, target, ctx, ObjectType(ObjectIdentity(oid_parts(oid))), lookupMib=False,
    )
    if err_ind:
        raise RuntimeError(str(err_ind))
    if not var_binds:
        raise RuntimeError("timeout")
    return var_binds[0][1]


async def _walk_columns(engine, creds, target, ctx) -> tuple[dict, bool]:
    from pysnmp.hlapi.v3arch.asyncio import ObjectIdentity, ObjectType, bulk_cmd

    columns = {col: {} for col in COLUMNS}
    cursors = {col: f"{CACHE}.{col}" for col in COLUMNS}
    active = {col: True for col in COLUMNS}
    truncated = False
    reps = BULK_REPS
    for _round in range(60):
        cols = [col for col in COLUMNS if active[col]]
        if not cols:
            break
        binds_req = [
            ObjectType(ObjectIdentity(oid_parts(cursors[col]))) for col in cols
        ]
        err_ind, err_stat, _err_idx, var_binds = await bulk_cmd(
            engine, creds, target, ctx, 0, reps, *binds_req, lookupMib=False,
        )
        if err_ind:
            raise RuntimeError(str(err_ind))
        if err_stat and str(err_stat).strip().lower() not in ("0", "noerror"):
            if "toobig" in str(err_stat).lower() and reps > 5:
                reps = 5
                continue
            raise RuntimeError("snmp-status")
        if not var_binds:
            break
        n = len(cols)
        moved = False
        for i, vb in enumerate(var_binds):
            col = cols[i % n]
            if not active[col]:
                continue
            oid = oid_text(vb[0])
            prefix = f"{CACHE}.{col}"
            if not oid or not oid_under(oid, prefix) or not oid_parts(oid) > oid_parts(cursors[col]):
                active[col] = False
                continue
            if _ended(vb[1]):
                active[col] = False
                continue
            cursors[col] = oid
            moved = True
            suffix = oid[len(prefix) + 1 :]
            if suffix and all(part.isdigit() for part in suffix.split(".")):
                columns[col][suffix] = vb[1]
        if not moved:
            break
        if len(columns[6]) >= ROW_CAP:
            truncated = True
            break
    return columns, truncated


def _neighbors_from_columns(columns: dict, port_names: dict) -> list[dict]:
    keys = set()
    for col in COLUMNS:
        keys.update(columns.get(col, {}))
    neighbors = []
    for key in keys:
        addr_type = _number(columns.get(3, {}).get(key))
        mgmt_type = _number(columns.get(19, {}).get(key))
        ifindex = 0
        head = str(key).split(".", 1)[0]
        if head.isdigit():
            ifindex = int(head)
        neighbors.append(
            {
                "ifindex": ifindex,
                "local_port": _text(port_names.get(str(ifindex))) if ifindex else "",
                "cache_ip": ipv4_from_octets(_octets(columns.get(4, {}).get(key)), addr_type),
                "mgmt_ip": ipv4_from_octets(_octets(columns.get(20, {}).get(key)), mgmt_type),
                "device_id": _text(columns.get(6, {}).get(key)),
                "remote_port": _text(columns.get(7, {}).get(key)),
                "platform": _text(columns.get(8, {}).get(key)),
                "sys_name": _text(columns.get(17, {}).get(key)),
                "caps": caps_value(_octets(columns.get(9, {}).get(key))),
            }
        )
    return neighbors


async def _walk_single(engine, creds, target, ctx, prefix: str, max_rows: int = 2000) -> dict:
    from pysnmp.hlapi.v3arch.asyncio import ObjectIdentity, ObjectType, bulk_cmd

    found = {}
    cursor = prefix
    for _round in range(40):
        err_ind, err_stat, _err_idx, var_binds = await bulk_cmd(
            engine,
            creds,
            target,
            ctx,
            0,
            BULK_REPS,
            ObjectType(ObjectIdentity(oid_parts(cursor))),
            lookupMib=False,
        )
        if err_ind:
            raise RuntimeError(str(err_ind))
        if err_stat and str(err_stat).strip().lower() not in ("0", "noerror"):
            raise RuntimeError("snmp-status")
        if not var_binds:
            break
        moved = False
        stop = False
        for vb in var_binds:
            oid = oid_text(vb[0])
            if not oid or not oid_under(oid, prefix) or not (oid_parts(oid) > oid_parts(cursor)):
                stop = True
                break
            if _ended(vb[1]):
                stop = True
                break
            cursor = oid
            moved = True
            suffix = oid[len(prefix) + 1 :]
            if suffix and all(part.isdigit() for part in suffix.split(".")):
                found[suffix] = vb[1]
            if len(found) >= max_rows:
                stop = True
                break
        if stop or not moved:
            break
    return found


async def read_cdp(host: str, user: str, auth: str, priv: str) -> dict:
    """One switch. Neighbors stay in the return value and are not logged."""
    from snmp_client import close_engine, new_engine
    from pysnmp.hlapi.v3arch.asyncio import (
        ContextData, UdpTransportTarget, UsmUserData,
        usmAesCfb128Protocol, usmHMACSHAAuthProtocol,
    )

    engine = new_engine()
    try:
        creds = UsmUserData(
            user, auth, priv,
            authProtocol=usmHMACSHAAuthProtocol,
            privProtocol=usmAesCfb128Protocol,
        )
        target = await UdpTransportTarget.create((host, 161), timeout=5.0, retries=1)
        ctx = ContextData()
        run_val = await asyncio.wait_for(_get_one(engine, creds, target, ctx, CDP_RUN), timeout=WALK_BUDGET_S)
        if _ended(run_val):
            return {"cdp": "view", "error": "view", "truncated": False, "neighbors": []}
        run_state = classify_cdp(_number(run_val))
        if run_state != "on":
            return {"cdp": run_state, "error": run_state, "truncated": False, "neighbors": []}
        columns, truncated = await asyncio.wait_for(
            _walk_columns(engine, creds, target, ctx), timeout=WALK_BUDGET_S,
        )
        port_names = {}
        try:
            port_names = await asyncio.wait_for(
                _walk_single(engine, creds, target, ctx, IF_NAME), timeout=15,
            )
        except Exception:
            port_names = {}
        neighbors = _neighbors_from_columns(columns, port_names)
        error = None
        if not neighbors:
            error = "empty"
        return {"cdp": "on", "error": error, "truncated": truncated, "neighbors": neighbors}
    except TimeoutError:
        return {"cdp": "timeout", "error": "timeout", "truncated": False, "neighbors": []}
    except Exception as exc:
        kind = _error_class(exc)
        return {"cdp": kind, "error": kind, "truncated": False, "neighbors": []}
    finally:
        close_engine(engine)


async def probe_switch(host: str, user: str, auth: str, priv: str, switches: list[dict], local_id: int) -> dict:
    raw = await read_cdp(host, user, auth, priv)
    if raw["cdp"] != "on":
        return result(local_id, raw["cdp"], raw["error"])
    counts = tally(raw["neighbors"], switches, local_id)
    error = None
    if counts["neighbor_count"] == 0:
        error = "empty"
    elif counts["switch_neighbor_count"] == 0:
        error = "no_switches"
    return result(local_id, "on", error, counts, bool(raw["truncated"]))


def self_test() -> None:
    assert oid_under(
        "1.3.6.1.4.1.9.9.23.1.2.1.1.17.5.1",
        "1.3.6.1.4.1.9.9.23.1.2.1.1.1",
    ) is False
    assert oid_under(
        "1.3.6.1.4.1.9.9.23.1.2.1.1.6.5.1",
        "1.3.6.1.4.1.9.9.23.1.2.1.1.6",
    ) is True
    assert is_switch_caps(caps_value(b"\x00\x00\x00\x29"))
    assert not is_switch_caps(caps_value(b"\x00\x00\x04\x90"))
    assert not is_switch_caps(caps_value(b"\x00\x00\x00\x01"))
    assert is_switch_caps(caps_value(b"\x08"))
    assert not is_switch_caps(caps_value(b""))
    assert norm_name("Edge-1.Example.com") == "edge-1"
    assert norm_name("") == ""
    assert ipv4_from_octets(b"\x0a\x00\x00\x03", 1) == "10.0.0.3"
    assert ipv4_from_octets(b"\x00\x1e\xbe\x91\x96\x30", 1) == ""
    switches = [
        {"id": 2, "ip": "10.0.0.2", "hostname": "core-1.example.com", "snmp_name": ""},
        {"id": 3, "ip": "10.0.0.3", "hostname": "edge-a", "snmp_name": ""},
    ]
    neighbors = [
        {"mgmt_ip": "10.0.0.3", "cache_ip": "10.9.9.9", "sys_name": "", "device_id": "serial", "caps": 0x29},
        {"mgmt_ip": "", "cache_ip": "", "sys_name": "core-1.example.com", "device_id": "", "caps": 0x29},
        {"mgmt_ip": "10.1.1.1", "cache_ip": "", "sys_name": "phone", "device_id": "SEP", "caps": 0x490},
        {"mgmt_ip": "", "cache_ip": "", "sys_name": "unknown-sw", "device_id": "", "caps": 0x08},
        {"mgmt_ip": "", "cache_ip": "", "sys_name": "edge-a.site", "device_id": "", "caps": 0},
        {"mgmt_ip": "", "cache_ip": "", "sys_name": "host-1", "device_id": "", "caps": 0x10},
    ]
    report = tally(neighbors, switches, local_id=2)
    assert report == {
        "neighbor_count": 6,
        "switch_neighbor_count": 3,
        "matched_count": 2,
        "unmatched_count": 1,
    }, report
    stored = kept_links(neighbors, switches, local_id=2)
    assert len(stored) == 3
    assert sum(1 for row in stored if row["neighbor_device_id"] == 3) == 2
    assert sum(1 for row in stored if row["neighbor_device_id"] is None) == 1
    assert classify_cdp(1) == "on"
    assert classify_cdp(2) == "off"
    assert classify_cdp(None) == "view"
    from switch_facts import self_test as facts_self_test

    facts_self_test()


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--id", type=int)
    parser.add_argument("--self-test", action="store_true")
    args = parser.parse_args()
    if args.self_test:
        self_test()
        print(json.dumps({"self_test": "ok"}))
        return
    device_id = int(args.id or 0)
    if device_id < 1:
        print(json.dumps(result(device_id, "missing", "missing")))
        return
    from db import connect

    con = connect()
    try:
        device = _load_device(con, device_id)
        switches = _load_switches(con) if device else []
    finally:
        con.close()
    if not device:
        print(json.dumps(result(device_id, "missing", "missing")))
        return
    if str(device.get("kind") or "").strip().lower() != "switch":
        print(json.dumps(result(device_id, "not_switch", "not_switch")))
        return
    host, user, auth, priv = _credentials(device)
    if not host or not user or not auth:
        print(json.dumps(result(device_id, "credentials", "credentials")))
        return
    try:
        payload = asyncio.run(probe_switch(host, user, auth, priv, switches, device_id))
    except Exception as exc:
        kind = _error_class(exc)
        payload = result(device_id, kind, kind)
    print(json.dumps({key: payload[key] for key in RESULT_KEYS}))


if __name__ == "__main__":
    main()
