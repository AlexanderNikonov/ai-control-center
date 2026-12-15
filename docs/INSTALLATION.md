# Установка и восстановление

Это руководство рассчитано на установку на **Ubuntu Server** пользователем, который раньше не разворачивал Docker-приложения. Команды выполняются в терминале самого сервера или по SSH на сервере. Не выполняйте их на Mac/Windows.

## Требования

- Ubuntu Server или другой Linux с systemd; архитектура x86_64 или ARM64.
- Docker Engine с работающим rootful daemon, Docker Compose plugin v2 и стандартным `/var/run/docker.sock`.
- Python 3.10+, `ip`, `curl`, `sudo`, `getent`, `systemctl` и группа `systemd-journal`.
- Не менее 2 логических CPU и 6 GiB RAM; 8 GiB RAM рекомендуется.
- Локальный IPv4-адрес для доступа к панели.
- Для сборки образов — не менее 34 GiB свободного места по умолчанию. Настройка не позволяет опустить этот минимум ниже 30 GiB резерва данных.
- Доступный из Docker host network URL llama.cpp/llama-router с хотя бы одной моделью в `GET /v1/models`. По умолчанию установщик проверяет `http://172.17.0.1:8080`.

## Установка с нуля: пошагово

### 1. Подключитесь к Ubuntu-серверу

Откройте терминал на сервере или подключитесь к нему по SSH. Дальше все команды вводятся в этом терминале. Проверьте, что это Linux-сервер и у вашей учётной записи есть `sudo`:

```bash
hostnamectl
whoami
sudo -v
```

`sudo -v` попросит пароль учётной записи Ubuntu. При вводе пароль не отображается — это нормально. Для первой установки используйте Ubuntu Server 22.04 или 24.04 LTS. На сервере должны быть минимум 2 логических CPU, 6 GiB RAM и достаточно свободного места на диске.

Проверьте память и свободное место:

```bash
nproc
free -h
df -h /
```

Установщик требует минимум 34 GiB свободного места до сборки и сохраняет не менее 30 GiB резерва. Проверьте также диск Docker, если он находится отдельно:

```bash
docker info --format '{{.DockerRootDir}}'
```

Если Docker ещё не установлен, последняя команда сообщит об ошибке — продолжайте со следующим шагом.

### 2. Установите Git и базовые системные команды

```bash
sudo apt update
sudo apt install -y git curl ca-certificates python3 iproute2 sudo
```

Проверьте Git:

```bash
git --version
```

### 3. Установите Docker Engine и Compose plugin

Установщик панели **не устанавливает Docker**. Если Docker уже есть, перейдите к проверке ниже. Для чистого Ubuntu используйте официальный репозиторий Docker:

```bash
sudo install -m 0755 -d /etc/apt/keyrings
sudo curl -fsSL https://download.docker.com/linux/ubuntu/gpg -o /etc/apt/keyrings/docker.asc
sudo chmod a+r /etc/apt/keyrings/docker.asc

sudo tee /etc/apt/sources.list.d/docker.sources >/dev/null <<EOF
Types: deb
URIs: https://download.docker.com/linux/ubuntu
Suites: $(. /etc/os-release && echo "${UBUNTU_CODENAME:-$VERSION_CODENAME}")
Components: stable
Architectures: $(dpkg --print-architecture)
Signed-By: /etc/apt/keyrings/docker.asc
EOF

sudo apt update
sudo apt install -y docker-ce docker-ce-cli containerd.io docker-buildx-plugin docker-compose-plugin
sudo systemctl enable --now docker
```

