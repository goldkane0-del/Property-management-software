.PHONY: env setup up down reset test check logs

env:
	@test -f .env || cp .env.example .env
	@grep -q "^APP_KEY=." .env || { sed "s|^APP_KEY=.*|APP_KEY=base64:$$(openssl rand -base64 32)|" .env > .env.tmp && mv .env.tmp .env; }

setup: env
	docker compose up --build --detach --wait

up: setup

down:
	docker compose down

# Deletes all local data.
reset:
	docker compose down --volumes

test: env
	docker compose run --rm tools sh -ec "DB_DATABASE=pms_test php artisan migrate --database=migrator --force && vendor/bin/pest"

check: env
	docker compose run --rm tools php artisan db:check-tenancy

logs:
	docker compose logs --follow api worker scheduler
