# Codex Project Context — Clean Air Finder

> Use this file as the project handoff/context when working on Clean Air Finder.
> Treat the facts below as the current investigation record. Do not silently invent missing data or treat provisional assumptions as official standards.

## 1. Project goal

Build **Clean Air Finder**, a web application where a user selects a historical date range and receives the Bulgarian city with the cleanest air for that period, based on PM2.5 measurements.

The result should include:
- the average PM2.5 concentration;
- data coverage/completeness for the selected period;
- the date range and source context;
- an explanation of limitations or insufficient data.

The first comparison presents three parallel station-selection scenarios,
each with its own cleanest-city result; it does not claim one scenario is
the uniquely correct representation of a city.

The application must not imply nationwide coverage if the selected data source does not cover all Bulgarian cities.

## 2. Agreed technology direction

The current preferred stack is:

- **Backend:** Laravel / PHP
- **Frontend:** Laravel Blade (not React)
- **Database:** PostgreSQL
- **Queue/cache:** Redis
- **Local development:** Docker / Docker Compose
- **Initial production hosting:** Railway, with GitHub deployments from `main`
- **Ingestion:** Laravel scheduled jobs and queue workers
- **Data analysis during discovery:** Python + pandas + pyarrow (exploratory only)

Prefer a modular monolith. Do not introduce a separate Python microservice unless there is a demonstrated need. Python scripts were used to inspect Parquet files and generate discovery reports; the production ingestion pipeline should be implemented in the Laravel application unless a clear technical reason suggests otherwise.

Railway is the selected initial application hosting platform. The initial
Railway topology uses the web app, PostgreSQL, Redis, queue worker, and
Laravel scheduler as separate services. The repository's
`.railway/railway.ts` is the project-level infrastructure definition;
production commits are deployed from the connected `main` branch. Railway
Storage Bucket is selected for the initial S3-compatible raw-file archive.
The approved PostgreSQL policy deletes dated measurement rows older than 36
months only after the corresponding file has been archived and verified.

## 3. Assignment constraints and product requirements

The assignment expects:
- a user-selectable historical from/to date range;
- a result identifying the Bulgarian city with the cleanest air;
- average air-quality information and context/trust indicators;
- real public data with terms that allow the intended use;
- local storage rather than proxying every user request to a third-party API;
- at least the most recent 12 months of queryable data;
- archival of data older than 36 months;
- fast queries;
- resilience to slow, unavailable, or malformed third-party data;
- one-command deployment;
- observability;
- README documentation of architecture, sources, assumptions, trade-offs, and future work;
- a deployed application.

The 36-month archive workflow copies processed EEA files containing any
measurement older than the cutoff to object storage, verifies size and
SHA-256, then deletes only dated measurement rows older than the cutoff from
PostgreSQL. Mixed-age files are archived whole; their newer and undated rows
remain queryable. Source-file metadata marks whether rows remain available.
Local Parquet files and verified bucket objects are retained. A restore
command can repopulate rows from a verified bucket object in batches and only
re-enable the source file after the original row count is restored. If the
Railway worker's local file is absent during archival, it can re-download from
the recorded EEA URL into a temporary file before verification and upload.
The initial city-comparison methodology was approved on
2026-12-05 and is documented in section 10.

## 4. EEA investigation — selected source

The primary source selected for the first historical version is the **European Environment Agency (EEA)**.

Useful endpoints:
- Download portal: https://eeadmz1-downloads-webapp.azurewebsites.net/
- API Swagger: https://eeadmz1-downloads-api-appservice.azurewebsites.net/swagger/index.html
- Swagger JSON: https://eeadmz1-downloads-api-appservice.azurewebsites.net/swagger/v1/swagger.json
- Metadata TSV downloaded from: https://ereporting.blob.core.windows.net/downloadservice/metadata.csv

The EEA API includes `/City`, `/ParquetFile/urls`, `/ParquetFile`, `/DownloadSummary`, `/Country`, `/Pollutant`, and other endpoints. There is no `/Dataset` endpoint in the inspected Swagger definition. `dataset` is an integer field in the Parquet download DTO; the Swagger schema does not expose a formal enum.

