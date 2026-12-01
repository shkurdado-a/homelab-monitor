# Homelab Monitor

[![CI](https://github.com/shkurdado-a/homelab-monitor/actions/workflows/ci.yml/badge.svg)](https://github.com/shkurdado-a/homelab-monitor/actions/workflows/ci.yml)

Monitoring for a few machines at home: what runs where, what needs an update
or a reboot, where the load is, and a Telegram message when something breaks.

A small Go agent on every host reports metrics and Docker containers. A
Laravel API stores them, evaluates alert rules and hands alerts to a separate
notifier service through a transactional outbox and RabbitMQ. A Vue dashboard
shows the result.

```mermaid
flowchart LR
    agent["Agent (Go)<br>one per host"] -- "POST /api/v1/ingest<br>every 30 s" --> api

    subgraph server [Server]
        api["API (Laravel)"]
        pg[("PostgreSQL<br>state, alerts, outbox")]
        redis[("Redis<br>buffer, queues, sessions")]
        ch[("ClickHouse<br>metric history")]
        relay["Outbox relay"]
        mq{{RabbitMQ}}
        notifier["Notifier (Laravel)<br>own database"]
        web["Dashboard (Vue)"]

        api --> pg
        api -- metrics --> redis -- "batch every 5 s" --> ch
        pg -- outbox rows --> relay -- "publisher confirms" --> mq --> notifier
        web -- "session cookie" --> api
    end

    notifier --> telegram([Telegram])
```

## What it does

- **Hosts**: CPU, memory, disks, temperature, load, uptime, pending apt
  updates and the "reboot required" flag.
- **Containers**: status, restarts, exit code, CPU and memory, grouped by
  compose project; whether a newer image exists in the registry.
- **Alerts**: host went silent, container restarted, and your own rules such
  as `disk.used_pct > 90 for 5 minutes`, evaluated per mount point or
  container. One message when it starts, one when it ends.
- **History**: per-minute aggregates in ClickHouse, charts for an hour, a day
  and a week.
- **Prometheus and Grafana** next to it, for comparison with the standard
  stack: the same machine seen by node_exporter and cAdvisor, and a Grafana
  dashboard that reads the project's own ClickHouse tables.

## Try it

Requirements: Docker with Compose, `make`. Nothing else is installed on the
host; PHP, Go and Node run in containers.

```sh
git clone https://github.com/shkurdado-a/homelab-monitor.git
cd homelab-monitor
make up          # builds, starts and waits until every service is healthy
make agent-up    # registers this machine as host "dev" and starts the agent
```

Open <http://localhost:8080> and sign in with `admin@example.com` / `admin`
(a development default from `.env.example`). Grafana is at `/grafana`
(`admin` / `admin`), the queue dashboard at `/horizon`.

Without a Telegram token alerts are written to the notifier's log
(`make logs s=notifier`). To get real messages, put `TELEGRAM_BOT_TOKEN` and
`TELEGRAM_CHAT_ID` into `.env` and run `make up` again.

```sh
make test        # API and notifier: Pest against real PostgreSQL, Redis, ClickHouse
make web-test    # dashboard: vue-tsc and Vitest
make agent-test  # agent: gofmt, go vet, go test
make lint        # Pint and Larastan
```

## How the interesting parts work

The reasons behind every choice are in [docs/decisions.md](docs/decisions.md).
The short version:

- **An alert is never lost and never sent twice.** The alert row and its
  event are written in one transaction (transactional outbox). A relay
  publishes events to RabbitMQ with publisher confirms and marks a row as sent
  only after the broker has acknowledged it. Delivery is therefore
  at-least-once, and the notifier makes it effectively-once by recording each
  event id in the same transaction as the delivery.
- **One firing alert per rule, host and target** is guaranteed by a partial
  unique index, not by a check in PHP that two workers could pass at once.
- **Ingestion does not wait for ClickHouse.** Samples go to a Redis list; a
  job moves them in batches. The batch is taken atomically into an
  "in flight" list and removed only after ClickHouse has accepted it, so a
  crash between the two repeats the insert instead of losing it, and
  ClickHouse deduplicates the repeat.
- **Failed deliveries retry through a TTL queue** and end up in a dead-letter
  queue after five attempts, where they can be inspected.
- **"Unknown" is not "zero".** No apt on the host means no number, not "0
  updates"; a silent host's containers are "unknown", not "running".
- **The agent is one static binary** with no Docker SDK: four read-only calls
  over the unix socket. It buffers reports while the API is unreachable.

## Layout

```
agent/     Go agent, one static binary per host
api/       Laravel: ingestion, alert rules, outbox, relay, dashboard API
notifier/  Laravel console service: RabbitMQ -> Telegram, its own database
web/       Vue 3 dashboard (Pinia, ECharts)
dev/       local development stack: compose, nginx, Prometheus, Grafana
deploy/    self-contained production bundle: compose file, service config, deploy script
docs/      decisions and their reasons
```

## Running it for real

Every push to `main` builds `linux/amd64` and `linux/arm64` images on native
runners and publishes them to GHCR, tagged with the commit. `deploy/` holds a
compose file that runs those images, with ClickHouse limited for a Raspberry
Pi. See [deploy/README.md](deploy/README.md) and
[agent/README.md](agent/README.md).

## License

[MIT](LICENSE)
