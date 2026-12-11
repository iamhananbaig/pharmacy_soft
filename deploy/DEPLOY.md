# Deploying Pharmacy with Docker + Cloudflare Tunnel

Same layout as test_portal (and ifrs16): the API and web app run in Docker, the VM's **native MySQL** is reached over TCP, and the app is exposed through a Cloudflare Tunnel. Nothing listens on a public port. The app is published on `127.0.0.1:5054` only, so it doesn't clash with the VM's other apps (test_portal uses 5053).

```
browser / tablet / Android app
        ──https──> Cloudflare ──tunnel──> cloudflared ──> 127.0.0.1:5054 / web:80
                                                            web        (nginx: React app, /api → app)
                                                            app        (PHP-FPM 8.4, Laravel) ──TCP──> MySQL (native)
                                                            scheduler  (nightly: delete old refresh tokens)
```

- **Database:**
  - **Prod (native MySQL):** the containers connect to `host.docker.internal:3306`, the VM's Docker bridge address (`172.17.0.1`). MySQL must listen there and allow the user from Docker's addresses. See [MySQL over TCP](#mysql-over-tcp-one-time).
  - Why not the unix socket: a mounted socket directory goes stale whenever MySQL restarts (systemd recreates `/var/run/mysqld`), and the containers lose the database until they're restarted. TCP reconnects by itself.
  - **Dev (MySQL in a container):** add `docker-compose.mysql-container.yml`. See [Dev machine](#dev-machine-mysql-in-a-container).
  - Times are stored as Pakistan local time (`Asia/Karachi`, MySQL sessions at `+05:00`). That's fixed in the compose file. Don't change it after go-live.
- **No uploads volume:** the app keeps nothing on disk. Everything, including products, stock, sales and the audit log, lives in MySQL, so backing up the database is enough.
- **Migrations:** they run when the `app` container starts, if `RUN_MIGRATIONS=true`. The same start-up adds any new roles and permissions a release brings. It never changes roles you edited on the Roles page.
- **Seeders:** the demo-data seeder never runs in Docker. Create the first user with `app:create-admin`.

## 1. Prepare

```bash
git clone https://github.com/iamhananbaig/pharmacy_soft.git /opt/pharmacy && cd /opt/pharmacy
cp .env.docker.example .env
```

Fill in `.env`:

- **Keys:**
  - `APP_KEY`: `echo "base64:$(openssl rand -base64 32)"`
  - `JWT_SECRET`: `openssl rand -base64 48`
  - Keep both keys stable. Changing `JWT_SECRET` signs everyone out, on the web and in the Android app.
- **Database:**
  - Keep `DB_HOST=host.docker.internal` and `DB_PORT=3306`.
  - `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD`: the account must be allowed from `'172.%'` (Docker's addresses). Create one:
    ```sql
    CREATE DATABASE pharmacy CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
    CREATE USER 'pharmacy'@'172.%' IDENTIFIED BY '…';
    GRANT ALL ON pharmacy.* TO 'pharmacy'@'172.%';
    ```
  - MySQL must listen on the Docker bridge. Do [MySQL over TCP](#mysql-over-tcp-one-time) once per VM. If test_portal already runs on this VM, it's done.
- **Public URL:** set `APP_URL` to the public `https://` hostname, e.g. `https://pharmacy.example.com`. Staff open it in the browser. It's also the **Server address** in the Android app.
- **HTTPS:** the sign-in cookie is sent over HTTPS only (`COOKIE_SECURE` defaults to `true`). Cloudflare provides the HTTPS. Only for a quick test over plain `http://`, set `COOKIE_SECURE=false`.

### MySQL over TCP (one-time)

1. **Listen on the Docker bridge as well as localhost.** In `/etc/mysql/mysql.conf.d/mysqld.cnf` (Debian/Ubuntu) or `/etc/my.cnf.d/mysql-server.cnf` (RHEL family), under `[mysqld]`:
   ```ini
   bind-address = 127.0.0.1,172.17.0.1
   ```
   This needs MySQL 8.0.13 or later. Check the bridge address with `ip -4 addr show docker0`. Port 3306 still isn't reachable from outside the VM.
2. **Start MySQL after Docker,** so `172.17.0.1` exists when MySQL binds to it at boot:
   ```bash
   sudo systemctl edit mysql        # "mysqld" on RHEL family; add the two lines below
   ```
   ```ini
   [Unit]
   After=docker.service
   ```
3. **Restart MySQL and check:**
   ```bash
   sudo systemctl restart mysql
   sudo ss -ltnp | grep 3306                     # 127.0.0.1:3306 and 172.17.0.1:3306
   ```
4. **Allow the user from Docker** (an existing `'user'@'localhost'` account doesn't cover containers). See the SQL in step 1.
5. **Firewall:** if `ufw`/`firewalld` is on, allow 3306 from Docker only, e.g. `sudo ufw allow from 172.16.0.0/12 to any port 3306 proto tcp`.

## 2. Back up, then start

```bash
mysqldump --single-transaction -u root -p pharmacy | gzip > ~/pharmacy_$(date +%F).sql.gz   # if the database already has data

docker compose build
docker compose up -d --wait
docker compose logs app | tail -20                          # migrations, roles, then "ready to handle connections"
curl -s -o /dev/null -w '%{http_code}\n' http://127.0.0.1:5054/up    # 200
docker compose exec app php artisan app:create-admin you@pharmacy.pk --name="Your Name"   # prompts for a password
```

`app:create-admin` makes a **super-admin**. On an existing account, it resets it to an active super-admin with the new password and signs it out everywhere, so you can use it if you're locked out. Each run is recorded in the activity log.

### First sign-in

A new install has no branches yet, so Home says "No branch".

1. **Branches:** open **Admin → Branches** and add each branch, with its name, code, address and phone. These print on receipts.
2. **Staff:** open **Admin → Staff**. Add the staff, give them roles, and assign them to branches.
3. **Settings:**
   - **Admin → Till & receipt:** payment methods, the invoice prefix, the above-MRP rule and the receipt text.
   - **Admin → Settings:** the remaining settings.
4. **Catalogue:**
   - **Catalogue → Import product list:** import the distributor lists.
   - **Stock → Opening stock:** load each branch's opening stock. Lock it once it's done.

## 3. Cloudflare Tunnel

In Cloudflare **Zero Trust → Networks → Tunnels**, pick one of these.

**A. cloudflared already runs on the VM** (natively, for other apps such as test_portal):

1. Open that tunnel and go to *Public hostnames* → *Add*.
2. Set the hostname (e.g. `pharmacy.example.com`) and the service **`http://localhost:5054`**.

If that tunnel uses a local `config.yml` instead of the dashboard, add this before the catch-all rule, then restart cloudflared:

```yaml
ingress:
  - hostname: pharmacy.example.com
    service: http://localhost:5054
  # ... existing rules ...
  - service: http_status:404
```

**B. A new tunnel for this app, run in this stack:**

1. Choose *Create a tunnel* → *Cloudflared*.
2. Copy the token into `CLOUDFLARE_TUNNEL_TOKEN` in `.env`.
3. Add a public hostname with the service **`http://web:80`**: the container name, not localhost.
4. Start it:
   ```bash
   docker compose --profile tunnel up -d
   docker compose logs cloudflared | tail      # "Registered tunnel connection"
   ```

With option B, use `--profile tunnel` on every later `up`.

**Zero Trust Access:** you can put an Access policy in front of the whole hostname for the web app. The Android app can't pass an Access login, though. If staff use the app, either leave `/api/*` outside the policy, or don't use Access. The app has its own sign-in, and phones can be blocked under **Admin → Devices**.

## 4. Android app

- **Server address:** on each phone, enter the `APP_URL` (e.g. `https://pharmacy.example.com`) in the app's sign-in screen.
- **Releases:** push a tag and GitHub builds, signs and publishes the APK (see "Releases" in `android/README.md`, which also has the one-time key setup):
  ```bash
  git tag -a android-v1.1 -m "What changed" && git push origin android-v1.1
  ```
  The key lives in `~/.android-keys/` and in the repo's secrets. **Back that key up.** An update signed with a different key can't be installed over the app.
- **Updates:**
  1. The GitHub release page shows the APK's download link and SHA-256 (the repo is public, so phones can download it).
  2. Fill in **Admin → Devices → app updates** (the `android` setting): `latest_version`, `download_url`, `sha256` and the release notes.
  3. Phones check on start. Setting `min_version` forces older apps to update.

## Updating

```bash
cd /opt/pharmacy
mysqldump --single-transaction -u root -p pharmacy | gzip > ~/pharmacy_$(date +%F).sql.gz
git pull
docker compose build
docker compose up -d --wait            # add --profile tunnel if cloudflared runs in this stack
```

## Backups

The whole system is in MySQL. Back it up daily, and keep a copy **off the VM**.

```bash
# /etc/cron.d/pharmacy-backup — 02:30 every night, keep 30 days
30 2 * * * root mysqldump --single-transaction --routines -u root -p'<pw>' pharmacy | gzip > /backups/pharmacy_$(date +\%F).sql.gz && find /backups -name 'pharmacy_*.sql.gz' -mtime +30 -delete
```

Then copy `/backups` somewhere else, such as another server, cloud storage or `rclone`. A backup on the same disk doesn't survive that disk failing.

**Test a restore** now and then, into a scratch database:

```bash
mysql -u root -p -e 'CREATE DATABASE pharmacy_restore_test'
gunzip -c /backups/pharmacy_2026-12-09.sql.gz | mysql -u root -p pharmacy_restore_test
mysql -u root -p -e 'SELECT COUNT(*) FROM pharmacy_restore_test.sales; DROP DATABASE pharmacy_restore_test'
```

### From the web app

**Admin → Backup & restore** (admins): **Download backup now** gives the whole database as one
`.sql.gz` file — keep copies off the server (USB, Google Drive). The super-admin can **restore**
such a file there: the current data is first saved as `before-restore-….sql.gz` in the `backups`
volume (listed on the page), then replaced; migrations run after it, and everyone signs in again.
Uploads up to 200 MB (nginx `client_max_body_size`, PHP `upload_max_filesize`). The nightly
`mysqldump` above stays the main safety net — a web download is the extra, off-site copy.

## Everyday commands

| | |
|---|---|
| Status | `docker compose ps` |
| Logs | `docker compose logs -f app web scheduler` |
| Laravel command | `docker compose exec app php artisan <command>` |
| Locked out / new admin | `docker compose exec app php artisan app:create-admin you@pharmacy.pk` |
| Restart | `docker compose restart` |
| Stop | `docker compose down` |

## Dev machine (MySQL in a container)

On this machine, MySQL runs in the `mysql8` container, which publishes on `127.0.0.1:3306`. Containers can't reach that address, so they join its Docker network instead. In `.env`, set:

```ini
COMPOSE_FILE=docker-compose.yml:docker-compose.mysql-container.yml
DB_HOST=mysql8
MYSQL_DOCKER_NETWORK=mess-soft_internal
COOKIE_SECURE=false
APP_URL=http://127.0.0.1:5054
```

Find a container's networks with `docker inspect mysql8 --format '{{range $k,$v := .NetworkSettings.Networks}}{{$k}} {{end}}'`. The default `bridge` network can't be joined by name. If MySQL is only on `bridge`, create a network for it:

```bash
docker network create mysql
docker network connect mysql mysql8
```

The MySQL user must be allowed from the Docker network, e.g. `'user'@'%'`.

`docker compose …` then works exactly as on prod. For day-to-day coding, the non-Docker setup still works (`php artisan serve` + `npm run dev`, see the README).

## Troubleshooting

- **The app keeps "Waiting for database"** (`docker compose logs app`):
  - MySQL isn't listening on the bridge: `sudo ss -ltnp | grep 3306` must show `172.17.0.1:3306`.
  - The user isn't allowed from Docker: `Access denied for 'user'@'172.x.x.x'` means create it for `'172.%'`.
  - A firewall drops it: test from a container with `docker compose exec app php -r 'new PDO("mysql:host=host.docker.internal;port=3306", getenv("DB_USERNAME"), getenv("DB_PASSWORD")); echo "ok\n";'`.
- **MySQL won't start after a reboot** (`Can't start server: Bind on TCP/IP port`): it started before Docker created `172.17.0.1`. Add the `After=docker.service` drop-in from [MySQL over TCP](#mysql-over-tcp-one-time).
- **Everyone is signed out after each page reload:** the refresh cookie needs HTTPS. Open the site through the `https://` Cloudflare hostname, or set `COOKIE_SECURE=false` only for a plain-http test.
- **The Android app says it can't reach the server:** check the Server address is the `https://` `APP_URL` (no `/api`), and that the hostname isn't behind a Zero Trust Access login.
- **You changed `.env`:** run `docker compose up -d`. The containers re-cache config on start.
- **Old sign-in sessions pile up:** the `scheduler` container deletes them nightly. Check that it's running with `docker compose ps`.
- **502 from Cloudflare:** the tunnel's service URL is wrong. Use `http://localhost:5054` for native cloudflared, or `http://web:80` for the one in this stack.
