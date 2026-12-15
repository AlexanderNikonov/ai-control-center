#!/usr/bin/env python3
"""Narrow read-only Docker metadata endpoint over a protected Unix socket.

This process is the only component with membership in the Docker group. It
accepts one fixed GET route from the Host Agent, queries only Docker GET
endpoints, and emits a strict allowlist. It never logs Docker response bodies.
"""

from __future__ import annotations

import json
import hashlib
import os
import re
import socket
import socketserver
import stat
import struct
import time
from concurrent.futures import ThreadPoolExecutor, as_completed
from datetime import datetime, timezone
from typing import Any
from urllib.parse import quote


DOCKER_SOCKET = os.getenv("DOCKER_SOCKET", "/var/run/docker.sock")
SOCKET_PATH = os.getenv("DOCKER_METADATA_SOCKET", "/run/ai-control-center-docker-metadata/metadata.sock")
ALLOWED_UID = int(os.getenv("DOCKER_METADATA_ALLOWED_UID", "996"))
MAX_CONTAINERS = 128
MAX_DOCKER_RESPONSE_BYTES = 1_048_576
MAX_HELPER_RESPONSE_BYTES = 524_288
MAX_DOCKER_LOG_RESPONSE_BYTES = 262_144
DOCKER_DEADLINE_SECONDS = 5.0
DOCKER_LOG_TAIL = 10
DOCKER_LOG_LOOKBACK_SECONDS = 120
ALLOWED_STATES = {"created", "restarting", "running", "removing", "paused", "exited", "dead"}
# Restrict inventory visibility to the AI platform's known Compose projects.
# This uses a Docker label internally but never returns arbitrary labels.
ALLOWED_COMPOSE_PROJECTS = {"ai-control-center", "alexanderphp-ai", "searxng"}
# Container log access is narrower than metadata discovery. Names are the
# production allowlist; newly added containers require an explicit code change.
ALLOWED_LOG_CONTAINER_NAMES = {
    "ai-control-center-web-1", "ai-control-center-backend-1",
    "ai-control-center-worker-1", "ai-control-center-scheduler-1",
    "ai-control-center-telemetry-collector-1", "ai-control-center-redis-1",
    "ai-control-center-mariadb-1", "open-webui", "searxng",
}
CONTAINER_LIST_PATHS = {
    project: "/containers/json?all=1&filters=" + quote(
        json.dumps({"label": [f"com.docker.compose.project={project}"]}, separators=(",", ":")), safe=""
    )
    for project in sorted(ALLOWED_COMPOSE_PROJECTS)
}
ALLOWED_CONTAINER_LIST_PATHS = set(CONTAINER_LIST_PATHS.values())
NETWORK_COUNTERS = (
    "rx_bytes", "tx_bytes", "rx_packets", "tx_packets",
    "rx_errors", "tx_errors", "rx_dropped", "tx_dropped",
)


class DockerMetadataUnavailable(RuntimeError):
    """A fixed Docker read failed or returned data outside the bounded contract."""


