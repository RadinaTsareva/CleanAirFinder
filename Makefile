.PHONY: help up setup down restart status logs app-logs worker-logs scheduler-logs shell sync-e1a sync-e2a test

help: ## Show available commands
	@awk 'BEGIN {FS = ":.*## "} /^[a-zA-Z0-9_-]+:.*## / {printf "\033[36m%-20s\033[0m %s\n", $$1, $$2}' $(MAKEFILE_LIST)

up: ## Build and start the app, database, Redis, worker, and scheduler
	@test -f .env || cp .env.example .env
	@docker compose build app
	@if ! grep -q '^APP_KEY=base64:.\{10\}' .env; then \
		key=$$(docker compose run --rm --no-deps app php artisan key:generate --show | tail -n 1); \
		awk -v key="APP_KEY=$$key" 'BEGIN {updated=0} /^APP_KEY=/ {print key; updated=1; next} {print} END {if (!updated) print key}' .env > .env.tmp && mv .env.tmp .env; \
	fi
	@docker compose up -d --remove-orphans
	@$(MAKE) status

setup: up ## Alias for the one-command local setup

down: ## Stop containers and keep local database/Redis data
	docker compose down

restart: ## Restart all application services
	docker compose restart

status: ## Show running services
	docker compose ps

logs: ## Follow logs from all services
	docker compose logs --follow --tail=100

app-logs: ## Follow web application logs
	docker compose logs --follow app

worker-logs: ## Follow background job logs
	docker compose logs --follow worker

scheduler-logs: ## Follow scheduler logs
	docker compose logs --follow scheduler

shell: ## Open a shell in the web application container
	docker compose exec app sh

sync-e1a: ## Run a one-time E1a sync
	docker compose exec app php artisan air-quality:sync-eea e1a

sync-e2a: ## Run a one-time E2a sync
	docker compose exec app php artisan air-quality:sync-eea e2a

test: ## Run the full test suite against an isolated, temporary PostgreSQL database
	./scripts/run-tests.sh
