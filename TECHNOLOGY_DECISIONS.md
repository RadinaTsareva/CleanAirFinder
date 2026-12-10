# Clean Air Finder --- Technology and Architecture Decisions

**Document type:** Architecture Decision Record (ADR) / technology
rationale\
**Status:** Proposed baseline for the first implementation\
**Last updated:** 25 November 2026\
**Related documents:** `CODEX_CONTEXT.md`, `DATA_SOURCE_ANALYSIS.md`

------------------------------------------------------------------------

## 1. Purpose

This document explains why the initial Clean Air Finder architecture
uses Laravel, Blade, PostgreSQL, Redis, Docker Compose, and AWS
S3-compatible object storage.

It also explains why Snowflake is not part of the first version, and
clarifies an important distinction: **AWS S3 and Snowflake are not
direct alternatives**. S3 is object storage; Snowflake is a managed
cloud data platform and analytical data warehouse. Snowflake can itself
run on AWS infrastructure. The project needs an archive for source files
and a transactional database for application queries, not a separate
enterprise analytical warehouse at this stage.

The decisions are based on the assignment's scope and the data
investigation completed so far. They are not claims that the selected
technologies are universally superior.

### Hosting decision update — 4 December 2026

**Decision: Railway is the initial production hosting platform.** The app
will deploy from the GitHub `main` branch. Railway PostgreSQL and Redis will
serve as the managed database and queue/cache services; the web app, queue
worker, and Laravel scheduler run as separate services built from the same
Dockerfile. `.railway/railway.ts` defines this topology using Railway's current
Infrastructure as Code interface. The old per-service `railway.json` /
`railway.toml` configuration path is not used.

This selects the initial app host. Railway Storage Bucket is selected as the
initial destination for the long-term raw-file archive; it provides an
S3-compatible API, so Laravel's S3 filesystem adapter remains usable without
an AWS account. A Railway project must first be linked to the GitHub
repository and provisioned; subsequent commits to the configured production
branch can deploy automatically. A public Railway
Deploy button requires a Railway template created from the provisioned
project.

GitHub Actions runs `make test` on every push to `main`, using the isolated
PostgreSQL test stack. Railway remains responsible for continuous deployment
from `main`; no separate Railway deployment job or GitHub deployment secret
is maintained. The two systems are triggered independently, so this simple
setup reports CI failures but does not gate Railway's automatic deployment.

## 2. Requirements driving the architecture

The assignment requires the application to:

-   allow users to select historical date ranges;
-   identify the Bulgarian city with the cleanest air for a selected
    period;
-   show average air quality and context about data
    quality/completeness;
-   use real public data and respect its terms;
-   ingest and store data locally instead of calling a third-party
    provider for every user request;
-   keep at least the most recent 12 months of data queryable;
-   archive data older than 36 months;
-   provide fast historical queries;
-   tolerate slow, unavailable, or malformed upstream data;
-   support one-command setup/deployment;
-   provide observability and documentation.

The current EEA investigation found E1a PM2.5 files for seven of the 17
Bulgarian cities returned by the EEA city endpoint. It found eight
sampling points in total. This limited coverage is a data limitation,
not something that a different database or cloud platform can solve.

## 3. Proposed architecture at a glance

``` text
                 EEA download API / Parquet files
                              |
                              v
                    Laravel ingestion jobs
                 (schedule, download, validate,
                   normalize, deduplicate)
                              |
                +-------------+-------------+
                |                           |
                v                           v
        PostgreSQL                    Object storage
   recent raw measurements,          Railway Bucket
   station metadata, aggregates      Parquet archive
                |                           |
                v                           |
       Laravel query services <-------------+
                |
                v
          Blade web interface
                |
         Redis cache / queues
```

Redis is an infrastructure component used for asynchronous work and
caching; it is not the authoritative store for measurements. PostgreSQL
remains the source of truth for application-queryable relational data.
The Railway Bucket stores archived files/objects through an S3-compatible
API; it is not queried as if it were a relational database.

The diagram is logical. Exact deployment topology, hosting services, and
the final archive retrieval workflow remain to be implemented and
tested.

## 4. Backend: Laravel / PHP

**Decision: use Laravel as the application backend.**

### Why it fits