def _classify_log_line(container_name: str, raw_line: bytes, ordinal: int = 0) -> dict[str, Any] | None:
    """Classify a line in memory and return no source text or variable fragments."""
    if container_name not in ALLOWED_LOG_CONTAINER_NAMES or len(raw_line) > 2048 or not isinstance(ordinal, int) or ordinal < 0 or ordinal >= DOCKER_LOG_TAIL:
        return None
    try:
        line = raw_line.decode("utf-8", "replace").rstrip("\r\n")
    except Exception:
        return None
    match = re.match(r"^(\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d(?:\.\d+)?(?:Z|[+-]\d\d:\d\d))\s+(.*)$", line)
    if not match:
        return None
    timestamp_text = match.group(1)
    timestamp_text = re.sub(r"\.(\d{7,})(?=Z|[+-]\d\d:\d\d)", lambda fraction: "." + fraction.group(1)[:6], timestamp_text)
    try:
        timestamp = datetime.fromisoformat(timestamp_text.replace("Z", "+00:00"))
    except ValueError:
        return None
    if timestamp.tzinfo is None:
        return None

    # The message is inspected only to classify severity/category. It is never
    # copied into a response, log, database field, cursor, or exception string.
    message = match.group(2).lower()
    if re.search(r"\b(critical|fatal|panic|out of memory|oom|cuda error)\b", message):
        priority, code = 2, "container.critical"
    elif re.search(r"\b(error|failed|failure|exception|denied|timeout)\b", message):
        priority, code = 3, "container.error"
    elif re.search(r"\b(warn|warning)\b", message):
        priority, code = 4, "container.warning"
    else:
        return None
    observed_at = timestamp.astimezone(timezone.utc).isoformat(timespec="microseconds")
    # Timestamp and fixed category are sufficient for stable deduplication;
    # no hash of the raw line is retained.
    key = hashlib.sha256(f"{container_name}|{observed_at}|{code}|{ordinal}".encode()).hexdigest()
    return {
        "cursor": "docker_" + key,
        "observed_at": observed_at,
        "unit": "docker:" + container_name,
        "priority": priority,
        "event_code": code,
        "message_id": None,
        "errno": None,
    }


def _integer(value: Any) -> int | None:
    if isinstance(value, bool) or not isinstance(value, int) or value < 0 or value > 9_223_372_036_854_775_807:
        return None
    return value


def _safe_text(value: Any, maximum: int) -> str | None:
    if not isinstance(value, str):
        return None
    value = "".join(char for char in value if char.isprintable()).strip()
    return value[:maximum] or None


def _started_at(value: Any) -> str | None:
    if not isinstance(value, str) or value.startswith("0001-01-01T00:00:00"):
        return None
    try:
        parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
    except ValueError:
        return None
    if parsed.tzinfo is None:
        return None
    return parsed.astimezone(timezone.utc).isoformat(timespec="microseconds")


