#!/usr/bin/env bash
source "$(dirname "${BASH_SOURCE[0]}")/scripts/compose-control-center.sh"
bash "$control_center_root/scripts/ensure-telemetry-secret.sh" "$control_center_root/.env"
build_min_free=$(python3 - "$control_center_root/.env" <<'PY'
import sys
values = {}
for line in open(sys.argv[1], encoding='utf-8'):
    key, separator, value = line.rstrip('\n').partition('=')
    if separator:
        values[key] = value
try:
    required = int(values.get('INSTALL_BUILD_MIN_FREE_BYTES', '36507222016'))
except ValueError:
    raise SystemExit('INSTALL_BUILD_MIN_FREE_BYTES must be an integer.')
if required < 32212254720:
    raise SystemExit('Build free-space threshold cannot be below the 30 GiB data reserve.')
print(required)
PY
)
if (( $(df --output=avail -B1 "$control_center_root" | tail -1) < build_min_free )); then
    printf 'Build requires %s bytes free to preserve the configured data reserve.\n' "$build_min_free" >&2
    exit 1
fi
cc_compose config --quiet
docker build --target backend -t ai-control-center-php:local "$control_center_root"
docker build --target web -t ai-control-center-web:local "$control_center_root"
cc_start
cc_compose ps
