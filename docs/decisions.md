# Decisions

Why things are the way they are. One section per piece of work, newest last.

## Skeleton and Docker Compose

- **Everything runs in containers.** The host needs only `docker` and `make`.
  The same PHP version and extensions run on a laptop, in CI and on the
  Raspberry Pi, so "works on my machine" bugs have nowhere to come from.
- **Multi-stage Dockerfile.** `dev` carries Composer and expects bind-mounted
  code; `prod` contains code and production dependencies only, no Composer, no
  tests, and runs as `www-data`. Dependencies are installed in a separate
  `vendor` stage keyed on `composer.lock`, so a code change does not reinstall
  them.
- **Healthcheck vs `depends_on`.** `depends_on` alone orders container *start*;
  a started PostgreSQL still refuses connections for a few seconds. Every
  service has a healthcheck and dependants wait for `service_healthy`, so
  `make up` returns only when the stack can serve a request. The api check is
  cheap (is php-fpm listening?), the nginx check goes end to end through
  `/api/health`.
- **`/api/health` touches no dependency.** A restarting database must not mark
  the API container unhealthy and take nginx down with it.
- **Data in named volumes, code bind-mounted.** Data must survive
  `docker compose down` and must not depend on host file ownership; code must
  be editable live. Dev containers run as the host UID so files created by
  artisan or Composer are not root-owned.
- **No `api/.env`.** The app reads real environment variables, exactly as it
  will when started from an image. One root `.env` feeds Compose; only
  `.env.example` is tracked.
- **Tests on real PostgreSQL**, in a separate `monitor_test` database: the
  schema uses jsonb and partial indexes that SQLite cannot emulate. Test
  settings are `<server>` entries in `phpunit.xml` because container variables
  beat `<env>`; `Tests\TestCase` refuses to boot against a non-test database.
- **nginx resolves the upstream per request** (Docker DNS + a variable in
  `fastcgi_pass`), so recreating the api container does not need an nginx
  restart.
- **Only nginx is published on all interfaces.** Database and broker ports
  bind to 127.0.0.1 for local debugging.

## Agent

- **Go, one static binary.** Nothing to install on a monitored host besides
  the file and a systemd unit; cross-compiling for the Pi is one env variable.
- **Standard library instead of the Docker SDK.** The agent needs four GET
  requests. The SDK would add dozens of transitive dependencies for that.
- **Container CPU is computed between agent cycles**, from the cumulative
  counters of two consecutive reports. Asking Docker for a ready-made delta
  blocks one second per container.
- **Bounded buffer, oldest dropped first.** For monitoring, the latest sample
  is worth more than a complete backlog, and an agent must never be the
  process that eats the host's memory.
- **The API's answer decides the retry**: retry on network errors, 5xx and
  429; drop on 422; back off fully on 401.
- **Absent is different from empty.** `containers` is omitted when Docker is
  unreachable; `pending_updates` is null without apt.

## Ingestion

- **Current state in PostgreSQL, history in ClickHouse.** The host list reads
  one row per host; charts read aggregates. A report therefore splits in two:
  upserts into `host_states` and `containers`, and metric samples appended to
  a Redis list on their way to ClickHouse.
- **202 Accepted, not 200.** The state is stored when the agent gets its
  answer, the metrics are only queued. 202 says exactly that.
- **A report delivered twice is harmless for state**: everything is an upsert
  inside one transaction. Metrics pushed twice would be duplicated in the raw
  table; that is accepted, because the push happens after the commit and an
  agent retries only when it did not get an answer.
- **Host tokens are stored as sha256.** A 48-character random token cannot be
  brute-forced, so a slow password hash buys nothing and would prevent the
  indexed lookup by hash that every request needs.
- **A host is not a user.** The token middleware puts the host into request
  attributes and never touches the auth guard.
- **Rate limit per host.** Keyed by host id, not IP: hosts can share an address
  behind NAT, and one looping agent must not block the others. The limit
  leaves room to replay a buffer after an outage; the agent honours
  `Retry-After`.
- **`last_seen_at` is server time, `collected_at` is agent time.** Liveness
  must not depend on a remote clock; a chart point must sit where the sample
  was actually taken, even if the report arrived an hour later.
- **Removed containers are marked, not deleted**, and only when the report
  contains a container list at all. A report without one means "Docker did
  not answer", not "no containers".
