"""Chassis identity and CDP-interface counters. Best-effort, off the UPS poll."""
from __future__ import annotations

import asyncio
import re
import time

SYS_DESCR = "1.3.6.1.2.1.1.1.0"
ENT_CLASS = "1.3.6.1.2.1.47.1.1.1.1.5"
ENT_NAME = "1.3.6.1.2.1.47.1.1.1.1.7"
ENT_MODEL = "1.3.6.1.2.1.47.1.1.1.1.13"
ENT_SOFTWARE = "1.3.6.1.2.1.47.1.1.1.1.10"
ENT_SERIAL = "1.3.6.1.2.1.47.1.1.1.1.11"
IF_NAME = "1.3.6.1.2.1.31.1.1.1.1"
IF_IN = "1.3.6.1.2.1.31.1.1.1.6"
IF_OUT = "1.3.6.1.2.1.31.1.1.1.10"
IF_SPEED = "1.3.6.1.2.1.31.1.1.1.15"
IF_OPER = "1.3.6.1.2.1.2.2.1.8"
CHASSIS_CLASS = 3
CLASS_CAP = 250
CHASSIS_CAP = 8
IF_CAP = 48
FACT_BUDGET_S = 12.0
BATCH = 10


def parse_firmware(text: str) -> str:
    match = re.search(r"(?i)\bversion\s+([0-9][0-9A-Za-z().]*)", str(text or ""))
    if not match:
        return ""
    return match.group(1)[:64]


def member_no_from_name(name: str) -> int:
    match = re.search(r"(?i)\bswitch\s*(\d+)\b", str(name or ""))
    if not match:
        return 0
    number = int(match.group(1))
    if number < 1 or number > 16:
        return 0
    return number


def cdp_ifindexes(links: list[dict], cap: int = IF_CAP) -> list[int]:
    found = []
    for link in links:
        try:
            number = int(link.get("local_ifindex") or 0)
        except (TypeError, ValueError):
            number = 0
        if number > 0 and number not in found:
            found.append(number)
        if len(found) >= cap:
            break
    return found


def apply_if_names(links: list[dict], interfaces: list[dict]) -> None:
    names = {}
    for row in interfaces:
        try:
            number = int(row.get("ifindex") or 0)
        except (TypeError, ValueError):
            number = 0
        name = str(row.get("name") or "").strip()
        if number > 0 and name:
            names[number] = name[:128]
    for link in links:
        if str(link.get("local_port") or "").strip():
            continue
        try:
            number = int(link.get("local_ifindex") or 0)
        except (TypeError, ValueError):
            number = 0
        name = names.get(number, "")
        if name:
            link["local_port"] = name


def assign_identity(chassis: list[dict], member_numbers: set[int], descr_firmware: str) -> dict:
    """Decide which inventory row receives each chassis serial.

    A serial already stored is left alone by the caller. Firmware is the running
    image from sysDescr when that parse succeeds.
    """
    present = set()
    for number in member_numbers:
        try:
            number = int(number)
        except (TypeError, ValueError):
            continue
        if 1 <= number <= 16:
            present.add(number)
    descr = str(descr_firmware or "").strip()[:64]
    rows = []
    for row in chassis:
        firmware = str(row.get("firmware") or "").strip() or descr
        rows.append(
            {
                "member_no": int(row.get("member_no") or 0),
                "name": str(row.get("name") or "").strip()[:128],
                "serial": str(row.get("serial") or "").strip()[:128],
                "model": str(row.get("model") or "").strip()[:128],
                "firmware": firmware[:64],
            }
        )
    members: dict[int, dict] = {}
    polled_serial = ""
    polled_model = ""
    polled_from = None
    for row in rows:
        number = int(row["member_no"] or 0)
        pack = {
            "serial": row["serial"],
            "firmware": row["firmware"],
            "model": row["model"],
        }
        if number >= 1 and number in present:
            members[number] = pack
        elif number == 1 and 1 not in present and pack["serial"] and not polled_serial:
            polled_serial = pack["serial"]
            polled_model = pack["model"]
            polled_from = pack
    serial_rows = [row for row in rows if row["serial"]]
    if not polled_serial and not present and len(serial_rows) == 1:
        polled_serial = serial_rows[0]["serial"]
        polled_model = serial_rows[0]["model"]
        polled_from = serial_rows[0]
    polled_firmware = descr
    if not polled_firmware and polled_from:
        polled_firmware = str(polled_from.get("firmware") or "")
    if not polled_firmware and len(rows) == 1:
        polled_firmware = rows[0]["firmware"]
    return {
        "polled": {
            "serial": polled_serial,
            "firmware": str(polled_firmware or "")[:64],
            "model": polled_model,
        },
        "members": members,
        "rows": rows,
    }


