#!/usr/bin/env bash
# Shared by deploy, backup and production-compose. Never source the dotenv file:
# Docker Compose parses its values without executing shell code.
set -Eeuo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
umask 077

export PROD_PROJECT_NAME="${PROD_PROJECT_NAME:-election-monitoring-prod}"
export PROD_ENV_FILE="${PROD_ENV_FILE:-.env.prod.local}"
if [[ ! "$PROD_PROJECT_NAME" =~ ^[a-z0-9][a-z0-9_-]*$ ]]; then
    echo 'Некорректное имя PROD_PROJECT_NAME.' >&2
    exit 1
fi
production_state_dir=".deploy/$PROD_PROJECT_NAME"

production_compose() {
    docker compose --project-name "$PROD_PROJECT_NAME" \
        --env-file "$PROD_ENV_FILE" \
        -f compose.yaml -f compose.production.yaml "$@"
}

require_production_env() {
    if [[ ! -f "$PROD_ENV_FILE" ]]; then
        echo "Нет $PROD_ENV_FILE. Сначала выполните bash bin/deploy --init." >&2
        exit 1
    fi
}
