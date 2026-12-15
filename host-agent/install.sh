#!/usr/bin/env bash
set -euo pipefail

project_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
env_file="$project_dir/.env"
cd "$project_dir"

command -v sudo >/dev/null
sudo -n true
test -r "$project_dir/host-agent/agent.py"
test -r "$project_dir/host-agent/ai-control-center-host-agent.service"
test -r "$project_dir/host-agent/docker_metadata_helper.py"
test -r "$project_dir/host-agent/ai-control-center-docker-metadata.service"
test -f "$env_file"

if ! getent group ai-control-agent-socket >/dev/null; then
  sudo -n /usr/sbin/groupadd --system ai-control-agent-socket
fi
if ! getent passwd ai-control-agent >/dev/null; then
  sudo -n /usr/sbin/useradd --system --no-create-home --home-dir /nonexistent \
    --shell /usr/sbin/nologin --gid ai-control-agent-socket ai-control-agent
fi
if ! getent passwd ai-control-docker-reader >/dev/null; then
  sudo -n /usr/sbin/useradd --system --no-create-home --home-dir /nonexistent \
    --shell /usr/sbin/nologin --gid ai-control-agent-socket ai-control-docker-reader
fi
if id -Gn ai-control-docker-reader | tr ' ' '\n' | grep -qx docker; then
  printf 'Отказ: ai-control-docker-reader не должен состоять в постоянной группе docker.\n' >&2
  exit 1
fi
getent group docker >/dev/null

agent_gid=$(getent group ai-control-agent-socket | awk -F: '{print $3}')
if [[ ! "$agent_gid" =~ ^[0-9]+$ ]]; then
  printf 'Не удалось определить GID группы Host Agent.\n' >&2
  exit 1
fi

backup_dir="$HOME/.local/state/ai-control-center/host-agent"
install -d -m 0700 "$backup_dir"
backup_file="$backup_dir/.env.before-$(date -u +%Y%m%dT%H%M%SZ)"
cp -p "$env_file" "$backup_file"
chmod 0600 "$backup_file"

python3 - "$env_file" "$agent_gid" <<'PY'
import os
import pathlib
import stat
import sys

path = pathlib.Path(sys.argv[1])
gid = sys.argv[2]
mode = stat.S_IMODE(path.stat().st_mode)
mode = (mode & 0o600) | 0o200
lines = path.read_text().splitlines()
updated = []
found = False
for line in lines:
    if line.startswith("HOST_AGENT_GID="):
        if not found:
            updated.append(f"HOST_AGENT_GID={gid}")
            found = True
    else:
        updated.append(line)
if not found:
    updated.append(f"HOST_AGENT_GID={gid}")
temporary = path.with_name(path.name + ".tmp")
temporary.write_text("\n".join(updated) + "\n")
os.chmod(temporary, mode & 0o600)
os.replace(temporary, path)
PY

sudo -n install -d -o root -g root -m 0755 /usr/local/libexec/ai-control-center
sudo -n install -o root -g root -m 0755 host-agent/agent.py \
  /usr/local/libexec/ai-control-center/host-agent.py
sudo -n install -o root -g root -m 0755 host-agent/docker_metadata_helper.py \
  /usr/local/libexec/ai-control-center/docker-metadata-helper.py
sudo -n install -o root -g root -m 0644 host-agent/ai-control-center-host-agent.service \
  /etc/systemd/system/ai-control-center-host-agent.service
sudo -n install -o root -g root -m 0644 host-agent/ai-control-center-docker-metadata.service \
  /etc/systemd/system/ai-control-center-docker-metadata.service
agent_uid=$(id -u ai-control-agent)
temporary_env=$(mktemp)
printf 'DOCKER_METADATA_ALLOWED_UID=%s\n' "$agent_uid" > "$temporary_env"
sudo -n install -o root -g root -m 0644 "$temporary_env" \
  /etc/default/ai-control-center-docker-metadata
rm -f "$temporary_env"
sudo -n systemctl daemon-reload
sudo -n systemctl enable ai-control-center-docker-metadata.service
sudo -n systemctl restart ai-control-center-docker-metadata.service
for _ in {1..20}; do
  if sudo -n test -S /run/ai-control-center-docker-metadata/metadata.sock; then
    break
  fi
  sleep 0.25
done
sudo -n test -S /run/ai-control-center-docker-metadata/metadata.sock
sudo -n systemctl is-active --quiet ai-control-center-docker-metadata.service
sudo -n systemctl enable ai-control-center-host-agent.service
sudo -n systemctl restart ai-control-center-host-agent.service

for _ in {1..20}; do
  if sudo -n test -S /var/lib/ai-control-center-host-agent/agent.sock; then
    break
  fi
  sleep 0.25
done
sudo -n test -S /var/lib/ai-control-center-host-agent/agent.sock
sudo -n systemctl is-active --quiet ai-control-center-host-agent.service

printf 'Host Agent установлен: только Unix socket, GID=%s; резерв .env сохранён в приватном каталоге.\n' "$agent_gid"
