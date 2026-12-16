#!/bin/sh
# Starts a new backend release on the server. Run from the hris folder by the GitHub
# Actions deploy job; every value comes from the environment (repository secrets).
set -eu

for name in HRIS_APP_IMAGE APP_KEY DB_PASSWORD DB_ROOT_PASSWORD RESEND_API_KEY; do
    eval "value=\${$name:-}"
    if [ -z "$value" ]; then
        echo "Missing $name. Add it under the repository's Actions secrets." >&2
        exit 1
    fi
done

DOMAIN_NAME=${DOMAIN_NAME:-hris.pavicontech.com}
HTTP_BIND=${HTTP_BIND:-127.0.0.1:8095}
MAIL_FROM_ADDRESS=${MAIL_FROM_ADDRESS:-noreply@comcraft.africa}

# A different key would leave national ID numbers, KRA PINs and contracts unreadable.
if [ -f .env.prod ] && ! grep -qxF "APP_KEY='$APP_KEY'" .env.prod; then
    echo "APP_KEY differs from the one this server already uses. Restore the original secret." >&2
    exit 1
fi

. deploy/common.sh

# The frontend releases on its own: keep the web image it last put here.
if [ -z "${HRIS_WEB_IMAGE:-}" ] && [ -f .env.prod ]; then
    HRIS_WEB_IMAGE=$(sed -n 's/^HRIS_WEB_IMAGE=//p' .env.prod)
fi
HRIS_WEB_IMAGE=${HRIS_WEB_IMAGE:-${HRIS_APP_IMAGE%:*}:web-latest}

umask 077
cat > .env.prod <<EOF
APP_NAME=PaviconHRIS
APP_ENV=production
APP_DEBUG=false
APP_KEY='$APP_KEY'
APP_URL=https://$DOMAIN_NAME
FRONTEND_URL=https://$DOMAIN_NAME
ORG_TIMEZONE=Africa/Nairobi
EMPLOYEE_NUMBER_PREFIX=EMP-

LOG_CHANNEL=stderr
LOG_LEVEL=info

DB_CONNECTION=mysql
DB_HOST=mysql
DB_PORT=3306
DB_DATABASE=hris
DB_USERNAME=hris
DB_PASSWORD='$DB_PASSWORD'
DB_ROOT_PASSWORD='$DB_ROOT_PASSWORD'

SESSION_DRIVER=database
SESSION_LIFETIME=120
SESSION_ENCRYPT=true
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=lax
SANCTUM_STATEFUL_DOMAINS=$DOMAIN_NAME
# The web container is only reachable through this server's Nginx.
TRUSTED_PROXIES=*

BROADCAST_CONNECTION=log
FILESYSTEM_DISK=local
QUEUE_CONNECTION=database
CACHE_STORE=database

MAIL_MAILER=resend
RESEND_API_KEY='$RESEND_API_KEY'
MAIL_FROM_ADDRESS='$MAIL_FROM_ADDRESS'
MAIL_FROM_NAME=PaviconHRIS

DEMO_PASSWORD='${DEMO_PASSWORD:-}'

HTTP_BIND=$HTTP_BIND
HRIS_APP_IMAGE=$HRIS_APP_IMAGE
HRIS_WEB_IMAGE=$HRIS_WEB_IMAGE
EOF

docker_login

if ! compose pull --policy missing; then
    echo "Could not pull the images. If the web image is missing, run the frontend repository's workflow first." >&2
    exit 1
fi
compose up -d --wait mysql
compose run --rm -T app php artisan migrate --force
# Adds new permissions and reference data; keeps what people have changed.
compose run --rm -T app php artisan db:seed --force
compose up -d --no-build
# The web server looks up the application container only when it starts.
compose restart web

# Demo data goes into an empty system only, so later releases never reset it.
if [ -n "${DEMO_PASSWORD:-}" ]; then
    users=$(compose exec -T -e HOME=/tmp app php artisan tinker --execute='echo App\Models\User::count();' | tr -d '[:space:]')
    if [ "$users" = "0" ]; then
        compose exec -T app php artisan db:seed --class=DemoDataSeeder --force
    else
        echo "Accounts already exist; demo data left as it is."
    fi
fi

wait_until_up

# Old releases of this application only.
repository=${HRIS_APP_IMAGE%:*}
docker images "$repository" --format '{{.Repository}}:{{.Tag}}' |
    grep -vxF -e "$HRIS_APP_IMAGE" -e "$HRIS_WEB_IMAGE" |
    xargs -r docker rmi >/dev/null 2>&1 || true
