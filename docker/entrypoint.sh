#!/bin/sh
set -e
# Built at start so the values come from this deployment's environment.
php artisan config:cache --no-ansi
php artisan route:cache --no-ansi
exec "$@"
