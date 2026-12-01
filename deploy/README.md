# Deployment

Runs the images published by CI. Written for a Raspberry Pi 5 with 8 GB, but
nothing here is specific to it.

## Before the first start on a Raspberry Pi

- **Page size.** Raspberry Pi OS on a Pi 5 uses a kernel with 16 KB memory
  pages, which some software built with jemalloc refuses to run on. Check
  with the same image the stack uses:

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

```sh
git clone https://github.com/shkurdado-a/homelab-monitor.git
cd homelab-monitor/deploy
cp .env.example .env && chmod 600 .env   # fill in; see the comments inside
./deploy.sh
```

`IMAGE_TAG` in `.env` names the build: a commit tag such as `sha-1a2b3c4`
from the CI run, never `main`. The file then says exactly what is running,
and a rollback is changing one line back and running `./deploy.sh` again.

On every start a one-shot `migrate` service applies PostgreSQL and ClickHouse
migrations and creates the dashboard account from `ADMIN_EMAIL` if it does
not exist. The application containers start only after it has succeeded.

The stack publishes one port, `HTTP_PORT`. It serves plain HTTP: reach it
over a private network such as Tailscale, or put a TLS-terminating proxy in
front of it. `APP_URL` must be the address typed into the browser, otherwise
logging in will not work.

## Add a host

```sh
docker compose exec api php artisan host:create pi
```

prints a token once. Install the agent on that machine as described in
[../agent/README.md](../agent/README.md); the binary is an artifact of the CI
run, the same code is also published as the `agent` image.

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