class DockerApi:
    """The caller can issue only fixed GET paths assembled by the collector."""

    def __init__(self, path: str = DOCKER_SOCKET, deadline: float | None = None):
        self.path = path
        self.deadline = deadline if deadline is not None else time.monotonic() + DOCKER_DEADLINE_SECONDS

    def get_json(self, path: str) -> Any:
        remaining = self.deadline - time.monotonic()
        if remaining <= 0:
            raise DockerMetadataUnavailable("deadline")
        if not (path in ALLOWED_CONTAINER_LIST_PATHS
                or re.fullmatch(r"/containers/[a-f0-9]{64}/json", path)
                or re.fullmatch(r"/containers/[a-f0-9]{64}/stats\?stream=false", path)):
            raise DockerMetadataUnavailable("route")

        connection = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        connection.settimeout(min(2.0, remaining))
        try:
            connection.connect(self.path)
            request = f"GET {path} HTTP/1.1\r\nHost: docker\r\nConnection: close\r\nAccept: application/json\r\n\r\n".encode("ascii")
            connection.sendall(request)
            response = bytearray()
            while b"\r\n\r\n" not in response:
                chunk = connection.recv(8192)
                if not chunk:
                    raise DockerMetadataUnavailable("response_headers")
                response.extend(chunk)
                if len(response) > 8192:
                    raise DockerMetadataUnavailable("response_headers")
            headers, _, initial_body = bytes(response).partition(b"\r\n\r\n")
            if len(headers) > 8192:
                raise DockerMetadataUnavailable("response_shape")
            header_values: dict[bytes, bytes] = {}
            for line in headers.split(b"\r\n")[1:]:
                key, colon, value = line.partition(b":")
                if colon:
                    header_values[key.strip().lower()] = value.strip().lower()
            transfer_encoding = header_values.get(b"transfer-encoding", b"")
            if b"chunked" in [token.strip() for token in transfer_encoding.split(b",")]:
                encoded_body = bytearray(initial_body)
                while True:
                    try:
                        body = self._decode_chunked(bytes(encoded_body))
                        break
                    except DockerMetadataUnavailable as error:
                        if str(error) != "chunk_incomplete":
                            raise
                        chunk = connection.recv(65536)
                        if not chunk:
                            raise DockerMetadataUnavailable("chunk_incomplete")
                        encoded_body.extend(chunk)
                        if len(encoded_body) > MAX_DOCKER_RESPONSE_BYTES + 8192:
                            raise DockerMetadataUnavailable("response_size")
            elif b"content-length" in header_values:
                try:
                    expected_length = int(header_values[b"content-length"])
                except ValueError as error:
                    raise DockerMetadataUnavailable("content_length") from error
                if expected_length < 0 or expected_length > MAX_DOCKER_RESPONSE_BYTES or len(initial_body) > expected_length:
                    raise DockerMetadataUnavailable("content_length")
                body_buffer = bytearray(initial_body)
                while len(body_buffer) < expected_length:
                    chunk = connection.recv(min(65536, expected_length - len(body_buffer)))
                    if not chunk:
                        raise DockerMetadataUnavailable("content_length")
                    body_buffer.extend(chunk)
                body = bytes(body_buffer)
            else:
                body_buffer = bytearray(initial_body)
                while True:
                    chunk = connection.recv(65536)
                    if not chunk:
                        break
                    body_buffer.extend(chunk)
                    if len(body_buffer) > MAX_DOCKER_RESPONSE_BYTES:
                        raise DockerMetadataUnavailable("response_size")
                body = bytes(body_buffer)
        except (OSError, TimeoutError) as error:
            raise DockerMetadataUnavailable("docker_unavailable") from error
        finally:
            connection.close()

        if len(body) > MAX_DOCKER_RESPONSE_BYTES:
            raise DockerMetadataUnavailable("response_shape")
        status = headers.split(b"\r\n", 1)[0].split()
        if len(status) < 2 or status[1] != b"200":
            raise DockerMetadataUnavailable("docker_status")
        try:
            return json.loads(body)
        except (json.JSONDecodeError, UnicodeDecodeError) as error:
            raise DockerMetadataUnavailable("docker_json") from error

    def get_container_logs(self, container_id: str, since: int) -> list[bytes]:
        """Fetch bounded Docker output; callers must discard raw lines in memory."""
        if not re.fullmatch(r"[a-f0-9]{64}", container_id) or not isinstance(since, int) or since < 0:
            raise DockerMetadataUnavailable("log_parameters")
        path = f"/containers/{container_id}/logs?stdout=1&stderr=1&timestamps=1&since={since}&tail={DOCKER_LOG_TAIL}"
        connection = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        connection.settimeout(min(2.0, max(0.1, self.deadline - time.monotonic())))
        try:
            connection.connect(self.path)
            connection.sendall((f"GET {path} HTTP/1.1\r\nHost: docker\r\nConnection: close\r\nAccept: application/vnd.docker.raw-stream\r\n\r\n").encode("ascii"))
            response = bytearray()
            while len(response) <= MAX_DOCKER_LOG_RESPONSE_BYTES + 16_384:
                chunk = connection.recv(16_384)
                if not chunk:
                    break
                response.extend(chunk)
            if len(response) > MAX_DOCKER_LOG_RESPONSE_BYTES + 16_384:
                raise DockerMetadataUnavailable("log_response_size")
        except (OSError, TimeoutError) as error:
            raise DockerMetadataUnavailable("docker_log_unavailable") from error
        finally:
            connection.close()

        headers, separator, body = bytes(response).partition(b"\r\n\r\n")
        if not separator or len(headers) > 8192:
            raise DockerMetadataUnavailable("log_response_headers")
        status = headers.split(b"\r\n", 1)[0].split()
        if len(status) < 2 or status[1] != b"200":
            raise DockerMetadataUnavailable("docker_log_status")
        if b"transfer-encoding: chunked" in headers.lower():
            body = self._decode_chunked(body)
        elif b"content-length:" in headers.lower():
            try:
                expected = int(next(line.split(b":", 1)[1].strip() for line in headers.split(b"\r\n") if line.lower().startswith(b"content-length:")))
            except (ValueError, StopIteration) as error:
                raise DockerMetadataUnavailable("log_content_length") from error
            if expected < 0 or expected > MAX_DOCKER_LOG_RESPONSE_BYTES or len(body) != expected:
                raise DockerMetadataUnavailable("log_content_length")
        if len(body) > MAX_DOCKER_LOG_RESPONSE_BYTES:
            raise DockerMetadataUnavailable("log_response_size")

        # Docker multiplexes stdout/stderr with an 8-byte frame header unless
        # TTY mode is enabled. Reject malformed framing; accept bounded raw TTY.
        frames: list[bytes] = []
        offset = 0
        framed = bool(body) and body[0] in (1, 2)
        if framed:
            while offset < len(body):
                if offset + 8 > len(body) or body[offset] not in (1, 2):
                    raise DockerMetadataUnavailable("log_frame_header")
                size = struct.unpack(">I", body[offset + 4:offset + 8])[0]
                offset += 8
                if size > 16_384 or offset + size > len(body):
                    raise DockerMetadataUnavailable("log_frame_size")
                frames.append(body[offset:offset + size])
                offset += size
        elif body:
            frames.append(body)
        lines: list[bytes] = []
        for frame in frames:
            for line in frame.splitlines()[-DOCKER_LOG_TAIL:]:
                if line:
                    lines.append(line[:2048])
        return lines[-DOCKER_LOG_TAIL:]

    @staticmethod
    def _decode_chunked(body: bytes) -> bytes:
        decoded = bytearray()
        offset = 0
        while True:
            line_end = body.find(b"\r\n", offset)
            if line_end < 0:
                if len(body) - offset <= 64:
                    raise DockerMetadataUnavailable("chunk_incomplete")
                raise DockerMetadataUnavailable("chunk_shape")
            if line_end - offset > 64:
                raise DockerMetadataUnavailable("chunk_shape")
            size_text = body[offset:line_end].split(b";", 1)[0]
            if not re.fullmatch(rb"[0-9A-Fa-f]{1,16}", size_text):
                raise DockerMetadataUnavailable("chunk_size")
            size = int(size_text, 16)
            offset = line_end + 2
            if size == 0:
                trailer = body[offset:]
                if trailer == b"\r\n":
                    return bytes(decoded)
                if len(trailer) <= 8192 and b"\r\n\r\n" not in trailer:
                    raise DockerMetadataUnavailable("chunk_incomplete")
                if len(trailer) > 8192 or not trailer.endswith(b"\r\n\r\n"):
                    raise DockerMetadataUnavailable("chunk_trailer")
                return bytes(decoded)
            if size > MAX_DOCKER_RESPONSE_BYTES - len(decoded):
                raise DockerMetadataUnavailable("chunk_response_size")
            if offset + size + 2 > len(body):
                raise DockerMetadataUnavailable("chunk_incomplete")
            if offset + size > len(body):
                raise DockerMetadataUnavailable("chunk_response_size")
            decoded.extend(body[offset:offset + size])
            offset += size
            if body[offset:offset + 2] != b"\r\n":
                raise DockerMetadataUnavailable("chunk_terminator")
            offset += 2