- **Schema changes relative to the first draft**: latest CPU, memory and disks
  are kept in PostgreSQL so the dashboard needs no ClickHouse query for the
  host card; `image_checks` holds only what the registry says, since the same
  image can be at different versions on different hosts; alert rules have a
  severity; built-in alerts are rows in `alert_rules`, so `alerts.rule_id` is
  never NULL and the partial unique index on firing alerts actually works.

## Alerts and the transactional outbox

- **The dual write problem.** Firing an alert means two things: a row in
  `alerts` and a message to the notifier. Doing them one after another has no
  safe order. Save, then publish: a crash in between leaves an alert nobody
  hears about. Publish, then save: a rollback announces an alert that does
  not exist. A broker cannot join a PostgreSQL transaction.
- **Outbox.** The event is written to an `outbox` table in the same
  transaction as the alert. Either both rows exist or neither. Publishing
  becomes a separate, retryable step.
- **The database decides who fires.** "Is there a firing alert already?" is
  answered by a partial unique index on `(rule_id, host_id, target) WHERE
  status = 'firing'` and `INSERT ... ON CONFLICT DO NOTHING`, not by a SELECT
  beforehand. Two evaluators racing each other produce one alert and one
  event. Resolving uses `UPDATE ... WHERE status = 'firing'` and checks the
  affected row count for the same reason.
- **Events are self-contained.** The payload carries the host name, the rule
  and the alert as they were when it happened. The consumer never calls back.
- **`host.down` reads PostgreSQL only** (`hosts.last_seen_at`), so the most
  important alert does not depend on ClickHouse being up.

## Outbox relay

- **At-least-once.** A row is marked published only after the broker
  confirmed it. A crash between the confirmation and the commit publishes the
  row again with the same id. Duplicates are possible; losses are not.
- **`FOR UPDATE SKIP LOCKED`.** Each relay locks the rows it picked; another
  relay skips them instead of waiting. Several relays can run without
  coordination and without publishing a row twice.
- **Publisher confirms plus `mandatory`.** A confirm alone only means the
  broker took the message. Published to an exchange with no matching queue,
  it is confirmed and dropped. With `mandatory` such a message is returned
  and treated as a failure.
- **A failed event backs off on its own** (`attempts`, `available_at`,
  exponential up to five minutes) and does not block the events behind it.
  The price is ordering: consumers must not assume events arrive in order.
- **Topology belongs to the broker.** Exchanges, queues and bindings are
  loaded from `deploy/rabbitmq/definitions.json` at boot. The publisher starts
  before the consumer exists, and nothing may be lost in that window; it also
  keeps queue arguments in exactly one place.
- **Graceful shutdown.** SIGTERM raises a flag; the batch in flight is
  confirmed and committed before the process exits.

## Notifier

- **A separate service with its own database.** It shares nothing with the
  API except the event contract. The API does not know the notifier exists;
  adding a second consumer is a new queue binding, not a code change.
- **Exactly-once delivery does not exist; idempotency does.** The relay may
  publish twice and the broker redelivers anything unacknowledged. The
  handler inserts the event id into `processed_events` with `ON CONFLICT DO
  NOTHING` before sending. A duplicate gets zero rows and is acknowledged
  without sending.
- **Claim, send, commit, ack.** The claim and the send share a transaction:
  if Telegram fails, the claim is rolled back and the retry is not mistaken
  for a duplicate. A crash after the send but before the commit sends the
  notification twice. The other order would lose it, and for an alert a
  duplicate is the cheaper mistake.
- **Manual ack and prefetch 10.** A message is acknowledged only after it is
  handled; prefetch keeps one consumer from hoarding the queue.
- **Delayed retry without plugins.** A rejected message is dead-lettered to a
  queue with a 30-second TTL that nobody consumes, and expires back into the
  work queue. The broker counts the round trips in the `x-death` header.
- **Dead-letter queue after five attempts**, and immediately for malformed
  messages: a retry cannot fix a broken payload, and a poison message must
  not circulate forever.
- **Works without a bot.** With no Telegram token, notifications go to the
  log, so the pipeline can be run and tested end to end locally.

## ClickHouse and batched writes

- **Why ClickHouse next to PostgreSQL.** One host with twenty containers
  produces about 130 000 samples a day. Charts need "average and maximum per
  minute for a week", which a columnar store answers from a few compressed
  ranges. PostgreSQL keeps what is small and transactional.
