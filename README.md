# Family Expenses Telegram Bot

Family Expenses is a Telegram bot for tracking shared household spending. Family members can record purchases, organize them by store and category, split expenses across categories, and review or search their shared history.

It also supports multi-currency expenses and reports with date ranges, grouping, exchange-rate details, and converted totals. The localized interface is available in English, Ukrainian, Polish, and Russian.

### Screenshots

| Choose an expense store | Choose an expense category |
| --- | --- |
| <img src="docs/img/expense-entry.png" alt="Store picker during expense entry" width="280"> | <img src="docs/img/expense-creation.png" alt="Expense category selection" width="280"> |
| Choose a purchase date | Choose an exchange rate |
| <img src="docs/img/expense-date-calendar.jpg" alt="Calendar for selecting an expense purchase date" width="280"> | <img src="docs/img/exchange-rate-choice.png" alt="Choose an automatic or manual exchange rate" width="280"> |
| Review an expense with category split | Expense report |
| <img src="docs/img/expense-preview.png" alt="Expense preview with two category allocations before saving" width="280"> | <img src="docs/img/report-actions.png" alt="Expense report summary and actions" width="280"> |

## Project structure and architecture

The application is a modular monolith organized around bounded contexts:

- `src/Identity/`, `src/Family/`, `src/Catalog/`, `src/Expense/`, `src/Currency/`, and `src/Reporting/` contain the corresponding business modules.
- Within a module, `Domain/` holds business rules and models, `Application/` contains use cases and orchestration, and `Infrastructure/` provides persistence and external-service adapters.
- `src/Core/` contains shared value objects and technical building blocks; `src/Presentation/Telegram/` handles Telegram updates, conversations, keyboards, and message delivery.

The design follows Clean Architecture and DDD, with CQRS-style commands and queries. Dependencies point inward: infrastructure implements ports owned by the inner layers, and modules communicate through application contracts, domain events, and shared identifiers. PostgreSQL stores durable business data, Redis backs temporary interaction state and caches, and RabbitMQ workers process asynchronous jobs.

## Run locally with Docker

Requirements: Docker Desktop (or Docker Engine) with the Compose plugin.

1. Create `.env.local` in the project root if it does not exist, then set `TELEGRAM_BOT_TOKEN` to the token from BotFather. Keep the token secret; do not commit it or share it. The bot username can also be set there. Long polling receives updates through the Telegram Bot API using `TELEGRAM_BOT_TOKEN` and does not use a webhook secret. `TELEGRAM_WEBHOOK_SECRET` is only required for webhook mode; webhook requests are rejected until a non-empty value is configured.

   For local webhook testing, set a randomly generated secret in `.env.local` and use the same value as Telegram's `secret_token` when registering the webhook:

   ```dotenv
   TELEGRAM_WEBHOOK_SECRET='replace-with-a-random-secret'
   ```

   The committed `.env` intentionally keeps this value empty. When deployment is configured, supply the real value through the container environment rather than a committed file or image.

2. Start the supporting services:

   ```bash
   docker compose up -d postgres redis rabbitmq
   ```

3. Install PHP dependencies in the project container:

   ```bash
   docker compose run --rm php-app composer install
   ```

4. Create or update the database schema:

   ```bash
   docker compose run --rm php-app php bin/console doctrine:migrations:migrate
   ```

5. If the bot currently has a webhook configured, remove it before polling. Export the token in your shell first:

   ```bash
   export TELEGRAM_BOT_TOKEN='your-bot-token'
   curl -sS -X POST "https://api.telegram.org/bot${TELEGRAM_BOT_TOKEN}/deleteWebhook" \
     -d drop_pending_updates=false
   ```

6. Start the supervised outbox publisher and lane-specific RabbitMQ consumers in the background:

   ```bash
   docker compose --profile workers up -d
   ```

   These services restart automatically if they exit. The `domain-events`, `interactive`, and `reporting` lanes have independent consumers. Follow their logs with `docker compose --profile workers logs -f`.

7. Start the bot's long-polling service in the background:

   ```bash
   docker compose --profile bot up -d
   ```

   Follow its logs:

   ```bash
   docker compose --profile bot logs -f php-telegram-poll
   ```

   Stop polling with `docker compose --profile bot stop php-telegram-poll`. The container remains managed by Compose and can be started again with `docker compose --profile bot start php-telegram-poll`.