Dataset IDs established through investigation and testing:
- `1` = E2a
- `2` = E1a
- `3` = AirBase
- `4` = CAMS downscaled
- `5` = gap-filled E2a

Treat this mapping as empirically identified during this project, not as a formal enum documented by the Swagger schema.

For PM2.5:
- API request notation must be `"PM2.5"` (not `"6001"`).
- Parquet `Pollutant` value is `6001`.
- Unit in inspected files is `ug.m-3` (µg/m³).

### Why E1a was selected

E1a is the primary historical source because it provides validated historical station measurements from 2013 onward and exposes station-level Parquet files suitable for repeatable local ingestion and historical queries.

Other options:
- **E2a:** ingested separately as the operational hourly series. Its discovered Bulgarian city coverage is narrower; the approved comparison uses it only to fill qualifying E1a station-day gaps and labels its non-validated status.
- **OpenAQ:** not selected as primary because sufficiently complete and consistent historical PM2.5 coverage for the target Bulgarian cities was not established during initial evaluation. It could be reconsidered as a supplementary source after a separate coverage, terms, attribution, and deduplication review.
- **Google Maps Air Quality API:** not selected for the historical core because the historical window considered during evaluation was too short for the long-range historical requirement. Review current product documentation and storage terms before making any future claim or reuse decision.
- **AirBase:** covers the earlier 2002–2012 period and is not needed for the initial 2013-onward scope. Could be considered later to extend the history.
- **Gap-filled E2a:** excluded from the primary ranking because it contains imputed values. Do not present imputed observations as direct measurements.
- **CAMS downscaled:** excluded from the primary ranking because it is modelled data, methodologically different from station measurements. Could be considered as a separately labelled model-based fallback for cities without monitoring data, not blended silently into the E1a ranking.

These are project-specific engineering decisions, not claims that the alternatives are generally unsuitable. Recheck current API capabilities, terms, and coverage before future use.

## 5. Bulgarian city coverage discovered

The EEA `/City` endpoint returned 17 Bulgarian cities:
Varna, Pleven, Veliko Tarnovo, Sofia, Burgas, Ruse, Pazardzhik, Plovdiv, Stara Zagora, Blagoevgrad, Pernik, Vidin, Shumen, Vratsa, Haskovo, Dobrich, Sliven.

### E2a inventory

The `/ParquetFile/urls` discovery for PM2.5, dataset 1, returned four files across three cities:

| City | E2a sampling points |
|---|---:|
| Varna | 1 |
| Sofia | 2 |
| Ruse | 1 |
| Total | 4 files / 3 cities |

No E2a PM2.5 files were returned for the other 14 cities in that discovery run.

The E2a inventory therefore adds more recent time coverage for three cities
already represented in E1a; it does not add a new city to the discovered
coverage. E2a is an operational, not officially validated, data flow.

### E1a inventory

The `/ParquetFile/urls` discovery for PM2.5, dataset 2, returned eight files across seven cities:

| City | Sampling point ID |
|---|---|
| Varna | `SPO-BG0075A_06001_100` |
| Veliko Tarnovo | `SPO-BG0020A_06001_100` |
| Sofia | `SPO-BG0050A_06001_100` |
| Sofia | `SPO-BG0070A_06001_100` |
| Ruse | `SPO-BG0045A_06001_100` |
| Plovdiv | `SPO-BG0051A_06001_100` |
| Stara Zagora | `SPO-BG0039A_06001_100` |
| Pernik | `SPO-BG0046A_06001_100` |

No E1a PM2.5 files were returned for Pleven, Burgas, Pazardzhik, Blagoevgrad, Vidin, Shumen, Vratsa, Haskovo, Dobrich, or Sliven in that discovery run.

This is only an inventory for the selected dataset, pollutant, API query, and discovery date. It does not prove that those cities have no air-quality data of any kind. The app must not claim that all 17 cities are covered.

## 6. Downloaded local discovery files

The user downloaded these eight E1a Parquet files:

```text
eea_data/e1a/
  SPO-BG0075A_06001_100.parquet
  SPO-BG0020A_06001_100.parquet
  SPO-BG0050A_06001_100.parquet
  SPO-BG0070A_06001_100.parquet
  SPO-BG0045A_06001_100.parquet
  SPO-BG0051A_06001_100.parquet
  SPO-BG0039A_06001_100.parquet
  SPO-BG0046A_06001_100.parquet
```