- **`ORDER BY (host, metric, target, ts)`** mirrors the main query: one series
  over a period. It is the hardest thing to change later, so it was decided
  first. `target` (mount point or container) is a column, not a label,
  because the aggregate groups by it: averaging `/` with `/boot` is noise.
- **Raw data for 90 days, per-minute aggregates for a year**, both by TTL.
- **`AggregatingMergeTree` stores states, not numbers.** An average of
  averages is wrong; merged `avg` states are exact. The materialized view
  sees one inserted block at a time, so a minute can be split over several
  rows until a merge: every read uses `GROUP BY` with `avgMerge`/`maxMerge`.
- **"Too many parts".** Every INSERT becomes a part on disk and parts are
  merged in the background. Many small inserts outrun the merges. Hence the
  buffer: agents' rows collect in a Redis list and one job writes up to
  10 000 of them per INSERT every five seconds.
- **Why not `async_insert`.** It batches inside ClickHouse. When ClickHouse
  restarts there is nowhere to put the rows. A buffer in Redis keeps
  ingestion answering while ClickHouse is down; verified by stopping the
  container: the list grows and drains after the restart.
- **Taking a batch is atomic and crash-safe.** A Lua script moves rows from
  the buffer to an in-flight list in one step, so no ingest can slip between
  the read and the trim. The in-flight list is deleted only after ClickHouse
  accepted the insert. After a failure the same batch is retried unchanged,
  and the table's deduplication window ignores an identical block, so a
  retry after a lost answer does not double the data.
- **`ShouldBeUnique` with an expiring lock.** Two flushes at once would replay
  the same in-flight batch. The lock expires after a minute so a killed
  worker cannot block all later flushes.
- **One schema file, applied by `clickhouse:migrate`.** Idempotent
  `CREATE ... IF NOT EXISTS` statements serve dev, CI and the Pi alike,
  instead of a dev-only init script that would drift from production.
- **Chart resolution is capped at 720 points.** The endpoint widens the bucket
  with the range: one minute for an hour, two for a day, fifteen for a week.
- **Tests run against a real ClickHouse** in a `monitor_test` database, for
  the same reason they run against a real PostgreSQL.

## Metric rules, container restarts, image updates

- **"Held for the whole window" is checked with one extreme.** For `>` the
  lowest minute average in the window must exceed the threshold; for `<` the
  highest must be below it. One query per rule returns min, max, latest value
  and the number of minutes with data for every series.
- **No data is not a met condition.** A window needs at least 80 % of its
  minutes to fire, which tolerates a single lost report but not a silent
  host. Without ClickHouse nothing fires and nothing resolves.
- **Resolve on the latest minute, fire on the whole window.** An alert closes
  only when the newest value is back to normal; an incomplete window with a
  bad value keeps it open. This asymmetry prevents flapping.
- **Rules are evaluated per target.** A disk rule fires separately for every
  mount point, a container rule for every container, each with its own
  firing alert.
- **A restart is an event, not a condition.** `container.restarted` fires when
  Docker's restart counter grew between two reports, inside the ingest
  transaction. It closes silently after ten quiet minutes, so a container in
  a restart loop sends one message per period instead of one per restart.
- **Deleting or disabling a rule resolves its alerts**, with an event: whoever
  was told about a problem is also told it is over.
- **Image updates are checked by the API, hourly.** Agents stay small and
  need no access to registries; an image used on several hosts is checked
  once. The check is a HEAD request for the manifest and reads
  `Docker-Content-Digest`.
- **The `Accept` header lists manifest lists and OCI indexes first.** Docker
  stores the digest of the multi-platform list; without those types the
  registry answers with one platform's manifest and the digests never match.
- **Authentication follows the registry's own challenge**: an anonymous
  request, a 401 with `WWW-Authenticate`, a token from the realm it names.
  One code path serves Docker Hub, GHCR and lscr.io.
- **A failed check is recorded as an error, not as "up to date"**, and keeps
  the last known digest. "Update available" is derived per container, by
  comparing its own digest with the registry's.

## Prometheus and Grafana

- **The standard stack runs next to the home-grown one, on purpose.** In
  production the answer to "how do you monitor this" is Prometheus and
  Grafana. Building a small version of the same thing shows what those tools
  do under the hood; running both shows where they differ.
- **Pull versus push.** Prometheus scrapes exporters on a schedule and learns
  about a dead target by failing to reach it. The Homelab Monitor agent
  pushes, which works from behind NAT and over a tailnet without opening
  ports on the monitored host, at the price of a "host went silent" check on
  the server.
