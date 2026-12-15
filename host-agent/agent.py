#!/usr/bin/env python3
"""Read-only host telemetry over a permission-protected Unix socket."""

from __future__ import annotations

import csv
import ipaddress
import json
import os
import platform
import re
import socket
import stat
import struct
import subprocess
import sys
import threading
import time
import uuid
from collections import defaultdict, deque
from datetime import datetime, timezone
from http.server import BaseHTTPRequestHandler, HTTPServer
from pathlib import Path
from socketserver import ThreadingMixIn
from typing import Any
from urllib.parse import parse_qs, urlsplit


NVIDIA_SMI = "/usr/bin/nvidia-smi"
SYSTEMCTL = "/usr/bin/systemctl"
GPU_FIELDS = (
    "index", "name", "uuid", "pci.bus_id", "driver_version", "compute_cap",
    "vbios_version", "temperature.gpu", "temperature.memory", "power.draw",
    "power.limit", "memory.total", "memory.used", "memory.free",
    "utilization.gpu", "utilization.memory", "pstate", "fan.speed",
    "clocks.current.graphics", "clocks.current.memory", "pcie.link.gen.gpucurrent",
    "pcie.link.gen.gpumax", "pcie.link.width.current", "pcie.link.width.max",
    "clocks_event_reasons.active",
)
GPU_QUERY = ",".join(GPU_FIELDS)
GPU_PROCESS_QUERY = "gpu_uuid,gpu_bus_id,pid,process_name,used_gpu_memory"
SERVICES = (
    (1, "llama.cpp", "ai-llama-server.service"),
    (2, "GPU resource gate", "ai-gpu-resource-gate.service"),
    (3, "GPU health monitor", "ai-gpu-health-monitor.service"),
    (4, "ComfyUI", "ai-comfyui.service"),
    (5, "Vision API", "ai-vision-api.service"),
    (6, "Docker", "docker.service"),
    (7, "Control Center Host Agent", "ai-control-center-host-agent.service"),
    (8, "Audio API", "ai-audio-api.service"),
    (9, "Embedding API", "ai-embedding-api.service"),
    (10, "Laravel demo", "ai-laravel-demo.service"),
    (11, "MariaDB", "mariadb.service"),
)
ROUTES = {
    "/v1/health": "health",
    "/v1/system": "system",
    "/v1/gpus": "gpus",
    "/v1/gpu-processes": "gpu_processes",
    "/v1/services": "services",
    "/v1/container-cgroups": "container_cgroups",
    "/v1/journal/events": "journal_events",
    "/v1/kernel-events": "kernel_events",
    "/v1/model-request-events": "model_request_events",
    "/v1/storage-sizes": "storage_sizes",
}
STORAGE_SIZE_SOURCES = (
    ("model_store", "/srv/ai/models"),
    ("system_journal", "/var/log/journal"),
)
DOCKER_METADATA_SOCKET = os.getenv("DOCKER_METADATA_SOCKET", "/run/ai-control-center-docker-metadata/metadata.sock")
JOURNAL_UNITS = {unit for _, _, unit in SERVICES}
DOCKER_LOG_UNITS = {
    "docker:ai-control-center-web-1", "docker:ai-control-center-backend-1",
    "docker:ai-control-center-worker-1", "docker:ai-control-center-scheduler-1",
    "docker:ai-control-center-telemetry-collector-1", "docker:ai-control-center-redis-1",
    "docker:ai-control-center-mariadb-1", "docker:open-webui", "docker:searxng",
}


class AgentUnavailable(RuntimeError):
    """A fixed telemetry source is unavailable."""


def utc_now() -> str:
    return datetime.now(timezone.utc).isoformat(timespec="seconds")


def parse_number(value: str) -> int | float | None:
    value = value.strip()
    if not value or value.upper() in {"N/A", "NA", "[N/A]", "NOT SUPPORTED"}:
        return None
    if re.fullmatch(r"-?\d+", value):
        try:
            return int(value)
        except ValueError:
            return None
    try:
        number = float(value)
    except ValueError:
        return None
    return int(number) if number.is_integer() else number


