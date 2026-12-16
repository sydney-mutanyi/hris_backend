#!/bin/sh
# Backs up the database and uploaded documents. Run from the hris folder on the server:
#   sh deploy/backup.sh /path/to/backups
set -eu
target="${1:?Give a folder for the backup}"
stamp=$(date +%Y%m%d-%H%M%S)
compose="${HRIS_COMPOSE:-docker compose -p hris --env-file .env.prod -f docker-compose.prod.yml}"
mkdir -p "$target"

$compose exec -T mysql sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --no-tablespaces "$MYSQL_DATABASE"' \
    > "$target/hris-db-$stamp.sql"
$compose exec -T app tar -C /app/storage/app -czf - . > "$target/hris-documents-$stamp.tar.gz"

echo "Backup written to $target ($stamp). Store it encrypted and away from this server."
