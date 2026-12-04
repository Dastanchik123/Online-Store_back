# Тестовый сервер на Oracle Cloud (бесплатно)

Бэкенд уже собирается в Docker-образ (`../Dockerfile`: PHP-FPM + nginx на 8080).
Здесь добавлен Caddy, который ставит HTTPS на поддомен DuckDNS.

## Что сделать вам (регистрации и оплаты делаете только вы)

1. **DuckDNS:** зайдите на https://www.duckdns.org, войдите и создайте поддомен,
   например `kurulush-test`. Адрес будет `kurulush-test.duckdns.org`.
   В поле IP пока ничего не меняйте, сюда впишем IP сервера на шаге 3.
2. **Oracle Cloud:** зарегистрируйтесь на https://www.oracle.com/cloud/free/
   (нужна карта для проверки личности, на бесплатном тарифе списаний не будет).
   Выберите домашний регион и создайте Compute-инстанс:
   - Image: **Canonical Ubuntu 22.04 или 24.04**
   - Shape: **VM.Standard.A1.Flex** (ARM), 2 OCPU и 12 ГБ памяти
   - Сохраните SSH-ключ (или скачайте приватный ключ), он понадобится для входа.
3. Скопируйте **Public IP** инстанса и вставьте его в DuckDNS для вашего поддомена.
4. **Открыть порты в Oracle:** Networking → Virtual Cloud Networks → ваша сеть →
   Security Lists → Default Security List → Add Ingress Rules:
   - Source `0.0.0.0/0`, TCP, порт `80`
   - Source `0.0.0.0/0`, TCP, порт `443`

## Подготовка сервера (делаем на VM по SSH)

Подключение (с вашего ПК, PowerShell):

```powershell
ssh -i "путь\к\вашему_ключу.key" ubuntu@ВАШ_PUBLIC_IP
```

Скопируйте папку `deploy` с компьютера на сервер, например через `scp` или
прямо скопируйте `Online-Store_back` (без `vendor` и `node_modules`, они не нужны).

Затем на сервере:

```bash
cd ~/Online-Store_back/deploy
bash setup-vm.sh
```

Выйдите из SSH и зайдите снова (нужно, чтобы применилась группа `docker`).

## Настройка и запуск

1. Создайте файл `deploy/.env` (он не попадает в git):

   ```
   DOMAIN=kurulush-test.duckdns.org
   ```

2. Создайте `../.env.production` — копию `.env` с правками:
   - `APP_ENV=production`, `APP_DEBUG=false`
   - `APP_URL=https://kurulush-test.duckdns.org`
   - `FRONTEND_URL` — адрес фронта, если он будет на этом же домене
   - `LOG_CHANNEL=stderr` (логи видно через `docker compose logs`)
   - Оставьте `DB_*` как есть (Neon Postgres), пока не нужна отдельная база.
   - GoPay: для теста используйте **тестовые** ключи и тестовый callback URL на
     новый домен (`https://kurulush-test.duckdns.org/...`).

3. Запуск:

   ```bash
   cd ~/Online-Store_back/deploy
   docker compose up -d --build
   ```

   Первая сборка занимает несколько минут. Caddy сам получит сертификат
   Let's Encrypt (в течение минуты, если DNS и порты уже настроены).

4. Проверка:

   ```bash
   docker compose ps
   docker compose logs -f caddy
   curl -I https://kurulush-test.duckdns.org
   ```

   Если в логах Caddy есть ошибка `obtaining certificate`, проверьте, что
   DuckDNS указывает на правильный IP, и что порты 80 и 443 открыты и в Oracle,
   и в `iptables` (шаг `setup-vm.sh`).

5. Миграции БД (если нужны):

   ```bash
   docker compose exec app php artisan migrate --force
   ```

## Что важно

- Oracle может остановить простаивающую бесплатную VM. Для теста это допустимо,
  но данные не храните только на ней.
- Для работы (рабочая CRM) переезд на платный VPS (~€4–5 в месяц) и свой домен
  (~$10 в год). Файлы из `deploy/` переносятся без изменений: поменяется только
  `DOMAIN` и `APP_URL`.
- Фронт (Nuxt/Electron) и мобильное приложение подключаются к
  `https://ваш-домен` — адрес в них нужно будет поменять на новый.
