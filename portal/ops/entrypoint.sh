#!/bin/sh
set -eu
install -m 600 -o www-data -g www-data /run/slax-config.php /tmp/slax-config.php
exec docker-php-entrypoint "$@"