class HostCollector:
    """Collect only fixed, read-only host telemetry sources."""

    def __init__(self) -> None:
        self._proc = Path("/proc")
        self._sys = Path("/sys")
        self._cgroup_root = Path("/sys/fs/cgroup/system.slice")
        self._gpu_cache_lock = threading.Lock()
        self._gpu_cache_at = 0.0
        self._gpu_cache: list[dict[str, Any]] = []

    @staticmethod
    def _run(argv: list[str], timeout: float = 3.0) -> str:
        result = subprocess.run(
            argv,
            stdin=subprocess.DEVNULL,
            stdout=subprocess.PIPE,
            stderr=subprocess.DEVNULL,
            text=True,
            timeout=timeout,
            check=False,
            close_fds=True,
            env={"PATH": "/usr/bin:/bin", "LC_ALL": "C"},
        )
        if result.returncode != 0:
            raise AgentUnavailable("fixed telemetry command failed")
        return result.stdout

    def _cpu_identity(self) -> tuple[str | None, int, int]:
        model = None
        logical = 0
        try:
            for line in (self._proc / "cpuinfo").read_text().splitlines():
                key, _, value = line.partition(":")
                key, value = key.strip(), value.strip()
                if key == "model name" and model is None:
                    model = value
                elif key == "processor":
                    logical += 1
        except OSError:
            pass
        pairs: set[tuple[str, str]] = set()
        try:
            current: dict[str, str] = {}
            for line in (self._proc / "cpuinfo").read_text().splitlines() + [""]:
                if not line.strip():
                    if "physical id" in current and "core id" in current:
                        pairs.add((current["physical id"], current["core id"]))
                    current = {}
                    continue
                key, _, value = line.partition(":")
                if key.strip() in {"physical id", "core id"}:
                    current[key.strip()] = value.strip()
        except OSError:
            pass
        if logical < 1:
            logical = os.cpu_count() or 1
        cores = len(pairs) or logical
        return model, cores, logical

    def _cpu_counters(self) -> dict[str, dict[str, int]]:
        counters: dict[str, dict[str, int]] = {}
        names = ("user", "nice", "system", "idle", "iowait", "irq", "softirq", "steal", "guest", "guest_nice")
        for line in (self._proc / "stat").read_text().splitlines():
            fields = line.split()
            if not fields or not fields[0].startswith("cpu"):
                if fields and fields[0] != "cpu":
                    break
                continue
            if fields[0] != "cpu" and not fields[0][3:].isdigit():
                break
            values = [int(value) for value in fields[1:]]
            if len(values) >= 4:
                counters[fields[0]] = {name: values[index] if index < len(values) else 0 for index, name in enumerate(names)}
        return counters

    @staticmethod
    def _cpu_percentages(before: dict[str, int], after: dict[str, int]) -> dict[str, float] | None:
        names = ("user", "nice", "system", "idle", "iowait", "irq", "softirq", "steal", "guest", "guest_nice")
        delta = {name: after.get(name, 0) - before.get(name, 0) for name in names}
        if any(value < 0 for value in delta.values()):
            return None
        total = sum(delta[name] for name in names[:8])
        if total <= 0:
            return None
        categories = {
            # guest/guest_nice are already included in user/nice and are not
            # part of the denominator, so subtracting them would under-report.
            "user_percent": delta["user"] + delta["nice"],
            "system_percent": delta["system"] + delta["irq"] + delta["softirq"],
            "idle_percent": delta["idle"],
            "iowait_percent": delta["iowait"],
            "steal_percent": delta["steal"],
        }
        return {name: round(value * 100.0 / total, 1) for name, value in categories.items()}

    def _cpu_frequencies(self) -> dict[int, float]:
        frequencies: dict[int, float] = {}
        for index in range(min(512, os.cpu_count() or 1)):
            directory = self._sys / "devices/system/cpu" / f"cpu{index}" / "cpufreq"
            for name in ("scaling_cur_freq", "cpuinfo_cur_freq"):
                try:
                    khz = int((directory / name).read_text().strip())
                except (OSError, ValueError):
                    continue
                if 100_000 <= khz <= 10_000_000:
                    frequencies[index] = round(khz / 1000.0, 1)
                    break
        return frequencies

    def _cpu_core_temperatures(self) -> dict[int, float]:
        sensor_temperatures: dict[int, float] = {}
        for directory in sorted(self._sys.glob("class/hwmon/hwmon*")):
            try:
                sensor_name = (directory / "name").read_text().strip().lower()
            except OSError:
                continue
            if sensor_name != "coretemp":
                continue
            for input_path in sorted(directory.glob("temp*_input")):
                label_path = input_path.with_name(input_path.name.removesuffix("_input") + "_label")
                try:
                    label = label_path.read_text().strip().lower()
                    raw = int(input_path.read_text().strip())
                except (OSError, ValueError):
                    continue
                match = re.fullmatch(r"core\s+(\d+)", label)
                if not match:
                    continue
                value = raw / 1000.0 if abs(raw) > 1000 else float(raw)
                if -40.0 <= value <= 150.0:
                    sensor_temperatures[int(match.group(1))] = round(value, 1)

        if not sensor_temperatures:
            return {}
        canonical_cpu_by_core: dict[int, int] = {}
        for index in range(min(512, os.cpu_count() or 1)):
            try:
                core_id = int((self._sys / "devices/system/cpu" / f"cpu{index}" / "topology/core_id").read_text().strip())
            except (OSError, ValueError):
                continue
            canonical_cpu_by_core.setdefault(core_id, index)
        return {
            canonical_cpu_by_core.get(core_id, core_id): value
            for core_id, value in sensor_temperatures.items()
        }

    def _cpu_usage_details(self) -> tuple[float | None, dict[str, float | None], list[dict[str, Any]]]:
        try:
            first = self._cpu_counters()
            time.sleep(0.08)
            second = self._cpu_counters()
            breakdown = self._cpu_percentages(first["cpu"], second["cpu"])
            rows: list[dict[str, Any]] = []
            frequencies = self._cpu_frequencies()
            temperatures = self._cpu_core_temperatures()
            for name, counters_now in second.items():
                if name == "cpu" or name not in first:
                    continue
                index = int(name[3:])
                core_breakdown = self._cpu_percentages(first[name], counters_now)
                core_usage = None if core_breakdown is None else round(
                    max(0.0, min(100.0, 100.0 - core_breakdown["idle_percent"] - core_breakdown["iowait_percent"])), 1
                )
                rows.append({
                    "core": index,
                    "usage": core_usage,
                    "frequency_mhz": frequencies.get(index),
                    "temperature_c": temperatures.get(index),
                })
            if breakdown is None:
                return None, {"user_percent": None, "system_percent": None, "idle_percent": None, "iowait_percent": None, "steal_percent": None}, rows
            usage = round(max(0.0, min(100.0, 100.0 - breakdown["idle_percent"] - breakdown["iowait_percent"])), 1)
            return usage, breakdown, rows
        except (OSError, ValueError, IndexError, KeyError):
            return None, {"user_percent": None, "system_percent": None, "idle_percent": None, "iowait_percent": None, "steal_percent": None}, []

    def _memory(self) -> dict[str, int]:
        values: dict[str, int] = {}
        for line in (self._proc / "meminfo").read_text().splitlines():
            key, _, rest = line.partition(":")
            parts = rest.split()
            if parts and parts[0].isdigit():
                values[key] = int(parts[0]) * (1024 if len(parts) > 1 and parts[1] == "kB" else 1)
        total = values.get("MemTotal", 0)
        available = values.get("MemAvailable", values.get("MemFree", 0))
        swap_total = values.get("SwapTotal", 0)
        swap_free = values.get("SwapFree", 0)
        return {
            "total": total,
            "used": max(0, total - available),
            "free": values.get("MemFree", 0),
            "available": available,
            "swap_total": swap_total,
            "swap_used": max(0, swap_total - swap_free),
        }

    def _vm_counters(self) -> dict[str, int | None]:
        values: dict[str, int] = {}
        try:
            for line in (self._proc / "vmstat").read_text().splitlines():
                key, _, raw = line.partition(" ")
                if key in {"pswpin", "pswpout", "oom_kill"}:
                    values[key] = int(raw.strip())
        except (OSError, ValueError):
            return {"swap_in_bytes_total": None, "swap_out_bytes_total": None, "oom_kill_total": None}
        try:
            page_size = int(os.sysconf("SC_PAGE_SIZE"))
        except (OSError, ValueError):
            page_size = 4096
        return {
            "swap_in_bytes_total": values["pswpin"] * page_size if "pswpin" in values else None,
            "swap_out_bytes_total": values["pswpout"] * page_size if "pswpout" in values else None,
            "oom_kill_total": values.get("oom_kill"),
        }

    @staticmethod
    def _disk(path: str) -> dict[str, Any]:
        try:
            usage = os.statvfs(path)
        except OSError:
            return {"path": path, "available": False}
        total = usage.f_blocks * usage.f_frsize
        free = usage.f_bavail * usage.f_frsize
        used = max(0, total - usage.f_bfree * usage.f_frsize)
        inode_total = getattr(usage, "f_files", 0) or None
        inode_free = getattr(usage, "f_favail", getattr(usage, "f_ffree", 0)) or None
        inode_used = max(0, inode_total - getattr(usage, "f_ffree", inode_free)) if inode_total else None
        return {
            "path": path,
            "available": True,
            "total": total,
            "used": used,
            "free": free,
            "usage_percent": round(used * 100.0 / total, 2) if total else 0.0,
            "reserved_bytes": max(0, usage.f_bfree - usage.f_bavail) * usage.f_frsize,
            "inodes_total": inode_total,
            "inodes_used": inode_used,
            "inodes_available": inode_free,
        }

    @staticmethod
    def _unescape_mount_field(value: str) -> str:
        return value.replace("\\040", " ").replace("\\011", "\t").replace("\\012", "\n").replace("\\134", "\\")

    def _mounted_filesystems(self) -> list[dict[str, Any]]:
        """Return bounded usage/inode samples for local block-backed mounts only."""
        supported_types = {"ext2", "ext3", "ext4", "xfs", "btrfs", "vfat", "exfat", "ntfs", "fuseblk", "zfs"}
        rows: list[dict[str, Any]] = []
        seen_mounts: set[str] = set()
        try:
            mount_rows = (self._proc / "mounts").read_text().splitlines()
        except OSError:
            return rows
        for line in mount_rows:
            fields = line.split()
            if len(fields) < 3:
                continue
            source, raw_mount, fs_type = fields[:3]
            if fs_type not in supported_types or not source.startswith("/dev/"):
                continue
            mount_point = self._unescape_mount_field(raw_mount)
            if mount_point in seen_mounts:
                continue
            seen_mounts.add(mount_point)
            try:
                usage = os.statvfs(mount_point)
            except OSError:
                continue
            total = usage.f_blocks * usage.f_frsize
            free_blocks = usage.f_bfree * usage.f_frsize
            available = usage.f_bavail * usage.f_frsize
            inode_total = getattr(usage, "f_files", 0) or None
            inode_free = getattr(usage, "f_favail", getattr(usage, "f_ffree", 0)) or None
            inode_used = max(0, inode_total - getattr(usage, "f_ffree", inode_free)) if inode_total else None
            rows.append({
                "mount_point": mount_point,
                "device_name": source[:255],
                "filesystem_type": fs_type[:32],
                "total_bytes": total,
                "used_bytes": max(0, total - free_blocks),
                "available_bytes": available,
                "reserved_bytes": max(0, free_blocks - available),
                "usage_percent": round(max(0, total - free_blocks) * 100.0 / total, 2) if total else None,
                "inodes_total": inode_total,
                "inodes_used": inode_used,
                "inodes_available": inode_free,
            })
            if len(rows) >= 128:
                break
        return rows

    def _network_interfaces(self) -> list[dict[str, Any]]:
        rows: list[dict[str, Any]] = []
        ipv4_by_interface = self._ipv4_addresses_by_interface()
        for line in (self._proc / "net/dev").read_text().splitlines()[2:]:
            interface, separator, counters = line.partition(":")
            if not separator:
                continue
            name = interface.strip()
            if not name or name == "lo":
                continue
            if not re.fullmatch(r"[A-Za-z0-9_.:-]{1,15}", name):
                continue
            values = [int(value) for value in counters.split()]
            if len(values) < 16:
                continue
            sysfs = self._sys / "class/net" / name
            oper_state = None
            carrier = None
            speed_mbps = None
            try:
                state = (sysfs / "operstate").read_text().strip().lower()
                if state in {"up", "down", "unknown", "dormant", "lowerlayerdown", "notpresent"}:
                    oper_state = state
            except OSError:
                pass
            try:
                raw_carrier = (sysfs / "carrier").read_text().strip()
                if raw_carrier in {"0", "1"}:
                    carrier = raw_carrier == "1"
            except OSError:
                pass
            # Virtual bridges/veths commonly report a nominal 10 Gbit/s value;
            # do not present that as physical link speed.
            if (sysfs / "device").exists():
                try:
                    raw_speed = int((sysfs / "speed").read_text().strip())
                    if 0 < raw_speed <= 1_000_000:
                        speed_mbps = raw_speed
                except (OSError, ValueError):
                    pass
            rows.append({
                "name": name,
                "addresses": sorted(set(self._interface_addresses(name)) | set(ipv4_by_interface.get(name, []))),
                "oper_state": oper_state,
                "carrier": carrier,
                "speed_mbps": speed_mbps,
                "rx_bytes_total": values[0], "rx_packets_total": values[1],
                "rx_errors_total": values[2], "rx_dropped_total": values[3],
                "tx_bytes_total": values[8], "tx_packets_total": values[9],
                "tx_errors_total": values[10], "tx_dropped_total": values[11],
            })
        return rows

    def _ipv4_addresses_by_interface(self) -> dict[str, list[str]]:
        """Map local IPv4 addresses to interfaces using read-only procfs routes."""
        local_addresses: set[ipaddress.IPv4Address] = set()
        local_section = False
        pending: ipaddress.IPv4Address | None = None
        try:
            for line in (self._proc / "net/fib_trie").read_text().splitlines():
                section = line.strip()
                if section in {"Main:", "Local:"}:
                    local_section = section == "Local:"
                    pending = None
                    continue
                if not local_section:
                    continue
                match = re.match(r"\s*[|+]--\s+(\d{1,3}(?:\.\d{1,3}){3})(?:/\d+)?(?:\s|$)", line)
                if match:
                    try:
                        pending = ipaddress.IPv4Address(match.group(1))
                    except ipaddress.AddressValueError:
                        pending = None
                    continue
                if pending is not None and re.search(r"/\d+\s+host\s+LOCAL\s*$", section):
                    local_addresses.add(pending)
                pending = None
        except OSError:
            return {}

        routes: dict[str, list[tuple[int, int, int]]] = defaultdict(list)
        try:
            lines = (self._proc / "net/route").read_text().splitlines()[1:]
        except OSError:
            return {}
        for line in lines:
            fields = line.split()
            if len(fields) < 8 or not re.fullmatch(r"[A-Za-z0-9_.:-]{1,15}", fields[0]):
                continue
            try:
                destination = int.from_bytes(bytes.fromhex(fields[1]), "little")
                flags = int(fields[3], 16)
                mask = int.from_bytes(bytes.fromhex(fields[7]), "little")
                if not flags & 0x1 or mask == 0:
                    continue
                prefix_length = bin(mask).count("1")
                # Ignore malformed non-contiguous masks rather than guessing a network.
                if mask != ((0xFFFFFFFF << (32 - prefix_length)) & 0xFFFFFFFF):
                    continue
                routes[fields[0]].append((destination, mask, prefix_length))
            except (ValueError, OverflowError):
                continue

        by_interface: dict[str, list[str]] = defaultdict(list)
        for address in local_addresses:
            address_value = int(address)
            matches = [
                (prefix_length, interface)
                for interface, networks in routes.items()
                for destination, mask, prefix_length in networks
                if address_value & mask == destination & mask
            ]
            if not matches:
                continue
            longest = max(prefix for prefix, _ in matches)
            interfaces = {interface for prefix, interface in matches if prefix == longest}
            if len(interfaces) == 1:
                by_interface[interfaces.pop()].append(str(address))
        return {interface: sorted(addresses) for interface, addresses in by_interface.items()}

    def _interface_addresses(self, name: str) -> list[str]:
        addresses: set[str] = set()
        # Host Agent is intentionally restricted to AF_UNIX by systemd.
        # Read IPv6 metadata from procfs instead of opening AF_INET/AF_NETLINK.
        try:
            for line in (self._proc / "net/if_inet6").read_text().splitlines():
                fields = line.split()
                if len(fields) != 6 or fields[5] != name:
                    continue
                addresses.add(str(ipaddress.IPv6Address(bytes.fromhex(fields[0]))))
        except (OSError, ValueError):
            pass
        return sorted(addresses)

    def _block_devices(self) -> list[dict[str, Any]]:
        rows: list[dict[str, Any]] = []
        for stat_path in sorted(self._sys.glob("class/block/*/stat")):
            try:
                values = [int(value) for value in stat_path.read_text().split()]
                if len(values) < 10:
                    continue
                rows.append({
                    "name": stat_path.parent.name,
                    "read_operations_total": values[0],
                    "read_bytes_total": values[2] * 512,
                    "read_time_ms_total": values[3],
                    "write_operations_total": values[4],
                    "written_bytes_total": values[6] * 512,
                    "write_time_ms_total": values[7],
                    "io_time_ms_total": values[9],
                })
            except (OSError, ValueError):
                continue
        return rows

    def storage_sizes(self) -> dict[str, Any]:
        """Measure only fixed, approved directories at a rare collector cadence."""
        entries: list[dict[str, Any]] = []
        for scope, path in STORAGE_SIZE_SOURCES:
            target = Path(path)
            if target.is_symlink() or not target.is_dir():
                entries.append({"scope": scope, "size_bytes": None, "available": False, "reason_code": "source_unavailable"})
                continue
            try:
                command = ["/usr/bin/ionice", "-c", "3", "/usr/bin/nice", "-n", "19", "/usr/bin/du", "--one-file-system", "--summarize", "--bytes", "--", path]
                output = self._run(command, timeout=120.0)
                lines = output.splitlines()
                if len(lines) != 1:
                    raise AgentUnavailable("directory size result is invalid")
                fields = lines[0].split("\t", 1)
                if len(fields) != 2 or fields[1] != path or not re.fullmatch(r"\d{1,16}", fields[0]):
                    raise AgentUnavailable("directory size result is invalid")
                size = int(fields[0])
                if size > 1 << 50:
                    raise AgentUnavailable("directory size result is outside the safe range")
                entries.append({"scope": scope, "size_bytes": size, "available": True, "reason_code": None})
            except subprocess.TimeoutExpired:
                entries.append({"scope": scope, "size_bytes": None, "available": False, "reason_code": "scan_timeout"})
            except (AgentUnavailable, OSError, ValueError):
                entries.append({"scope": scope, "size_bytes": None, "available": False, "reason_code": "measurement_unavailable"})
        return {"entries": entries, "timestamp": utc_now()}

    def system(self) -> dict[str, Any]:
        cpu_model, cpu_cores, cpu_threads = self._cpu_identity()
        load_parts = (self._proc / "loadavg").read_text().split()
        uptime_parts = (self._proc / "uptime").read_text().split()
        os_release = platform.freedesktop_os_release()
        root_disk = self._disk("/")
        ai_disk = self._disk("/srv/ai")
        cpu_usage, cpu_breakdown, cpu_cores_usage = self._cpu_usage_details()
        try:
            process_count = sum(1 for entry in self._proc.iterdir() if entry.name.isdigit())
        except OSError:
            process_count = None
        return {
            "hostname": socket.gethostname(),
            "scope": "host",
            "os": os_release.get("PRETTY_NAME", platform.system()),
            "kernel": platform.release(),
            "uptime": int(float(uptime_parts[0])) if uptime_parts else None,
            "cpu": {
                "model": cpu_model,
                "cores": cpu_cores,
                "threads": cpu_threads,
                "count": cpu_threads,
                "usage": cpu_usage,
                **cpu_breakdown,
                "per_core": cpu_cores_usage,
            },
            "memory": self._memory(),
            "disk": {
                "root": root_disk,
                "ai": ai_disk,
                "total": root_disk.get("total"),
                "used": root_disk.get("used"),
                "free": root_disk.get("free"),
            },
            "filesystems": self._mounted_filesystems(),
            "load": {
                "1_minute": float(load_parts[0]) if len(load_parts) > 0 else None,
                "5_minutes": float(load_parts[1]) if len(load_parts) > 1 else None,
                "15_minutes": float(load_parts[2]) if len(load_parts) > 2 else None,
            },
            "temperature": self._cpu_temperature(),
            "process_count": process_count,
            "thread_count": int(load_parts[3].split("/", 1)[1]) if len(load_parts) > 3 and "/" in load_parts[3] and load_parts[3].split("/", 1)[1].isdigit() else None,
            "vm_counters": self._vm_counters(),
            "network_interfaces": self._network_interfaces(),
            "block_devices": self._block_devices(),
            "timestamp": utc_now(),
        }

    def _cpu_temperature(self) -> float | None:
        package_sensors = {
            "coretemp": ("package id",),
            "k10temp": ("tctl", "tdie"),
            "zenpower": ("tctl", "tdie"),
        }
        package_candidates: list[float] = []
        try:
            hwmon_directories = sorted(self._sys.glob("class/hwmon/hwmon*"))
        except OSError:
            hwmon_directories = []
        for directory in hwmon_directories:
            try:
                sensor_name = (directory / "name").read_text().strip().lower()
            except OSError:
                continue
            accepted_labels = package_sensors.get(sensor_name)
            if not accepted_labels:
                continue
            for input_path in sorted(directory.glob("temp*_input")):
                label_path = input_path.with_name(input_path.name.removesuffix("_input") + "_label")
                try:
                    label = label_path.read_text().strip().lower()
                    raw = int(input_path.read_text().strip())
                except (OSError, ValueError):
                    continue
                if not any(label.startswith(candidate) for candidate in accepted_labels):
                    continue
                value = raw / 1000.0 if abs(raw) > 1000 else float(raw)
                if -40.0 <= value <= 150.0:
                    package_candidates.append(value)
        if package_candidates:
            return round(max(package_candidates), 1)

        # Older kernels may expose the package sensor only in thermal_zone.
        # Prefer package-specific zones; generic ACPI zones can be board sensors.
        candidates: list[float] = []
        for directory in self._sys.glob("class/thermal/thermal_zone*"):
            try:
                label = (directory / "type").read_text().strip().lower()
                value = int((directory / "temp").read_text().strip())
            except (OSError, ValueError):
                continue
            if "x86_pkg" not in label and "package" not in label and "cpu" not in label:
                continue
            value = value / 1000.0 if abs(value) > 1000 else float(value)
            if -40.0 <= value <= 150.0:
                candidates.append(value)
        return round(max(candidates), 1) if candidates else None

    def gpus(self) -> list[dict[str, Any]]:
        with self._gpu_cache_lock:
            if self._gpu_cache and time.monotonic() - self._gpu_cache_at <= 3.0:
                return [dict(row) for row in self._gpu_cache]
            self._gpu_cache = self._query_gpus()
            self._gpu_cache_at = time.monotonic()
            return [dict(row) for row in self._gpu_cache]

    def _query_gpus(self) -> list[dict[str, Any]]:
        output = self._run(
            [NVIDIA_SMI, f"--query-gpu={GPU_QUERY}", "--format=csv,noheader,nounits"],
            timeout=5.0,
        )
        rows: list[dict[str, Any]] = []
        for values in csv.reader(output.splitlines(), skipinitialspace=True):
            if len(values) != len(GPU_FIELDS):
                continue
            number = lambda index: parse_number(values[index])
            rows.append(
                {
                    "index": number(0),
                    "name": values[1].strip(),
                    "uuid": values[2].strip(),
                    "pci_bus_id": values[3].strip(),
                    "driver_version": values[4].strip(),
                    "compute_capability": values[5].strip(),
                    "vbios_version": values[6].strip(),
                    "temperature": number(7),
                    "memory_temperature": number(8),
                    "power_usage": number(9),
                    "power_limit": number(10),
                    "memory_total": number(11),
                    "memory_used": number(12),
                    "memory_free": number(13),
                    "gpu_utilization": number(14),
                    "memory_utilization": number(15),
                    "pstate": values[16].strip(),
                    "fan_speed": number(17),
                    "graphics_clock_mhz": number(18),
                    "memory_clock_mhz": number(19),
                    "pcie_generation_current": number(20),
                    "pcie_generation_max": number(21),
                    "pcie_width_current": number(22),
                    "pcie_width_max": number(23),
                    "throttle_reasons": values[24].strip() if values[24].strip().upper() not in {"N/A", "NA", "[N/A]"} else None,
                }
            )
        if not rows:
            raise AgentUnavailable("GPU telemetry is empty")
        return rows

    def gpu_processes(self) -> list[dict[str, Any]]:
        output = self._run(
            [NVIDIA_SMI, f"--query-compute-apps={GPU_PROCESS_QUERY}", "--format=csv,noheader,nounits"],
            timeout=5.0,
        )
        process_utilization: dict[tuple[str, int], float] = {}
        try:
            pmon_output = self._run([NVIDIA_SMI, "pmon", "-c", "1", "-s", "u"], timeout=5.0)
            gpu_uuids_by_index = {
                int(gpu["index"]): str(gpu["uuid"])
                for gpu in self.gpus()
                if isinstance(gpu.get("index"), (int, float)) and gpu.get("uuid")
            }
            for (gpu_index, pid), utilization in self._parse_gpu_process_utilization(pmon_output).items():
                gpu_uuid = gpu_uuids_by_index.get(gpu_index)
                if gpu_uuid is not None:
                    process_utilization[(gpu_uuid, pid)] = utilization
        except (AgentUnavailable, subprocess.TimeoutExpired, OSError, ValueError, TypeError):
            # Per-process utilization is optional; the PID/VRAM inventory remains useful.
            pass
        boot_id = (self._proc / "sys/kernel/random/boot_id").read_text().strip()
        uptime_seconds = float((self._proc / "uptime").read_text().split()[0])
        boot_time_epoch = time.time() - uptime_seconds
        ticks_per_second = int(os.sysconf("SC_CLK_TCK"))
        rows: list[dict[str, Any]] = []
        for values in csv.reader(output.splitlines(), skipinitialspace=True):
            if len(values) != 5:
                continue
            pid = parse_number(values[2])
            if pid is None:
                continue
            process_start_ticks = None
            service_unit = None
            container_id = None
            try:
                raw_stat = (self._proc / str(pid) / "stat").read_text()
                suffix = raw_stat[raw_stat.rfind(")") + 1:].split()
                if len(suffix) > 19:
                    process_start_ticks = int(suffix[19])
            except (OSError, ValueError, IndexError):
                pass
            try:
                cgroup = (self._proc / str(pid) / "cgroup").read_text()
                unit_match = re.search(r"(?:^|/)([A-Za-z0-9_.@:-]+\.service)(?:/|$)", cgroup, re.MULTILINE)
                container_match = re.search(r"(?:docker-|cri-containerd-|libpod-)([0-9a-f]{12,64})", cgroup, re.IGNORECASE)
                service_unit = unit_match.group(1) if unit_match else None
                container_id = container_match.group(1).lower() if container_match else None
            except OSError:
                pass
            process_name = Path(values[3].strip()).name[:160] or "unknown"
            rows.append({
                "gpu_uuid": values[0].strip(),
                "gpu_bus_id": values[1].strip(),
                "pid": int(pid),
                "process_name": process_name,
                "used_memory_mib": parse_number(values[4]),
                "gpu_utilization_percent": process_utilization.get((values[0].strip(), int(pid))),
                "boot_id": boot_id,
                "process_start_ticks": process_start_ticks,
                "process_started_at": datetime.fromtimestamp(boot_time_epoch + process_start_ticks / ticks_per_second, timezone.utc).isoformat(timespec="microseconds") if process_start_ticks is not None and ticks_per_second > 0 else None,
                "service_unit": service_unit,
                "container_id": container_id,
            })
        return rows

    @staticmethod
    def _parse_gpu_process_utilization(output: str) -> dict[tuple[int, int], float]:
        """Parse one nvidia-smi pmon utilization sample; unsupported fields stay absent."""
        result: dict[tuple[int, int], float] = {}
        for line in output.splitlines():
            fields = line.split()
            if len(fields) < 5 or not fields[0].isdigit() or not fields[1].isdigit():
                continue
            gpu_index, pid = int(fields[0]), int(fields[1])
            sm_percent = parse_number(fields[3])
            if sm_percent is None or not 0 <= sm_percent <= 100:
                continue
            result[(gpu_index, pid)] = float(sm_percent)
        return result

    @staticmethod
    def services() -> list[dict[str, Any]]:
        rows: list[dict[str, Any]] = []
        fields = (
            "Id", "Description", "LoadState", "ActiveState", "SubState", "UnitFileState", "NRestarts",
            "MainPID", "MemoryCurrent", "CPUUsageNSec", "ActiveEnterTimestamp",
        )
        for service_id, label, unit in SERVICES:
            try:
                output = HostCollector._run(
                    [SYSTEMCTL, "show", unit, "--no-pager", *[f"--property={field}" for field in fields]],
                    timeout=2.0,
                )
                properties = dict(
                    line.split("=", 1) for line in output.splitlines() if "=" in line
                )
            except (AgentUnavailable, subprocess.TimeoutExpired):
                properties = {}
            active = properties.get("ActiveState", "unavailable")
            unit_state = properties.get("UnitFileState", "unknown")
            active_since = properties.get("ActiveEnterTimestamp", "")
            try:
                active_since = datetime.strptime(active_since, "%a %Y-%m-%d %H:%M:%S %Z").replace(tzinfo=timezone.utc).isoformat(timespec="seconds")
            except ValueError:
                active_since = None
            rows.append(
                {
                    "id": service_id,
                    "unit": unit,
                    "name": label,
                    "description": properties.get("Description", label),
                    "status": active,
                    "substate": properties.get("SubState", "unknown"),
                    "load_state": properties.get("LoadState", "unknown"),
                    "unit_file_state": unit_state,
                    "is_enabled": unit_state in {"enabled", "enabled-runtime", "static", "indirect", "linked"},
                    "restart_count": int(properties.get("NRestarts", "0") or 0),
                    "main_pid": int(properties.get("MainPID", "0") or 0) or None,
                    "memory_current_bytes": parse_number(properties.get("MemoryCurrent", "")),
                    "cpu_usage_nsec": parse_number(properties.get("CPUUsageNSec", "")),
                    "active_since": active_since,
                }
            )
        return rows

    @staticmethod
    def _read_cgroup_integer(path: Path, *, unlimited: bool = False) -> int | None:
        try:
            value = path.read_text(encoding="ascii").strip()
        except (OSError, UnicodeError):
            return None
        if unlimited and value == "max":
            return None
        return int(value) if re.fullmatch(r"\d+", value) else None

    @staticmethod
    def _read_cgroup_pairs(path: Path) -> dict[str, int]:
        result: dict[str, int] = {}
        try:
            lines = path.read_text(encoding="ascii").splitlines()
        except (OSError, UnicodeError):
            return result
        for line in lines[:64]:
            fields = line.split()
            if len(fields) != 2 or not re.fullmatch(r"[a-z_]+", fields[0]) or not re.fullmatch(r"\d+", fields[1]):
                continue
            result[fields[0]] = int(fields[1])
        return result

    def container_cgroups(self) -> list[dict[str, Any]]:
        """Read bounded cgroup counters and merge the helper's filtered Docker metadata."""
        try:
            entries = sorted(self._cgroup_root.iterdir(), key=lambda item: item.name)
        except OSError as exc:
            raise AgentUnavailable("container cgroup source is unavailable") from exc

        rows: list[dict[str, Any]] = []
        for entry in entries:
            match = re.fullmatch(r"docker-([a-f0-9]{64})\.scope", entry.name)
            if not match:
                continue
            try:
                if not stat.S_ISDIR(os.lstat(entry).st_mode):
                    continue
            except OSError:
                continue

            cpu = self._read_cgroup_pairs(entry / "cpu.stat")
            events = self._read_cgroup_pairs(entry / "cgroup.events")
            io_totals = {"rbytes": 0, "wbytes": 0, "rios": 0, "wios": 0}
            io_found = False
            try:
                io_lines = (entry / "io.stat").read_text(encoding="ascii").splitlines()
            except (OSError, UnicodeError):
                io_lines = []
            for line in io_lines[:128]:
                fields = line.split()
                if not fields or not re.fullmatch(r"\d+:\d+", fields[0]):
                    continue
                for field in fields[1:]:
                    key, separator, raw = field.partition("=")
                    if separator and key in io_totals and re.fullmatch(r"\d+", raw):
                        io_totals[key] += int(raw)
                        io_found = True

            populated = events.get("populated")
            rows.append({
                "container_id": match.group(1),
                "scope_populated": bool(populated) if populated in (0, 1) else None,
                "memory_current_bytes": self._read_cgroup_integer(entry / "memory.current"),
                "memory_limit_bytes": self._read_cgroup_integer(entry / "memory.max", unlimited=True),
                "cpu_usage_usec": cpu.get("usage_usec"),
                "cpu_user_usec": cpu.get("user_usec"),
                "cpu_system_usec": cpu.get("system_usec"),
                "cpu_nr_periods": cpu.get("nr_periods"),
                "cpu_nr_throttled": cpu.get("nr_throttled"),
                "cpu_throttled_usec": cpu.get("throttled_usec"),
                "pids_current": self._read_cgroup_integer(entry / "pids.current"),
                "pids_limit": self._read_cgroup_integer(entry / "pids.max", unlimited=True),
                "io_read_bytes_total": io_totals["rbytes"] if io_found else None,
                "io_written_bytes_total": io_totals["wbytes"] if io_found else None,
                "io_read_operations_total": io_totals["rios"] if io_found else None,
                "io_write_operations_total": io_totals["wios"] if io_found else None,
                "sampled_at": utc_now(),
            })
            if len(rows) >= 256:
                break
        metadata = self._docker_metadata()
        cgroup_ids = {row["container_id"] for row in rows}
        for row in rows:
            row.update(metadata.get(row["container_id"], self._empty_docker_metadata()))
        for container_id, container in metadata.items():
            if container_id in cgroup_ids:
                continue
            rows.append({
                "container_id": container_id,
                "scope_populated": None,
                "memory_current_bytes": None,
                "memory_limit_bytes": None,
                "cpu_usage_usec": None,
                "cpu_user_usec": None,
                "cpu_system_usec": None,
                "cpu_nr_periods": None,
                "cpu_nr_throttled": None,
                "cpu_throttled_usec": None,
                "pids_current": None,
                "pids_limit": None,
                "io_read_bytes_total": None,
                "io_written_bytes_total": None,
                "io_read_operations_total": None,
                "io_write_operations_total": None,
                **container,
                "sampled_at": utc_now(),
            })
        return rows

    @staticmethod
    def _empty_docker_metadata() -> dict[str, Any]:
        return {
            "docker_metadata_available": False,
            "docker_name": None,
            "docker_image": None,
            "docker_state": None,
            "docker_health": None,
            "docker_restart_count": None,
            "docker_started_at": None,
            "network_rx_bytes_total": None,
            "network_tx_bytes_total": None,
            "network_rx_packets_total": None,
            "network_tx_packets_total": None,
            "network_rx_errors_total": None,
            "network_tx_errors_total": None,
            "network_rx_dropped_total": None,
            "network_tx_dropped_total": None,
        }

    def _docker_metadata(self) -> dict[str, dict[str, Any]]:
        """Read the helper's single allowlisted endpoint; never connect to Docker here."""
        connection: socket.socket | None = None
        try:
            connection = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            connection.settimeout(6.0)
            connection.connect(DOCKER_METADATA_SOCKET)
            connection.sendall(
                b"GET /v1/containers HTTP/1.1\r\nHost: local\r\nAccept: application/json\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"
            )
            response = bytearray()
            while True:
                chunk = connection.recv(65536)
                if not chunk:
                    break
                response.extend(chunk)
                if len(response) > 524288:
                    return {}
            headers, separator, body = bytes(response).partition(b"\r\n\r\n")
            if not separator or len(body) > 524288 or not headers.startswith(b"HTTP/1.1 200 "):
                return {}
            payload = json.loads(body)
            if not isinstance(payload, dict) or payload.get("success") is not True or payload.get("complete") is not True:
                return {}
            rows = payload.get("data")
            if not isinstance(rows, list) or len(rows) > 128:
                return {}
        except (OSError, UnicodeError, json.JSONDecodeError, ValueError):
            return {}
        finally:
            if connection is not None:
                connection.close()

        allowed_states = {"created", "restarting", "running", "removing", "paused", "exited", "dead", "unknown"}
        allowed_health = {"starting", "healthy", "unhealthy", "not_configured", "unknown"}
        metadata: dict[str, dict[str, Any]] = {}
        for row in rows:
            if not isinstance(row, dict):
                continue
            container_id = row.get("container_id")
            if not isinstance(container_id, str) or not re.fullmatch(r"[a-f0-9]{64}", container_id):
                continue
            name = row.get("name")
            image = row.get("image")
            state = row.get("state")
            health = row.get("health")
            started_at = row.get("started_at")
            metadata[container_id] = {
                "docker_metadata_available": True,
                "docker_name": "".join(c for c in name if c.isprintable())[:160] if isinstance(name, str) else None,
                "docker_image": "".join(c for c in image if c.isprintable())[:256] if isinstance(image, str) else None,
                "docker_state": state if isinstance(state, str) and state in allowed_states else "unknown",
                "docker_health": health if isinstance(health, str) and health in allowed_health else "unknown",
                "docker_restart_count": row.get("restart_count") if isinstance(row.get("restart_count"), int) and not isinstance(row.get("restart_count"), bool) and 0 <= row["restart_count"] <= 2_147_483_647 else None,
                "docker_started_at": started_at if isinstance(started_at, str) and len(started_at) <= 64 else None,
            }
            for key in ("rx_bytes", "tx_bytes", "rx_packets", "tx_packets", "rx_errors", "tx_errors", "rx_dropped", "tx_dropped"):
                value = row.get(f"network_{key}_total")
                metadata[container_id][f"network_{key}_total"] = value if isinstance(value, int) and not isinstance(value, bool) and 0 <= value <= 9_223_372_036_854_775_807 else None
        return metadata

    def _docker_log_events(self, limit: int) -> list[dict[str, Any]]:
        """Fetch only bounded, already-normalized events from the Docker helper."""
        allowed_priority = {2, 3, 4}
        connection: socket.socket | None = None
        try:
            connection = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            connection.settimeout(8.0)
            connection.connect(DOCKER_METADATA_SOCKET)
            connection.sendall(
                b"GET /v1/container-logs HTTP/1.1\r\nHost: local\r\nAccept: application/json\r\nConnection: close\r\nContent-Length: 0\r\n\r\n"
            )
            response = bytearray()
            while True:
                chunk = connection.recv(16384)
                if not chunk:
                    break
                response.extend(chunk)
                if len(response) > 262144:
                    return []
            headers, separator, body = bytes(response).partition(b"\r\n\r\n")
            if not separator or len(body) > 262144 or not headers.startswith(b"HTTP/1.1 200 "):
                return []
            payload = json.loads(body)
            if not isinstance(payload, dict) or payload.get("success") is not True or payload.get("complete") is not True:
                return []
            data = payload.get("data")
            rows = data.get("entries") if isinstance(data, dict) else None
            if not isinstance(rows, list) or len(rows) > 100:
                return []
        except (OSError, UnicodeError, json.JSONDecodeError, ValueError):
            return []
        finally:
            if connection is not None:
                connection.close()

        events: list[dict[str, Any]] = []
        for row in rows[:limit]:
            if not isinstance(row, dict):
                continue
            cursor = row.get("cursor")
            unit = row.get("unit")
            priority = row.get("priority")
            observed_at = row.get("observed_at")
            event_code = row.get("event_code")
            if (not isinstance(cursor, str) or not re.fullmatch(r"docker_[0-9a-f]{64}", cursor)
                    or not isinstance(unit, str) or unit not in DOCKER_LOG_UNITS
                    or not isinstance(priority, int) or isinstance(priority, bool) or priority not in allowed_priority
                    or not isinstance(observed_at, str) or len(observed_at) > 40):
                continue
            try:
                parsed = datetime.fromisoformat(observed_at.replace("Z", "+00:00"))
            except ValueError:
                continue
            if parsed.tzinfo is None:
                continue
            events.append({
                "cursor": cursor,
                "observed_at": parsed.astimezone(timezone.utc).isoformat(timespec="microseconds"),
                "unit": unit,
                "priority": priority,
                "event_code": event_code if isinstance(event_code, str) and event_code in {"container.critical", "container.error", "container.warning"} else None,
                "message_id": None,
                "errno": None,
            })
        return events

    def journal_events(self, cursor: str | None, limit: int) -> dict[str, Any]:
        """Return bounded structured warning/error metadata without journal message text."""
        if not 1 <= limit <= 100:
            raise ValueError("journal limit is outside the allowed range")
        if cursor is not None and (len(cursor) > 512 or not re.fullmatch(r"[A-Za-z0-9;=:_-]+", cursor)):
            raise ValueError("invalid journal cursor")

        command = [
            "/usr/bin/journalctl", "--no-pager", "--output=json",
            "--output-fields=__CURSOR,__REALTIME_TIMESTAMP,PRIORITY,UNIT,_SYSTEMD_UNIT,SYSLOG_IDENTIFIER,MESSAGE_ID,ERRNO",
            f"--lines={'+' if cursor else ''}{limit}",
        ]
        if cursor:
            command.append(f"--after-cursor={cursor}")
        for unit in sorted(JOURNAL_UNITS):
            command.extend(["--unit", unit])
        result = subprocess.run(command, capture_output=True, text=True, timeout=5, check=False)
        if result.returncode not in (0, 1):
            raise AgentUnavailable("system journal source is unavailable")
        if len(result.stdout) > 512 * 1024:
            raise AgentUnavailable("system journal result exceeded the bounded response size")

        entries: list[dict[str, Any]] = []
        next_cursor = cursor
        for line in result.stdout.splitlines()[:limit]:
            try:
                raw = json.loads(line)
            except (json.JSONDecodeError, TypeError):
                continue
            if not isinstance(raw, dict):
                continue
            item_cursor = raw.get("__CURSOR")
            if isinstance(item_cursor, str) and len(item_cursor) <= 512 and re.fullmatch(r"[A-Za-z0-9;=:_-]+", item_cursor):
                next_cursor = item_cursor
            unit = raw.get("UNIT") or raw.get("_SYSTEMD_UNIT")
            if unit not in JOURNAL_UNITS:
                continue
            try:
                priority = int(raw.get("PRIORITY"))
                timestamp_us = int(raw.get("__REALTIME_TIMESTAMP"))
            except (TypeError, ValueError):
                continue
            if not 0 <= priority <= 4 or timestamp_us <= 0 or not item_cursor:
                continue
            timestamp = datetime.fromtimestamp(timestamp_us / 1_000_000, timezone.utc).isoformat(timespec="microseconds")
            message_id = raw.get("MESSAGE_ID")
            errno = raw.get("ERRNO")
            entries.append({
                "cursor": item_cursor,
                "observed_at": timestamp,
                "unit": unit,
                "priority": priority,
                "message_id": message_id if isinstance(message_id, str) and re.fullmatch(r"[0-9a-fA-F]{32}", message_id) else None,
                "errno": int(errno) if isinstance(errno, str) and errno.isdigit() else None,
            })
        entries.extend(self._docker_log_events(max(0, min(100 - len(entries), limit))))
        return {"entries": entries, "next_cursor": next_cursor}

    def kernel_events(self, cursor: str | None, limit: int) -> dict[str, Any]:
        """Normalize NVIDIA Xid and PCIe AER kernel records without returning MESSAGE text."""
        if not 1 <= limit <= 100:
            raise ValueError("kernel event limit is outside the allowed range")
        if cursor is not None and (len(cursor) > 512 or not re.fullmatch(r"[A-Za-z0-9;=:_-]+", cursor)):
            raise ValueError("invalid kernel event cursor")

        command = [
            "/usr/bin/journalctl", "-k", "--no-pager", "--output=json",
            "--output-fields=__CURSOR,__REALTIME_TIMESTAMP,MESSAGE",
            f"--lines={'+' if cursor else ''}{limit}",
        ]
        if cursor:
            command.append(f"--after-cursor={cursor}")
        result = subprocess.run(command, capture_output=True, text=True, timeout=5, check=False)
        if result.returncode not in (0, 1):
            raise AgentUnavailable("kernel journal source is unavailable")
        if len(result.stdout) > 512 * 1024:
            raise AgentUnavailable("kernel journal result exceeded the bounded response size")

        entries: list[dict[str, Any]] = []
        next_cursor = cursor
        for line in result.stdout.splitlines()[:limit]:
            try:
                raw = json.loads(line)
            except (json.JSONDecodeError, TypeError):
                continue
            if not isinstance(raw, dict):
                continue
            item_cursor = raw.get("__CURSOR")
            if isinstance(item_cursor, str) and len(item_cursor) <= 512 and re.fullmatch(r"[A-Za-z0-9;=:_-]+", item_cursor):
                next_cursor = item_cursor
            message = raw.get("MESSAGE")
            if isinstance(message, list):
                message = " ".join(str(part) for part in message)
            if not isinstance(message, str) or not item_cursor:
                continue
            event = self._normalize_kernel_event(message)
            if event is None:
                continue
            try:
                timestamp_us = int(raw.get("__REALTIME_TIMESTAMP"))
            except (TypeError, ValueError):
                continue
            if timestamp_us <= 0:
                continue
            entries.append({
                "cursor": item_cursor,
                "observed_at": datetime.fromtimestamp(timestamp_us / 1_000_000, timezone.utc).isoformat(timespec="microseconds"),
                **event,
            })
        return {"entries": entries, "next_cursor": next_cursor}

    def model_request_events(self, cursor: str | None, limit: int) -> dict[str, Any]:
        """Return only validated request metadata emitted by the fixed resource-gate unit."""
        if not 1 <= limit <= 100:
            raise ValueError("model request event limit is outside the allowed range")
        if cursor is not None and (len(cursor) > 512 or not re.fullmatch(r"[A-Za-z0-9;=:_-]+", cursor)):
            raise ValueError("invalid model request event cursor")
        command = [
            "/usr/bin/journalctl", "--no-pager", "--output=json",
            "--output-fields=__CURSOR,__REALTIME_TIMESTAMP,MESSAGE",
            "--unit=ai-gpu-resource-gate.service",
            f"--lines={'+' if cursor else ''}{limit}",
        ]
        if cursor:
            command.append(f"--after-cursor={cursor}")
        result = subprocess.run(command, capture_output=True, text=True, timeout=5, check=False)
        if result.returncode not in (0, 1):
            raise AgentUnavailable("model request journal source is unavailable")
        if len(result.stdout) > 512 * 1024:
            raise AgentUnavailable("model request journal result exceeded the bounded response size")
        entries: list[dict[str, Any]] = []
        next_cursor = cursor
        for line in result.stdout.splitlines()[:limit]:
            try:
                raw = json.loads(line)
            except (json.JSONDecodeError, TypeError):
                continue
            if not isinstance(raw, dict):
                continue
            journal_cursor = raw.get("__CURSOR")
            if isinstance(journal_cursor, str) and len(journal_cursor) <= 512 and re.fullmatch(r"[A-Za-z0-9;=:_-]+", journal_cursor):
                next_cursor = journal_cursor
            message = raw.get("MESSAGE")
            prefix = "AI_GATE_REQUEST_EVENT "
            if not isinstance(message, str) or not message.startswith(prefix) or len(message) > 4096:
                continue
            try:
                event = json.loads(message[len(prefix):])
                timestamp_us = int(raw.get("__REALTIME_TIMESTAMP"))
                event_id = str(uuid.UUID(event.get("request_id", "")))
            except (json.JSONDecodeError, TypeError, ValueError, AttributeError):
                continue
            endpoint = event.get("endpoint")
            model_id = event.get("model_id")
            kind = event.get("event")
            if endpoint not in {"chat_completions", "responses", "completions", "embeddings"}:
                continue
            if model_id is not None and (not isinstance(model_id, str) or not re.fullmatch(r"[A-Za-z0-9._:-]{1,191}", model_id)):
                continue
            client_source = event.get("client_source", "unknown")
            client_source_basis = event.get("client_source_basis", "unknown")
            if client_source not in {"unknown", "opencode", "codex", "open_webui"}:
                continue
            if client_source_basis not in {"unknown", "reported_user_agent"}:
                continue
            if (client_source == "unknown") != (client_source_basis == "unknown"):
                continue
            if kind not in {"started", "finished"} or event.get("timing_scope") not in {"after_gpu_lease", "from_body_received"}:
                continue
            slot_id = event.get("llama_slot_id")
            slot_basis = event.get("slot_assignment_basis")
            if slot_id is not None or slot_basis is not None:
                if (isinstance(slot_id, bool) or slot_id != 0
                        or slot_basis not in {"model_profile_parallel_1", "vision_service_parallel_1"}):
                    continue
            normalized: dict[str, Any] = {
                "event_id": event_id,
                "event": kind,
                "request_id": event_id,
                "model_id": model_id,
                "endpoint": endpoint,
                "client_source": client_source,
                "client_source_basis": client_source_basis,
                "observed_at": datetime.fromtimestamp(timestamp_us / 1_000_000, timezone.utc).isoformat(timespec="microseconds"),
            }
            if slot_id is not None:
                normalized["llama_slot_id"] = slot_id
                normalized["slot_assignment_basis"] = slot_basis
            started_at = event.get("started_at")
            if not isinstance(started_at, str) or len(started_at) > 40:
                continue
            try:
                normalized["started_at"] = datetime.fromisoformat(started_at.replace("Z", "+00:00")).astimezone(timezone.utc).isoformat(timespec="microseconds")
            except ValueError:
                continue
            queue_wait = event.get("queue_wait_ms")
            if queue_wait is not None and (isinstance(queue_wait, bool) or not isinstance(queue_wait, int) or not 0 <= queue_wait <= 86_400_000):
                continue
            normalized["queue_wait_ms"] = queue_wait
            if kind == "finished":
                status = event.get("http_status")
                ttft = event.get("backend_first_output_ms")
                gateway_first_output = event.get("gateway_first_output_ms")
                duration = event.get("duration_ms")
                result_kind = event.get("result")
                error = event.get("error_code")
                if status is not None and (not isinstance(status, int) or not 100 <= status <= 599):
                    continue
                if any(value is not None and (isinstance(value, bool) or not isinstance(value, int) or not 0 <= value <= 86_400_000) for value in (ttft, gateway_first_output, duration)):
                    continue
                if result_kind not in {"completed", "error", "cancelled"}:
                    continue
                if error not in {None, "upstream_http_error", "upstream_timeout", "upstream_failure", "request_cancelled", "cuda_oom"}:
                    continue
                normalized.update({
                    "http_status": status,
                    "backend_first_output_ms": ttft,
                    "gateway_first_output_ms": gateway_first_output,
                    "duration_ms": duration,
                    "result": result_kind,
                    "error_code": error,
                })
                for field in ("prompt_tokens", "completion_tokens", "reasoning_tokens", "cached_prompt_tokens"):
                    count = event.get(field)
                    if isinstance(count, int) and not isinstance(count, bool) and 0 <= count <= 1_000_000_000:
                        normalized[field] = count
                usage_source = event.get("token_usage_source")
                if usage_source == "upstream_sse" and any(field in normalized for field in (
                    "prompt_tokens", "completion_tokens", "reasoning_tokens", "cached_prompt_tokens",
                )):
                    normalized["token_usage_source"] = usage_source
                decode_window = event.get("decode_window_ms")
                if isinstance(decode_window, int) and not isinstance(decode_window, bool) and 0 <= decode_window <= 86_400_000:
                    normalized["decode_window_ms"] = decode_window
            entries.append(normalized)
        return {"entries": entries, "next_cursor": next_cursor}

    @staticmethod
    def _normalize_kernel_event(message: str) -> dict[str, Any] | None:
        # Preserve only a normalized OOM marker. Kernel text can include host
        # process details; never forward or persist that raw message.
        if re.search(
            r"(?:\bOut of memory:\s+Killed process\s+\d+|"
            r"\bMemory cgroup out of memory:\s+Killed process\s+\d+|"
            r"\boom-kill:constraint=)",
            message,
            re.IGNORECASE,
        ):
            return {"event_code": "kernel.oom_kill", "severity": "critical", "priority": 2}

        bdf = r"[0-9a-fA-F]{4}:[0-9a-fA-F]{2}:[0-9a-fA-F]{2}(?:\.[0-7])?"
        xid = re.search(rf"\bNVRM:\s*Xid\s+\((?:PCI:)?(?P<bdf>{bdf})\):\s*(?P<code>\d{{1,3}})\b", message, re.IGNORECASE)
        if xid:
            reported_bdf = xid.group("bdf").lower()
            code = int(xid.group("code"))
            return {"event_code": f"nvidia.xid.{code}@{reported_bdf}"[:40], "severity": "error", "priority": 3}

        aer = re.search(rf"(?P<bdf>{bdf}):\s*(?:PCIe Bus Error:\s*severity=|AER:\s*)(?P<severity>Corrected|Uncorrectable|Uncorrected|Fatal)(?:\s*\((?P<detail>Fatal|Non-Fatal)\))?", message, re.IGNORECASE)
        if aer:
            reported_bdf = aer.group("bdf").lower()
            label = (aer.group("detail") or aer.group("severity")).lower().replace("uncorrectable", "uncorrected")
            if label == "corrected":
                severity, priority = "warning", 4
            elif label == "fatal":
                severity, priority = "critical", 2
            else:
                severity, priority = "error", 3
            return {"event_code": f"pcie.aer.{label}@{reported_bdf}"[:40], "severity": severity, "priority": priority}
        return None