-   The project is a web application with ingestion workflows,
    validation, database access, scheduled tasks, queues, and a
    user-facing interface. Laravel provides these capabilities within
    one framework.
-   The EEA ingestion process can be implemented as jobs: download a
    file, validate its schema and metadata, normalize records, persist
    them, and record the outcome.
-   Laravel queues allow time-consuming work to run outside a normal
    HTTP request. This prevents a slow EEA download or large Parquet
    import from blocking a user-facing request.
-   Laravel's scheduler can trigger periodic ingestion and maintenance
    tasks.
-   The application can remain a modular monolith: ingestion,
    measurement processing, ranking, and presentation are separated into
    modules/services without the operational overhead of multiple
    independently deployed microservices.

Official references: - Laravel queues:
<https://laravel.com/docs/13.x/queues> - Laravel task scheduling:
<https://laravel.com/docs/13.x/scheduling>

### Why not microservices initially?

The current system has one main domain, one primary upstream data
source, and a relatively small initial dataset. Splitting ingestion,
API, ranking, and UI into separate services would add network
boundaries, deployment configuration, service-to-service authentication,
distributed tracing, and failure modes before there is a demonstrated
scaling need.

A modular monolith keeps clear internal boundaries while allowing a
module to be extracted later if its independent scaling or deployment
becomes necessary.

### Why not a separate Python ingestion service?

Python and pandas/pyarrow were useful for exploratory Parquet
inspection. The production importer now uses the flow-php/parquet
reader inside Laravel, avoiding a second runtime and service. It reads
rows as a generator and allows the ingestion service to persist bounded
batches. This keeps deployment simpler; the trade-off is that parsing
uses PHP worker CPU and memory and should be monitored as file volume
grows.

## 5. Frontend: Blade instead of a separate React SPA

**Decision: use Laravel Blade for the first version.**

### Why it fits

-   The UI is relatively focused: date-range selection, result display,
    coverage, source details, and limitations.
-   Server-rendered pages avoid maintaining a separate frontend
    application, build pipeline, API authentication layer, and
    deployment.
-   Blade is integrated into Laravel and supports reusable layouts and
    components.
-   It is sufficient for forms, tables, status indicators, and simple
    charts. If richer interactions are needed, a small progressive
    enhancement can be added without turning the first version into a
    separate SPA.

Official reference: <https://laravel.com/docs/13.x/blade>

### Why not React initially?

React would be reasonable for a highly interactive application or a
frontend shared across multiple clients. For this assignment, a separate
React SPA would increase the number of moving parts without a clear
product benefit. It would also require a separately managed
frontend/backend contract.

This is a scope decision, not a claim that React is unsuitable.

## 6. Primary relational database: PostgreSQL

**Decision: use PostgreSQL for application data and queryable
measurements.**

### Why it fits

The domain contains related entities and constraints:

-   cities;
-   stations and sampling points;
-   pollutants;
-   source datasets;
-   measurement records;
-   ingestion runs;
-   daily station and city aggregates.

PostgreSQL provides relational constraints and SQL queries suited to
filtering measurements by station, pollutant, and date range. It can
also support indexes, date-based query patterns, and precomputed
aggregates.

PostgreSQL supports declarative table partitioning. Partitioning is an
option if data volume and query plans justify it; it should not be added
prematurely.

Official reference:
<https://www.postgresql.org/docs/current/ddl-partitioning.html>

### Why not Snowflake as the application's main database?

Snowflake is a managed cloud data platform with analytical SQL compute
and data-warehouse capabilities. It is designed for analytical workloads
and separates storage, compute, and cloud-services layers.

For the current application, the main workload is not enterprise-scale
BI across many departments or large concurrent analytical warehouses. It
is a web application's transactional metadata plus date-range reads over
measurements and precomputed aggregates.

PostgreSQL is a more direct fit for: - application transactions and
relational constraints; - Laravel integration; - local Docker
development and automated tests; - a straightforward deployment model; -
the current expected volume and query patterns.

Introducing Snowflake now would add another platform, integration path,
data-loading process, operational concepts, and potentially separate
cost controls without solving a current requirement that PostgreSQL
cannot reasonably handle.

This is not a technical limitation of Snowflake. Snowflake could become
useful if the project later grows into a larger analytical platform with
much larger datasets, multiple data sources, many independent analytical
workloads, or organization-wide BI.

