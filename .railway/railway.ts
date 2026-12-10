import {
    bucket,
    defineRailway,
    github,
    group,
    postgres,
    preserve,
    project,
    ref,
    redis,
    service,
} from "railway/iac";

export default defineRailway(() => {
    const source = github("RadinaTsareva/CleanAirFinder", {
        branch: "main",
        checkSuites: true,
    });
    const database = postgres("Postgres");
    const cache = redis("Redis");
    const archive = bucket("clean-air-finder-archive", { region: "sjc" });

    const appEnvironment = {
        APP_NAME: "Clean Air Finder",
        APP_ENV: "production",
        APP_DEBUG: "false",
        APP_URL: "https://cleanairfinder-production.up.railway.app",
        DB_CONNECTION: "pgsql",
        DB_URL: database.env.DATABASE_URL,
        QUEUE_CONNECTION: "redis",
        REDIS_CLIENT: "phpredis",
        REDIS_URL: cache.env.REDIS_URL,
        REDIS_QUEUE_RETRY_AFTER: "1900",
        CACHE_STORE: "redis",
        SESSION_DRIVER: "redis",
        LOG_CHANNEL: "stderr",
    };

    const web = service("CleanAirFinder", {
        source,
        start: "/usr/local/bin/railway-entrypoint apache2-foreground",
        preDeploy: "php artisan migrate --force && php artisan db:seed --force",
        healthcheck: "/up",
        healthcheckTimeout: 300,
        env: {
            ...appEnvironment,
            APP_KEY: preserve(),
        },
    });

    const worker = service("air-quality-worker", {
        source,
        start: "php artisan queue:work redis --queue=default --sleep=3 --tries=3 --timeout=1800",
        env: {
            ...appEnvironment,
            APP_KEY: preserve(),
            AWS_ACCESS_KEY_ID: ref(archive, "ACCESS_KEY_ID"),
            AWS_SECRET_ACCESS_KEY: ref(archive, "SECRET_ACCESS_KEY"),
            AWS_BUCKET: ref(archive, "BUCKET"),
            AWS_DEFAULT_REGION: ref(archive, "REGION"),
            AWS_ENDPOINT: ref(archive, "ENDPOINT"),
            AWS_USE_PATH_STYLE_ENDPOINT: "false",
            AIR_QUALITY_ARCHIVE_DISK: "s3",
            AIR_QUALITY_ARCHIVE_ENABLED: "true",
        },
    });

    const scheduler = service("air-quality-scheduler", {
        source,
        start: "php artisan schedule:work",
        env: {
            ...appEnvironment,
            APP_KEY: preserve(),
            AIR_QUALITY_ARCHIVE_DISK: "s3",
            AIR_QUALITY_ARCHIVE_ENABLED: "true",
        },
    });

    return project("creative-connection", {
        resources: [
            group("Application", [web, worker, scheduler]),
            group("Data services", [database, cache]),
            group("Storage", [archive]),
        ],
    });
});