class DockerMetadataCollector:
    def __init__(self, docker_socket: str = DOCKER_SOCKET, deadline_seconds: float = DOCKER_DEADLINE_SECONDS):
        self.docker_socket = docker_socket
        self.deadline_seconds = deadline_seconds

    def collect(self) -> list[dict[str, Any]]:
        api = DockerApi(self.docker_socket, time.monotonic() + self.deadline_seconds)
        containers_by_id: dict[str, dict[str, Any]] = {}
        for list_path in CONTAINER_LIST_PATHS.values():
            containers = api.get_json(list_path)
            if not isinstance(containers, list) or len(containers) > MAX_CONTAINERS:
                raise DockerMetadataUnavailable("container_count")
            for container in containers:
                if not isinstance(container, dict):
                    raise DockerMetadataUnavailable("container_shape")
                container_id = container.get("Id")
                if not isinstance(container_id, str) or not re.fullmatch(r"[a-f0-9]{64}", container_id):
                    raise DockerMetadataUnavailable("container_id")
                containers_by_id[container_id] = container
                if len(containers_by_id) > MAX_CONTAINERS:
                    raise DockerMetadataUnavailable("container_count")

        result: list[dict[str, Any]] = []
        running_ids: list[str] = []
        for container in containers_by_id.values():
            container_id = container.get("Id")
            if not isinstance(container_id, str) or not re.fullmatch(r"[a-f0-9]{64}", container_id):
                raise DockerMetadataUnavailable("container_id")
            names = container.get("Names")
            raw_name = names[0] if isinstance(names, list) and names else None
            name = _safe_text(raw_name, 160)
            if name is not None and name.startswith("/"):
                name = name[1:]
            image = _safe_text(container.get("Image"), 256)

            inspect = api.get_json(f"/containers/{container_id}/json")
            if not isinstance(inspect, dict):
                raise DockerMetadataUnavailable("inspect_shape")
            config = inspect.get("Config") if isinstance(inspect.get("Config"), dict) else {}
            labels = config.get("Labels") if isinstance(config.get("Labels"), dict) else {}
            project = labels.get("com.docker.compose.project")
            if project not in ALLOWED_COMPOSE_PROJECTS:
                continue
            state = inspect.get("State") if isinstance(inspect.get("State"), dict) else {}
            state_name = state.get("Status")
            state_name = state_name if isinstance(state_name, str) and state_name in ALLOWED_STATES else "unknown"
            health_info = state.get("Health") if isinstance(state.get("Health"), dict) else None
            health = health_info.get("Status") if health_info else "not_configured"
            if not isinstance(health, str) or health not in {"starting", "healthy", "unhealthy"}:
                health = "unknown" if health_info else "not_configured"

            restart_count = _integer(inspect.get("RestartCount"))
            result.append({
                "container_id": container_id,
                "docker_metadata_available": True,
                "name": name,
                "image": image,
                "state": state_name,
                "health": health,
                "restart_count": restart_count,
                "started_at": _started_at(state.get("StartedAt")),
                **{f"network_{key}_total": None for key in NETWORK_COUNTERS},
            })
            if state_name == "running":
                running_ids.append(container_id)

        def network_totals(container_id: str) -> tuple[str, dict[str, int | None]]:
            empty = {f"network_{key}_total": None for key in NETWORK_COUNTERS}
            try:
                stats = api.get_json(f"/containers/{container_id}/stats?stream=false")
            except DockerMetadataUnavailable:
                return container_id, empty
            interfaces = stats.get("networks") if isinstance(stats, dict) else None
            if not isinstance(interfaces, dict) or len(interfaces) > 64:
                return container_id, empty
            totals = {key: 0 for key in NETWORK_COUNTERS}
            found = {key: False for key in NETWORK_COUNTERS}
            for interface in interfaces.values():
                if not isinstance(interface, dict):
                    continue
                for key in NETWORK_COUNTERS:
                    value = _integer(interface.get(key))
                    if value is not None:
                        totals[key] += value
                        found[key] = True
            data = {f"network_{key}_total": totals[key] if found[key] and totals[key] <= 9_223_372_036_854_775_807 else None for key in NETWORK_COUNTERS}
            return container_id, data

        by_id = {row["container_id"]: row for row in result}
        if running_ids:
            executor = ThreadPoolExecutor(max_workers=min(4, len(running_ids)))
            futures = [executor.submit(network_totals, container_id) for container_id in running_ids]
            try:
                api_deadline = getattr(api, "deadline", time.monotonic() + self.deadline_seconds)
                for future in as_completed(futures, timeout=max(0.1, api_deadline - time.monotonic())):
                    try:
                        container_id, network = future.result()
                    except (DockerMetadataUnavailable, OSError):
                        continue
                    by_id[container_id].update(network)
            except TimeoutError:
                for future in futures:
                    future.cancel()
            finally:
                executor.shutdown(wait=False, cancel_futures=True)
        return result

    def collect_log_events(self) -> list[dict[str, Any]]:
        """Return only timestamp, allowlisted container, severity, and fixed code."""
        api = DockerApi(self.docker_socket, time.monotonic() + 3.0)
        targets: list[tuple[str, str]] = []
        by_id: dict[str, str] = {}
        for project, list_path in CONTAINER_LIST_PATHS.items():
            try:
                listed = api.get_json(list_path)
            except DockerMetadataUnavailable:
                continue
            if not isinstance(listed, list):
                continue
            for item in listed[:MAX_CONTAINERS]:
                if not isinstance(item, dict):
                    continue
                container_id = item.get("Id")
                names = item.get("Names")
                name = names[0][1:] if isinstance(names, list) and names and isinstance(names[0], str) and names[0].startswith("/") else (names[0] if isinstance(names, list) and names and isinstance(names[0], str) else None)
                if not isinstance(container_id, str) or not re.fullmatch(r"[a-f0-9]{64}", container_id) or name not in ALLOWED_LOG_CONTAINER_NAMES:
                    continue
                try:
                    inspect = api.get_json(f"/containers/{container_id}/json")
                except DockerMetadataUnavailable:
                    continue
                if not isinstance(inspect, dict):
                    continue
                config = inspect.get("Config") if isinstance(inspect.get("Config"), dict) else {}
                labels = config.get("Labels") if isinstance(config.get("Labels"), dict) else {}
                state = inspect.get("State") if isinstance(inspect.get("State"), dict) else {}
                if labels.get("com.docker.compose.project") == project and state.get("Status") == "running":
                    by_id[container_id] = name
        targets = list(by_id.items())[:len(ALLOWED_LOG_CONTAINER_NAMES)]
        since = max(0, int(time.time()) - DOCKER_LOG_LOOKBACK_SECONDS)
        events: list[dict[str, Any]] = []
        seen: set[str] = set()
        if targets:
            executor = ThreadPoolExecutor(max_workers=min(4, len(targets)))
            futures = {executor.submit(api.get_container_logs, container_id, since): (container_id, name) for container_id, name in targets}
            try:
                for future in as_completed(futures, timeout=max(0.1, api.deadline - time.monotonic())):
                    _container_id, name = futures[future]
                    try:
                        lines = future.result()
                    except (DockerMetadataUnavailable, OSError):
                        continue
                    for ordinal, raw_line in enumerate(lines[-DOCKER_LOG_TAIL:]):
                        event = _classify_log_line(name, raw_line, ordinal)
                        if event is None or event["cursor"] in seen:
                            continue
                        seen.add(event["cursor"])
                        events.append(event)
                        if len(events) >= 100:
                            return events
            except TimeoutError:
                for future in futures:
                    future.cancel()
            finally:
                executor.shutdown(wait=False, cancel_futures=True)
        return events


