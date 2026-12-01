# Homelab Monitor: entry points for the local dev stack.
#
# Everything runs in containers; the host needs only docker and make.
# The compose file is dev/docker-compose.yml, so relative paths inside it are
# resolved from dev/. Variables come from .env in the repo root.

COMPOSE := docker compose --env-file .env -f dev/docker-compose.yml

# Go toolchain in a throwaway container, running as the host user. Build and
# module caches live in .cache/ so repeated runs do not download the world.
GO_IMAGE := golang:1.27-alpine
GO := docker run --rm -u "$$(id -u):$$(id -g)" \
	-v "$(CURDIR)/agent:/src" -v "$(CURDIR)/.cache/go:/cache" -w /src \
	-e HOME=/tmp -e GOCACHE=/cache/build -e GOMODCACHE=/cache/mod -e CGO_ENABLED=0 \
	$(GO_IMAGE)
AGENT_VERSION := $(shell git describe --tags --always --dirty 2>/dev/null || echo dev)

.DEFAULT_GOAL := help
.DELETE_ON_ERROR:
.PHONY: help agent-up up down logs test web-test lint fix migrate shell-api agent-test agent-build

help: ## Show this help
	@awk -F ':.*## ' '/^[a-zA-Z_-]+:.*## / {printf "  make %-10s %s\n", $$1, $$2}' $(MAKEFILE_LIST)

up: .env api/vendor/autoload.php notifier/vendor/autoload.php web/node_modules/.package-lock.json ## Build, start and wait until every service is healthy
	$(COMPOSE) up --detach --build --wait
	$(COMPOSE) exec -T api php artisan migrate --force
	$(COMPOSE) exec -T api php artisan clickhouse:migrate
	$(COMPOSE) exec -T api php artisan user:create

down: .env ## Stop the stack (data volumes are kept)
	$(COMPOSE) --profile agent down

logs: .env ## Follow logs; one service: make logs s=api
	$(COMPOSE) logs --follow --tail=100 $(s)

test: .env ## Run API and notifier tests; pass options: make test a="--filter=Health"
	$(COMPOSE) exec api php artisan test $(a)
	$(COMPOSE) exec notifier php artisan test $(a)

web-test: .env ## Type-check and test the dashboard
	$(COMPOSE) exec web npm run typecheck
	$(COMPOSE) exec web npm test

lint: .env ## Code style (Pint) and static analysis (Larastan)
	$(COMPOSE) exec api vendor/bin/pint --test
	$(COMPOSE) exec api vendor/bin/phpstan analyse --memory-limit=1G --no-progress
	$(COMPOSE) exec notifier vendor/bin/pint --test
	$(COMPOSE) exec notifier vendor/bin/phpstan analyse --memory-limit=1G --no-progress

fix: .env ## Fix code style in place
	$(COMPOSE) exec api vendor/bin/pint
	$(COMPOSE) exec notifier vendor/bin/pint

migrate: .env ## Apply database migrations
	$(COMPOSE) exec api php artisan migrate --force

shell-api: .env ## Open a shell in the api container
	$(COMPOSE) exec api sh

agent-up: .env ## Monitor this machine: register it as host "dev" (once) and start the agent
	@grep -q '^AGENT_TOKEN=' .env || echo 'AGENT_TOKEN=' >> .env
	@grep -q '^AGENT_TOKEN=.' .env || { \
		token=$$($(COMPOSE) exec -T api php artisan host:create dev --token-only) || { echo "$$token" >&2; exit 1; }; \
		sed -i "s|^AGENT_TOKEN=.*|AGENT_TOKEN=$$token|" .env; \
		echo 'Registered host "dev", token saved to .env'; \
	}
	$(COMPOSE) --profile agent up --detach --build agent

agent-test: | .cache/go ## Vet and test the Go agent
	$(GO) sh -c 'test -z "$$(gofmt -l .)" || { gofmt -l .; echo "gofmt: files above need formatting" >&2; exit 1; } && go vet ./... && go test ./...'

agent-build: | .cache/go ## Build static agent binaries into agent/dist/
	$(GO) sh -c 'for target in linux/amd64 linux/arm64 darwin/arm64; do \
		GOOS=$${target%/*} GOARCH=$${target#*/} go build -trimpath \
			-ldflags "-s -w -X main.version=$(AGENT_VERSION)" \
			-o dist/agent-$${target%/*}-$${target#*/} . || exit 1; \
	done' && ls -lh agent/dist

.cache/go:
	@mkdir -p $@

# First run only: an existing .env is never touched, because this rule has no
# prerequisites. APP_KEY is generated only if it is empty in the template;
# HOST_UID/HOST_GID are filled in only if the template defines them.
.env:
	@test -f .env.example || { echo "error: .env.example not found, it is the template for .env" >&2; exit 1; }
	@key="base64:$$(head -c 32 /dev/urandom | base64)"; \
	sed -e "s|^APP_KEY=\$$|APP_KEY=$$key|" \
	    -e "s|^HOST_UID=.*|HOST_UID=$$(id -u)|" \
	    -e "s|^HOST_GID=.*|HOST_GID=$$(id -g)|" \
	    .env.example > .env
	@echo "Created .env from .env.example"

# The code is bind-mounted, so vendor/ lives on the host and a fresh clone has
# none. Re-runs whenever composer.lock is newer than the installed autoloader.
# --no-deps: installing packages needs neither the database nor Redis.
# touch: Composer leaves autoload.php alone when its content is unchanged, so
# without it the file would stay older than the lock and this would run forever.
api/vendor/autoload.php: api/composer.lock | .env
	$(COMPOSE) run --rm --no-deps api composer install
	@touch $@

# npm writes this file last, so it is newer than the lock after an install.
web/node_modules/.package-lock.json: web/package-lock.json | .env
	$(COMPOSE) run --rm --no-deps web npm ci --no-audit --no-fund
	@touch $@

notifier/vendor/autoload.php: notifier/composer.lock | .env
	$(COMPOSE) run --rm --no-deps notifier composer install
	@touch $@
