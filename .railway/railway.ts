import {
    defineRailway,
    github,
    group,
    postgres,
    preserve,
    project,
    redis,
    service,
} from "railway/iac";

export default defineRailway(() => {
    const source = github("RadinaTsareva/CleanAirFinder", { branch: "main" });
    const database = postgres("postgres");
    const cache = redis("redis");

    const appEnvironment = {
        APP_NAME: "Clean Air Finder",
        APP_ENV: "production",
        APP_DEBUG: "false",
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

    const web = service("web", {
        source,
        start: "apache2-foreground",
        preDeploy: "php artisan migrate --force && php artisan db:seed --force",
        healthcheck: "/up",
        healthcheckTimeout: 300,
        env: {
            ...appEnvironment,
            APP_KEY: preserve(),
        },
    });

    const worker = service("worker", {
        source,
        start: "php artisan queue:work redis --queue=default --sleep=3 --tries=3 --timeout=1800",
        env: appEnvironment,
    });

    const scheduler = service("scheduler", {
        source,
        start: "php artisan schedule:work",
        env: appEnvironment,
    });

    return project("Clean Air Finder", {
        resources: [
            group("Application", [web, worker, scheduler]),
            group("Data services", [database, cache]),
        ],
    });
});
