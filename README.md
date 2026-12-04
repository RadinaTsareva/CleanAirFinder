# CleanAirFinder

Laravel application for comparing PM2.5 measurements across Bulgarian cities. EEA E1a is the historical daily series; EEA E2a is ingested separately as the current hourly series.

## EEA source ingestion

The EEA API client discovers Parquet file URLs, downloads new files, validates their Parquet signature, verifies archive checksums, and records provenance. The flow-php/parquet library processes rows in batches into `measurements` (PHP 8.3–8.5 with ext-bcmath and ext-zlib). All rows and source quality flags are stored; `quality_eligible` indicates rows that pass the project rules: `Validity = 1`, `Verification = 1`, PM2.5, expected unit and dataset aggregation, and a matching sampling point. Files and measurements retain their E1a/E2a dataset provenance.

E1a is checked daily; E2a is checked hourly. E2a timestamps are stored as given by the source with no timezone conversion. E1a and E2a are not combined into one ranking until hourly-to-daily aggregation, timezone handling, and overlap rules are decided.

Run a manual sync:

```sh
php artisan air-quality:sync-eea e1a
php artisan air-quality:sync-eea e2a
```

The scheduler dispatches the E1a job daily at 03:00 and the E2a job hourly (application timezone). In a local environment, run both the scheduler and queue worker for automatic updates:

```sh
php artisan schedule:work
php artisan queue:work
```

The database queue retry window is 1,900 seconds, longer than the EEA job timeout of 1,800 seconds, so a slow run is not reserved by another worker while still executing.

Configure `EEA_BASE_URL` and `EEA_DOWNLOAD_HOST_SUFFIX` in `.env` when needed. Dataset identifiers are stored in the seeded reference data.