Inventory/report files created:
```text
eea_inventory/
  eea_e1a_pm25_inventory.csv
  eea_e2a_pm25_inventory.csv
  metadata.csv
  station_metadata_bg_pm25.csv

eea_reports/
  sampling_points_summary.csv
  yearly_coverage.csv
```

Python scripts created during discovery include:
- `discover_eea_urls.py`
- `download_eea_data.py`
- `analyze_eea_data.py`
- `extract_station_metadata.py`
- `inspect_varna_metadata.py`
- `check_varna_point.py`

These are exploratory local artifacts, not necessarily production code.

## 7. E1a Parquet schema and observed data quality

The inspected Parquet schema contains:
`Samplingpoint`, `Pollutant`, `Start`, `End`, `Value`, `Unit`, `AggType`, `Validity`, `Verification`, `ResultTime`, `DataCapture`, `FkObservationLog`.

For all eight inspected E1a files:
- `AggType = day`
- `Unit = ug.m-3`
- `Pollutant = 6001`
- all inspected rows had `Validity = 1`
- all inspected rows had `Verification = 1`
- no duplicate daily date key was found in the initial individual-file inspection
- measurements span 2013-01-01 (or shortly after for some points) through 2025-12-31

Do not assume all future EEA files or E2a records have the same flag distribution.

### Coverage calculation

Historical period used: 2013-01-01 through 2025-12-31 inclusive = 4,748 calendar days.

Coverage formula:
`distinct calendar days with qualifying records / all calendar days in requested period * 100`

Always include calendar days with zero records in the denominator. A prior naive approach that grouped only dates with observations would overstate coverage; the current analysis correctly compares against the full calendar.

### 2013–2025 coverage

| City | Sampling point | Available days | Expected | Coverage |
|---|---|---:|---:|---:|
| Varna | BG0075A | 4,233 | 4,748 | 89.15% |
| Veliko Tarnovo | BG0020A | 4,232 | 4,748 | 89.13% |
| Sofia | BG0050A | 3,986 | 4,748 | 83.95% |
| Sofia | BG0070A | 3,602 | 4,748 | 75.86% |
| Ruse | BG0045A | 4,424 | 4,748 | 93.18% |
| Plovdiv | BG0051A | 4,304 | 4,748 | 90.65% |
| Stara Zagora | BG0039A | 4,712 | 4,748 | 99.24% |
| Pernik | BG0046A | 3,472 | 4,748 | 73.13% |

### 2025 coverage and means

| City | Sampling point | Available days | Expected | Coverage | Mean PM2.5 µg/m³ |
|---|---|---:|---:|---:|---:|
| Varna | BG0075A | 364 | 365 | 99.73% | 11.19 |
| Veliko Tarnovo | BG0020A | 342 | 365 | 93.70% | 16.26 |
| Sofia | BG0050A | 320 | 365 | 87.67% | 15.22 |
| Sofia | BG0070A | 349 | 365 | 95.62% | 10.39 |
| Ruse | BG0045A | 359 | 365 | 98.36% | 15.07 |
| Plovdiv | BG0051A | 357 | 365 | 97.81% | 15.25 |
| Stara Zagora | BG0039A | 360 | 365 | 98.63% | 19.26 |
| Pernik | BG0046A | 337 | 365 | 92.33% | 16.51 |

These are sampling-point means, not a final city ranking. Sofia has two stations with materially different 2025 means; do not simply select the lower one or average them without a defensible method.

## 8. Station metadata findings

The metadata file downloaded from EEA is tab-separated (TSV) despite its `.csv` extension. It includes fields such as:
`Countrycode`, `Timezone`, `AirQualityNetwork`, `AirQualityStation`, `AirQualityStationEoICode`, `AirQualityStationNatCode`, `SamplingPoint`, `AirPollutant`, `Longitude`, `Latitude`, `Altitude`, `MeasurementType`, `MeasurementMethod`, `AirQualityStationType`, `AirQualityStationArea`, and equipment/height/distance fields.

