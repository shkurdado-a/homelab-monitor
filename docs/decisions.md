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
