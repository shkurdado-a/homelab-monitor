#!/bin/sh
# POSTGRES_DB creates a single database. The stack needs four: one per service
# plus a throwaway twin for each test suite.
#
# The entrypoint runs this script only when the data volume is empty. After
# editing it, recreate the volume: `make down` and
# `docker volume rm homelab-monitor_postgres-data`.
set -eu

for db in notifier monitor_test notifier_test; do
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
        -c "CREATE DATABASE \"$db\" OWNER \"$POSTGRES_USER\""
done
