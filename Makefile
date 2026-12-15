SAIL := ./vendor/bin/sail
RUN := docker compose run --rm --no-deps app

.PHONY: help bootstrap prepare setup up down restart shell artisan composer test browser \
        pint phpstan rector migrate fresh logs rebuild rebuild-clean reset npm-dev npm-build infection lint

help: ## Show available commands
	@echo 'Usage: make <command> [f=<path>] [cmd="..."]'
	@awk -F ':.*## ' '/^[a-z-]+:.*## / {printf "  %-18s %s\n", $$1, $$2}' $(MAKEFILE_LIST)

# Sail's build context lives in vendor. Check the real platform and run scripts in prepare.
bootstrap:
	@test -f .env || sed -e "s/^WWWUSER=.*/WWWUSER=$$(id -u)/" \
		-e "s/^WWWGROUP=.*/WWWGROUP=$$(id -g)/" .env.example > .env
	docker run --rm -u "$$(id -u):$$(id -g)" -v "$(CURDIR):/app" -w /app -e HOME=/tmp \
		composer:2 install --no-interaction --no-progress --no-autoloader --no-scripts --ignore-platform-reqs

prepare:
	docker compose run --rm --no-deps -e SUPERVISOR_PHP_USER=root app chown -R sail: storage bootstrap/cache
	$(RUN) composer install --no-interaction --no-progress
	@if grep -qx 'APP_KEY=' .env; then $(RUN) php artisan key:generate; fi
	$(RUN) npm ci
	$(RUN) npm run build
	docker compose up -d --wait --wait-timeout 120 mysql

setup: bootstrap ## Install dependencies, build assets, migrate and start the app
	docker compose build app
	$(MAKE) prepare
	$(RUN) php artisan migrate
	@test -L public/storage || $(RUN) php artisan storage:link
	$(MAKE) up

up: ## Start the app, queue, MySQL and Mailpit
	$(SAIL) up -d --wait

down: ## Stop containers and keep database data
	$(SAIL) down

restart: ## Restart containers without rebuilding
	$(SAIL) restart

rebuild: ## Refresh the base image, rebuild with caching and restart
	$(SAIL) build --pull $(BUILD_FLAGS) app
	$(MAKE) up

rebuild-clean: BUILD_FLAGS := --no-cache
rebuild-clean: rebuild ## Rebuild without the Docker layer cache

reset: ## Delete all project volumes including MySQL data and run setup
	$(SAIL) down -v
	$(MAKE) setup

shell: ## Open a shell in the app container
	$(SAIL) shell

artisan: ## Run Artisan, e.g. make artisan cmd="route:list"
	$(SAIL) artisan $(cmd)

composer: ## Run Composer, e.g. make composer cmd="outdated"
	$(SAIL) composer $(cmd)

test: ## Run PHPUnit, optionally with f=tests/Feature/DashboardTest.php
	$(SAIL) $(if $(f),phpunit $(f),composer test)

browser: ## Run the Chromium browser suite with traces
	$(RUN) bash docker/run-browser-tests

pint: ## Fix PHP style, optionally with f=<path>
	$(SAIL) pint $(f)

phpstan: ## Run static analysis, optionally with f=<path>
	$(SAIL) bin phpstan analyse --memory-limit=1G $(f)

rector: ## Apply Rector refactoring, optionally with f=<path>
	$(SAIL) bin rector $(f)

infection: ## Run mutation tests, optionally with f=<path>
	$(SAIL) bin infection --threads=1 $(if $(f),--filter=$(f),)

lint: ## Check PHP style and run PHPStan, optionally with f=<path>
	$(SAIL) pint --test $(f)
	$(MAKE) phpstan

migrate: ## Run pending migrations
	$(SAIL) artisan migrate

fresh: ## Drop all tables, migrate and seed
	$(SAIL) artisan migrate:fresh --seed

logs: ## Tail Laravel logs
	$(SAIL) artisan pail --timeout=0

npm-dev: ## Start Vite with hot reload
	$(SAIL) npm run dev

npm-build: ## Build production assets
	$(SAIL) npm run build