- **Grafana reads both stores**: Prometheus natively and ClickHouse through
  the official plugin. The ClickHouse dashboard queries `metrics_1m` with
  `GROUP BY` and `-Merge`, like the API does.
- **Everything is provisioned from files.** Datasources and dashboards are in
  the repository; a fresh `make up` gives a working Grafana with no clicking.
- **Community dashboards are downloaded, not committed.** A one-shot service
  fetches "Node Exporter Full" into a volume before Grafana starts and keeps
  it there, so the stack also starts offline after the first run.
- **Remote hosts are added by dropping a file** into
  `dev/prometheus/targets/`; `file_sd_configs` reloads it without a restart.

## Dashboard

- **Session cookie, not a token in JavaScript.** The dashboard is a
  first-party SPA on the same origin as the API, so it uses Sanctum's SPA
  authentication: an HttpOnly session cookie plus the XSRF header. A token in
  `localStorage` would be readable by any script on the page.
- **One origin in development too.** nginx proxies `/` to the Vite dev server
  and `/api` to Laravel, so cookies, CSRF and routing behave as in production
  and there is no CORS configuration to get wrong.
- **Sanctum's CSRF route lives under `/api/v1`**, so the reverse proxy needs
  one rule for Laravel instead of two.
- **Agents and the dashboard authenticate differently on purpose.** A host
  token can only post reports; it is not accepted by any read endpoint.
- **The first account comes from `ADMIN_EMAIL`/`ADMIN_PASSWORD`** and is
  created by `make up` only if missing, so a fresh clone can be logged in to
  and a changed password is never overwritten.
- **The summary is computed on the server.** KPI numbers and the "Needs
  attention" list come from one endpoint; the browser does not re-derive
  alert logic from raw rows.
- **A silent host's last state is not current state.** Its containers are
  shown as "unknown", greyed out, and are not counted as running or failed.
- **"Unknown" stays visible as unknown**: no apt means "No data", not zero
  updates; an image that cannot be checked says "Not checked", not "Up to
  date".
- **Exit code 0 is a finished job, not a problem.** The agent reports the
  exit code so that a one-shot container does not sit in the problem list
  forever.
- **Sparklines are plain SVG, charts are ECharts**, imported piecewise and
  split into their own chunk, loaded only by the host page.
- **Filtering, grouping and formatting are pure functions** in `web/src/lib`
  with unit tests; components only render their result.
- **No product logos.** The design mock-up used them; they are trademarks, so
  the table shows a generic icon per kind of software instead.
- **Polling every 30 seconds, paused while the tab is hidden.** The agent
  reports at the same interval; a WebSocket would add a moving part for no
  fresher data.

## CI and deployment

- **Tests in CI run against the same engines as production**: PostgreSQL,
  Redis and ClickHouse as service containers. SQLite would not even create
  the schema.
- **Each architecture is built on a runner of that architecture.** The arm64
  image is built on `ubuntu-24.04-arm`, not under QEMU, where compiling PHP
  extensions takes several times longer. Each build pushes by digest; a
  final job joins the two digests into one multi-arch tag.
- **Images are published only from `main` and only after every check is
  green.** Pull requests build and test, they never push.
- **A deployment pins a commit tag, not `latest`.** What runs is written in
  one line of `.env`; a rollback is that line changed back.
- **Migrations are a one-shot service every other container depends on.**
  New code never starts against an old schema, and a failed migration stops
  the rollout instead of producing a half-working stack.
- **One production image serves the dashboard and proxies the API.** There
  is a single published port and no separate reverse proxy to configure.
- **Deployment is a script run on the server, not a push from CI.** The
  server sits in a private network; giving a public CI runner a way in would
  be the largest attack surface of the whole project.
- **ClickHouse is limited twice**: its own memory ceiling, so it degrades
  gracefully, and a container limit, so a mistake in the first cannot take
  the machine down. Its system log tables are removed: on a small disk they
  outgrow the data they describe.

### `deploy/` is self-contained and loopback-only by default

- The PostgreSQL init script and the RabbitMQ topology moved from `dev/` to
  `deploy/`; the dev stack mounts them from there. A server needs a copy of
  one directory, not a checkout, and there is still a single copy of each
  file, so the two stacks cannot drift apart.
- The published port binds to `127.0.0.1` unless `HTTP_BIND` says otherwise.
  The expected setup is a TLS proxy on the same host (`tailscale serve`):
  the dashboard gets HTTPS and is reachable from the tailnet only, while the
  stack itself stays plain HTTP.