Это официальные команды установки через apt-репозиторий Docker. Если apt сообщает о конфликте с ранее установленными пакетами Docker/Podman, **не удаляйте их наугад**: сначала выясните, используются ли на сервере контейнеры или тома. Следуйте [официальной инструкции Docker для Ubuntu](https://docs.docker.com/engine/install/ubuntu/) с учётом уже работающих приложений. Не удаляйте `/var/lib/docker`.

Добавьте свою учётную запись в группу Docker, чтобы установщик мог проверять Docker и собирать контейнеры без запуска от root:

```bash
sudo usermod -aG docker "$USER"
```

> **Важно:** членство в группе `docker` фактически предоставляет права уровня root на этом сервере. Делайте это только для личной доверенной учётной записи администратора. Не добавляйте в группу Docker пользователей приложения или обычных пользователей.

Выйдите из SSH/терминала и подключитесь заново, чтобы обновилось членство в группе. Затем проверьте Docker:

```bash
id -nG
docker --version
docker compose version
sudo systemctl is-active docker
docker run --rm hello-world
```

В выводе `id -nG` должно быть `docker`; Compose должен иметь версию `v2.x`. Команда `hello-world` загрузит небольшой тестовый образ. Не используйте `chmod 666 /var/run/docker.sock` и не открывайте Docker API в сеть.

### 4. Проверьте llama.cpp

На сервере уже должен работать llama.cpp server или llama.cpp router, а в нём должна быть доступна хотя бы одна модель. Проверьте endpoint с Ubuntu-сервера. Если router слушает порт 8080 на этом же сервере:

```bash
curl -fsS http://127.0.0.1:8080/v1/models
```

В ответе ожидается JSON со списком моделей, а не ошибка соединения. Если router находится на другом сервере, используйте его внутренний IP и порт. Установщик принимает только базовый URL вроде `http://172.17.0.1:8080`: без `/v1/models`, других путей, логина, пароля, query-параметров и токенов.

Важное различие: внутри Docker-контейнера `127.0.0.1` указывает на сам контейнер, а не на Ubuntu-хост. Поэтому для llama.cpp на том же сервере часто подходит адрес Docker-шлюза `http://172.17.0.1:8080` — это значение по умолчанию. Реальную доступность из backend-контейнера установщик проверит после запуска. Если проверка не проходит, установка сообщит об ошибке; не отключайте проверку, а проверьте адрес router, его bind address и правила локальной сети.

### 5. Скачайте проект с GitHub

На странице репозитория GitHub нажмите **Code → HTTPS** и скопируйте адрес:

```bash
git clone https://github.com/AlexanderNikonov/ai-control-center.git ai-control-center
cd ai-control-center
```

Например, если GitHub показывает адрес `https://github.com/example/AlexanderPHP-AI-Control-Center.git`, используйте его целиком вместо примера. Проверьте, что вы вошли в каталог проекта:

```bash
pwd
ls
```

В списке должны быть `install.sh`, `compose.yaml` и каталог `backend`.

### 6. Запустите установщик

```bash
./install.sh
```

Если оболочка отвечает `Permission denied`, запустите тот же скрипт через Bash:

```bash
bash install.sh
```

Установщик сначала проверит Linux, Python, CPU/RAM, свободное место, Docker/Compose, systemd, доступ к Docker socket, адрес/порт панели и llama.cpp. Проверка не отправляет prompt и не запускает inference. При сообщении `[FAIL]` остановитесь и устраните указанную причину; не обходите preflight.

Далее установщик задаст три вопроса:

1. **`IPv4 address to bind`** — адрес сервера, на котором будет слушать панель. Для доступа только с этого сервера укажите `127.0.0.1`. Для входа с компьютера или телефона в домашней/офисной сети укажите внутренний IPv4 сервера, например `192.168.1.50`. Этот адрес должен быть назначен сетевому интерфейсу сервера.
2. **`Panel port`** — порт панели, по умолчанию `8090`. Оставьте значение по умолчанию, если он не занят.
3. **`llama.cpp router base URL`** — базовый URL проверенного llama.cpp router. Если router на этом Ubuntu-сервере и доступен через Docker bridge, оставьте предложенное значение `http://172.17.0.1:8080`. Не вводите путь `/v1/models`.

Установщик запросит пароль `sudo`, создаст защищённый `.env`, установит ограниченные Host Agent-службы, соберёт Docker-образы, создаст пустую базу и выполнит миграции. Сборка может занять несколько минут и скачает образы Docker. Не закрывайте терминал, пока процесс не завершится.

В конце появятся:

```text
Адрес панели: http://<выбранный-IP>:<порт>
Логин администратора: <случайный логин>
Пароль администратора: <случайный пароль>
```

Скопируйте все три значения в менеджер паролей. Пароль выводится только при первой установке. База начинается без демонстрационных измерений и тестовых пользователей; история начнёт накапливаться после запуска collector.

### 7. Откройте панель и войдите

На компьютере/телефоне, подключённом к той же доверенной сети, откройте напечатанный адрес, например `http://192.168.1.50:8090`. Введите выведенные установщиком логин и пароль. Если выбрали `127.0.0.1`, открыть страницу можно только в браузере на самом сервере.

Панель по умолчанию работает по HTTP. Не направляйте на неё публичный домен, не настраивайте проброс порта на роутере и не делайте её доступной из Интернета. Если включён UFW, учтите: публикация Docker-портов может обходить стандартные правила UFW. Используйте адрес внутреннего интерфейса и настройте сетевую фильтрацию с учётом [рекомендаций Docker по firewall](https://docs.docker.com/engine/network/packet-filtering-firewalls/).

### 8. Убедитесь, что службы запущены

Вернитесь в терминал сервера, перейдите в каталог проекта и выполните:

```bash
cd ~/ai-control-center
docker compose --project-name ai-control-center --env-file .env --file compose.yaml ps
curl -fsS "$(sed -n 's/^APP_URL=//p' .env)/api/health"
```

У контейнеров должны быть состояния `running`/`healthy`, а проверка API должна завершиться без ошибки. Host Agent и collector запускаются автоматически; веб-браузер не должен оставаться открытым для сбора истории.

Если страница не открывается, сначала проверьте выбранный IP и порт, что компьютер в той же сети, и что сервер не выключен. Для диагностики выполните команды из раздела [Диагностика](#диагностика). Не публикуйте журналы без проверки на секреты.

## Если Docker уже установлен

Не устанавливайте Docker повторно. Проверьте, что это rootful Docker Engine, работает daemon, доступны стандартный `/var/run/docker.sock` и группа `docker`, а Compose — версии 2:

```bash
docker info --format '{{.OSType}} {{.DockerRootDir}}'
docker compose version
getent group docker
getent group systemd-journal
```

Если `docker info` выдаёт `permission denied`, добавьте свою доверенную административную учётную запись в группу Docker, выйдите из SSH и подключитесь снова. Если уже работающие службы используют rootless Docker, нестандартный socket или старый Compose, установщик остановится: сначала перенесите/настройте систему штатно и сохраните её данные.

Установщик перед изменениями проверяет ОС, архитектуру, версии Python и Compose, Docker daemon/socket и группы, systemd, RAM, CPU, свободное место, выбранный IP и порт. Он не устанавливает Docker и не меняет сетевые настройки. Host Agent устанавливается отдельным системным пользователем с ограниченными правами; для создания пользователя, группы, unit-файлов и каталогов `sudo` запросит пароль. Отсутствие NVIDIA GPU отмечается предупреждением: приложение запускается, но показатели GPU будут недоступны. cgroup v1 также отмечается предупреждением, так как история Docker workloads будет ограничена.

## Проверка llama.cpp

Установщик спрашивает базовый URL llama.cpp и до записи `.env` выполняет безопасные GET-запросы к `/v1/models`, `/health`, а при обнаруженной загруженной модели — к `/slots?model=…&autoload=false` и `/metrics?model=…`. URL должен разрешаться в loopback/private/link-local адрес; credentials, query и URL-путь запрещены. Пустой каталог моделей или несовместимый `/v1/models` останавливает установку до системных изменений.

После запуска контейнеров `control-center:check-llama` проверяет ту же интеграцию из backend-контейнера через реальный `LlamaRouterClient`, используемый панелью. Проверка не отправляет prompt, не запускает inference и не загружает модель. Имена моделей и тела ответов не выводятся. Отсутствие дополнительных `/slots` или Prometheus-метрик показывается как ограничение доступной аналитики.

## Краткая команда первой установки

```bash
git clone https://github.com/AlexanderNikonov/ai-control-center.git ai-control-center
cd ai-control-center
./install.sh
```

Укажите IPv4, назначенный этому серверу, и порт. По умолчанию используется `127.0.0.1:8090`; такой адрес доступен только на сервере. Чтобы открывать панель с другого устройства в LAN, выберите локальный адрес сетевого интерфейса сервера. Не выбирайте публичный интерфейс без отдельно настроенных TLS, аутентифицированного reverse proxy и сетевого ограничения доступа.

Установщик атомарно создаёт `.env` с правами `0600`, генерирует случайные ключи и пароли базы, настраивает read-only Host Agent, собирает контейнеры, выполняет `php artisan migrate --force`, ждёт healthcheck и проверяет API. В конце создаёт первого администратора со случайным адресом входа и паролем, после чего печатает URL, логин и пароль в терминал. Сохраните пароль в менеджере паролей. Он не сохраняется в файлах и не может быть восстановлен из панели.

Если в базе уже есть администратор, повторный запуск сохраняет его и не меняет пароль; обычные пользовательские учётные записи также сохраняются. Если есть только обычные пользователи, установщик создаст отдельного администратора. Для смены пароля существующего администратора выполните интерактивную команду внутри backend-контейнера:

```bash
docker compose --project-name ai-control-center --env-file .env --file compose.yaml exec backend \
  php artisan control-center:account admin@example.invalid --rotate
```

Команда спросит новый пароль дважды. Не помещайте пароль в аргументы shell или журналы.

## Начальные данные и обновления

Новая MariaDB получает только структуру таблиц и встроенные системные правила оповещений, создаваемые миграциями. Пользователей, демонстрационных измерений, истории и тестовых запросов нет. Первый администратор создаётся только после успешного запуска сервисов.

Обновляйте проект из его каталога:

```bash
git pull --ff-only
./update.sh
```

Обновление выполняет обычные forward migrations и сохраняет named volumes. Не запускайте `migrate:fresh`, `docker compose down -v` или Docker prune для обновления. Перед обновлением сделайте резервную копию.

## Адрес панели после установки

Параметры находятся в `.env`:

```dotenv
CONTROL_CENTER_BIND_IP=127.0.0.1
CONTROL_CENTER_PORT=8090
APP_URL=http://127.0.0.1:8090
```

Чтобы изменить IP или порт, отредактируйте все три значения, затем примените конфигурацию:

```bash
docker compose --project-name ai-control-center --env-file .env --file compose.yaml up -d --force-recreate web backend worker scheduler telemetry-collector
```

URL текстового backend хранится в `LLAMA_ROUTER_URL`; Vision при необходимости задаётся отдельно через `VISION_ROUTER_URL`. После изменения URL пересоздайте PHP-сервисы и проверьте доступ из контейнера:

```bash
docker compose --project-name ai-control-center --env-file .env --file compose.yaml up -d --force-recreate backend worker scheduler telemetry-collector
docker compose --project-name ai-control-center --env-file .env --file compose.yaml exec -T backend php artisan control-center:check-llama --require-model
```

Порт должен быть свободен, а IP назначен серверу. После изменения проверьте `/api/health` и войдите в панель. Для production-доступа используйте HTTPS перед приложением и firewall, ограничивающий доверенную сеть.

## Резервное копирование и восстановление

Сохраните `.env` в закрытом месте отдельно от публичного репозитория: без `APP_KEY` и паролей база и сессии не восстановятся корректно. Сделайте согласованную резервную копию MariaDB и храните её вне Docker volume. Файлы backup и runtime logs не включайте в GitHub release.

После восстановления базы в тот же Compose project примените текущие миграции:

```bash
docker compose --project-name ai-control-center --env-file .env --file compose.yaml run --rm --no-deps backend php artisan migrate --force
./start.sh
```

Не удаляйте named volumes, если требуется сохранить историю. Проверка:

```bash
docker compose --project-name ai-control-center --env-file .env --file compose.yaml ps
curl --fail "$(sed -n 's/^APP_URL=//p' .env)/api/health"
```

## Диагностика

```bash
./start.sh
docker compose --project-name ai-control-center --env-file .env --file compose.yaml ps
docker compose --project-name ai-control-center --env-file .env --file compose.yaml logs --tail=100 backend web telemetry-collector
```

Журналы остаются на установленном сервере и не входят в исходный релиз. Перед публикацией логов для диагностики проверьте их на учётные данные, адреса и пользовательские данные.