Filtering by `Countrycode = BG`, `AirPollutant = PM2.5`, and the eight sampling point IDs returned seven records:

| City | Station EoI code | Type | Area | Altitude m |
|---|---|---|---|---:|
| Veliko Tarnovo | BG0020A | background | suburban | 214 |
| Stara Zagora | BG0039A | background | urban | 223 |
| Ruse | BG0045A | background | urban | 41 |
| Pernik | BG0046A | background | suburban | 770 |
| Sofia | BG0050A | background | urban | 581 |
| Plovdiv | BG0051A | background | urban | 166 |
| Sofia | BG0070A | background | rural-nearcity | 1321 |
| Varna | BG0075A | not found | not found | not found |

All seven matched metadata rows have `Longitude = NaN` and `Latitude = NaN`. Their timezone field references `UTC+01`.

The Varna Parquet file was inspected directly:
- Parquet `Samplingpoint` value: `BG/SPO-BG0075A_06001_100`
- Pollutant: `6001`
- 4,233 rows
- dates 2013-01-01 through 2025-12-31
- daily PM2.5 data

A broad search for `0075` in the metadata TSV found no Bulgarian `BG0075A` record; matches were for other countries. Therefore, the Parquet measurements exist but the corresponding station metadata was not found in this export.

An attempt to access the EEA ArcGIS spatial service timed out. Do not invent coordinates or station type. Keep those fields nullable and record metadata provenance.

### Implication for Sofia

- `BG0050A` is classified `background / urban`.
- `BG0070A` is classified `background / rural-nearcity`.

The points may not represent the same urban environment. The 2025 mean difference (15.22 vs 10.39 µg/m³) reinforces the need to investigate station representativeness before city aggregation.

## 9. Time handling and hourly-to-daily rule

The [EEA Up-To-Date viewer](https://discomap.eea.europa.eu/map/UTDViewer/UTDViewer/)
states that E2a hourly data and daily averages calculated from hourly data
use UTC+1. The viewer's daily average requires at least 75% coverage (18
valid hourly values). The project adopts these rules
for the comparison: retain source timestamps unchanged, group E2a rows by the
source date as stored (UTC+1 convention), and calculate a station-day mean
only when there are at least 18 distinct, quality-eligible hourly timestamps.
No conversion to `Europe/Sofia` is applied to E2a. This source date convention
is fixed UTC+1 and is not Bulgaria's civil timezone throughout the year.

When a station and date have both an E1a daily value and a qualifying E2a
daily mean, E1a takes precedence. E2a supplies a station-day only where no
qualifying E1a value exists. E2a-derived values must be labelled as
operational and not officially validated. Do not change E1a dates.

## 10. Confirmed calculation and source decisions

The following decisions were confirmed for the first version:

- Use verified EEA E1a PM2.5 daily measurements as the preferred ranking
  source, with qualifying E2a station-day averages filling E1a gaps.
- Include a measurement in calculations only when both `Validity = 1` and
  `Verification = 1`. Preserve both flags on every stored raw record.
- Require at least 75% coverage of the inclusive calendar-day period for a
  city result to qualify. This is a project rule, not an EEA standard.
- Use three parallel station-selection scenarios, each with its own winner:
  1. `urban` only;
  2. `urban`, `suburban`, and stations with unknown area/type;
  3. all available stations, including `rural-nearcity`.
- In each scenario, calculate one city value per observed day as the
  arithmetic mean of the selected stations' eligible daily values. Each
  station contributes equally on a day when it has a qualifying value. The
  period average is the arithmetic mean of the available city-day values.
- City coverage is the number of calendar days with at least one qualifying
  selected station divided by every calendar day in the requested period.
  Cities below 75% coverage, and cities with no qualifying data, remain in
  the 17-city table as unavailable and cannot win.
- Varna's station has no confirmed area/type in the inspected EEA metadata.
  It participates as unclassified in scenario 2 and in scenario 3; it is
  excluded from urban-only scenario 1. No station category or coordinates
  are inferred for it.
- Treat these as three transparent comparison views. Each winner is valid
  only within its displayed scenario; the product does not combine the three
  into a fourth winner.
- Calculate coverage against every calendar day in the requested interval,
  including days with no qualifying measurements.
