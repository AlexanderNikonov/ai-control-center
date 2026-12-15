#!/usr/bin/env python3
"""Create/update the private install .env without evaluating shell content."""

from __future__ import annotations

import argparse
import base64
import ipaddress
import os
import secrets
import subprocess
import tempfile
from pathlib import Path
from urllib.parse import urlsplit


def read_values(path: Path) -> dict[str, str]:
    values: dict[str, str] = {}
    if path.exists():
        for line in path.read_text(encoding="utf-8").splitlines():
            key, separator, value = line.partition("=")
            if separator and key and not key.startswith("#"):
                values[key] = value
    return values


def main() -> None:
    parser = argparse.ArgumentParser()
    parser.add_argument("--project-dir", type=Path, required=True)
    parser.add_argument("--bind-ip", required=True)
    parser.add_argument("--port", type=int, required=True)
    parser.add_argument("--llama-url", required=True)
    args = parser.parse_args()
    if not 1024 <= args.port <= 65535:
        raise SystemExit("Port must be between 1024 and 65535.")
    try:
        bind_ip = ipaddress.IPv4Address(args.bind_ip)
    except ipaddress.AddressValueError as error:
        raise SystemExit("Panel bind address must be an IPv4 address.") from error
    if not bind_ip.is_loopback:
        assigned = subprocess.run(
            ["ip", "-o", "-4", "addr", "show"], check=True, capture_output=True, text=True
        ).stdout
        if not any(line.split()[3].split("/")[0] == str(bind_ip) for line in assigned.splitlines() if len(line.split()) > 3):
            raise SystemExit("Panel bind address must be assigned to this server.")
    try:
        llama_url = urlsplit(args.llama_url)
        valid_llama_url = (
            llama_url.scheme in {"http", "https"} and bool(llama_url.hostname)
            and llama_url.username is None and llama_url.password is None
            and llama_url.path in {"", "/"} and not llama_url.query and not llama_url.fragment
        )
    except ValueError:
        valid_llama_url = False
    if not valid_llama_url:
        raise SystemExit("LLAMA_ROUTER_URL must be a base HTTP(S) URL without credentials or a path.")

    project_dir = args.project_dir.resolve()
    env_path = project_dir / ".env"
    if env_path.is_symlink():
        raise SystemExit("Refusing to replace a symlinked .env.")
    template = project_dir / ".env.example"
    current = read_values(env_path)
    defaults = read_values(template)
    values = {**defaults, **current}
    values.update(
        {
            "CONTROL_CENTER_BIND_IP": str(bind_ip),
            "CONTROL_CENTER_PORT": str(args.port),
            "APP_URL": f"http://{bind_ip}:{args.port}",
            "LLAMA_ROUTER_URL": args.llama_url.rstrip("/"),
        }
    )
    values["APP_KEY"] = values.get("APP_KEY") or (
        "base64:" + base64.b64encode(secrets.token_bytes(32)).decode("ascii")
    )
    for key in ("DB_PASSWORD", "TELEMETRY_DB_PASSWORD", "MYSQL_ROOT_PASSWORD"):
        values[key] = values.get(key) or secrets.token_hex(32)

    lines = [f"{key}={value}" for key, value in values.items()]
    fd, temporary = tempfile.mkstemp(prefix=".env.install.", dir=project_dir, text=True)
    try:
        with os.fdopen(fd, "w", encoding="utf-8") as stream:
            stream.write("\n".join(lines) + "\n")
            stream.flush()
            os.fsync(stream.fileno())
        os.chmod(temporary, 0o600)
        os.replace(temporary, env_path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)
    print("Created protected .env; application and database secrets were not displayed.")


if __name__ == "__main__":
    main()
