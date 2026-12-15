#!/usr/bin/env python3
"""Read-only preflight for the Linux host and its llama.cpp API."""

from __future__ import annotations

import argparse
import ipaddress
import json
import os
import platform
import re
import shutil
import socket
import subprocess
import sys
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urlsplit
from urllib.request import HTTPRedirectHandler, Request, build_opener

GIB = 1024**3
PASS = "PASS"
WARN = "WARN"
FAIL = "FAIL"
results: list[tuple[str, str, str]] = []


class NoRedirect(HTTPRedirectHandler):
    def redirect_request(self, request, response, code, message, headers, new_url):
        return None


def report(level: str, name: str, detail: str) -> None:
    results.append((level, name, detail))
    print(f"[{level}] {name}: {detail}")


def command(args: list[str], timeout: float = 10) -> subprocess.CompletedProcess[str] | None:
    try:
        return subprocess.run(args, check=False, capture_output=True, text=True, timeout=timeout)
    except (OSError, subprocess.TimeoutExpired):
        return None


def ipv4_is_assigned(address: str) -> bool:
    if address == "127.0.0.1":
        return True
    result = command(["ip", "-o", "-4", "addr", "show"])
    if result is None or result.returncode != 0:
        return False
    for line in result.stdout.splitlines():
        fields = line.split()
        if len(fields) > 3 and fields[3].split("/", 1)[0] == address:
            return True
    return False


def existing_compose_owns_port(project_dir: Path, bind_ip: str, port: int) -> bool:
    env_file = project_dir / ".env"
    compose_file = project_dir / "compose.yaml"
    if not env_file.is_file() or not compose_file.is_file():
        return False
    containers = command([
        "docker", "compose", "--project-name", "ai-control-center", "--env-file", str(env_file),
        "--file", str(compose_file), "ps", "-q", "web",
    ])
    if containers is None or containers.returncode != 0:
        return False
    for container_id in containers.stdout.splitlines():
        inspected = command(["docker", "inspect", "--format", "{{json .NetworkSettings.Ports}}", container_id])
        if inspected is None or inspected.returncode != 0:
            continue
        try:
            mappings = json.loads(inspected.stdout)
        except json.JSONDecodeError:
            continue
        for binding in mappings.get("80/tcp") or []:
            if binding.get("HostIp") == bind_ip and binding.get("HostPort") == str(port):
                return True
    return False


def llama_get(base: str, path: str, timeout: float = 4) -> tuple[int, bytes, str]:
    request = Request(base + path, headers={"Accept": "application/json, text/plain", "Connection": "close"})
    try:
        with build_opener(NoRedirect).open(request, timeout=timeout) as response:
            payload = response.read(1024 * 1024 + 1)
            if len(payload) > 1024 * 1024:
                raise ValueError("response_too_large")
            return response.status, payload, response.headers.get("Content-Type", "")
    except HTTPError as error:
        # Do not read or print response bodies: they can contain server details.
        return error.code, b"", ""
    except (URLError, TimeoutError, OSError) as error:
        raise ConnectionError(type(error).__name__) from None


