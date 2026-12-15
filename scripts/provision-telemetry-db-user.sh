#!/usr/bin/env bash
set -euo pipefail

control_center_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)

python3 - "$control_center_root/.env" <<'PY' | docker compose --project-name "${CONTROL_CENTER_COMPOSE_PROJECT:-ai-control-center}" --env-file "$control_center_root/.env" --file "$control_center_root/compose.yaml" exec -T mariadb sh -c 'MYSQL_PWD="$MARIADB_ROOT_PASSWORD" exec mariadb --protocol=socket -uroot ai_control_center'
import sys

values = {}
with open(sys.argv[1], encoding='utf-8') as stream:
    for line in stream:
        key, separator, value = line.rstrip('\n').partition('=')
        if separator:
            values[key] = value
password = values.get('TELEMETRY_DB_PASSWORD', '')
if len(password) < 48 or any(character not in '0123456789abcdef' for character in password):
    raise SystemExit('Telemetry credential is missing or does not meet the generated-secret format.')

def sql_quote(value):
    return "'" + value.replace('\\', '\\\\').replace("'", "\\'") + "'"

user = "'ai_control_telemetry'@'%'"
statements = [
    f"CREATE USER IF NOT EXISTS {user} IDENTIFIED BY {sql_quote(password)};",
    f"ALTER USER {user} IDENTIFIED BY {sql_quote(password)};",
    f"REVOKE ALL PRIVILEGES, GRANT OPTION FROM {user};",
]
privileges = {
    # MariaDB requires SELECT on columns read by ON DUPLICATE KEY UPDATE.
    'telemetry_servers': 'SELECT, INSERT, UPDATE',
    'gpu_inventory': 'SELECT, INSERT, UPDATE',
    'system_samples': 'INSERT',
    'cpu_core_samples': 'INSERT',
    'gpu_samples': 'INSERT',
    'network_samples': 'INSERT',
    'disk_samples': 'INSERT',
    'filesystem_samples': 'INSERT',
    'service_samples': 'INSERT',
    'journal_events': 'INSERT',
    'telemetry_journal_cursors': 'SELECT, INSERT, UPDATE',
    # Transition inference reads only the immediately prior complete sample
    # and marker; it writes the new bounded marker and idempotent events.
    'container_samples': 'SELECT, INSERT',
    'container_scope_snapshots': 'SELECT, INSERT',
    'container_scope_events': 'INSERT',
    'gpu_process_snapshots': 'INSERT',
    'gpu_process_lifecycles': 'SELECT, INSERT, UPDATE',
    'gpu_process_samples': 'INSERT',
    'telemetry_collector_health': 'SELECT, INSERT, UPDATE',
    'directory_size_samples': 'INSERT',
    'model_inventory': 'SELECT, INSERT, UPDATE',
    'model_runtime_samples': 'INSERT',
    'model_lifecycle_events': 'INSERT',
    # Request metadata is payload-free; the collector needs read for idempotent
    # existence checks, insert for starts, and update for completion events.
    'llm_requests': 'SELECT, INSERT, UPDATE',
}
for table, grants in privileges.items():
    statements.append(f'GRANT {grants} ON ai_control_center.{table} TO {user};')
statements.append('FLUSH PRIVILEGES;')
sys.stdout.write('\n'.join(statements) + '\n')
PY

echo 'Dedicated telemetry database account provisioned with table-scoped privileges.'
