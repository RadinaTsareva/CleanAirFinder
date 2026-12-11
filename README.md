# CleanAirFinder

Laravel application for comparing PM2.5 measurements across Bulgarian cities. EEA E1a is the historical daily series; EEA E2a is ingested separately as the current hourly series.

## Local development with Docker

Requirements: Docker Desktop (or Docker Engine with Compose v2) and `make`.

Start the full local stack with one command:

```sh
make up
```

The first start builds the PHP/Node image, creates `.env` if it is missing,
generates an application key, starts PostgreSQL and Redis, runs migrations,
reference-data and station-metadata seeders, then starts the web app, queue worker, and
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

The PHP Apache image explicitly enables only `mpm_prefork`, which is required
for mod_php. The Railway web Start Command invokes the container entrypoint
so it sets the assigned port and checks that no second Apache MPM is loaded;
the Docker build also checks the MPM configuration.

For the first deployment, use Node.js 22.6 or newer with the Railway CLI.
The CLI's IaC evaluator uses Node's `--experimental-strip-types` option, which
is not available in the Node 20.16 runtime. Connect Railway to the GitHub
repository and apply the infrastructure configuration with the Railway CLI:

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
migrations and idempotent reference-data seeders before the web deployment
becomes active.

After the repository is connected, Railway can automatically deploy commits
to the configured production branch. Use pull requests for feature branches
and merge to `main` when the change is ready for production. The worker and
scheduler are separate always-on services, so they deploy the same commit and
continue processing jobs in the background. Railway's IaC configuration does
not publish a Deploy button by itself; that button is created from a Railway
project/template after the first project exists.

GitHub Actions runs the full PostgreSQL-backed test suite on every push to
`main` using `make test`. It starts a temporary test database and does not use
production credentials. Railway's automatic deployment and this workflow are
triggered independently by the push; the workflow reports the test result but
does not block a Railway deployment that has already started.

## Error monitoring with Sentry

The Laravel Sentry SDK reports unhandled exceptions, request traces, SQL query
spans, warning-or-higher application logs, and compare metrics when
`SENTRY_LARAVEL_DSN` is configured. The `/compare` route records request
counts by HTTP status, response duration in milliseconds, and the number of
cities with measurements. SQL query text and timing are captured for
performance diagnosis;
SQL binding values, user information, cookies, request headers and request
bodies are disabled by default. Local tracing defaults to 10% through
`SENTRY_TRACES_SAMPLE_RATE`; adjust this in Railway to control production
volume. Set the project DSN as a Railway variable on the `web`, `worker`, and
`scheduler` services that should report events. Never commit the DSN. Leave
`SENTRY_SEND_DEFAULT_PII=false` unless the data collection policy is reviewed.

## EEA source ingestion

The EEA API client discovers Parquet file URLs, downloads new files, validates their Parquet signature, verifies archive checksums, and records provenance. The flow-php/parquet library processes rows in batches into `measurements` (PHP 8.3–8.5 with ext-bcmath and ext-zlib). All rows and source quality flags are stored; `quality_eligible` indicates rows that pass the project rules: `Validity = 1`, `Verification = 1`, PM2.5, expected unit and dataset aggregation, and a matching sampling point. Files and measurements retain their E1a/E2a dataset provenance.

Transient connection errors, HTTP 408, 429, and 5xx responses are retried up to three attempts. Other HTTP errors are handled as terminal responses.

E1a is checked daily; E2a is checked hourly. E2a timestamps are stored as given by the source with no timezone conversion. The comparison groups E2a by its stored UTC+1 source date, requires 18 valid hourly observations for a daily mean, and uses E2a only when the same station/date has no qualifying E1a value. E2a remains labelled as operational and not officially validated.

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

## Tests

Run the complete suite against a temporary PostgreSQL database with:

```sh
make test
```

The test command uses its own Compose project and a throwaway PostgreSQL
container with no persistent volume. It does not connect to the local
development database or use the application's `.env` credentials. The
container is removed after the test run. For a quick local-only run,
`php artisan test --testsuite=Unit` uses the in-memory SQLite connection
configured in `phpunit.xml`. Feature and repository integration tests
require PostgreSQL and should be run with `make test`.

## Raw EEA file archive

The archive process copies each original processed EEA Parquet file that
contains at least one dated measurement older than the rolling 36-month
cutoff to the configured Laravel archive disk (S3 by default). It verifies
the archived object's size and SHA-256 before deleting any database rows.
Only rows with a parsed measurement date before the cutoff are deleted; newer
rows in a file that crosses the cutoff and undated rows remain in PostgreSQL.
The source-file metadata remains in the database, and the original Parquet
file is retained locally as well as in the bucket.

Preview candidates without copying anything:

```sh
php artisan air-quality:archive-eea
```

To execute a copy, configure the archive disk and credentials, set
`AIR_QUALITY_ARCHIVE_ENABLED=true`, then run:

```sh
php artisan air-quality:archive-eea --execute
```

On Railway, set `AIR_QUALITY_ARCHIVE_ENABLED=true` on both the `scheduler`
and `worker` services. On the `worker`, configure
`AIR_QUALITY_ARCHIVE_DISK=s3`, `AWS_BUCKET`, `AWS_DEFAULT_REGION`,
`AWS_ACCESS_KEY_ID`, and `AWS_SECRET_ACCESS_KEY`. Keep credentials in Railway
variables, never in the repository. When enabled, the scheduler queues this
operation monthly on the first day at 04:00 Europe/Sofia. Each run is recorded
in `archive_runs`; each source file records its archive status, remote object
key, verification time, attempt count, last error, and measurement purge and
restore state. The run records how many measurement rows were deleted.

The initial object key reuses the source file's deterministic `archive_uri`
(dataset, SHA-256, filename). Uploads are verified against the stored size and
SHA-256. If Railway's ephemeral worker filesystem no longer has the local
file, the archiver downloads it from the stored EEA URL to a temporary file
and verifies it before upload. A file fully purged from PostgreSQL is excluded
from comparison queries until restored. The bucket copy is never deleted by
the retention job.

Restore a verified archived file by its `source_files.id`:

```sh
php artisan air-quality:restore-eea 123
```

The restore command verifies the bucket object's size and SHA-256, parses the
Parquet file in batches, and idempotently upserts its rows. It re-enables the
file for comparison only after the restored row count matches the recorded
source row count. The bucket object is retained.

## Historical city comparison

Choose an inclusive date range on the home page to compare all 17 Bulgarian
reference cities using locally stored EEA E1a daily PM2.5 data, supplemented
by qualifying E2a hourly data when E1a is missing. The page shows
three separate winners: urban stations; urban, suburban, and unclassified
stations; and all available stations including rural-nearcity. Each day,
selected stations have equal weight in the city's daily mean; the period mean
is the average of available daily city values. Coverage counts days with at
least one qualifying station against every calendar day in the selected
period. A city needs 75% coverage to qualify. Cities without enough data
remain visible as unavailable, and each scenario has its own winner.

Only rows with `Validity = 1` and `Verification = 1` participate. E2a hourly
rows are grouped by their stored source date in the EEA UTC+1 convention; the
daily average requires at least 18 distinct quality-eligible hours. E1a has
priority for the same station and date, and E2a fills only missing E1a
station-days. E2a is operational and not officially validated; the page
labels results that use it. The inspected E2a inventory includes Varna,
Sofia, and Ruse only, so it does not add cities to the discovered E1a
coverage. Varna's station category remains unknown; its measurements are
included in the latter two scenarios and its metadata limitations are
disclosed.