def main() -> int:
    parser = argparse.ArgumentParser()
    parser.add_argument("--project-dir", type=Path, required=True)
    parser.add_argument("--bind-ip", required=True)
    parser.add_argument("--port", type=int, required=True)
    parser.add_argument("--llama-url", required=True)
    parser.add_argument("--minimum-free-bytes", type=int, default=34 * GIB)
    args = parser.parse_args()
    project_dir = args.project_dir.resolve()

    report(PASS if platform.system() == "Linux" else FAIL, "Linux", platform.system())
    supported_arch = platform.machine().lower() in {"x86_64", "amd64", "aarch64", "arm64"}
    report(PASS if supported_arch else FAIL, "CPU architecture", platform.machine())
    py_supported = sys.version_info >= (3, 10)
    report(PASS if py_supported else FAIL, "Python", platform.python_version() + " (3.10+ required)")

    systemd = Path("/run/systemd/system").is_dir() and Path("/usr/bin/systemctl").is_file()
    report(PASS if systemd else FAIL, "systemd", "available" if systemd else "required for the Host Agent")
    cgroup_v2 = Path("/sys/fs/cgroup/cgroup.controllers").is_file()
    report(PASS if cgroup_v2 else WARN, "cgroup v2", "available" if cgroup_v2 else "unavailable; container history will be limited")

    required_commands = [
        "bash", "docker", "python3", "ip", "curl", "sudo", "getent", "awk", "sed", "tail",
        "grep", "tr", "df", "cp", "chmod", "mktemp", "sleep", "id",
        "/usr/bin/python3", "/usr/sbin/groupadd", "/usr/sbin/useradd", "/usr/bin/install",
    ]
    missing = [name for name in required_commands if shutil.which(name) is None]
    report(PASS if not missing else FAIL, "Required commands", "all present" if not missing else "missing: " + ", ".join(missing))

    docker_info = command(["docker", "info", "--format", "{{.OSType}}/{{.Architecture}}"], timeout=15) if shutil.which("docker") else None
    docker_ok = docker_info is not None and docker_info.returncode == 0 and docker_info.stdout.strip().startswith("linux/")
    report(PASS if docker_ok else FAIL, "Docker Engine", docker_info.stdout.strip() if docker_ok else "daemon unavailable or not a Linux engine")
    docker_root_result = command(["docker", "info", "--format", "{{.DockerRootDir}}"], timeout=15) if docker_ok else None
    docker_root = Path(docker_root_result.stdout.strip()) if docker_root_result and docker_root_result.returncode == 0 and docker_root_result.stdout.strip() else None
    compose = command(["docker", "compose", "version", "--short"], timeout=10) if docker_ok else None
    compose_version = compose.stdout.strip().removeprefix("v") if compose is not None else ""
    compose_ok = compose is not None and compose.returncode == 0 and re.match(r"^2\.", compose_version) is not None
    report(PASS if compose_ok else FAIL, "Docker Compose", compose.stdout.strip() if compose_ok else "Compose plugin v2 is required")

    docker_socket = Path("/var/run/docker.sock")
    docker_group = command(["getent", "group", "docker"]) if shutil.which("getent") else None
    docker_socket_ok = docker_socket.exists() and docker_socket.is_socket() and docker_group is not None and docker_group.returncode == 0
    report(PASS if docker_socket_ok else FAIL, "Docker host socket", "standard Docker socket and docker group available" if docker_socket_ok else "rootful /var/run/docker.sock and docker group are required by the bounded metadata helper")
    journal_group = command(["getent", "group", "systemd-journal"]) if shutil.which("getent") else None
    journal_ok = journal_group is not None and journal_group.returncode == 0
    report(PASS if journal_ok else FAIL, "systemd-journal group", "available for the restricted journal reader" if journal_ok else "required by the read-only Host Agent")

    total_memory = 0
    available_memory = 0
    try:
        memory = {}
        for line in Path("/proc/meminfo").read_text().splitlines():
            key, _, raw = line.partition(":")
            if key in {"MemTotal", "MemAvailable"}:
                memory[key] = int(raw.strip().split()[0]) * 1024
        total_memory = memory.get("MemTotal", 0)
        available_memory = memory.get("MemAvailable", 0)
    except (OSError, ValueError, IndexError):
        pass
    mem_ok = total_memory >= 6 * GIB
    report(PASS if mem_ok else FAIL, "RAM", f"{total_memory / GIB:.1f} GiB total; at least 6 GiB required for configured service limits")
    if mem_ok and total_memory < 8 * GIB:
        report(WARN, "RAM headroom", f"{available_memory / GIB:.1f} GiB currently available; 8 GiB or more is recommended")

    cpu_count = os.cpu_count() or 0
    report(PASS if cpu_count >= 2 else FAIL, "CPU cores", f"{cpu_count} logical cores; at least 2 required")

    disk_targets = [("project/build", project_dir)]
    if docker_root is not None and docker_root.resolve() != project_dir.resolve():
        disk_targets.append(("Docker image store", docker_root))
    for label, path in disk_targets:
        try:
            free_bytes = shutil.disk_usage(path).free
        except OSError:
            free_bytes = 0
        target_ok = free_bytes >= args.minimum_free_bytes
        report(PASS if target_ok else FAIL, f"Free disk ({label})", f"{free_bytes / GIB:.1f} GiB free; build requires {args.minimum_free_bytes / GIB:.1f} GiB and must preserve at least 30 GiB")
    if args.minimum_free_bytes < 30 * GIB:
        report(FAIL, "Disk reserve setting", "INSTALL_BUILD_MIN_FREE_BYTES cannot be below 30 GiB")

    ip_ok = ipv4_is_assigned(args.bind_ip)
    report(PASS if ip_ok else FAIL, "Panel bind address", "assigned to this host" if ip_ok else "IPv4 address is not assigned to this host")
    port_ok = 1024 <= args.port <= 65535
    if port_ok and ip_ok:
        try:
            with socket.socket(socket.AF_INET, socket.SOCK_STREAM) as listener:
                listener.bind((args.bind_ip, args.port))
        except OSError:
            port_ok = existing_compose_owns_port(project_dir, args.bind_ip, args.port)
    report(PASS if port_ok else FAIL, "Panel port", f"{args.port} is available" if port_ok else f"{args.port} is unavailable; choose an unused port from 1024 to 65535")

    nvidia_smi = Path("/usr/bin/nvidia-smi")
    if nvidia_smi.is_file():
        gpu_result = command([str(nvidia_smi), "--query-gpu=uuid", "--format=csv,noheader"], timeout=8)
        gpu_count = len([line for line in gpu_result.stdout.splitlines() if line.strip()]) if gpu_result and gpu_result.returncode == 0 else 0
        report(PASS if gpu_count else WARN, "NVIDIA telemetry", f"{gpu_count} GPU(s) detected" if gpu_count else "nvidia-smi exists but no GPUs were queried; GPU metrics may be unavailable")
    else:
        report(WARN, "NVIDIA telemetry", "nvidia-smi not found at /usr/bin/nvidia-smi; GPU metrics will be unavailable")

    try:
        parsed = urlsplit(args.llama_url)
        valid_url = (
            parsed.scheme in {"http", "https"}
            and bool(parsed.hostname)
            and parsed.username is None and parsed.password is None
            and parsed.path in {"", "/"} and not parsed.query and not parsed.fragment
        )
    except ValueError:
        valid_url = False
    if not valid_url:
        report(FAIL, "llama.cpp URL", "use a base URL such as http://127.0.0.1:8080; credentials, paths, query and fragment are not accepted")
    else:
        base = args.llama_url.rstrip("/")
        try:
            addresses = {ipaddress.ip_address(item[4][0]) for item in socket.getaddrinfo(parsed.hostname, parsed.port or (443 if parsed.scheme == "https" else 80))}
            private_target = bool(addresses) and all(
                not address.is_unspecified and not address.is_multicast
                and (address.is_private or address.is_loopback or address.is_link_local)
                for address in addresses
            )
        except (OSError, ValueError):
            private_target = False
        if not private_target:
            report(FAIL, "llama.cpp network scope", "endpoint must resolve only to a private, loopback or link-local address")
            base = ""
        if base:
            catalog_ok = False
            try:
                status, body, _ = llama_get(base, "/v1/models")
                payload = json.loads(body) if status == 200 else None
                rows = payload.get("data") if isinstance(payload, dict) else None
                catalog_shape_ok = isinstance(rows, list) and all(
                    isinstance(row, dict) and isinstance(row.get("id"), str) and bool(row["id"].strip())
                    for row in rows
                )
                catalog_ok = catalog_shape_ok and len(rows) > 0
                if catalog_ok:
                    report(PASS, "llama.cpp OpenAI model catalog", f"/v1/models returned a compatible catalog ({len(rows)} model(s)); model names are not logged")
                elif catalog_shape_ok:
                    report(FAIL, "llama.cpp OpenAI model catalog", "GET /v1/models is compatible but lists no models; configure at least one model before installation")
                else:
                    report(FAIL, "llama.cpp OpenAI model catalog", "GET /v1/models did not return the expected data[] model list")
            except (ConnectionError, ValueError, json.JSONDecodeError):
                report(FAIL, "llama.cpp OpenAI model catalog", "endpoint is unreachable or returned invalid JSON; check LLAMA_ROUTER_URL and routing")

            if catalog_ok:
                loaded = []
                for row in rows:
                    state = row.get("status")
                    state = state.get("value") if isinstance(state, dict) else state
                    if isinstance(state, str) and state.lower() in {"loaded", "ready"}:
                        loaded.append(row["id"])
                if loaded:
                    model_query = urlencode({"model": loaded[0], "autoload": "false"})
                    try:
                        status, slots_body, _ = llama_get(base, "/slots?" + model_query)
                        slot_rows = json.loads(slots_body) if status == 200 else None
                        slots_ok = isinstance(slot_rows, list)
                        report(PASS if slots_ok else WARN, "llama.cpp slots", "GET /slots is compatible; autoload is disabled" if slots_ok else "catalog is available, but GET /slots did not return a JSON array")
                    except (ConnectionError, ValueError, json.JSONDecodeError):
                        report(WARN, "llama.cpp slots", "model catalog works, but slot metrics are unavailable")
                    try:
                        status, metrics_body, _ = llama_get(base, "/metrics?" + model_query)
                        metric_names = {line.split(None, 1)[0].split("{", 1)[0] for line in metrics_body.decode("utf-8", "replace").splitlines() if line and not line.startswith("#") and " " in line}
                        metrics_ok = status == 200 and bool(metric_names & {"llamacpp:requests_processing", "llamacpp:prompt_tokens_total", "llamacpp:tokens_predicted_total"})
                        report(PASS if metrics_ok else WARN, "llama.cpp metrics", "recognized llama.cpp Prometheus metrics are available" if metrics_ok else "catalog works, but expected llama.cpp metrics were not found")
                    except (ConnectionError, ValueError):
                        report(WARN, "llama.cpp metrics", "model catalog works, but GET /metrics is unavailable")
                else:
                    report(WARN, "llama.cpp runtime", "catalog is valid but no model is currently reported loaded; slot and runtime metrics were not probed")
                try:
                    health_status, _, _ = llama_get(base, "/health")
                    health_ok = health_status == 200
                    report(PASS if health_ok else WARN, "llama.cpp health", "GET /health returned HTTP 200" if health_ok else f"GET /health returned HTTP {health_status}; model may be loading or not ready")
                except ConnectionError:
                    report(WARN, "llama.cpp health", "catalog works, but GET /health is unavailable")

    failed = sum(level == FAIL for level, _, _ in results)
    warnings = sum(level == WARN for level, _, _ in results)
    print(f"Preflight: {len(results) - failed - warnings} passed, {warnings} warning(s), {failed} failure(s).")
    return 1 if failed else 0


if __name__ == "__main__":
    raise SystemExit(main())
