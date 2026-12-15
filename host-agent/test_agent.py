#!/usr/bin/env python3
"""Local contract/security tests for the Host Agent Unix-socket API."""

import json
import io
import os
from pathlib import Path
import socket
import subprocess
import sys
import tempfile
import threading
from types import SimpleNamespace
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parent))
import agent  # noqa: E402
import docker_metadata_helper as docker_helper  # noqa: E402


class FakeCollector:
    def system(self):
        return {"hostname": "test-host", "scope": "host", "memory": {"total": 1024}}

    def gpus(self):
        return [{"index": 0, "name": "fixture GPU", "temperature": 30}]

    def gpu_processes(self):
        return [{"gpu_uuid": "GPU-fixture", "pid": 1, "process_name": "safe-name"}]

    def services(self):
        return [{"id": 1, "unit": "example.service", "status": "active"}]

    def container_cgroups(self):
        return [{"container_id": "a" * 64, "scope_populated": True, "memory_current_bytes": 1024}]

    def storage_sizes(self):
        return {"entries": [{"scope": "model_store", "size_bytes": 4096, "available": True, "reason_code": None}]}

    def journal_events(self, cursor, limit):
        return {"entries": [], "next_cursor": cursor}

    def kernel_events(self, cursor, limit):
        return {"entries": [], "next_cursor": cursor}

    def model_request_events(self, cursor, limit):
        return {"entries": [], "next_cursor": cursor}


def request(socket_path: str, method: str, path: str) -> tuple[int, dict]:
    connection = socket.socket(socket.AF_UNIX, socket.SOCK_STREAM)
    connection.settimeout(2)
    connection.connect(socket_path)
    connection.sendall(
        f"{method} {path} HTTP/1.1\r\nHost: local\r\nConnection: close\r\nContent-Length: 0\r\n\r\n".encode()
    )
    response = bytearray()
    while True:
        chunk = connection.recv(4096)
        if not chunk:
            break
        response.extend(chunk)
    connection.close()
    headers, body = bytes(response).split(b"\r\n\r\n", 1)
    status = int(headers.split(b"\r\n", 1)[0].split()[1])
    return status, json.loads(body)


