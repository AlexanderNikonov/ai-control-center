#!/usr/bin/env bash
set -euo pipefail

script_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
env_file=${1:-$(dirname "$script_dir")/.env}
if [[ ! -f "$env_file" || -L "$env_file" ]]; then
  echo 'Refusing to edit a missing or symlinked deployment .env.' >&2
  exit 1
fi

python3 - "$env_file" <<'PY'
import os
import secrets
import stat
import sys
import tempfile

path = sys.argv[1]
mode = stat.S_IMODE(os.stat(path, follow_symlinks=False).st_mode)
if mode & 0o077:
    raise SystemExit('Deployment .env permissions are too broad; expected owner-only access.')

with open(path, 'r', encoding='utf-8') as stream:
    lines = stream.read().splitlines()

found = False
updated = []
for line in lines:
    if line.startswith('TELEMETRY_DB_PASSWORD='):
        found = True
        if line.partition('=')[2].strip():
            updated.append(line)
        else:
            updated.append('TELEMETRY_DB_PASSWORD=' + secrets.token_hex(32))
    else:
        updated.append(line)
if not found:
    updated.append('TELEMETRY_DB_PASSWORD=' + secrets.token_hex(32))

directory = os.path.dirname(path)
fd, temporary = tempfile.mkstemp(prefix='.env.telemetry.', dir=directory, text=True)
try:
    with os.fdopen(fd, 'w', encoding='utf-8') as stream:
        stream.write('\n'.join(updated) + '\n')
        stream.flush()
        os.fsync(stream.fileno())
    os.chmod(temporary, mode)
    os.replace(temporary, path)
finally:
    if os.path.exists(temporary):
        os.unlink(temporary)
print('Telemetry database secret is present; its value was not displayed.')
PY