- Use E1a daily dates as provided. For E2a, use the stored source date under
  the EEA UTC+1 convention without converting it to Bulgaria's civil timezone.
- Calculate an E2a station-day average only when at least 18 distinct,
  quality-eligible hourly observations exist for that source date.
- Prefer E1a over E2a for the same station/date. Use E2a only to fill a
  missing qualifying E1a station-day, and disclose its operational,
  unvalidated status in results.
- Poll the EEA API for E1a once per day and E2a once per hour. This is the
  ingestion frequency; E1a rows remain daily and E2a rows remain hourly.
- Persist all source rows with provenance and original quality flags.
  quality_eligible is true only for rows that meet the project checks,
  including Validity = 1 and Verification = 1; ineligible rows remain
  stored for audit and recomputation.
- Store E2a timestamps as source wall-clock values without timezone
  conversion. The approved E2a comparison date is the stored source date in
  the EEA UTC+1 convention; the hourly aggregation and E1a precedence rules
  are documented above.
- Keep Varna in the calculations where its E1a measurements qualify. Its
  station metadata remains unknown; do not invent a station type or
  coordinates. Show that limitation with the result.
- Do not include Google Search results or claims from other websites as an
  air-quality data source or ranking input. The comparison uses measured EEA
  records only: validated E1a where available and clearly labelled
  operational, unvalidated E2a as a limited fallback.
- Retain source records and provenance even when a record does not qualify
  for a calculation, so results can be audited and recomputed.

The following remain open:

1. Whether supplementary gap-filled E2a or CAMS modelled data should be
   investigated as separately labelled fallbacks for cities without
   measurements. They must not be silently mixed with measured values.
2. The initial archive destination is the Railway Storage Bucket
   `clean-air-finder-archive` in US West (California; region `sjc`),
   configured through `.railway/railway.ts` and S3-compatible credentials.
   The Railway IaC enables the archive workflow for the scheduler and
   worker. Applying the IaC change is required before this is active in
   production. The scheduler queues the job monthly; it archives and verifies
   eligible files before deleting only measurement rows older than the
   cutoff. Local source files and bucket objects remain stored.
   Railway Buckets do not currently support
   lifecycle configuration. The implementation reuses the existing
   deterministic source-file URI as its object key.

## 11. Database schema implemented

The current Laravel migrations implement:

- `cities`
- `air_quality_stations`
- `sampling_points`
- `pollutants`
- `air_quality_sources`
- `air_quality_datasets`
- `dataset_pollutants`
- `measurements`
- `source_files`
- `ingestion_runs`
- `source_city_names`

Keep raw measurement provenance:
- source/dataset identifier;
- station and sampling-point identifiers;
- pollutant;
- start/end timestamps;
- value and unit;
- aggregation type;
- validity and verification flags;
- result time / source record identifier where useful;
- ingestion batch/run reference.

The measurements table preserves source fields, quality flags, raw payload,
sampling-point provenance, source-file id and row index. Source-file row
indexes are unique within each file so a retried import is idempotent.
The historical comparison calculates station/day and city/day values from
locally stored E1a and qualifying E2a measurements at request time. The
repository resolves EEA dataset and PM2.5 identifiers once, then filters
measurement rows directly by those identifiers, avoiding repeated joins to
the source, dataset, and pollutant lookup tables on measurement rows. The
query keeps the range bounded and selects the latest
successfully processed file revision per filename so prior revisions are not
counted twice. Partial PostgreSQL indexes support qualifying E2a hourly rows
and latest processed-file selection. Persisted aggregate tables can be added
if measured query plans still show a need.

The uniqueness key on source file plus row index makes retries of one file idempotent. It is not a natural key for observations across different file revisions. The initial comparison selects the latest successfully processed source-file revision per E1a filename to avoid counting old and new copies together. Validate EEA file-update semantics as part of production data-quality work.

## 12. Architecture direction