class MetadataHandler(socketserver.StreamRequestHandler):
    collector: DockerMetadataCollector
    allowed_uid: int | None

    def handle(self) -> None:
        try:
            peer_uid = None
            if self.server.allowed_uid is not None:
                if not hasattr(socket, "SO_PEERCRED"):
                    self.respond(503, {"success": False, "error": "peer_credentials_unavailable"})
                    return
                peer_uid = struct.unpack("3i", self.request.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, struct.calcsize("3i")))[1]
            request = self.rfile.readline(4097)
            headers_size = len(request)
            if not request.endswith(b"\r\n") or headers_size > 4096:
                self.respond(400, {"success": False, "error": "invalid_request"})
                return
            parts = request.decode("ascii", "strict").strip().split(" ")
            if len(parts) != 3 or parts[0] != "GET" or parts[1] not in {"/v1/containers", "/v1/container-logs"} or parts[2] not in {"HTTP/1.0", "HTTP/1.1"}:
                self.respond(404 if len(parts) > 1 and parts[1] not in {"/v1/containers", "/v1/container-logs"} else 405, {"success": False, "error": "route_not_allowed"})
                return
            content_length = 0
            while True:
                line = self.rfile.readline(4097)
                headers_size += len(line)
                if not line or headers_size > 8192:
                    self.respond(400, {"success": False, "error": "invalid_headers"})
                    return
                if line in (b"\r\n", b"\n"):
                    break
                key, separator, value = line.partition(b":")
                if separator and key.lower() == b"content-length":
                    try:
                        content_length = int(value.strip())
                    except ValueError:
                        content_length = -1
            if self.server.allowed_uid is not None and peer_uid != self.server.allowed_uid:
                self.respond(403, {"success": False, "error": "forbidden"})
                return
            if content_length != 0:
                self.respond(400, {"success": False, "error": "body_not_allowed"})
                return
            if parts[1] == "/v1/container-logs":
                rows = self.server.collector.collect_log_events()
                payload = {"success": True, "available": True, "complete": True, "data": {"entries": rows}}
            else:
                rows = self.server.collector.collect()
                payload = {"success": True, "available": True, "complete": True, "data": rows}
            self.respond(200, payload)
        except (UnicodeDecodeError, ValueError, OSError):
            self.respond(400, {"success": False, "error": "invalid_request"})
        except DockerMetadataUnavailable:
            self.respond(503, {"success": False, "available": False, "complete": False, "error": "docker_metadata_unavailable", "data": []})

    def respond(self, status: int, payload: dict[str, Any]) -> None:
        body = json.dumps(payload, separators=(",", ":"), ensure_ascii=True).encode("ascii")
        if len(body) > MAX_HELPER_RESPONSE_BYTES:
            status = 503
            body = b'{"success":false,"available":false,"complete":false,"error":"response_size","data":[]}'
        reason = {200: "OK", 400: "Bad Request", 403: "Forbidden", 404: "Not Found", 405: "Method Not Allowed", 503: "Service Unavailable"}.get(status, "Error")
        self.wfile.write(f"HTTP/1.1 {status} {reason}\r\nContent-Type: application/json\r\nContent-Length: {len(body)}\r\nConnection: close\r\nCache-Control: no-store\r\n\r\n".encode("ascii") + body)


class MetadataServer(socketserver.UnixStreamServer):
    allow_reuse_address = True
    request_queue_size = 8

    def __init__(self, path: str, collector: DockerMetadataCollector, allowed_uid: int | None):
        self.collector = collector
        self.allowed_uid = allowed_uid
        self.socket_path = path
        try:
            mode = os.lstat(path).st_mode
            if not stat.S_ISSOCK(mode):
                raise RuntimeError("Refusing to replace non-socket helper path")
            os.unlink(path)
        except FileNotFoundError:
            pass
        super().__init__(path, MetadataHandler)
        os.chmod(path, 0o660)

    def handle_error(self, request, client_address):
        # Never let a framework traceback include request or Docker metadata.
        return


def main() -> int:
    if os.geteuid() != 0 and not os.path.exists(DOCKER_SOCKET):
        raise SystemExit("Docker socket is unavailable")
    server = MetadataServer(SOCKET_PATH, DockerMetadataCollector(), ALLOWED_UID)
    try:
        server.serve_forever(poll_interval=0.5)
    finally:
        server.server_close()
        try:
            os.unlink(SOCKET_PATH)
        except FileNotFoundError:
            pass
    return 0


if __name__ == "__main__":
    raise SystemExit(main())
