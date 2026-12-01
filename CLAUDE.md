# Homelab Monitor

Monitoring for a homelab: a Go agent on each host reports metrics and container
state, a Laravel API stores them and raises alerts, a separate notifier service
delivers alerts to Telegram, a Vue dashboard shows the result.

## Where the plan lives

The task list, the order of work and the acceptance criteria are in
`docs/private/development-plan.md`; the original spec is next to it. That folder
is not in git. Read the plan at the start of every task. Never copy its content
into tracked files: the repository is public.

Decisions and their reasons are recorded in `docs/decisions.md` (tracked).

## How we work

Claude builds the project end to end; the owner reviews the result.

1. Read the plan before starting a task and follow its order and acceptance
   criteria. A task is done only when its criteria are verified on the running
   stack, not when the code is written.
2. Commit locally, one logical change per commit, Conventional Commits style.
   Never push: the owner pushes.
3. Record every non-obvious decision and its reason in `docs/decisions.md`.
4. Talk to the user in Russian. Code, comments, commit messages and docs inside
   the repository are in English only.

## Layout

```
agent/     Go agent, one static binary per host            (task 2)
api/       Laravel: ingest, alert rules, outbox, API       (task 1+)
notifier/  Laravel: RabbitMQ -> Telegram, its own database (task 8)
web/       Vue 3 dashboard                                 (task 9)
dev/       local dev stack only: compose, nginx, Prometheus, Grafana
deploy/    self-contained production bundle: compose file, service config, deploy script
```

## Commands

The host has only `docker` and `make`: no PHP, Composer, Go or Node. Run
everything through the stack, never on the host.

```
make up          build, start, wait until every service is healthy
make down        stop, keep data volumes
make logs        follow logs (make logs s=api)
make test        API tests (make test a="--filter=Health")
make web-test    dashboard: vue-tsc and Vitest
make agent-test  agent: gofmt, go vet, go test
make lint        Pint and Larastan (make fix to apply Pint)
make shell-api   shell in the api container (artisan, composer)
```

Files created from a container must end up owned by the host user (UID 1000),
not root. For a one-off container pass `-u "$(id -u):$(id -g)"`.

## Configuration

- One `.env` in the repo root feeds compose; only `.env.example` is tracked.
- The API has no `api/.env`. It reads real environment variables set by
  compose, the same way it will run from an image on the Raspberry Pi.
- Structural choices (PostgreSQL, Redis for cache, queues and sessions, logs to
  stderr) are defaults in `api/config/`. The environment carries only
  addresses and secrets.

## Tests

- Pest. Feature tests extend `Tests\TestCase`; unit tests do not boot Laravel.
- Tests run against real PostgreSQL in the database `monitor_test`, never
  SQLite: the schema relies on jsonb and partial indexes.
- Test settings are `<server>` entries in `api/phpunit.xml`, not `<env>`:
  container variables beat `<env>` and would point tests at the dev database.
  `Tests\TestCase` refuses to boot unless the environment is `testing` and the
  database name ends with `_test`.