Run the Telegram inbox retention cleanup periodically (the default completed-record retention is seven days):

```bash
docker compose run --rm php-app php bin/console app:telegram:retention:cleanup
```

Quarantined Telegram updates can be inspected without exposing their payload, replayed, or discarded from the CLI:

```bash
docker compose run --rm php-app php bin/console app:telegram:quarantine:list
docker compose run --rm php-app php bin/console app:telegram:quarantine:replay <update-id>
docker compose run --rm php-app php bin/console app:telegram:quarantine:discard <update-id>
```

Processed inbox records and quarantine replay payloads are retained for seven days; quarantined metadata is retained for 30 days. Replay payloads are minimal, are not shown or logged, and are cleared after successful replay, discard, or expiry cleanup. A deferred replay remains quarantined for retry.

The PHP service is a CLI container, not a web server; interact with the application through Telegram.
Long polling and webhooks cannot run at the same time for one bot.
To switch to webhooks, stop polling and register a webhook URL that is publicly reachable over HTTPS.
The webhook endpoint is `/webhook/telegram`.

To stop the supporting services:

```bash
docker compose down
```

The database and service data are stored in Docker volumes and are preserved by this command.

## Debug with Xdebug

The development PHP image includes Xdebug, configured to connect to the IDE on the host at port `9003`. Rebuild it after changing the Dockerfile:

```bash
docker compose build php-app
```

In IDE, start listening for Xdebug connections, then set `XDEBUG_TRIGGER=1` when starting the PHP command. For the persistent polling service, recreate it with the trigger enabled:

```bash
XDEBUG_TRIGGER=1 docker compose --profile bot up -d --force-recreate php-telegram-poll
```

Follow the service logs in another terminal:

```bash
docker compose --profile bot logs -f php-telegram-poll
```

Stop and start it normally to disable the trigger:

```bash
docker compose --profile bot stop
docker compose --profile bot up -d
```

Without the trigger, Xdebug stays inactive and does not pause normal development commands.

## Run tests

### phpunit
```bash
docker compose run --rm php-app vendor/bin/phpunit
```

### PostgreSQL integration tests
```bash
docker compose up -d --wait postgres redis
docker compose run --rm php-app php bin/test-integration.php
```

The command uses a separate `DATABASE_URL_TEST`, derived from the Compose PostgreSQL credentials and suffixed with `_test`. It validates the exact database suffix before creating the database or running migrations, validates Doctrine mapping metadata with `doctrine:schema:validate --skip-sync`, then starts the separate integration suite. The schema check does not compare the physical schema with mappings; migrations define the schema, and PostgreSQL integration tests cover critical mappings and queries. The harness also refuses to reset a database whose name does not end in `_test` and clears its tables before every test. Telegram fencing integration tests use only Redis database `15` through `REDIS_URL_TEST`; do not store application data in that database. Stop the PostgreSQL and Redis services when finished with `docker compose stop postgres redis`.

### phpstan
```bash
docker compose run --rm php-app vendor/bin/phpstan analyse --memory-limit 256M
```

### Psalm
```bash
docker compose run --rm php-app vendor/bin/psalm --no-cache
```

### PHP-CS-Fixer (PER-CS check)
```bash
docker compose run --rm php-app vendor/bin/php-cs-fixer check --diff
```

This command only checks and displays a diff; it does not modify files.
It uses PER-CS 3.0 plus the PER-CS 3.1 checks supported by the locked fixer version.

### Ensure that arguments injected into services match type declarations
```bash
docker compose run --rm php-app bin/console lint:container
```

### Lint translations files syntax
```bash
docker compose run --rm php-app bin/console lint:translations --locale=uk
docker compose run --rm php-app bin/console lint:translations --locale=en
docker compose run --rm php-app bin/console lint:translations --locale=pl
docker compose run --rm php-app bin/console lint:translations --locale=ru
```

### Architecture checks
```bash
docker compose run --rm php-app composer architecture:deptrac
docker compose run --rm php-app php bin/check-architecture.php
```

### Security audit
```bash
docker compose run --rm php-app composer audit
```
