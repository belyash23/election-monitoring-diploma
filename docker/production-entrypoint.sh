#!/bin/sh
set -eu
if [ "$#" -eq 0 ]; then
    set -- php-fpm
fi

# Each new container has its own cache; warming a disposable migration container
# alone would not prepare the PHP-FPM and Messenger containers.
php bin/console cache:warmup --env=prod --no-debug
exec docker-php-entrypoint "$@"
