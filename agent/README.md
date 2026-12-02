# Agent

A single static binary that runs on every monitored host. Every 30 seconds it
samples the host and its Docker containers and posts one JSON report to the
API.

## What it collects

| Source | Data |
| --- | --- |
| `/proc`, `/sys` | CPU %, memory %, load average, uptime, CPU temperature (when the board has a thermal zone) |
| Mounted filesystems | Used % per real disk; one entry per block device, read-only and memory-backed filesystems are skipped |
| apt | Pending upgrades with current and new version (`apt-get --simulate upgrade`, no root, refreshed every 15 minutes) and the `reboot-required` flag |
| Docker socket | Every container: name, compose project and service, image, its registry digest, version and source repository (OCI labels; without a version label, the image's own `NAME_VERSION` variable), status, restart count, exit code, start and finish time, CPU % and memory |

The report format is defined in [`internal/report`](internal/report/report.go).

## Design notes

- **No Docker SDK.** Four read-only calls over the unix socket with `net/http`.
  The binary stays small and the CPU calculation is visible in one file.
- **CPU is a delta between two reports**, i.e. an average over the interval,
  not an instantaneous spike.
- **Collecting and sending are separate loops.** A hanging API never delays a
  sample. Up to 100 reports wait in memory; when the buffer is full the oldest
  one is dropped.
- **Retry policy.** Network errors, `5xx` and `429` are retried with
  exponential backoff (1 s to 5 min, jitter, `Retry-After` honoured). `422`
  drops the report, otherwise one bad payload would block the queue forever.
  `401` waits the maximum interval: a wrong token does not fix itself.
- **"Unknown" is not "zero".** No apt means `pending_updates: null`. An
  unreachable Docker daemon omits `containers` entirely, so the API does not
  mark every container as removed during a Docker restart.

## Configuration

| Variable | Default | Meaning |
| --- | --- | --- |
| `API_URL` | required | Base URL of the API |
| `HOST_TOKEN` / `HOST_TOKEN_FILE` | required | Token from `php artisan host:create <name>`; the file form keeps it out of the environment |
| `INTERVAL` | `30s` | Time between reports |
| `UPDATES_INTERVAL` | `15m` | How often apt is asked |
| `DOCKER_SOCKET` | `/var/run/docker.sock` | Docker Engine socket |
| `UPDATES_ENABLED` | `false` | Accept update and rollback commands, see below |
| `UPDATE_ALLOWED_DIRS` | required with updates | Colon-separated directories; only compose projects under them are touched |
| `STATE_DIR` | `/var/lib/homelab-agent` | Rollback records and pre-update archives |
| `COMMANDS_INTERVAL` | `10s` | How often the agent asks the API for commands |
| `HOST_PROC`, `HOST_SYS`, `HOST_ETC`, `HOST_VAR`, `HOST_ROOT` | `/proc`, `/sys`, `/etc`, `/var`, empty | Where the host's directories are mounted when the agent itself runs in a container |

## Updating containers

Off by default: out of the box the agent only reads. With
`UPDATES_ENABLED=true` it also asks the API for commands every ten seconds and
executes two of them, `update` and `rollback`, for one container at a time.
The agent opens no port; it is always the one that calls.

A command names a container and nothing else. The project directory, the
compose files and the service name are read from that container's own compose
labels and must lie under `UPDATE_ALLOWED_DIRS` (symlinks are resolved), so
the API cannot point the agent at an arbitrary path or make it run an
arbitrary command.

An update is what a careful person would type:

1. tag the running image, so it survives `docker image prune`;
2. `docker compose pull <service>` while the old version keeps running;
3. if the service asks for it, stop it and archive its data (below);
4. `docker compose up -d <service>`;
5. wait until the container is healthy, or stays up for 20 seconds when it
   has no health check. Otherwise the command fails and the log says why.

While a command runs the agent tells the API which step it is on and repeats
that every ten seconds, so the dashboard can tell a long download from an
agent that went away.

Nothing is rolled back automatically: whether a failed start is worth going
back for is a human decision. A rollback points the image reference at the
previous image again (no file is edited), restores the archive if there is
one and recreates the service. It goes one step back.

A service whose new version may migrate its data in a way the old one cannot
read asks for a cold copy with two labels in its compose file:

```yaml
services:
  homeassistant:
    labels:
      # relative to the compose project directory, comma-separated
      homelab-monitor.update.backup: config
      homelab-monitor.update.backup-exclude: config/backups
```

Requirements: the `docker` CLI with the compose plugin on the host, read
access to the project directories and write access to `STATE_DIR`. Under
systemd that means the drop-in [`deploy/updates.conf`](deploy/updates.conf),
which runs the agent as root; read its header before installing it. The
container image cannot update anything: it has no docker CLI.

## Try it without an API

```sh
make agent-build
./agent/dist/agent-linux-amd64 --once --stdout | jq
```

## Build and test

Go is not required on the host; both targets run in a container.

```sh
make agent-test    # gofmt, go vet, go test
make agent-build   # linux/amd64, linux/arm64, darwin/arm64 into agent/dist/
```

## Install on a Raspberry Pi

```sh
sudo install -m 0755 agent-linux-arm64 /usr/local/bin/homelab-agent
sudo useradd --system --no-create-home --shell /usr/sbin/nologin homelab-agent
sudo install -d -m 0750 -o root -g homelab-agent /etc/homelab-agent
sudo install -m 0640 -o root -g homelab-agent deploy/agent.env.example /etc/homelab-agent/agent.env
echo '<token>' | sudo install -m 0640 -o root -g homelab-agent /dev/stdin /etc/homelab-agent/token
sudo install -m 0644 deploy/homelab-agent.service /etc/systemd/system/
sudo systemctl daemon-reload && sudo systemctl enable --now homelab-agent
journalctl -u homelab-agent -f
```