class RateLimiter:
    def __init__(self, limit: int = 120, window_seconds: float = 60.0) -> None:
        self.limit = limit
        self.window = window_seconds
        self._lock = threading.Lock()
        self._events: dict[int | None, deque[float]] = defaultdict(deque)

    def allow(self, uid: int | None) -> bool:
        now = time.monotonic()
        with self._lock:
            events = self._events[uid]
            while events and events[0] <= now - self.window:
                events.popleft()
            if len(events) >= self.limit:
                return False
            events.append(now)
            return True


class AgentHTTPServer(ThreadingMixIn, HTTPServer):
    address_family = socket.AF_UNIX
    daemon_threads = True
    request_queue_size = 8

    def handle_error(self, request, client_address):
        exception = sys.exc_info()[1]
        if isinstance(exception, (BrokenPipeError, ConnectionResetError)):
            return
        super().handle_error(request, client_address)

    def __init__(self, socket_path: str, collector: HostCollector, allowed_uid: int | None) -> None:
        self.socket_path = socket_path
        self.collector = collector
        self.allowed_uid = allowed_uid
        self.rate_limiter = RateLimiter()
        super().__init__(socket_path, AgentRequestHandler, bind_and_activate=False)
        try:
            self._remove_stale_socket()
            self.server_bind()
            self.server_activate()
            os.chmod(socket_path, 0o660)
            info = os.stat(socket_path)
            self._socket_identity = (info.st_dev, info.st_ino)
        except Exception:
            self.server_close()
            raise

    def _remove_stale_socket(self) -> None:
        try:
            info = os.lstat(self.socket_path)
        except FileNotFoundError:
            return
        if not stat.S_ISSOCK(info.st_mode):
            raise RuntimeError("Refusing to replace a non-socket path")
        probe = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        try:
            probe.settimeout(0.5)
            probe.connect(self.socket_path)
        except (ConnectionRefusedError, FileNotFoundError):
            os.unlink(self.socket_path)
        else:
            raise RuntimeError("Another Host Agent is already listening")
        finally:
            probe.close()

    def server_close(self) -> None:
        super().server_close()
        try:
            info = os.lstat(self.socket_path)
            if (info.st_dev, info.st_ino) == getattr(self, "_socket_identity", None):
                os.unlink(self.socket_path)
        except FileNotFoundError:
            pass


