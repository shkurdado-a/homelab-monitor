# Agent

A single static binary that runs on every monitored host. Every 30 seconds it
samples the host and its Docker containers and posts one JSON report to the
API.

## What it collects

| Source | Data |
| --- | --- |
| `/proc`, `/sys` | CPU %, memory %, load average, uptime, CPU temperature (when the board has a thermal zone) |
| Mounted filesystems | Used % per real disk; one entry per block device, read-only and memory-backed filesystems are skipped |
| apt | Number of pending upgrades (`apt-get --simulate upgrade`, no root, refreshed every 15 minutes) and the `reboot-required` flag |
| Docker socket | Every container: name, compose project and service, image and its registry digest, status, restart count, exit code, start and finish time, CPU % and memory |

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
| `HOST_PROC`, `HOST_SYS`, `HOST_ETC`, `HOST_VAR`, `HOST_ROOT` | `/proc`, `/sys`, `/etc`, `/var`, empty | Where the host's directories are mounted when the agent itself runs in a container |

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
