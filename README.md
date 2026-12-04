# CleanAirFinder

Laravel application for comparing PM2.5 measurements across Bulgarian cities. EEA E1a is the historical daily series; EEA E2a is ingested separately as the current hourly series.

## Local development with Docker

Requirements: Docker Desktop (or Docker Engine with Compose v2) and `make`.

Start the full local stack with one command:

```sh
make up
```

The first start builds the PHP/Node image, creates `.env` if it is missing,
generates an application key, starts PostgreSQL and Redis, runs migrations
and reference-data seeders, then starts the web app, queue worker, and
scheduler in the background. Open <http://localhost:8000>. Later starts reuse
the containers and persisted database/Redis volumes.

Useful commands:

```sh
make status          # show service status
make logs            # follow logs from every service
make worker-logs     # follow background ingestion jobs
make scheduler-logs  # follow scheduled task dispatch
make down            # stop containers, preserving database/Redis data
```

`docker compose down -v` removes the persistent local database and Redis
volumes. Use it only when you intend to delete local data. The local Compose
stack is for local development; it uses Apache for the web process.

## Production deployment on Railway

Railway is the selected initial hosting platform. The project configuration
in `.railway/railway.ts` defines the web app, PostgreSQL, Redis, queue worker,
and Laravel scheduler. It uses the repository's `main` branch for all three
application services.

For the first deployment, connect Railway to the GitHub repository and apply
the infrastructure configuration with the Railway CLI:

```sh
railway login
railway init
railway config plan
railway config apply
```

Use Railway CLI 5.42.1 or newer and review the plan before applying it. Set a
production `APP_KEY` on the `web` service before opening the app; generate
one with `php artisan key:generate --show`. Configure the app's public domain
in Railway after the first service is created. The IaC pre-deploy step runs
migrations and the idempotent reference-data seeder before the web deployment
becomes active.

After the repository is connected, Railway can automatically deploy commits
to the configured production branch. Use pull requests for feature branches
and merge to `main` when the change is ready for production. The worker and
scheduler are separate always-on services, so they deploy the same commit and
continue processing jobs in the background. Railway's IaC configuration does
not publish a Deploy button by itself; that button is created from a Railway
project/template after the first project exists.

## EEA source ingestion

The EEA API client discovers Parquet file URLs, downloads new files, validates their Parquet signature, verifies archive checksums, and records provenance. The flow-php/parquet library processes rows in batches into `measurements` (PHP 8.3–8.5 with ext-bcmath and ext-zlib). All rows and source quality flags are stored; `quality_eligible` indicates rows that pass the project rules: `Validity = 1`, `Verification = 1`, PM2.5, expected unit and dataset aggregation, and a matching sampling point. Files and measurements retain their E1a/E2a dataset provenance.

E1a is checked daily; E2a is checked hourly. E2a timestamps are stored as given by the source with no timezone conversion. E1a and E2a are not combined into one ranking until hourly-to-daily aggregation, timezone handling, and overlap rules are decided.

Run a manual sync:

```sh
php artisan air-quality:sync-eea e1a
php artisan air-quality:sync-eea e2a
```

The scheduler dispatches the E1a job daily at 03:00 and the E2a job hourly
(application timezone). With Docker, the scheduler and queue worker start
automatically as background services; no separate terminal commands are
needed. They wait for their next scheduled times after startup. To request a
one-off sync manually:

```sh
make sync-e1a
make sync-e2a
```

Jobs use Redis for queueing, while PostgreSQL stores measurements and
application data. The Redis queue retry window is 1,900 seconds, longer than
the EEA job timeout of 1,800 seconds, so a slow run is not reserved by another
worker while still executing.

Configure `EEA_BASE_URL` and `EEA_DOWNLOAD_HOST_SUFFIX` in `.env` when needed. Dataset identifiers are stored in the seeded reference data.