class AgentRequestHandler(BaseHTTPRequestHandler):
    protocol_version = "HTTP/1.1"
    server_version = "ControlCenterHostAgent/1.0"
    sys_version = ""

    @property
    def agent_server(self) -> AgentHTTPServer:
        return self.server  # type: ignore[return-value]

    def _peer_uid(self) -> int | None:
        if not hasattr(socket, "SO_PEERCRED"):
            return None
        try:
            credentials = self.connection.getsockopt(
                socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize("3i")
            )
            _, uid, _ = struct.unpack("3i", credentials)
            return uid
        except OSError:
            return None

    def _json(self, status: int, payload: dict[str, Any]) -> None:
        body = json.dumps(payload, ensure_ascii=False, separators=(",", ":")).encode("utf-8")
        self.send_response(status)
        self.send_header("Content-Type", "application/json; charset=utf-8")
        self.send_header("Content-Length", str(len(body)))
        self.send_header("Cache-Control", "no-store")
        self.send_header("X-Content-Type-Options", "nosniff")
        self.send_header("Connection", "close")
        self.end_headers()
        try:
            self.wfile.write(body)
        except (BrokenPipeError, ConnectionResetError, ConnectionAbortedError):
            # Browsers may cancel an in-flight live request during navigation.
            # The telemetry read has already completed; avoid noisy tracebacks.
            pass
        self.close_connection = True

    def do_GET(self) -> None:  # noqa: N802 - BaseHTTPRequestHandler API
        peer_uid = self._peer_uid()
        if self.agent_server.allowed_uid is not None and peer_uid != self.agent_server.allowed_uid:
            self._json(403, {"success": False, "error": "forbidden"})
            return
        if not self.agent_server.rate_limiter.allow(peer_uid):
            self._json(429, {"success": False, "error": "rate limit exceeded"})
            return
        if self.headers.get("Content-Length", "0") not in {"", "0"} or "Transfer-Encoding" in self.headers:
            self._json(400, {"success": False, "error": "request body is not accepted"})
            return
        parsed = urlsplit(self.path)
        if parsed.fragment or parsed.path not in ROUTES:
            self._json(404, {"success": False, "error": "not found"})
            return
        route = ROUTES[parsed.path]
        try:
            query = parse_qs(parsed.query, keep_blank_values=True, strict_parsing=True) if parsed.query else {}
        except ValueError:
            self._json(400, {"success": False, "error": "invalid query"})
            return
        if route not in {"journal_events", "kernel_events", "model_request_events"} and query:
            self._json(404, {"success": False, "error": "not found"})
            return
        if route in {"journal_events", "kernel_events", "model_request_events"} and (set(query) - {"cursor", "limit"} or any(len(value) != 1 for value in query.values())):
            self._json(400, {"success": False, "error": "invalid journal query"})
            return
        try:
            if route == "health":
                data: Any = {"status": "healthy", "mode": "read-only", "timestamp": utc_now()}
            elif route == "system":
                data = self.agent_server.collector.system()
            elif route == "gpus":
                data = self.agent_server.collector.gpus()
            elif route == "gpu_processes":
                data = self.agent_server.collector.gpu_processes()
            elif route == "container_cgroups":
                data = self.agent_server.collector.container_cgroups()
            elif route == "storage_sizes":
                data = self.agent_server.collector.storage_sizes()
            elif route == "journal_events":
                cursor_value = query.get("cursor", [None])[0]
                limit_value = query.get("limit", ["100"])[0]
                if cursor_value == "":
                    cursor_value = None
                if not isinstance(limit_value, str) or not re.fullmatch(r"\d{1,3}", limit_value) or not 1 <= int(limit_value) <= 100:
                    self._json(400, {"success": False, "error": "invalid journal limit"})
                    return
                if cursor_value is not None and (len(cursor_value) > 512 or not re.fullmatch(r"[A-Za-z0-9;=:_-]+", cursor_value)):
                    self._json(400, {"success": False, "error": "invalid journal cursor"})
                    return
                data = self.agent_server.collector.journal_events(cursor_value, int(limit_value))
            elif route == "kernel_events":
                cursor_value = query.get("cursor", [None])[0]
                limit_value = query.get("limit", ["100"])[0]
                if cursor_value == "":
                    cursor_value = None
                if not isinstance(limit_value, str) or not re.fullmatch(r"\d{1,3}", limit_value) or not 1 <= int(limit_value) <= 100:
                    self._json(400, {"success": False, "error": "invalid kernel event limit"})
                    return
                if cursor_value is not None and (len(cursor_value) > 512 or not re.fullmatch(r"[A-Za-z0-9;=:_-]+", cursor_value)):
                    self._json(400, {"success": False, "error": "invalid kernel event cursor"})
                    return
                data = self.agent_server.collector.kernel_events(cursor_value, int(limit_value))
            elif route == "model_request_events":
                cursor_value = query.get("cursor", [None])[0]
                limit_value = query.get("limit", ["100"])[0]
                if cursor_value == "":
                    cursor_value = None
                if not isinstance(limit_value, str) or not re.fullmatch(r"\d{1,3}", limit_value) or not 1 <= int(limit_value) <= 100:
                    self._json(400, {"success": False, "error": "invalid model request event limit"})
                    return
                if cursor_value is not None and (len(cursor_value) > 512 or not re.fullmatch(r"[A-Za-z0-9;=:_-]+", cursor_value)):
                    self._json(400, {"success": False, "error": "invalid model request event cursor"})
                    return
                data = self.agent_server.collector.model_request_events(cursor_value, int(limit_value))
            else:
                data = self.agent_server.collector.services()
            self._json(200, {"success": True, "data": data, "source": "host-agent", "updated_at": utc_now()})
        except (AgentUnavailable, OSError, subprocess.TimeoutExpired, ValueError):
            self._json(503, {"success": False, "error": "telemetry source unavailable", "source": route})

    def do_POST(self) -> None:  # noqa: N802 - BaseHTTPRequestHandler API
        peer_uid = self._peer_uid()
        if self.agent_server.allowed_uid is not None and peer_uid != self.agent_server.allowed_uid:
            self._json(403, {"success": False, "error": "forbidden"})
            return
        if not self.agent_server.rate_limiter.allow(peer_uid):
            self._json(429, {"success": False, "error": "rate limit exceeded"})
            return
        self._json(405, {"success": False, "error": "read-only endpoint"})

    do_PUT = do_POST
    do_PATCH = do_POST
    do_DELETE = do_POST

    def log_request(self, code: int | str = "-", size: int | str = "-") -> None:
        request_path = getattr(self, "path", "")
        route = ROUTES.get(urlsplit(request_path).path, "unmatched")
        sys.stderr.write(f"host-agent uid={self._peer_uid()} route={route} status={code} size={size}\n")

    def log_error(self, fmt: str, *args: Any) -> None:
        sys.stderr.write("host-agent request rejected during HTTP parsing\n")


def main() -> None:
    socket_path = os.environ.get(
        "HOST_AGENT_SOCKET", "/var/lib/ai-control-center-host-agent/agent.sock"
    )
    allowed_uid_raw = os.environ.get("HOST_AGENT_ALLOWED_UID", "82")
    allowed_uid = None if allowed_uid_raw == "" else int(allowed_uid_raw)
    server = AgentHTTPServer(socket_path, HostCollector(), allowed_uid)
    try:
        server.serve_forever(poll_interval=0.5)
    except KeyboardInterrupt:
        pass
    finally:
        server.server_close()


if __name__ == "__main__":
    main()