Official Snowflake architecture reference:
<https://docs.snowflake.com/en/user-guide/intro-key-concepts>

### Important distinction: Snowflake versus S3

They are not interchangeable:

  -----------------------------------------------------------------------
  Technology              Primary role            Role in this project
  ----------------------- ----------------------- -----------------------
  PostgreSQL              Relational operational  Queryable measurements,
                          database                metadata, ingestion
                                                  state, aggregates

  Amazon S3               Object storage          Durable storage for
                                                  archived Parquet files

  Snowflake               Managed analytical data Not required for the
                          platform / warehouse    first version
  -----------------------------------------------------------------------

Snowflake can be deployed on AWS, Azure, or Google Cloud. Choosing AWS
S3 for object storage does not mean Snowflake is an alternative cloud
provider. Snowflake itself uses underlying cloud infrastructure.

Reference:
<https://docs.snowflake.com/en/user-guide/intro-cloud-platforms>

## 7. Cache and queue backend: Redis

**Decision: use Redis for queues and cache.**

### Queue use

EEA ingestion can take longer than a normal web request. Jobs such as
downloading files, parsing data, validating rows, and recalculating
aggregates should run asynchronously.

Redis provides a queue backend supported by Laravel. Queue workers can
retry transient failures and process jobs independently from web
requests.

### Cache use

Redis can cache frequently requested results, for example: - a city
ranking for a common date range; - a city/station summary; - metadata
that changes infrequently.

Cache entries must have explicit expiration or invalidation rules when
new measurements or aggregates are ingested.

### Why Redis is not the source of truth

Redis is used for speed and coordination, not permanent measurement
storage. PostgreSQL remains authoritative. If a cache entry disappears,
the application must be able to rebuild it from PostgreSQL.

### Why not start with only synchronous processing?

Synchronous ingestion would tie a user's request or deployment process
to external download speed and parsing time. Queue-based processing
isolates upstream slowness and supports retries and operational
visibility.

Official references: - Laravel queues:
<https://laravel.com/docs/13.x/queues> - Redis overview:
<https://redis.io/about/>

## 8. Archive storage: Railway Storage Bucket

**Decision: use the Railway Storage Bucket as the initial production object
store for archived source data.** It provides an S3-compatible API, so the
application can use its existing Laravel S3 filesystem adapter without
requiring AWS hosting or an AWS account.

The EEA source provides Parquet files, which preserve the source's tabular
data in a compact, portable format. Object storage separates these files
from the operational PostgreSQL database, while PostgreSQL retains
query-ready measurements and aggregates.

### Data placement

| Data | Location | Reason |
| --- | --- | --- |
| Recent raw measurements | PostgreSQL | Filtering and historical queries |
| Daily station aggregates | PostgreSQL | Period calculations |
| Daily city aggregates | PostgreSQL | Ranking and result display |
| Original EEA Parquet files older than 36 months | Railway Storage Bucket | Archive and reproducibility |
| Ingestion metadata and archive references | PostgreSQL | Track what was ingested and where the archive is stored |

Keep the latest 12 months queryable. The retention workflow copies each
source file containing measurements older than the rolling 36-month cutoff
to the Railway Bucket, verifies its size and SHA-256, then deletes only
measurement rows older than the cutoff from PostgreSQL. Newer and undated
rows in mixed-age files remain in PostgreSQL. Source-file metadata records
the purge state, and an explicit restore command can load a verified bucket
copy back into PostgreSQL when needed. Local Parquet files and bucket objects
are retained.

Railway Buckets currently do not support lifecycle configuration or cold
storage classes. Keep query-ready aggregates separately in PostgreSQL, and
delete old measurement rows only after verifying the corresponding bucket
object. If later requirements need lifecycle rules or cold
storage, evaluate another S3-compatible provider or an application-managed
retention process as a separate decision.

### Why not Snowflake for archiving?

Snowflake is an analytical data platform, not a simple replacement for an
object-storage bucket. The project needs durable file storage for older
source data, not a separate analytical engine just to retain Parquet files.

### Local development

For local development, the application can use a filesystem-based test disk
or a local S3-compatible service such as MinIO. Production configuration
points to the Railway Bucket. This avoids requiring production credentials
for every developer or test run.

