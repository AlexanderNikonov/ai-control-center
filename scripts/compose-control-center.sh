#!/usr/bin/env bash
set -euo pipefail

control_center_root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
control_center_compose="$control_center_root/compose.yaml"
control_center_project=${CONTROL_CENTER_COMPOSE_PROJECT:-ai-control-center}

cc_compose() {
    docker compose --project-name "$control_center_project" \
        --env-file "$control_center_root/.env" \
        --file "$control_center_compose" "$@"
}

cc_start() {
    bash "$control_center_root/scripts/ensure-telemetry-secret.sh" "$control_center_root/.env"
    cc_compose config --quiet
    cc_compose up -d --wait --wait-timeout 120 --no-build mariadb redis
    cc_compose run --rm -T --no-deps backend php artisan migrate --force
    bash "$control_center_root/scripts/provision-telemetry-db-user.sh"
    cc_compose up -d --wait --wait-timeout 120 --no-build
}