async def _get_many(engine, creds, target, ctx, oids: list[str]) -> dict:
    from pysnmp.hlapi.v3arch.asyncio import ObjectIdentity, ObjectType, get_cmd
    from cdp_probe import oid_parts, oid_text

    oids = [oid for oid in oids if oid]
    if not oids:
        return {}
    binds = [ObjectType(ObjectIdentity(oid_parts(oid))) for oid in oids]
    err_ind, err_stat, _err_idx, var_binds = await get_cmd(
        engine, creds, target, ctx, *binds, lookupMib=False,
    )
    if err_ind:
        raise RuntimeError(str(err_ind))
    status = str(err_stat or "").strip().lower()
    if status and status not in ("0", "noerror"):
        if "toobig" in status and len(oids) > 1:
            mid = len(oids) // 2
            left = await _get_many(engine, creds, target, ctx, oids[:mid])
            right = await _get_many(engine, creds, target, ctx, oids[mid:])
            left.update(right)
            return left
        raise RuntimeError("snmp-status")
    found = {}
    for vb in var_binds or []:
        oid = oid_text(vb[0])
        if oid:
            found[oid] = vb[1]
    return found


def _counter(val) -> str:
    from cdp_probe import _ended, _number

    if val is None or _ended(val):
        return ""
    pretty = val.prettyPrint().strip() if hasattr(val, "prettyPrint") else str(val).strip()
    if pretty.isdigit():
        return pretty[:32]
    number = _number(val)
    if number is None or number < 0:
        return ""
    return str(number)


def _lookup(found: dict, oid: str):
    if oid in found:
        return found[oid]
    dotted = "." + oid
    for key, val in found.items():
        if key == oid or key.endswith(dotted) or key == dotted:
            return val
    return None


async def _batched(engine, creds, target, ctx, oids: list[str], deadline: float) -> dict:
    found = {}
    for start in range(0, len(oids), BATCH):
        if time.monotonic() >= deadline:
            break
        chunk = oids[start : start + BATCH]
        try:
            part = await asyncio.wait_for(
                _get_many(engine, creds, target, ctx, chunk),
                timeout=max(0.2, deadline - time.monotonic()),
            )
        except Exception:
            break
        found.update(part)
    return found


async def read_switch_facts(host: str, user: str, auth: str, priv: str, ifindexes: list[int]) -> dict:
    """One extra session. A miss leaves the neighbor rows already collected."""
    from snmp_client import close_engine, new_engine
    from pysnmp.hlapi.v3arch.asyncio import (
        ContextData, UdpTransportTarget, UsmUserData,
        usmAesCfb128Protocol, usmHMACSHAAuthProtocol,
    )
    from cdp_probe import _get_one, _number, _text, _walk_single

    empty = {"descr_firmware": "", "chassis": [], "interfaces": []}
    engine = new_engine()
    try:
        creds = UsmUserData(
            user, auth, priv,
            authProtocol=usmHMACSHAAuthProtocol,
            privProtocol=usmAesCfb128Protocol,
        )
        target = await UdpTransportTarget.create((host, 161), timeout=2.0, retries=0)
        ctx = ContextData()
        deadline = time.monotonic() + FACT_BUDGET_S
        descr = ""
        try:
            raw = await asyncio.wait_for(
                _get_one(engine, creds, target, ctx, SYS_DESCR),
                timeout=max(0.2, deadline - time.monotonic()),
            )
            descr = parse_firmware(_text(raw))
        except Exception:
            descr = ""
        classes = {}
        try:
            classes = await asyncio.wait_for(
                _walk_single(engine, creds, target, ctx, ENT_CLASS, CLASS_CAP),
                timeout=max(0.2, deadline - time.monotonic()),
            )
        except Exception:
            classes = {}
        chassis_ids = []
        for suffix, val in classes.items():
            if _number(val) == CHASSIS_CLASS and str(suffix).isdigit():
                chassis_ids.append(int(suffix))
        chassis_ids = sorted(set(chassis_ids))[:CHASSIS_CAP]
        oids = []
        for index in chassis_ids:
            oids.extend(
                [
                    f"{ENT_NAME}.{index}",
                    f"{ENT_MODEL}.{index}",
                    f"{ENT_SOFTWARE}.{index}",
                    f"{ENT_SERIAL}.{index}",
                ]
            )
        fields = await _batched(engine, creds, target, ctx, oids, deadline)
        chassis = []
        for index in chassis_ids:
            name = _text(_lookup(fields, f"{ENT_NAME}.{index}"))
            chassis.append(
                {
                    "member_no": member_no_from_name(name),
                    "name": name,
                    "model": _text(_lookup(fields, f"{ENT_MODEL}.{index}")),
                    "firmware": _text(_lookup(fields, f"{ENT_SOFTWARE}.{index}"))[:64],
                    "serial": _text(_lookup(fields, f"{ENT_SERIAL}.{index}")),
                }
            )
        indexes = []
        for number in ifindexes:
            try:
                number = int(number)
            except (TypeError, ValueError):
                continue
            if number > 0 and number not in indexes:
                indexes.append(number)
            if len(indexes) >= IF_CAP:
                break
        if_oids = []
        for index in indexes:
            if_oids.extend(
                [
                    f"{IF_NAME}.{index}",
                    f"{IF_IN}.{index}",
                    f"{IF_OUT}.{index}",
                    f"{IF_SPEED}.{index}",
                    f"{IF_OPER}.{index}",
                ]
            )
        if_fields = await _batched(engine, creds, target, ctx, if_oids, deadline)
        interfaces = []
        for index in indexes:
            speed = _number(_lookup(if_fields, f"{IF_SPEED}.{index}"))
            oper = _number(_lookup(if_fields, f"{IF_OPER}.{index}"))
            interfaces.append(
                {
                    "ifindex": index,
                    "name": _text(_lookup(if_fields, f"{IF_NAME}.{index}")),
                    "in_octets": _counter(_lookup(if_fields, f"{IF_IN}.{index}")),
                    "out_octets": _counter(_lookup(if_fields, f"{IF_OUT}.{index}")),
                    "speed_mbps": int(speed) if speed and speed > 0 else None,
                    "oper": int(oper) if oper and oper > 0 else None,
                }
            )
        return {"descr_firmware": descr, "chassis": chassis, "interfaces": interfaces}
    except Exception:
        return empty
    finally:
        close_engine(engine)