class HostAgentContractTest(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.socket_path = str(Path(self.temp.name) / "agent.sock")
        uid_check = os.getuid() if hasattr(socket, "SO_PEERCRED") else None
        self.server = agent.AgentHTTPServer(self.socket_path, FakeCollector(), uid_check)
        self.server.rate_limiter.limit = 60
        self.thread = threading.Thread(target=self.server.serve_forever, daemon=True)
        self.thread.start()

    def tearDown(self):
        self.server.shutdown()
        self.server.server_close()
        self.thread.join(timeout=2)
        self.temp.cleanup()

    def test_cpu_temperature_prefers_coretemp_package_over_generic_thermal_zone(self):
        root = Path(self.temp.name)
        hwmon = root / "class/hwmon/hwmon0"
        hwmon.mkdir(parents=True)
        (hwmon / "name").write_text("coretemp\n", encoding="ascii")
        (hwmon / "temp1_label").write_text("Package id 0\n", encoding="ascii")
        (hwmon / "temp1_input").write_text("41000\n", encoding="ascii")
        (hwmon / "temp2_label").write_text("Core 0\n", encoding="ascii")
        (hwmon / "temp2_input").write_text("56000\n", encoding="ascii")
        zone = root / "class/thermal/thermal_zone0"
        zone.mkdir(parents=True)
        (zone / "type").write_text("x86_pkg_temp\n", encoding="ascii")
        (zone / "temp").write_text("28000\n", encoding="ascii")

        collector = agent.HostCollector()
        collector._sys = root
        self.assertEqual(collector._cpu_temperature(), 41.0)

    def test_cpu_breakdown_counts_guest_ticks_once_and_accounts_for_all_cpu_time(self):
        before = {name: 0 for name in ("user", "nice", "system", "idle", "iowait", "irq", "softirq", "steal", "guest", "guest_nice")}
        after = {**before, "user": 40, "nice": 5, "system": 20, "idle": 100, "iowait": 10, "irq": 2, "softirq": 3, "guest": 10}

        breakdown = agent.HostCollector._cpu_percentages(before, after)

        self.assertIsNotNone(breakdown)
        self.assertEqual(breakdown["user_percent"], 25.0)
        self.assertEqual(breakdown["system_percent"], round(25 / 180 * 100, 1))
        self.assertAlmostEqual(sum(breakdown.values()), 100.0, delta=0.2)

    def test_per_core_frequency_and_temperature_are_read_from_sysfs(self):
        root = Path(self.temp.name)
        cpu = root / "devices/system/cpu/cpu0"
        (cpu / "cpufreq").mkdir(parents=True)
        (cpu / "cpufreq/scaling_cur_freq").write_text("800000\n", encoding="ascii")
        (cpu / "topology").mkdir()
        (cpu / "topology/core_id").write_text("2\n", encoding="ascii")
        hwmon = root / "class/hwmon/hwmon0"
        hwmon.mkdir(parents=True)
        (hwmon / "name").write_text("coretemp\n", encoding="ascii")
        (hwmon / "temp2_label").write_text("Core 2\n", encoding="ascii")
        (hwmon / "temp2_input").write_text("42000\n", encoding="ascii")
        collector = agent.HostCollector()
        collector._sys = root

        with patch("agent.os.cpu_count", return_value=1):
            self.assertEqual(collector._cpu_frequencies(), {0: 800.0})
            self.assertEqual(collector._cpu_core_temperatures(), {0: 42.0})

    def test_vm_counters_convert_swap_pages_to_bytes_and_keep_oom_total(self):
        root = Path(self.temp.name) / "proc"
        root.mkdir()
        (root / "vmstat").write_text("pswpin 2\npswpout 3\noom_kill 4\n", encoding="ascii")
        collector = agent.HostCollector()
        collector._proc = root

        with patch("agent.os.sysconf", return_value=4096):
            self.assertEqual(collector._vm_counters(), {
                "swap_in_bytes_total": 8192,
                "swap_out_bytes_total": 12288,
                "oom_kill_total": 4,
            })

    def test_pmon_process_utilization_parses_supported_values_and_ignores_unknowns(self):
        output = """# gpu        pid  type    sm   mem   enc   dec   command
0 1234 C 42 17 - - llama-server
2 2345 C - - - - python
3 3456 C 101 4 - - invalid-value
- - - - - - -
"""

        self.assertEqual(agent.HostCollector._parse_gpu_process_utilization(output), {
            (0, 1234): 42.0,
        })

    def test_gpu_processes_attach_sampled_sm_utilization_by_uuid_and_pid(self):
        root = Path(self.temp.name) / "proc"
        process = root / "1234"
        process.mkdir(parents=True)
        boot = root / "sys/kernel/random"
        boot.mkdir(parents=True)
        (boot / "boot_id").write_text("boot-fixture\n", encoding="ascii")
        (root / "uptime").write_text("1000.0 0.0\n", encoding="ascii")
        (process / "stat").write_text("1234 (llama-server) " + " ".join(["0"] * 19 + ["500"]) + "\n", encoding="ascii")
        (process / "cgroup").write_text("0::/system.slice/ai-llama-server.service\n", encoding="ascii")

        collector = agent.HostCollector()
        collector._proc = root
        query_output = "GPU-fixture, 0000:01:00.0, 1234, /usr/bin/llama-server, 4096\n"
        pmon_output = "# gpu pid type sm mem enc dec command\n0 1234 C 42 17 - - llama-server\n"
        with patch.object(collector, "_run", side_effect=[query_output, pmon_output]) as run, \
             patch.object(collector, "gpus", return_value=[{"index": 0, "uuid": "GPU-fixture"}]), \
             patch("agent.time.time", return_value=1_700_000_000.0), \
             patch("agent.os.sysconf", return_value=100):
            rows = collector.gpu_processes()

        self.assertEqual(rows[0]["gpu_utilization_percent"], 42.0)
        self.assertEqual(run.call_args_list[1].args[0], [agent.NVIDIA_SMI, "pmon", "-c", "1", "-s", "u"])

    def test_gpu_processes_keep_inventory_when_pmon_is_unavailable(self):
        root = Path(self.temp.name) / "proc"
        boot = root / "sys/kernel/random"
        boot.mkdir(parents=True)
        (boot / "boot_id").write_text("boot-fixture\n", encoding="ascii")
        (root / "uptime").write_text("1000.0 0.0\n", encoding="ascii")
        collector = agent.HostCollector()
        collector._proc = root
        query_output = "GPU-fixture, 0000:01:00.0, 1234, /usr/bin/llama-server, 4096\n"
        with patch.object(collector, "_run", side_effect=[query_output, agent.AgentUnavailable("unavailable")]), \
             patch.object(collector, "gpus", return_value=[{"index": 0, "uuid": "GPU-fixture"}]):
            rows = collector.gpu_processes()

        self.assertEqual(len(rows), 1)
        self.assertIsNone(rows[0]["gpu_utilization_percent"])

    def test_cpu_temperature_uses_package_specific_fallback_and_rejects_bad_values(self):
        root = Path(self.temp.name)
        hwmon = root / "class/hwmon/hwmon0"
        hwmon.mkdir(parents=True)
        (hwmon / "name").write_text("coretemp\n", encoding="ascii")
        (hwmon / "temp1_label").write_text("Package id 0\n", encoding="ascii")
        (hwmon / "temp1_input").write_text("999999\n", encoding="ascii")
        for index, (label, value) in enumerate((("acpitz", "39000"), ("x86_pkg_temp", "33000"))):
            zone = root / f"class/thermal/thermal_zone{index}"
            zone.mkdir(parents=True)
            (zone / "type").write_text(label + "\n", encoding="ascii")
            (zone / "temp").write_text(value + "\n", encoding="ascii")

        collector = agent.HostCollector()
        collector._sys = root
        self.assertEqual(collector._cpu_temperature(), 33.0)

    def test_network_interfaces_expose_read_only_addresses_link_and_counters(self):
        root = Path(self.temp.name)
        proc_net = root / "proc/net"
        proc_net.mkdir(parents=True)
        (proc_net / "dev").write_text(
            "Inter-| Receive | Transmit\n face |bytes packets errs drop fifo frame compressed multicast|bytes packets errs drop fifo colls carrier compressed\n"
            "  eth0: 100 2 3 4 0 0 0 0 200 3 4 5 0 0 0 0\n"
            " veth0: 300 4 0 1 0 0 0 0 400 5 0 2 0 0 0 0\n"
            "    lo: 10 1 0 0 0 0 0 0 10 1 0 0 0 0 0 0\n",
            encoding="ascii",
        )
        (proc_net / "if_inet6").write_text(
            "20010db8000000000000000000000001 02 40 00 00 eth0\n",
            encoding="ascii",
        )
        (proc_net / "route").write_text(
            "Iface\tDestination\tGateway\tFlags\tRefCnt\tUse\tMetric\tMask\n"
            "eth0\t0001A8C0\t00000000\t0001\t0\t0\t0\t00FFFFFF\n"
            "veth0\t000011AC\t00000000\t0001\t0\t0\t0\t0000FFFF\n",
            encoding="ascii",
        )
        (proc_net / "fib_trie").write_text(
            "Main:\n  +-- 192.168.1.0/24\n"
            "Local:\n  +-- 172.17.0.0/16\n"
            "     |-- 172.17.0.1\n        /32 host LOCAL\n"
            "  +-- 192.168.1.0/24\n"
            "     |-- 192.0.2.62\n        /32 host LOCAL\n",
            encoding="ascii",
        )
        net = root / "sys/class/net/eth0"
        net.mkdir(parents=True)
        (net / "device").mkdir()
        for field, value in (("operstate", "up\n"), ("carrier", "1\n"), ("speed", "1000\n")):
            (net / field).write_text(value, encoding="ascii")
        virtual = root / "sys/class/net/veth0"
        virtual.mkdir()
        (virtual / "operstate").write_text("up\n", encoding="ascii")
        (virtual / "carrier").write_text("1\n", encoding="ascii")
        (virtual / "speed").write_text("10000\n", encoding="ascii")
        collector = agent.HostCollector()
        collector._proc = root / "proc"
        collector._sys = root / "sys"
        interfaces = collector._network_interfaces()

        self.assertEqual(len(interfaces), 2)
        eth0 = next(row for row in interfaces if row["name"] == "eth0")
        veth0 = next(row for row in interfaces if row["name"] == "veth0")
        self.assertEqual(eth0["addresses"], ["192.0.2.62", "2001:db8::1"])
        self.assertEqual(veth0["addresses"], ["172.17.0.1"])
        self.assertEqual(eth0["oper_state"], "up")
        self.assertIs(eth0["carrier"], True)
        self.assertEqual(eth0["speed_mbps"], 1000)
        self.assertEqual(eth0["rx_errors_total"], 3)
        self.assertEqual(eth0["tx_dropped_total"], 5)
        self.assertIsNone(veth0["speed_mbps"])

    def test_ambiguous_ipv4_route_mapping_is_not_attributed_to_an_interface(self):
        proc_net = Path(self.temp.name) / "proc/net"
        proc_net.mkdir(parents=True)
        (proc_net / "fib_trie").write_text(
            "Local:\n  +-- 192.168.1.0/24\n"
            "     |-- 192.0.2.62\n        /32 host LOCAL\n",
            encoding="ascii",
        )
        (proc_net / "route").write_text(
            "Iface\tDestination\tGateway\tFlags\tRefCnt\tUse\tMetric\tMask\n"
            "eth0\t0001A8C0\t00000000\t0001\t0\t0\t0\t00FFFFFF\n"
            "eth1\t0001A8C0\t00000000\t0001\t0\t0\t0\t00FFFFFF\n",
            encoding="ascii",
        )
        collector = agent.HostCollector()
        collector._proc = Path(self.temp.name) / "proc"

        self.assertEqual(collector._ipv4_addresses_by_interface(), {})

    def test_read_only_routes_return_expected_envelopes(self):
        for path, key in (
            ("/v1/health", "status"),
            ("/v1/system", "hostname"),
            ("/v1/gpus", "index"),
            ("/v1/gpu-processes", "pid"),
            ("/v1/services", "unit"),
            ("/v1/container-cgroups", "container_id"),
            ("/v1/storage-sizes", "entries"),
            ("/v1/journal/events?limit=2", "entries"),
            ("/v1/kernel-events?limit=2", "entries"),
            ("/v1/model-request-events?limit=2", "entries"),
        ):
            with self.subTest(path=path):
                status, payload = request(self.socket_path, "GET", path)
                self.assertEqual(status, 200)
                self.assertTrue(payload["success"])
                if path == "/v1/health":
                    self.assertEqual(payload["data"][key], "healthy")
                elif isinstance(payload["data"], list):
                    self.assertIn(key, payload["data"][0])
                else:
                    self.assertIn(key, payload["data"])

    def test_unknown_routes_and_query_parameters_are_rejected(self):
        self.assertEqual(request(self.socket_path, "GET", "/v1/system?path=/etc/passwd")[0], 404)
        self.assertEqual(request(self.socket_path, "GET", "/v1/storage-sizes?path=/etc/passwd")[0], 404)
        self.assertEqual(request(self.socket_path, "GET", "/v1/read-file?path=/etc/passwd")[0], 404)
        self.assertEqual(request(self.socket_path, "GET", "/v1/logs?path=/var/log/auth.log")[0], 404)
        self.assertEqual(request(self.socket_path, "GET", "/v1/exec")[0], 404)
        self.assertEqual(request(self.socket_path, "POST", "/v1/system")[0], 405)
        self.assertEqual(request(self.socket_path, "DELETE", "/v1/gpus")[0], 405)
        self.assertEqual(request(self.socket_path, "GET", "/v1/journal/events?limit=999")[0], 400)
        self.assertEqual(request(self.socket_path, "GET", "/v1/journal/events?cursor=unsafe%2Fvalue")[0], 400)
        self.assertEqual(request(self.socket_path, "GET", "/v1/kernel-events?limit=999")[0], 400)
        self.assertEqual(request(self.socket_path, "GET", "/v1/kernel-events?cursor=unsafe%2Fvalue")[0], 400)
        self.assertEqual(request(self.socket_path, "GET", "/v1/model-request-events?limit=999")[0], 400)
        self.assertEqual(request(self.socket_path, "GET", "/v1/model-request-events?cursor=unsafe%2Fvalue")[0], 400)

    def test_storage_sizes_are_fixed_bounded_and_do_not_return_paths(self):
        model_store = Path(self.temp.name) / "model-store"
        journals = Path(self.temp.name) / "journals"
        model_store.mkdir()
        journals.mkdir()
        collector = agent.HostCollector()
        with patch.object(agent, "STORAGE_SIZE_SOURCES", (("model_store", str(model_store)), ("system_journal", str(journals)))), \
             patch.object(collector, "_run", side_effect=[f"123456\t{model_store}\n", f"654321\t{journals}\n"]) as run:
            result = collector.storage_sizes()

        self.assertEqual([row["size_bytes"] for row in result["entries"]], [123456, 654321])
        self.assertTrue(all(row["available"] for row in result["entries"]))
        self.assertNotIn(str(model_store), json.dumps(result))
        self.assertEqual(run.call_args_list[0].args[0][-1], str(model_store))
        self.assertIn("--one-file-system", run.call_args_list[0].args[0])
        self.assertEqual(run.call_args_list[0].kwargs["timeout"], 120.0)

    def test_storage_sizes_preserve_unavailable_and_timeout_as_null(self):
        model_store = Path(self.temp.name) / "model-store"
        journals = Path(self.temp.name) / "journals"
        model_store.mkdir()
        journals.mkdir()
        collector = agent.HostCollector()
        with patch.object(agent, "STORAGE_SIZE_SOURCES", (("model_store", str(model_store)), ("system_journal", str(journals)))), \
             patch.object(collector, "_run", side_effect=subprocess.TimeoutExpired("du", 120)):
            result = collector.storage_sizes()

        self.assertEqual([row["size_bytes"] for row in result["entries"]], [None, None])
        self.assertEqual([row["reason_code"] for row in result["entries"]], ["scan_timeout", "scan_timeout"])

    def test_kernel_event_parser_returns_only_normalized_xid_and_aer_metadata(self):
        xid = agent.HostCollector._normalize_kernel_event(
            "NVRM: Xid (PCI:0000:03:00): 79, GPU has fallen off the bus, pid=42, name=private"
        )
        aer = agent.HostCollector._normalize_kernel_event(
            "0000:00:1c.0: PCIe Bus Error: severity=Uncorrectable (Fatal), type=Transaction Layer"
        )
        oom = agent.HostCollector._normalize_kernel_event(
            "Out of memory: Killed process 1234 (llama-server) total-vm=123456 secret=private"
        )
        self.assertEqual(xid, {"event_code": "nvidia.xid.79@0000:03:00", "severity": "error", "priority": 3})
        self.assertEqual(aer, {"event_code": "pcie.aer.fatal@0000:00:1c.0", "severity": "critical", "priority": 2})
        self.assertEqual(oom, {"event_code": "kernel.oom_kill", "severity": "critical", "priority": 2})
        self.assertIsNone(agent.HostCollector._normalize_kernel_event("unrelated private text"))

    def test_kernel_journal_query_omits_raw_messages_and_advances_cursor(self):
        now = "1797091872000000"
        rows = [
            {"__CURSOR": "cursor-1", "__REALTIME_TIMESTAMP": now, "MESSAGE": "NVRM: Xid (PCI:0000:03:00): 31, private data"},
            {"__CURSOR": "cursor-2", "__REALTIME_TIMESTAMP": now, "MESSAGE": "Out of memory: Killed process 1234 (llama-server) secret=hidden"},
            {"__CURSOR": "cursor-3", "__REALTIME_TIMESTAMP": now, "MESSAGE": "unrelated secret=hidden"},
        ]
        result = SimpleNamespace(returncode=0, stdout="\n".join(json.dumps(row) for row in rows), stderr="")
        with patch("agent.subprocess.run", return_value=result) as run:
            data = agent.HostCollector().kernel_events(None, 10)
        command = run.call_args.args[0]
        self.assertIn("-k", command)
        self.assertNotIn("--kernel", command)
        self.assertEqual(data["next_cursor"], "cursor-3")
        self.assertEqual(len(data["entries"]), 2)
        self.assertEqual(data["entries"][0]["event_code"], "nvidia.xid.31@0000:03:00")
        self.assertEqual(data["entries"][1]["event_code"], "kernel.oom_kill")
        self.assertNotIn("MESSAGE", data["entries"][0])
        self.assertNotIn("MESSAGE", data["entries"][1])
        self.assertNotIn("llama-server", json.dumps(data))
        self.assertNotIn("secret=hidden", json.dumps(data))

    def test_model_request_journal_returns_only_validated_event_metadata(self):
        event = {
            "request_id": "5f085359-3976-47c2-9576-a340e94942f6",
            "event": "finished", "started_at": "2026-12-12T18:14:30.000000+00:00", "model_id": "qwen4-original", "endpoint": "chat_completions",
            "client_source": "unknown", "timing_scope": "from_body_received", "http_status": 200,
            "backend_first_output_ms": 431, "gateway_first_output_ms": 982,
            "queue_wait_ms": 287, "duration_ms": 1200, "result": "completed", "error_code": None,
            "prompt_tokens": 42, "completion_tokens": 9, "reasoning_tokens": 2, "cached_prompt_tokens": 7,
            "token_usage_source": "upstream_sse", "decode_window_ms": 765,
            "llama_slot_id": 0, "slot_assignment_basis": "model_profile_parallel_1",
            "prompt": "secret prompt must never escape",
        }
        legacy_event = {**event, "request_id": "5f085359-3976-47c2-9576-a340e94942f8", "timing_scope": "after_gpu_lease"}
        codex_event = {**event, "request_id": "5f085359-3976-47c2-9576-a340e94942f8", "client_source": "codex", "client_source_basis": "reported_user_agent"}
        cuda_oom_event = {
            **event, "request_id": "5f085359-3976-47c2-9576-a340e94942f9", "http_status": 500,
            "result": "error", "error_code": "cuda_oom", "prompt": "secret payload must not persist",
        }
        for field in ("prompt_tokens", "completion_tokens", "reasoning_tokens", "cached_prompt_tokens", "token_usage_source", "decode_window_ms"):
            cuda_oom_event.pop(field, None)
        invalid_queue_event = {**event, "request_id": "5f085359-3976-47c2-9576-a340e94942f7", "queue_wait_ms": True}
        invalid_gateway_time = {**event, "request_id": "5f085359-3976-47c2-9576-a340e94942fa", "gateway_first_output_ms": True}
        invalid_usage_event = {**event, "request_id": "5f085359-3976-47c2-9576-a340e94942f9", "prompt_tokens": True, "completion_tokens": "9"}
        rows = [
            {"__CURSOR": "cursor-1", "__REALTIME_TIMESTAMP": "1797091872000000", "MESSAGE": "ordinary service message"},
            {"__CURSOR": "cursor-2", "__REALTIME_TIMESTAMP": "1797091873000000", "MESSAGE": "AI_GATE_REQUEST_EVENT "+json.dumps(event)},
            {"__CURSOR": "cursor-3", "__REALTIME_TIMESTAMP": "1797091873500000", "MESSAGE": "AI_GATE_REQUEST_EVENT "+json.dumps(legacy_event)},
            {"__CURSOR": "cursor-4", "__REALTIME_TIMESTAMP": "1797091873700000", "MESSAGE": "AI_GATE_REQUEST_EVENT "+json.dumps(codex_event)},
            {"__CURSOR": "cursor-5", "__REALTIME_TIMESTAMP": "1797091873800000", "MESSAGE": "AI_GATE_REQUEST_EVENT "+json.dumps(cuda_oom_event)},
            {"__CURSOR": "cursor-6", "__REALTIME_TIMESTAMP": "1797091874000000", "MESSAGE": "AI_GATE_REQUEST_EVENT {bad-json"},
            {"__CURSOR": "cursor-7", "__REALTIME_TIMESTAMP": "1797091875000000", "MESSAGE": "AI_GATE_REQUEST_EVENT "+json.dumps(invalid_queue_event)},
            {"__CURSOR": "cursor-8", "__REALTIME_TIMESTAMP": "1797091876000000", "MESSAGE": "AI_GATE_REQUEST_EVENT "+json.dumps(invalid_usage_event)},
            {"__CURSOR": "cursor-9", "__REALTIME_TIMESTAMP": "1797091877000000", "MESSAGE": "AI_GATE_REQUEST_EVENT "+json.dumps(invalid_gateway_time)},
        ]
        result = SimpleNamespace(returncode=0, stdout="\n".join(json.dumps(row) for row in rows), stderr="")
        with patch("agent.subprocess.run", return_value=result) as run:
            data = agent.HostCollector().model_request_events(None, 10)
        command = run.call_args.args[0]
        self.assertIn("--unit=ai-gpu-resource-gate.service", command)
        self.assertIn("MESSAGE", next(arg for arg in command if arg.startswith("--output-fields=")))
        self.assertEqual(data["next_cursor"], "cursor-9")
        self.assertEqual(len(data["entries"]), 5)
        self.assertEqual(data["entries"][0]["backend_first_output_ms"], 431)
        self.assertEqual(data["entries"][0]["gateway_first_output_ms"], 982)
        self.assertEqual(data["entries"][0]["queue_wait_ms"], 287)
        self.assertEqual(data["entries"][0]["prompt_tokens"], 42)
        self.assertEqual(data["entries"][0]["completion_tokens"], 9)
        self.assertEqual(data["entries"][0]["reasoning_tokens"], 2)
        self.assertEqual(data["entries"][0]["cached_prompt_tokens"], 7)
        self.assertEqual(data["entries"][0]["token_usage_source"], "upstream_sse")
        self.assertEqual(data["entries"][0]["decode_window_ms"], 765)
        self.assertEqual(data["entries"][0]["llama_slot_id"], 0)
        self.assertEqual(data["entries"][0]["slot_assignment_basis"], "model_profile_parallel_1")
        self.assertEqual(data["entries"][0]["client_source"], "unknown")
        self.assertEqual(data["entries"][0]["client_source_basis"], "unknown")
        self.assertEqual(data["entries"][1]["client_source"], "unknown")
        self.assertEqual(data["entries"][2]["client_source"], "codex")
        self.assertEqual(data["entries"][2]["client_source_basis"], "reported_user_agent")
        self.assertEqual(data["entries"][2]["prompt_tokens"], 42)
        self.assertEqual(data["entries"][2]["completion_tokens"], 9)
        self.assertEqual(data["entries"][3]["error_code"], "cuda_oom")
        self.assertNotIn("secret payload", json.dumps(data))
        self.assertNotIn("prompt_tokens", data["entries"][3])
        self.assertNotIn("completion_tokens", data["entries"][3])
        self.assertNotIn("reasoning_tokens", data["entries"][3])
        self.assertNotIn("5f085359-3976-47c2-9576-a340e94942fa", json.dumps(data))
        self.assertNotIn("prompt", data["entries"][0])
        self.assertNotIn("secret prompt", json.dumps(data))

    def test_malformed_http_request_is_logged_without_leaking_or_raising(self):
        handler = object.__new__(agent.AgentRequestHandler)
        handler.server = SimpleNamespace(agent_server=SimpleNamespace(allowed_uid=82))
        with patch.object(handler, "_peer_uid", return_value=82), patch("agent.sys.stderr", new_callable=io.StringIO) as stderr:
            handler.log_request(400, 0)
        self.assertIn("route=unmatched status=400", stderr.getvalue())

    def test_mutations_are_rejected(self):
        status, payload = request(self.socket_path, "POST", "/v1/services/stop")
        self.assertEqual(status, 405)
        self.assertEqual(payload["error"], "read-only endpoint")

    def test_service_snapshot_includes_read_only_process_and_resource_counters(self):
        output = "\n".join((
            "Description=fixture service", "LoadState=loaded", "ActiveState=active", "SubState=running",
            "UnitFileState=enabled", "NRestarts=2", "MainPID=4321", "MemoryCurrent=1048576",
            "CPUUsageNSec=3000000000", "ActiveEnterTimestamp=Sat 2026-12-12 10:11:12 UTC",
        ))
        with patch.object(agent.HostCollector, "_run", return_value=output):
            rows = agent.HostCollector.services()
        self.assertEqual(len(rows), len(agent.SERVICES))
        self.assertEqual({row["unit"] for row in rows}, {unit for _, _, unit in agent.SERVICES})
        self.assertTrue({
            "ai-audio-api.service", "ai-embedding-api.service", "ai-laravel-demo.service", "mariadb.service",
        }.issubset({row["unit"] for row in rows}))
        self.assertEqual(rows[0]["main_pid"], 4321)
        self.assertEqual(rows[0]["memory_current_bytes"], 1048576)
        self.assertEqual(rows[0]["cpu_usage_nsec"], 3000000000)
        self.assertEqual(rows[0]["restart_count"], 2)
        self.assertEqual(rows[0]["unit_file_state"], "enabled")
        self.assertEqual(rows[0]["active_since"], "2026-12-12T10:11:12+00:00")
        self.assertEqual(agent.parse_number("9007199254740993"), 9007199254740993)

    def test_container_cgroup_reader_uses_only_exact_scope_names_and_aggregates_counters(self):
        host = agent.HostCollector()
        host._cgroup_root = Path(self.temp.name)
        container_id = "a" * 64
        scope = Path(self.temp.name) / f"docker-{container_id}.scope"
        scope.mkdir()
        values = {
            "memory.current": "4096\n", "memory.max": "max\n", "pids.current": "3\n", "pids.max": "max\n",
            "cgroup.events": "populated 1\nfrozen 0\n",
            "cpu.stat": "usage_usec 9007199254740993\nuser_usec 9007199254740000\nsystem_usec 993\nnr_periods 10\nnr_throttled 2\nthrottled_usec 30\n",
            "io.stat": "8:0 rbytes=100 wbytes=200 rios=3 wios=4 dbytes=0 dios=0\n252:0 rbytes=5 wbytes=7 rios=1 wios=2\n",
        }
        for name, value in values.items():
            (scope / name).write_text(value, encoding="ascii")
        (Path(self.temp.name) / "docker-not-a-container.scope").mkdir()

        rows = host.container_cgroups()
        self.assertEqual(len(rows), 1)
        row = rows[0]
        self.assertEqual(row["container_id"], container_id)
        self.assertTrue(row["scope_populated"])
        self.assertEqual(row["memory_current_bytes"], 4096)
        self.assertIsNone(row["memory_limit_bytes"])
        self.assertEqual(row["cpu_usage_usec"], 9007199254740993)
        self.assertEqual(row["io_read_bytes_total"], 105)
        self.assertEqual(row["io_written_bytes_total"], 207)
        self.assertEqual(row["io_read_operations_total"], 4)
        self.assertEqual(row["io_write_operations_total"], 6)

    def test_container_cgroup_reader_merges_only_helper_allowlisted_fields(self):
        container_id = "d" * 64
        helper_path = str(Path(self.temp.name) / "docker-metadata.sock")

        class FakeMetadataCollector:
            def collect(self):
                return [{
                    "container_id": container_id, "docker_metadata_available": True,
                    "name": "ai-control-center-worker-1", "image": "ai-control-center-php:local",
                    "state": "running", "health": "healthy", "restart_count": 1,
                    "started_at": "2026-12-13T10:00:00+00:00", "network_rx_bytes_total": 100,
                    "network_tx_bytes_total": 200,
                }]

        server = docker_helper.MetadataServer(helper_path, FakeMetadataCollector(), None)
        thread = threading.Thread(target=server.serve_forever, daemon=True)
        thread.start()
        host = agent.HostCollector()
        host._cgroup_root = Path(self.temp.name) / "cgroups"
        host._cgroup_root.mkdir()
        try:
            with patch.object(agent, "DOCKER_METADATA_SOCKET", helper_path):
                rows = host.container_cgroups()
            self.assertEqual(1, len(rows))
            self.assertIsNone(rows[0]["scope_populated"])
            self.assertIsNone(rows[0]["memory_current_bytes"])
            self.assertEqual("ai-control-center-worker-1", rows[0]["docker_name"])
            self.assertEqual("healthy", rows[0]["docker_health"])
            self.assertEqual(100, rows[0]["network_rx_bytes_total"])
            self.assertNotIn("labels", rows[0])
            self.assertNotIn("environment", rows[0])
        finally:
            server.shutdown()
            server.server_close()
            thread.join(timeout=2)

    def test_block_device_reader_exposes_cumulative_read_and_write_service_time(self):
        host = agent.HostCollector()
        (Path(self.temp.name) / "class/block/nvme0n1").mkdir(parents=True)
        (Path(self.temp.name) / "class/block/nvme0n1/stat").write_text(
            "12 3 400 56 7 2 800 90 0 101 202\n", encoding="ascii"
        )
        host._sys = Path(self.temp.name)

        rows = host._block_devices()

        self.assertEqual(len(rows), 1)
        self.assertEqual(rows[0]["read_operations_total"], 12)
        self.assertEqual(rows[0]["read_time_ms_total"], 56)
        self.assertEqual(rows[0]["write_operations_total"], 7)
        self.assertEqual(rows[0]["write_time_ms_total"], 90)

    def test_journal_reader_returns_only_allowlisted_warning_metadata_and_never_message_text(self):
        host = agent.HostCollector()
        cursor = "s=abc;i=1;b=def;m=2;t=3;x=4"
        payloads = [
            {"__CURSOR": cursor, "__REALTIME_TIMESTAMP": "1797086774516490", "PRIORITY": "3",
             "UNIT": "ai-llama-server.service", "MESSAGE_ID": "0123456789abcdef0123456789abcdef",
             "MESSAGE": "Authorization: Bearer secret-user-prompt"},
            {"__CURSOR": cursor+";i=2", "__REALTIME_TIMESTAMP": "1797086774516491", "PRIORITY": "6",
             "UNIT": "ai-llama-server.service", "MESSAGE": "ordinary info"},
        ]
        completed = type("Completed", (), {
            "returncode": 0,
            "stdout": "\n".join(json.dumps(item) for item in payloads),
        })()
        with patch.object(agent.subprocess, "run", return_value=completed) as run:
            result = host.journal_events(None, 100)
        self.assertEqual(result["next_cursor"], cursor+";i=2")
        self.assertEqual(len(result["entries"]), 1)
        self.assertEqual(result["entries"][0]["unit"], "ai-llama-server.service")
        self.assertEqual(result["entries"][0]["priority"], 3)
        self.assertNotIn("MESSAGE", result["entries"][0])
        self.assertNotIn("secret-user-prompt", json.dumps(result))
        command = run.call_args.args[0]
        self.assertTrue(any(argument.startswith("--output-fields=") for argument in command))
        output_fields = next(argument for argument in command if argument.startswith("--output-fields=")).split("=", 1)[1].split(",")
        self.assertNotIn("MESSAGE", output_fields)
        self.assertIn("MESSAGE_ID", output_fields)
        self.assertNotIn("--all", command)
        unit_args = [command[index + 1] for index, value in enumerate(command[:-1]) if value == "--unit"]
        self.assertEqual(set(unit_args), agent.JOURNAL_UNITS)

    def test_journal_cursor_reads_oldest_next_page_without_skipping_bursts(self):
        cursor = "s=abc;i=1;b=def;m=2;t=3;x=4"
        completed = type("Completed", (), {"returncode": 0, "stdout": ""})()
        with patch.object(agent.subprocess, "run", return_value=completed) as run:
            agent.HostCollector().journal_events(cursor, 100)
        command = run.call_args.args[0]
        self.assertIn("--after-cursor=" + cursor, command)
        self.assertIn("--lines=+100", command)

    def test_journal_reader_merges_only_normalized_docker_events(self):
        normalized = [{
            "cursor": "docker_" + "a" * 64,
            "observed_at": "2026-12-15T12:00:00+00:00",
            "unit": "docker:ai-control-center-backend-1",
            "priority": 3,
            "event_code": "container.error",
            "message_id": None,
            "errno": None,
        }]
        completed = type("Completed", (), {"returncode": 0, "stdout": ""})()
        collector = agent.HostCollector()
        with patch.object(agent.subprocess, "run", return_value=completed), \
             patch.object(collector, "_docker_log_events", return_value=normalized):
            result = collector.journal_events(None, 100)
        self.assertEqual(normalized, result["entries"])
        self.assertIsNone(result["next_cursor"])
        self.assertNotIn("MESSAGE", json.dumps(result))

    def test_rate_limit_is_enforced(self):
        self.server.rate_limiter.limit = 1
        self.assertEqual(request(self.socket_path, "GET", "/v1/health")[0], 200)
        self.assertEqual(request(self.socket_path, "GET", "/v1/health")[0], 429)

    def test_unexpected_peer_uid_is_rejected(self):
        if not hasattr(socket, "SO_PEERCRED"):
            self.skipTest("SO_PEERCRED is a Linux-only Unix-socket feature")
        self.server.allowed_uid = os.getuid() + 1
        self.assertEqual(request(self.socket_path, "GET", "/v1/health")[0], 403)

    def test_only_socket_paths_can_be_replaced(self):
        path = str(Path(self.temp.name) / "regular-file")
        Path(path).write_text("keep")
        with self.assertRaises(RuntimeError):
            agent.AgentHTTPServer(path, FakeCollector(), os.getuid())
        self.assertEqual(Path(path).read_text(), "keep")

    def test_disk_usage_uses_filesystem_block_size_and_reports_reserved_free_space(self):
        stat = type("Stat", (), {"f_blocks": 100, "f_frsize": 4096, "f_bavail": 10, "f_bfree": 20,
                                  "f_files": 1000, "f_ffree": 400, "f_favail": 350})()
        with patch("agent.os.statvfs", return_value=stat):
            disk = agent.HostCollector._disk("/")
        self.assertEqual(disk["total"], 409_600)
        self.assertEqual(disk["used"], 327_680)
        self.assertEqual(disk["free"], 40_960)
        self.assertEqual(disk["usage_percent"], 80.0)
        self.assertEqual(disk["reserved_bytes"], 40_960)
        self.assertEqual(disk["inodes_used"], 600)
        self.assertEqual(disk["inodes_available"], 350)

    def test_filesystem_inventory_includes_only_local_block_filesystems_and_inode_counts(self):
        proc = Path(self.temp.name)
        (proc / "mounts").write_text(
            "/dev/mapper/ubuntu-root / ext4 rw 0 0\n"
            "/dev/nvme0n1p2 /srv/ai ext4 rw 0 0\n"
            "tmpfs /run tmpfs rw 0 0\n"
            "server:/share /mnt/network nfs rw 0 0\n"
        )
        collector = agent.HostCollector()
        collector._proc = proc
        stat = type("Stat", (), {"f_blocks": 100, "f_frsize": 4096, "f_bavail": 10, "f_bfree": 20,
                                  "f_files": 1000, "f_ffree": 400, "f_favail": 350})()
        with patch("agent.os.statvfs", return_value=stat) as statvfs:
            filesystems = collector._mounted_filesystems()
        self.assertEqual([row["mount_point"] for row in filesystems], ["/", "/srv/ai"])
        self.assertEqual(filesystems[0]["filesystem_type"], "ext4")
        self.assertEqual(filesystems[0]["inodes_used"], 600)
        self.assertEqual(filesystems[0]["inodes_available"], 350)
        self.assertEqual(statvfs.call_count, 2)

    def test_gpu_inventory_is_cached_for_concurrent_reads(self):
        values = ["0", "P104-100", "GPU-cache", "00000000:01:00.0", "580", "6.1", "86.04", "35", "N/A", "40", "180", "8192", "1024", "7168", "5", "1", "P8", "45", "1000", "5000", "1", "1", "1", "1", "Not Active"]
        with patch.object(agent.HostCollector, "_run", return_value=",".join(values)) as command:
            collector = agent.HostCollector()
            self.assertEqual(collector.gpus()[0]["uuid"], "GPU-cache")
            self.assertEqual(collector.gpus()[0]["uuid"], "GPU-cache")
        command.assert_called_once()


if __name__ == "__main__":
    unittest.main()
