#!/usr/bin/env python3
"""Security and contract tests for the allowlisted Docker metadata helper."""

import json
import os
from pathlib import Path
import socket
import tempfile
import threading
import time
import unittest
from unittest.mock import patch

import docker_metadata_helper as helper


CONTAINER_ID = "a" * 64


class FixtureCollector(helper.DockerMetadataCollector):
    def __init__(self):
        super().__init__(docker_socket="unused")
        self.calls = []

    def collect(self):
        return [{
            "container_id": CONTAINER_ID,
            "docker_metadata_available": True,
            "name": "ai-control-center-web-1",
            "image": "ai-control-center-web:local",
            "state": "running",
            "health": "healthy",
            "restart_count": 0,
            "started_at": "2026-12-14T20:00:00.000000+00:00",
            "network_rx_bytes_total": 11,
            "network_tx_bytes_total": 12,
            "network_rx_packets_total": 3,
            "network_tx_packets_total": 4,
            "network_rx_errors_total": 0,
            "network_tx_errors_total": 0,
            "network_rx_dropped_total": 0,
            "network_tx_dropped_total": 0,
        }]


class DockerMetadataHelperTest(unittest.TestCase):
    def test_log_classifier_discards_raw_text_and_accepts_only_fixed_container_names(self):
        raw = b'2026-12-15T12:00:00.123456789Z ERROR password=hunter2 Authorization: Bearer abc123 database timeout'
        event = helper._classify_log_line("ai-control-center-backend-1", raw)
        self.assertIsNotNone(event)
        encoded = json.dumps(event)
        for secret in ("hunter2", "abc123", "Authorization", "password=", "database timeout"):
            self.assertNotIn(secret, encoded)
        self.assertEqual("docker:ai-control-center-backend-1", event["unit"])
        self.assertEqual("container.error", event["event_code"])
        self.assertRegex(event["cursor"], r"\Adocker_[0-9a-f]{64}\Z")
        self.assertIsNone(helper._classify_log_line("unapproved-container", raw))
        self.assertIsNone(helper._classify_log_line("ai-control-center-backend-1", b"not timestamped ERROR"))

    def test_log_collection_reads_only_fixed_names_and_returns_normalized_metadata(self):
        class FakeCollector(helper.DockerMetadataCollector):
            def collect(self):
                return [{"container_id": CONTAINER_ID, "name": "ai-control-center-web-1", "state": "running"},
                        {"container_id": "b" * 64, "name": "private-container", "state": "running"}]

        calls = []

        class FakeApi:
            def __init__(self, _socket, _deadline):
                self.deadline = time.monotonic() + 3

            def get_json(self, path):
                if path == helper.CONTAINER_LIST_PATHS["ai-control-center"]:
                    return [{"Id": CONTAINER_ID, "Names": ["/ai-control-center-web-1"]}]
                if path in helper.ALLOWED_CONTAINER_LIST_PATHS:
                    return []
                return {"Config": {"Labels": {"com.docker.compose.project": "ai-control-center"}},
                        "State": {"Status": "running"}}

            def get_container_logs(self, container_id, since):
                calls.append((container_id, since))
                return [b"2026-12-15T12:00:00Z warning raw secret=discard"]

        with patch.object(helper, "DockerApi", FakeApi), patch.object(helper.time, "time", return_value=1_800_000_000):
            result = FakeCollector().collect_log_events()
        self.assertEqual(1, len(result))
        self.assertEqual([(CONTAINER_ID, 1_799_999_880)], calls)
        self.assertEqual({"cursor", "observed_at", "unit", "priority", "event_code", "message_id", "errno"}, set(result[0]))
        self.assertNotIn("discard", json.dumps(result))

    def test_collector_returns_only_allowlisted_fields_and_summed_network_counters(self):
        rows = [
            {"Id": CONTAINER_ID, "Names": ["/web"], "Image": "web:local", "Labels": {"token": "never-return"}},
        ]
        inspect = {
            "Name": "/web", "Config": {"Env": ["SECRET=never-return"], "Image": "web:local", "Labels": {"com.docker.compose.project": "ai-control-center", "credential": "never-return"}},
            "Mounts": [{"Source": "/secret"}], "RestartCount": 3,
            "State": {"Status": "running", "StartedAt": "2026-12-14T20:00:00Z", "Health": {"Status": "healthy"}},
        }
        stats = {"networks": {
            "eth0": {"rx_bytes": 100, "tx_bytes": 200, "rx_packets": 2},
            "eth1": {"rx_bytes": 9, "tx_bytes": 10, "rx_packets": 1},
        }, "secret": "never-return"}
        calls = []

        class FakeApi:
            def __init__(self, _socket, _deadline):
                pass

            def get_json(self, path):
                calls.append(path)
                return {helper.CONTAINER_LIST_PATHS["ai-control-center"]: rows,
                        helper.CONTAINER_LIST_PATHS["alexanderphp-ai"]: [], helper.CONTAINER_LIST_PATHS["searxng"]: [],
                        f"/containers/{CONTAINER_ID}/json": inspect,
                        f"/containers/{CONTAINER_ID}/stats?stream=false": stats}[path]

        with patch.object(helper, "DockerApi", FakeApi):
            result = helper.DockerMetadataCollector().collect()

        self.assertEqual(1, len(result))
        self.assertEqual(109, result[0]["network_rx_bytes_total"])
        self.assertEqual(210, result[0]["network_tx_bytes_total"])
        self.assertEqual(3, result[0]["restart_count"])
        self.assertEqual("healthy", result[0]["health"])
        self.assertEqual([*helper.CONTAINER_LIST_PATHS.values(), f"/containers/{CONTAINER_ID}/json", f"/containers/{CONTAINER_ID}/stats?stream=false"], calls)
        serialized = json.dumps(result)
        for secret in ("never-return", "SECRET", "Mounts", "/secret", "Labels"):
            self.assertNotIn(secret, serialized)
        self.assertEqual({
            "container_id", "docker_metadata_available", "name", "image", "state", "health", "restart_count", "started_at",
            "network_rx_bytes_total", "network_tx_bytes_total", "network_rx_packets_total", "network_tx_packets_total",
            "network_rx_errors_total", "network_tx_errors_total", "network_rx_dropped_total", "network_tx_dropped_total",
        }, set(result[0]))

    def test_non_running_container_does_not_request_network_stats(self):
        inspect = {"Config": {"Labels": {"com.docker.compose.project": "searxng"}}, "RestartCount": 1, "State": {"Status": "exited", "StartedAt": "0001-01-01T00:00:00Z"}}
        calls = []

        class FakeApi:
            def __init__(self, _socket, _deadline):
                pass

            def get_json(self, path):
                calls.append(path)
                if path in helper.ALLOWED_CONTAINER_LIST_PATHS:
                    return [{"Id": CONTAINER_ID, "Names": ["/old"], "Image": "old:tag"}]
                return inspect

        with patch.object(helper, "DockerApi", FakeApi):
            result = helper.DockerMetadataCollector().collect()[0]
        self.assertEqual("exited", result["state"])
        self.assertEqual("not_configured", result["health"])
        self.assertIsNone(result["started_at"])
        self.assertEqual(3 + 1, len(calls))

    def test_unapproved_or_unlabeled_projects_are_not_exposed(self):
        container_ids = ["a" * 64, "b" * 64]

        class FakeApi:
            def __init__(self, _socket, _deadline):
                pass

            def get_json(self, path):
                if path in helper.ALLOWED_CONTAINER_LIST_PATHS:
                    return [{"Id": item, "Names": ["/private"], "Image": "private:latest"} for item in container_ids]
                return {"Config": {"Labels": {"com.docker.compose.project": "other-project"}}, "State": {"Status": "exited"}}

        with patch.object(helper, "DockerApi", FakeApi):
            self.assertEqual([], helper.DockerMetadataCollector().collect())

    def test_docker_api_rejects_any_non_allowlisted_path(self):
        api = helper.DockerApi("unused")
        for path in ("/containers/json?all=0", "/containers/create", f"/containers/{CONTAINER_ID}/json?secrets=1"):
            with self.subTest(path=path), self.assertRaises(helper.DockerMetadataUnavailable):
                api.get_json(path)

    def test_chunked_docker_http_body_is_bounded_and_decoded(self):
        self.assertEqual(b'{"ok":true}', helper.DockerApi._decode_chunked(
            b"4\r\n{\"ok\r\n7\r\n\":true}\r\n0\r\n\r\n"
        ))
        for body in (b"z\r\ninvalid\r\n0\r\n\r\n", b"4\r\nabc\r\n0\r\n\r\n", b"1\naX\r\n0\r\n\r\n"):
            with self.subTest(body=body), self.assertRaises(helper.DockerMetadataUnavailable):
                helper.DockerApi._decode_chunked(body)

    def test_docker_log_request_is_read_only_bounded_and_unframes_output(self):
        with tempfile.TemporaryDirectory() as directory:
            path = str(Path(directory) / "docker.sock")
            server = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
            server.bind(path)
            server.listen(1)
            seen = []
            line = b"2026-12-15T12:00:00Z ERROR private text\n"
            frame = bytes([1, 0, 0, 0]) + len(line).to_bytes(4, "big") + line

            def serve():
                client, _ = server.accept()
                request = client.recv(4096)
                seen.append(request)
                client.sendall(
                    b"HTTP/1.1 200 OK\r\nContent-Type: application/vnd.docker.raw-stream\r\nContent-Length: "
                    + str(len(frame)).encode() + b"\r\nConnection: close\r\n\r\n" + frame
                )
                client.close()
                server.close()

            thread = threading.Thread(target=serve, daemon=True)
            thread.start()
            result = helper.DockerApi(path, time.monotonic() + 2).get_container_logs(CONTAINER_ID, 123)
            thread.join(timeout=2)
        self.assertEqual([line.rstrip(b"\n")], result)
        self.assertIn(b"GET /containers/" + CONTAINER_ID.encode() + b"/logs?stdout=1&stderr=1&timestamps=1&since=123&tail=10", seen[0])
        self.assertNotIn(b"POST ", seen[0])
        with self.assertRaises(helper.DockerMetadataUnavailable):
            helper.DockerApi("unused").get_container_logs("../other", 123)

    def test_helper_socket_accepts_only_fixed_get_and_allowlisted_peer_uid(self):
        with tempfile.TemporaryDirectory() as directory:
            path = str(Path(directory) / "metadata.sock")
            server = helper.MetadataServer(path, FixtureCollector(), None)
            thread = threading.Thread(target=server.serve_forever, daemon=True)
            thread.start()
            try:
                status, payload = self._request(path, "GET", "/v1/containers")
                self.assertEqual(200, status)
                self.assertTrue(payload["complete"])
                self.assertEqual("ai-control-center-web-1", payload["data"][0]["name"])
                self.assertNotIn("env", payload["data"][0])

                with patch.object(server.collector, "collect_log_events", return_value=[{
                    "cursor": "docker_" + "f" * 64, "observed_at": "2026-12-15T12:00:00+00:00",
                    "unit": "docker:ai-control-center-web-1", "priority": 4, "event_code": "container.warning",
                    "message_id": None, "errno": None,
                }]):
                    status, payload = self._request(path, "GET", "/v1/container-logs")
                self.assertEqual(200, status)
                self.assertEqual("container.warning", payload["data"]["entries"][0]["event_code"])
                self.assertNotIn("raw", json.dumps(payload))
                status, _ = self._request(path, "GET", "/v1/container-logs?name=anything")
                self.assertEqual(404, status)

                status, _ = self._request(path, "POST", "/v1/containers")
                self.assertEqual(405, status)
                status, _ = self._request(path, "GET", "/containers/json")
                self.assertEqual(404, status)
            finally:
                server.shutdown()
                server.server_close()
                thread.join(timeout=2)

    @staticmethod
    def _request(path, method, route):
        client = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
        client.settimeout(2)
        client.connect(path)
        client.sendall(f"{method} {route} HTTP/1.1\r\nHost: local\r\nConnection: close\r\nContent-Length: 0\r\n\r\n".encode())
        response = bytearray()
        while True:
            chunk = client.recv(4096)
            if not chunk:
                break
            response.extend(chunk)
        client.close()
        headers, body = bytes(response).split(b"\r\n\r\n", 1)
        return int(headers.split(b"\r\n", 1)[0].split()[1]), json.loads(body)


if __name__ == "__main__":
    unittest.main()