def self_test() -> None:
    assert parse_firmware("Cisco IOS Software, Version 17.9.4a, RELEASE") == "17.9.4a"
    assert parse_firmware("Cisco NX-OS(tm), Version 9.3(8), RELEASE SOFTWARE") == "9.3(8)"
    assert parse_firmware("no version here") == ""
    assert member_no_from_name("Switch 2") == 2
    assert member_no_from_name("Switch 2 Chassis") == 2
    assert member_no_from_name("GigabitEthernet1/0/1") == 0
    links = [
        {"local_ifindex": 5, "local_port": ""},
        {"local_ifindex": 5, "local_port": "Gi1/0/1"},
        {"local_ifindex": 9, "local_port": ""},
    ]
    assert cdp_ifindexes(links) == [5, 9]
    apply_if_names(links, [{"ifindex": 9, "name": "GigabitEthernet1/0/24"}])
    assert links[0]["local_port"] == ""
    assert links[1]["local_port"] == "Gi1/0/1"
    assert links[2]["local_port"] == "GigabitEthernet1/0/24"
    one = assign_identity(
        [{"member_no": 0, "name": "Chassis", "serial": "ABC123", "model": "C9300-48P", "firmware": ""}],
        set(),
        "17.9.4a",
    )
    assert one["polled"]["serial"] == "ABC123"
    assert one["polled"]["firmware"] == "17.9.4a"
    assert one["polled"]["model"] == "C9300-48P"
    stack = assign_identity(
        [
            {"member_no": 1, "name": "Switch 1", "serial": "SER1", "model": "C9300-24P", "firmware": "17.12.4"},
            {"member_no": 2, "name": "Switch 2", "serial": "SER2", "model": "C9300-48P", "firmware": "17.12.4"},
        ],
        {2},
        "17.12.4",
    )
    assert stack["polled"]["serial"] == "SER1"
    assert stack["members"][2]["serial"] == "SER2"
    assert 1 not in stack["members"]
    both = assign_identity(
        [
            {"member_no": 1, "name": "Switch 1", "serial": "SER1", "model": "A", "firmware": "1"},
            {"member_no": 2, "name": "Switch 2", "serial": "SER2", "model": "B", "firmware": "1"},
        ],
        {1, 2},
        "17.12.4",
    )
    assert both["polled"]["serial"] == ""
    assert both["polled"]["firmware"] == "17.12.4"
    assert both["members"][1]["serial"] == "SER1"
    unnamed = assign_identity(
        [
            {"member_no": 0, "name": "A", "serial": "S1", "model": "", "firmware": ""},
            {"member_no": 0, "name": "B", "serial": "S2", "model": "", "firmware": ""},
        ],
        set(),
        "",
    )
    assert unnamed["polled"]["serial"] == ""
    assert len(unnamed["rows"]) == 2


if __name__ == "__main__":
    self_test()
    print("ok")
