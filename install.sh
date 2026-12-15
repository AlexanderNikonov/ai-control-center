#!/usr/bin/env bash
set -euo pipefail

project_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)
source "$project_dir/scripts/compose-control-center.sh"

for tool in docker python3 ip curl; do
    command -v "$tool" >/dev/null || { echo "Missing required command: $tool" >&2; exit 1; }
done
[[ $(uname -s) == Linux ]] || { echo 'Install this application on a Linux host with Docker Engine.' >&2; exit 1; }
command -v sudo >/dev/null || { echo 'sudo is required to install the read-only Host Agent.' >&2; exit 1; }

env_value() {
    local key=$1
    local env_file="$control_center_root/.env"
    [[ -f "$env_file" ]] || env_file="$control_center_root/.env.example"
    if [[ -f "$env_file" ]]; then
        sed -n "s/^${key}=//p" "$env_file" | tail -n 1
    fi
}

default_ip=$(ip -4 route get 1.1.1.1 2>/dev/null | awk '{for (i=1;i<=NF;i++) if ($i=="src") {print $(i+1); exit}}')
if [[ ! "$default_ip" =~ ^10\.|^192\.168\.|^172\.(1[6-9]|2[0-9]|3[01])\. ]]; then
    default_ip=127.0.0.1
fi
current_ip=$(env_value CONTROL_CENTER_BIND_IP)
current_port=$(env_value CONTROL_CENTER_PORT)
llama_url=$(env_value LLAMA_ROUTER_URL)
minimum_free=$(env_value INSTALL_BUILD_MIN_FREE_BYTES)
[[ -n "$current_ip" ]] && default_ip=$current_ip
[[ -n "$current_port" ]] || current_port=8090
[[ -n "$llama_url" ]] || llama_url=http://172.17.0.1:8080
[[ "$minimum_free" =~ ^[0-9]+$ ]] || minimum_free=36507222016

while true; do
    read -r -p "IPv4 address to bind [${default_ip}]: " bind_ip
    bind_ip=${bind_ip:-$default_ip}
    if [[ "$bind_ip" == "127.0.0.1" ]] || ip -o -4 addr show | awk '{split($4,a,"/"); print a[1]}' | grep -Fxq "$bind_ip"; then
        break
    fi
    echo 'Choose an IPv4 address assigned to this server, or 127.0.0.1.' >&2
done

while true; do
    read -r -p "Panel port [${current_port}]: " panel_port
    panel_port=${panel_port:-$current_port}
    if [[ "$panel_port" =~ ^[0-9]{1,5}$ ]] && ((panel_port >= 1024 && panel_port <= 65535)); then
        break
    fi
    echo 'Port must be an unused integer from 1024 to 65535.' >&2
done

while true; do
    read -r -p "llama.cpp router base URL [${llama_url}]: " selected_llama_url
    selected_llama_url=${selected_llama_url:-$llama_url}
    if [[ "$selected_llama_url" =~ ^https?://[^/@?#]+(:[0-9]+)?/?$ ]]; then
        break
    fi
    echo 'Enter a base URL such as http://127.0.0.1:8080; do not include credentials, a path, query, or fragment.' >&2
done

python3 "$control_center_root/scripts/check-install-requirements.py" \
    --project-dir "$control_center_root" --bind-ip "$bind_ip" --port "$panel_port" \
    --llama-url "$selected_llama_url" --minimum-free-bytes "$minimum_free"

echo 'Preflight passed. The Host Agent needs a few system-level files; sudo may ask for your password.'
sudo -v
sudo -n true

python3 "$control_center_root/scripts/configure-install.py" \
    --project-dir "$control_center_root" --bind-ip "$bind_ip" --port "$panel_port" \
    --llama-url "$selected_llama_url"
chmod 0600 "$control_center_root/.env"

socket_gid=$(getent group ai-control-agent-socket | awk -F: '{print $3}' || true)
configured_gid=$(env_value HOST_AGENT_GID)
if ! sudo -n test -S /var/lib/ai-control-center-host-agent/agent.sock || \
   [[ -z "$socket_gid" || "$configured_gid" != "$socket_gid" ]]; then
    bash "$control_center_root/host-agent/install.sh"
fi

bash "$control_center_root/update.sh"
cc_compose exec -T backend php artisan control-center:check-llama --require-model
panel_url="http://${bind_ip}:${panel_port}"
curl --fail --silent --show-error --max-time 15 "${panel_url}/api/health" >/dev/null

echo
echo 'Панель доступна. Подготавливаю первую учётную запись администратора…'
account_output=$(cc_compose exec -T backend php artisan control-center:account --generate-if-empty)
admin_login=$(printf '%s\n' "$account_output" | sed -n 's/^Логин: //p' | tail -n 1)
admin_password=$(printf '%s\n' "$account_output" | sed -n 's/^Пароль: //p' | tail -n 1)
echo
echo 'Установка завершена.'
echo "Адрес панели: ${panel_url}"
if [[ -n "$admin_login" && -n "$admin_password" ]]; then
    echo "Логин администратора: ${admin_login}"
    echo "Пароль администратора: ${admin_password}"
    echo 'Сохраните пароль в менеджере паролей: он показывается только один раз.'
else
    echo 'Существующий администратор сохранён; его пароль не менялся и повторно не выводится.'
fi
unset account_output admin_login admin_password