- `X-Forwarded-*` headers are trusted only when `TRUSTED_PROXIES` is set.
  Trusting them unconditionally would let any client that can reach the
  port choose its own address and so reset the login throttle.
- The session cookie's `Secure` flag follows the scheme of `APP_URL`, so an
  HTTPS installation needs no extra setting and an HTTP one keeps working.
- On the machine that runs the stack the agent is still a systemd binary,
  not a container: it counts pending upgrades with the host's `apt-get`,
  which a container does not have, and it keeps reporting when Docker
  itself is down.
- RabbitMQ's application user is created by `deploy/rabbitmq/start.sh` on
  every start. A broker that loads definitions at boot does not seed the
  default user, so a fresh installation had no account at all and the
  notifier was refused; an old dev volume, seeded before the definitions
  file existed, hid this. The password cannot live in the tracked
  definitions file, and setting it on every start makes `.env` its single
  source. The health check waits for a marker the script leaves once the
  user and its permissions are in place.

## Updating containers from the dashboard

- **The agent pulls commands; nothing is pushed to it.** A host behind NAT or
  a tailnet needs no open port, and the API holds no credentials for any
  host. The cost is a delay of up to ten seconds before a command starts.
- **Off by default, enabled on the host, not in the API.** An update is
  remote control of a machine. The switch (`UPDATES_ENABLED`) and the scope
  (`UPDATE_ALLOWED_DIRS`) live in the agent's own configuration, so taking
  over the API alone does not grant it. The agent reports per container
  whether it would act, and the dashboard shows the button only then.
- **A command names a container, never a path or a shell command.** The agent
  derives everything from the container's compose labels and checks them
  against the allowed directories. The worst a compromised API can do is
  update or roll back a service the operator already allowed.
- **Through the docker CLI and compose, not the Engine API.** Recreating a
  container by hand (what Watchtower does) means re-implementing compose and
  drifting from what `docker compose up` produces. The read path keeps using
  the socket directly; only this optional feature needs the CLI.
- **Root for updates.** Compose must read the project's `.env`, and a cold
  copy must read data owned by other users. The docker group was already
  root-equivalent, so a separate drop-in that says so plainly is more honest
  than an unprivileged user with a list of exceptions.
- **No automatic rollback.** The agent reports a failed start with the log
  and stops. Going back, possibly losing what the new version wrote, is
  offered as a button, not decided by a timeout.
- **A cold copy is declared by the service, with labels.** Which directories
  to archive is knowledge about the application, so it lives in its compose
  file next to the volumes, not in the monitor's configuration.
- **One command per host at a time.** Two pulls competing for one SD card or
  one registry connection gain nothing, and a single queue keeps the log of
  each command readable.
- **Versions come from OCI labels, changes from GitHub releases.** A tag like
  `stable` says nothing; `org.opencontainers.image.version` does. The label
  of the image on offer costs three registry requests, two of which count
  against Docker Hub's pull limit, so it is read once per new digest and only
  for images that name their own version. Release notes are fetched when the
  dialog is opened and cached for an hour: anonymous GitHub calls are limited
  to 60 per hour. When versions do not line up with release tags, the newest
  release is shown and marked as a guess.
- **Packages are listed, not installed.** Upgrading Docker restarts every
  container, the monitor included, and firmware needs a reboot. The dashboard
  shows what is pending and the command to run; it does not run it.
- **Without a version label, the image's own version variable.** Official
  images (rabbitmq, redis, postgres, nginx) carry no OCI labels but set
  `RABBITMQ_VERSION` and the like. Only the variable named after the image is
  read, with a short alias list (`postgres` uses `PG_VERSION`): the same image
  also sets `GOSU_VERSION`, and a wrong version is worse than a digest. The
  rule exists twice, in the agent for the running image and in the API for the
  one on offer, because neither side sees the other's image.
- **A finished one-off job is not updatable.** A container with restart
  policy "no" that exited with code 0 is a migration or an init job;
  "updating" it would run it again. It gets its image when its stack is
  deployed.
- **Workers wait for Redis themselves.** `depends_on` orders a `compose up`,
  but a restarted Docker daemon starts all containers at once. Horizon then
  exited on its first connection attempt and was restarted by Docker, which
  the monitor reported as a container restart. `redis:wait` in front of it
  removes the race instead of hiding the alert.

