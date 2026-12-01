# Deployment

Runs the images published by CI. Written for a Raspberry Pi 5 with 8 GB, but
nothing here is specific to it.

## Before the first start on a Raspberry Pi

- **Page size.** Raspberry Pi OS on a Pi 5 uses a kernel with 16 KB memory
  pages, which some software built with jemalloc refuses to run on. Every
  image of this stack was checked on such a kernel (Pi 5, Debian 13). To
  repeat the check with the image the stack uses:

  ```sh
  docker run --rm clickhouse/clickhouse-server:25.8-alpine clickhouse-local -q "SELECT version()"
  ```

  If it fails with "Unsupported system page size", add `kernel=kernel8.img`
  to `/boot/firmware/config.txt` and reboot.
- **Container memory accounting.** If `docker info` warns "No memory limit
  support", add `cgroup_enable=memory cgroup_memory=1` to
  `/boot/firmware/cmdline.txt` and reboot. Without it container memory is
  reported as zero and the ClickHouse limit below does nothing.
- **Disk.** PostgreSQL and ClickHouse write continuously. Keep Docker's data
  on an SSD, not on the SD card (`lsblk`, `docker info | grep Root`).

## Start

This directory is self-contained: nothing outside it is needed on the
server. Copy it there (or clone the repository and use it in place), then:

```sh
cp .env.example .env && chmod 600 .env   # fill in; see the comments inside
./deploy.sh
```

`IMAGE_TAG` in `.env` names the build: a commit tag such as `sha-1a2b3c4`
from the CI run, never `main`. The file then says exactly what is running,
and a rollback is changing one line back and running `./deploy.sh` again.

On every start a one-shot `migrate` service applies PostgreSQL and ClickHouse
migrations and creates the dashboard account from `ADMIN_EMAIL` if it does
not exist. The application containers start only after it has succeeded.

## Access

The stack publishes one port, `HTTP_PORT`, as plain HTTP and by default on
loopback only. A proxy on the same machine terminates TLS and faces the
network. With Tailscale that is one command, and the dashboard is reachable
from the tailnet only:

```sh
sudo tailscale serve --bg --https=8444 http://127.0.0.1:8090
```

- `APP_URL` must be exactly the address typed into the browser
  (`https://<machine>.<tailnet>.ts.net:8444`), otherwise logging in will not
  work. With an `https://` address the session cookie is HTTPS-only.
- `TRUSTED_PROXIES=*` makes the API believe the proxy's `X-Forwarded-*`
  headers. That is safe exactly while the port is bound to loopback.
- Without a proxy: `HTTP_BIND=0.0.0.0`, an `http://` `APP_URL` and an empty
  `TRUSTED_PROXIES`. Do this on a trusted network only.

## Add a host

```sh
docker compose exec api php artisan host:create pi
```

prints a token once. Install the agent on that machine as described in
[../agent/README.md](../agent/README.md). The binary is an artifact of the CI
run; it can also be copied out of the published image, which needs no
GitHub login and matches the deployed version:

```sh
id=$(docker create ghcr.io/shkurdado-a/homelab-monitor/agent:sha-1a2b3c4)
docker cp "$id:/agent" ./homelab-agent && docker rm "$id"
```

An agent on the same machine as the stack reports to
`http://127.0.0.1:<HTTP_PORT>`; agents elsewhere use `APP_URL`.

## Backup

Everything worth keeping is in PostgreSQL: hosts and their tokens, alert
rules, alert history, the dashboard account, the notifier's delivery log.
Dump it from the running stack; the result is a consistent snapshot:

```sh
docker compose exec -T postgres pg_dumpall -U monitor --clean | gzip > monitor.sql.gz
```

Metrics in ClickHouse, the Redis buffer and RabbitMQ queues are not worth
backing up: they refill within minutes of a restart. Keep a copy of `.env`
as well: `APP_KEY` and the passwords are not stored anywhere else.

## Update

Change `IMAGE_TAG` in `.env`, then `./deploy.sh`.

## Memory

`clickhouse/low-memory.xml` caps ClickHouse at a quarter of the machine's RAM
and removes its system log tables, which otherwise write to disk around the
clock. Compose adds a hard limit of 2 GB on top.

## Not included

Prometheus and Grafana are part of the development stack (`../dev`). The
dashboard's "Grafana" link works when a container named `grafana` is attached
to this stack's network; without one it answers 502.
