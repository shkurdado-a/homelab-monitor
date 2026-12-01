#!/bin/sh
# Deploys the version named by IMAGE_TAG in .env: pull, start, wait until
# everything is healthy, check the API from the outside.
set -eu
cd "$(dirname "$0")"

[ -f .env ] || { echo "error: no .env here; copy .env.example and fill it in" >&2; exit 1; }

port=$(sed -n 's/^HTTP_PORT=//p' .env)
tag=$(sed -n 's/^IMAGE_TAG=//p' .env)

echo "Deploying ${tag}"
docker compose pull --quiet
# Migrations run in the one-shot "migrate" service; the application
# containers are recreated only after it has succeeded.
docker compose up --detach --wait --remove-orphans

if wget -q -O /dev/null "http://127.0.0.1:${port:-8080}/api/health"; then
    echo "OK: ${tag} is up, /api/health answers"
else
    echo "error: the stack started but /api/health does not answer" >&2
    docker compose ps
    exit 1
fi
