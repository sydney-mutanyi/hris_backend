#!/bin/sh
# Puts a new frontend release on the server. Run from the hris folder by the frontend
# repository's deploy job, which passes HRIS_WEB_IMAGE.
set -eu

: "${HRIS_WEB_IMAGE:?HRIS_WEB_IMAGE is not set}"
export HRIS_WEB_IMAGE

if [ ! -f .env.prod ]; then
    echo "The backend has not been deployed yet. The image is published; the backend deployment will start it."
    exit 0
fi

. deploy/common.sh
docker_login

compose pull --policy missing web
compose up -d --no-build --no-deps web
wait_until_up

# Recorded only after it works, so later backend releases keep this frontend.
sed -i "s|^HRIS_WEB_IMAGE=.*|HRIS_WEB_IMAGE=$HRIS_WEB_IMAGE|" .env.prod
