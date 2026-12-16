# Deployment

This repository (`hris_backend`) and `hris_frontend` deploy together into one stack. It is `docker-compose.prod.yml`: Nginx (serves the application and passes `/api` to PHP on the same address), PHP-FPM, a queue worker, a scheduler and MySQL 8.4. The development stack is a separate `docker-compose.yml` in the folder that holds both repositories.

Status: the stack was built and smoke-tested locally over HTTP on 30 November 2026 (sign-in, main API reads, export, security headers, cross-site request refusal, database backup and restore). It has **not** been run on a real server, behind HTTPS, with a real mail service, or under load.

## 1. Requirements

- A Linux server with Docker Engine, the Compose plugin, Nginx and Certbot. Suggested start: 2 CPUs, 4 GB memory, 40 GB disk.
- A DNS record for the domain pointing at the server. Production is `hris.pavicontech.com` on `143.198.131.95`, in the `~/hris` folder.
- A Resend account with the sending domain verified.
- A Docker Hub account.

## 2. First deployment (GitHub Actions)

Each repository has its own `.github/workflows/ci-cd.yml`. A push to `main` or `master` runs the tests, pushes an image to Docker Hub (`<user>/hris`, tags `app-...` and `web-...`), then deploys it. The backend deployment copies `docker-compose.prod.yml` and `deploy/` to the server; the frontend deployment only replaces the web container. The server holds no source code. Pull requests only run the tests.

1. On Docker Hub create the repository `hris` and set it to **private** before the first push. The images contain the source code.
2. In **both** GitHub repositories, under Settings > Secrets and variables > Actions, add `HOST`, `USERNAME`, `SSH_PRIVATE_KEY`, `PORT` (if needed), `DOCKERHUB_USERNAME` and `DOCKERHUB_TOKEN`.
3. Add the rest to `hris_backend` only:

| Secret | Value |
|---|---|
| `APP_KEY` | `base64:` followed by 32 random bytes |
| `DB_PASSWORD`, `DB_ROOT_PASSWORD` | Long random values without quotes |
| `RESEND_API_KEY` | Resend key |
| `MAIL_FROM_ADDRESS` | Defaults to `noreply@comcraft.africa` |
| `DEMO_PASSWORD` | Only to load demo data: 12 or more characters |
| `DOMAIN_NAME` | Only if not `hris.pavicontech.com` |

**Keep a copy of `APP_KEY` somewhere safe, apart from the database backups**: encrypted sessions and queued messages depend on it, and so do national ID numbers, KRA PINs and contract wording. **Without the key those cannot be recovered from a backup.** The deploy script refuses a different key.

4. Run the workflow of `hris_frontend` first, so its image exists; then the one of `hris_backend`. Later releases can happen in any order.
5. Once, after that first backend deployment, add the Nginx site and certificate. As root on the server:

```sh
sh ~/hris/deploy/server-setup.sh you@example.com
```

The web container listens on `127.0.0.1:8095` only; Nginx on the server is the way in.

### Demo data

With `DEMO_PASSWORD` set, a deployment into an empty system loads the demonstration data. The accounts (`admin@demo.test`, `hr@demo.test` and others, listed in `database/seeders/DemoDataSeeder.php`) all use that password. No email is sent to `@demo.test` addresses in production.

To create a real administrator:

```sh
cd ~/hris && docker compose --env-file .env.prod -f docker-compose.prod.yml exec app php artisan hris:create-admin
```

Before real staff records go in, start again with an empty database: demo accounts share one password and must not sit next to real data.

## 3. Verify

- `https://your-address/up` answers 200.
- Sign in; open Dashboard, Reports and Audit log.
- Create a test account and confirm its invitation **arrives**. System settings > Email delivery shows failures.
- `$HRIS exec app php artisan schedule:list` shows the daily jobs.

## 4. Updating

Back up first, then push to `main` or `master`. The workflow migrates the database and adds new permissions and reference data without overwriting your changes.

```sh
cd ~/hris && sh deploy/backup.sh /var/backups/hris
```

To change a setting, change the repository secret and re-run the workflow; `.env.prod` on the server is rewritten on every deployment.

Destructive database commands are blocked in the application. To roll back, restore the backup taken before the update.

## 5. Backup and restore

`deploy/backup.sh <folder>` writes a database dump and a documents archive. Schedule it daily, encrypt the copies, keep them off the server, and rehearse a restore.

Restore into an empty database:

```sh
$HRIS exec -T mysql sh -c 'mysql -uroot -p"$MYSQL_ROOT_PASSWORD" "$MYSQL_DATABASE"' < hris-db-STAMP.sql
$HRIS exec -T app tar -C /app/storage/app -xzf - < hris-documents-STAMP.tar.gz
```

## 6. Operations

On the server, from `~/hris`, first run:

```sh
export HRIS="docker compose --env-file .env.prod -f docker-compose.prod.yml"
```

| Task | Command |
|---|---|
| Logs | `$HRIS logs -f app queue scheduler web` |
| Failed background jobs | `$HRIS exec app php artisan queue:failed` |
| Retry them | `$HRIS exec app php artisan queue:retry all` |
| Maintenance mode | `$HRIS exec app php artisan down` / `up` |

Monitor `/up`, disk space, failed jobs and backup success. Apply operating system and image updates regularly.

`docker compose ... down -v` deletes the database and all documents. Never use it in production.