Preferred direction:
- Laravel modular monolith;
- Blade UI;
- PostgreSQL for raw measurements and precomputed aggregates;
- Redis for queues/cache;
- Laravel scheduler dispatches ingestion jobs;
- queued ingestion downloads source files, validates, normalizes, and stores records in idempotent file-row batches;
- aggregate jobs update station/day and city/day summaries;
- API/provider abstraction (e.g. `AirQualityProvider`) isolates EEA-specific retrieval from domain logic;
- archive raw data older than 36 months to the Railway S3-compatible Storage Bucket, while keeping the required recent queryable history readily available;
- fast user queries read precomputed aggregates where possible.

Do not build a second microservice unless justified. Do not fetch third-party data on every user query.

## 13. Current next steps

1. Validate EEA source-file revision/update semantics against subsequent
   E1a and E2a imports; the current query uses the latest successfully
   processed revision per filename.
2. Investigate whether separately labelled gap-filled E2a or CAMS modelled
   data can responsibly extend coverage to cities without direct measurements.
3. Review archive dry-run results and production run counts. Verify a
   production archive copy and checksum before allowing its old measurement
   rows to be removed. Keep bucket objects and local source files.
4. Add comparison tests and inspect query performance as stored history
   grows.

## 14. Instructions for Codex

When working on this project:

- First inspect the repository and existing code before proposing or changing architecture.
- Read the assignment document and `DATA_SOURCE_ANALYSIS.md` if present in the repository.
- Do not overwrite or delete the user's exploratory scripts or downloaded source files.
- Do not assume that all 17 cities have data; the current E1a inventory covers seven cities only.
- Do not invent missing coordinates, station metadata, API responses, or source coverage.
- Do not collapse the three approved city-comparison scenarios into one
  winner; label each scenario and show its coverage.
- Do not mix E1a, E2a, AirBase, gap-filled E2a, and CAMS values without explicit source-specific rules and provenance.
- Treat the 75% coverage threshold and the `Validity = 1` plus
  `Verification = 1` filters as confirmed project rules, not EEA standards.
- Use the approved 2026-12-05 station-selection, station/day weighting, and
  coverage rules in section 10. Ask before changing them.
- Do not use Google Search results or third-party web claims as ranking data;
  use EEA measurements, with E1a as the validated source and clearly labelled
  E2a operational values as the limited fallback in section 10.
- Prefer Laravel/PHP for production ingestion and application logic; Python was used for exploratory data inspection.
- Explain significant architectural choices and trade-offs so they can be defended in a technical interview.
- Make changes incrementally, run tests, and report exactly which files were changed and which commands/tests were run.
- If a future feature requires changing an approved calculation rule, ask
  before hard-coding the change.

## 15. Suggested first prompt to Codex

Read `CODEX_CONTEXT.md`, the assignment brief, and `DATA_SOURCE_ANALYSIS.md` if available. Then inspect the existing repository and report:

1. what already exists;
2. what is missing relative to the assignment;
3. any conflicts between the current code and this project context;
4. a proposed implementation plan in small milestones.

Follow the approved methodology in section 10. Ask before changing any
remaining open decisions, including supplementary modelled sources or data
retention behavior.

## 16. Current EEA ingestion architecture

- `EeaAirQualityProvider` isolates EEA HTTP calls; `EeaDownloadClient` under `app/Providers/AirQuality/Eea` implements discovery, metadata checks, and streamed downloads.
- `EeaIngestionRepository` and its Eloquent implementation own application database queries and writes for the ingestion use case.
- `SyncEeaDatasetJob` is dispatched daily for E1a and hourly for E2a. The Artisan command is a thin manual entry point.
- `FlowParquetMeasurementReader` reads rows incrementally; `EeaMeasurementNormalizer` preserves source values and marks project quality eligibility; `MeasurementRepository` upserts batches using (source_file_id, source_row_index).
- A local import on 2026-12-04 processed eight E1a files and four E2a files: 32,965 E1a rows and 31,814 E2a rows. All rows were retained; 1,489 E2a rows were marked quality-ineligible. This is an observed inventory, not proof that other cities have no source data.
- The date-range comparison uses verified daily E1a PM2.5, with E2a daily
  means (at least 18 eligible hours, grouped by the EEA UTC+1 source date)
  filling only missing station-days. E1a wins any same-station/date overlap.
  E2a use is disclosed because the operational dataset is not officially
  validated. The comparison presents three parallel city-ranking scenarios
  with a 75% period-coverage threshold.