## 9. File format: Parquet for archive; relational rows for application queries

**Decision: retain EEA source Parquet files and use PostgreSQL for
query-ready records.**

Parquet is already the source delivery format for the inspected EEA
files. Keeping the original source files in the archive supports
traceability and reprocessing.

The application should not require every user query to read Parquet
objects from S3. Instead: 1. download the source file in a background
job; 2. validate its schema and provenance; 3. normalize records into
PostgreSQL; 4. calculate station/day and city/day aggregates; 5. archive
source files and older raw data according to the retention policy.

The current archive stores original EEA Parquet files in the Railway
Storage Bucket using the deterministic source-file URI already recorded in
the database. Storing normalized historical partitions in Parquet can be
considered later as a separate optimization.

### Railway Bucket archive configuration — 9 December 2026

**Decision: use the Railway Storage Bucket `clean-air-finder-archive` in
US West (California; Railway bucket region `sjc`) as the initial production
archive destination.** The application uses its
existing S3-compatible filesystem adapter and credentials are referenced from
the bucket into the `worker` service in `.railway/railway.ts`. The bucket is
private. Railway Bucket lifecycle configuration is not currently supported;
the application retains archived objects and does not delete them.

### Verified archive and database retention — 10 December 2026

The implementation archives original processed EEA Parquet files. A file
qualifies when at least one dated measurement is before the rolling 36-month
cutoff. The entire original file is copied using its deterministic
`archive_uri` (dataset, SHA-256, filename). Only after the remote object's
size and SHA-256 have been verified are old dated measurement rows deleted.
Rows at or after the cutoff and rows with no parsed date remain in PostgreSQL.
Local Parquet files and bucket objects are retained.

Archive and purge state is recorded on `source_files`; each run records how
many rows were deleted. A fully purged source file is excluded from
comparison queries until restore completes. Restore uses the verified bucket
object, checksum validation, bounded Parquet batches, and idempotent upserts
keyed by source file and row index. Its original row count must match before
the file is re-enabled. If Railway's local worker file is absent during
archiving, it can download the stored EEA URL to a temporary file, verify it,
and upload it. The default command is a dry run; execution and monthly queue
scheduling require `AIR_QUALITY_ARCHIVE_ENABLED=true`.

## 10. Containers and local environment: Docker Compose

**Decision: use Docker Compose for local development and repeatable
setup.**

The application depends on multiple processes/services, such as: -
Laravel/PHP runtime; - PostgreSQL; - Redis; - queue worker; -
scheduler; - optional local S3-compatible storage.

Docker Compose describes and runs a multi-container application from a
YAML configuration. It supports a repeatable local setup and a
one-command start, which directly supports the assignment's
deployment/setup expectation.

Official reference: <https://docs.docker.com/compose/>

Docker Compose is the local orchestration choice. It does not imply that
production must run on Docker Compose. Railway is the selected production
platform; the same Docker image uses Apache for HTTP requests and separate
long-running worker and scheduler processes.

## 11. Why not add more infrastructure now?

The first version should avoid introducing services without a clear
requirement:

  -----------------------------------------------------------------------
  Technology/service not  Why it is not needed    When to reconsider
  selected initially      yet                     
  ----------------------- ----------------------- -----------------------
  Snowflake               No current need for a   Much larger datasets,
                          separate analytical     multiple analytical
                          warehouse               teams/workloads,
                                                  complex BI

  Kafka                   A scheduled ingestion   High-throughput event
                          pipeline and Laravel    streaming, many
                          queues are sufficient   independent consumers,
                          initially               replayable event
                                                  streams

  Kubernetes              One application and a   Multiple independently
                          few supporting services scaled services and
                          do not justify cluster  operational team
                          orchestration           maturity

  Elasticsearch /         The main access pattern Search requirements or
  OpenSearch              is relational filtering query patterns that
                          and aggregation, not    PostgreSQL cannot serve
                          full-text search        well

  Separate Python         Exploratory Python      PHP parsing/performance
  microservice            scripts are sufficient  limitations
                          for discovery;          demonstrated by
                          production ingestion    benchmarks
                          can start in Laravel    

  Dedicated data          PostgreSQL aggregates   Analytics workloads
  warehouse               can serve the current   begin to compete with
                          result screens          application queries
  -----------------------------------------------------------------------

