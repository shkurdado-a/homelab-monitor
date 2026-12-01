#!/bin/sh
# Starts the broker and makes sure the application user exists.
#
# A broker that loads definitions at boot does not seed the default user, so
# RABBITMQ_DEFAULT_USER/PASS alone would leave a fresh installation with no
# account at all. The definitions file cannot carry the user either: it is
# under version control and the password is not. So the user is created here,
# on every start, which also makes .env the single source of the password:
# change it there, restart, and the broker follows.
set -eu

# The health check looks for this file: logging in works one command before
# the permissions are set, and a client that connects in between is refused.
ready=/tmp/rabbitmq-ready
rm -f "$ready"

docker-entrypoint.sh rabbitmq-server &
server=$!
trap 'kill -TERM "$server" 2>/dev/null' TERM INT

# Not a single rabbitmqctl call before the broker listens: on an empty volume
# the first Erlang process to start creates the cookie file, and one created
# here, by root, is unreadable for the broker, which then refuses to start.
until nc -z 127.0.0.1 5672 2>/dev/null; do
    kill -0 "$server" 2>/dev/null || exit 1
    sleep 1
done
rabbitmqctl -q await_startup

user=$RABBITMQ_DEFAULT_USER
rabbitmqctl -q add_user "$user" "$RABBITMQ_DEFAULT_PASS" 2>/dev/null ||
    rabbitmqctl -q change_password "$user" "$RABBITMQ_DEFAULT_PASS"
rabbitmqctl -q set_user_tags "$user" administrator
rabbitmqctl -q set_permissions -p / "$user" '.*' '.*' '.*'
touch "$ready"
echo "start.sh: user \"$user\" is ready"

# The first wait returns when a signal arrives; the second one waits for the
# broker to finish shutting down.
wait "$server" || true
wait "$server" 2>/dev/null || true
