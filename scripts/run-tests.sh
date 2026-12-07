#!/usr/bin/env sh
set -eu

project_name=clean-air-finder-tests

cleanup() {
    docker compose -p "$project_name" --profile testing down --remove-orphans
}

trap cleanup EXIT INT TERM

docker compose -p "$project_name" --profile testing up \
    --build \
    --abort-on-container-exit \
    --exit-code-from test-runner \
    test-runner