These are deferred options, not technologies that are inherently
unsuitable.

## 12. Trade-offs and risks

The proposed design intentionally favors simplicity and explainability
over maximum theoretical scale.

Trade-offs: - PostgreSQL may eventually need partitioning, tuning, or a
separate analytical store as data grows. - S3 archives are not directly
queryable like PostgreSQL; old raw files may require restoration and
processing. - Redis introduces another service to monitor, but supports
asynchronous ingestion and caching. - A modular monolith is simpler to
deploy but requires disciplined module boundaries as the codebase
grows. - Blade reduces frontend complexity but is less suited than a
dedicated SPA to highly interactive client-side workflows. - EEA
coverage currently includes only seven Bulgarian cities in the
discovered E1a PM2.5 inventory; the technology stack cannot compensate
for missing source coverage.

## 13. Decisions still open

The initial city-comparison methodology was approved on 2026-12-05 and is
documented in section 10 and `CODEX_CONTEXT.md`. For the first version,
the comparison prefers verified E1a daily PM2.5 values and uses qualifying
E2a daily means only to fill missing station-days. Both flows require the
stored quality flags to equal 1, and E2a is labelled operational and not
officially validated. It reports three independent scenarios:
urban only; urban, suburban, and unclassified stations; and all stations.
Station values have equal weight within each day, coverage uses the full
inclusive calendar-day period, and 75% is the project threshold for a
city to qualify. Each scenario has its own winner. These are project
rules, not EEA standards.

The following decisions remain open:

1.  Railway production region, plan, custom domain, and GitHub branch protection.
2.  Local object storage choice (MinIO versus filesystem test disk).
3.  Whether a future external object store is needed for lifecycle policies or cold storage.
4.  Whether raw records older than 36 months are removed from PostgreSQL
    after successful archive verification.
5.  Which historical aggregates remain in PostgreSQL and for how long.
6.  How users are informed if archived raw data needs to be retrieved from
    object storage.
7.  Whether separately labelled gap-filled E2a or CAMS modelled data should
    be explored for cities without direct measurements. E2a hourly-to-daily
    aggregation is settled: use the stored UTC+1 source date, require 18
    eligible hours, and prefer E1a for a matching station/date.

## 14. Short interview explanation

A concise way to explain the architecture:

> I chose Laravel with Blade because this is a focused web application,
> and keeping the backend and UI in one framework reduces deployment and
> integration complexity. PostgreSQL stores the relational measurement
> data and precomputed aggregates because the main workload is
> date-range filtering and aggregation, not enterprise-scale warehouse
> analytics. Redis handles background ingestion jobs and caching so slow
> upstream downloads do not block user requests. Docker Compose makes
> the local environment reproducible. For long-term raw-data retention,
> I propose S3 object storage with Parquet archives and lifecycle
> policies. I did not introduce Snowflake because we do not currently
> need a separate analytical warehouse. Also, S3 and Snowflake solve
> different problems: S3 stores objects, while Snowflake provides an
> analytical data platform. If the project grows into a larger BI
> workload, Snowflake could be reconsidered later.

## 15. Official references

-   Laravel queues: <https://laravel.com/docs/13.x/queues>
-   Laravel task scheduling: <https://laravel.com/docs/13.x/scheduling>
-   Laravel Blade: <https://laravel.com/docs/13.x/blade>
-   PostgreSQL partitioning:
    <https://www.postgresql.org/docs/current/ddl-partitioning.html>
-   Redis overview: <https://redis.io/about/>
-   Docker Compose: <https://docs.docker.com/compose/>
-   Amazon S3 storage classes:
    <https://docs.aws.amazon.com/AmazonS3/latest/userguide/storage-class-intro.html>
-   Amazon S3 Lifecycle:
    <https://docs.aws.amazon.com/AmazonS3/latest/userguide/object-lifecycle-mgmt.html>
-   Amazon S3 archive retrieval considerations:
    <https://docs.aws.amazon.com/AmazonS3/latest/userguide/lifecycle-transition-general-considerations.html>
-   Snowflake architecture:
    <https://docs.snowflake.com/en/user-guide/intro-key-concepts>
-   Snowflake supported cloud platforms:
    <https://docs.snowflake.com/en/user-guide/intro-cloud-platforms>
