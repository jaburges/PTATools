#!/usr/bin/env bash
# Run from any directory: bash tests/integration/run-pta-access.sh
# The two images must already exist locally. No ports, pulls, or existing DB.
set -euo pipefail
here=$(cd "$(dirname "$0")" && pwd)
root=$(cd "$here/../.." && pwd)
wp_image=wordpress:7.1.3-php8.3-apache
db_image=mariadb:11
docker image inspect "$wp_image" "$db_image" >/dev/null

cleanup() {
    if [[ -n ${wp:-} ]]; then docker rm -fv "$wp" >/dev/null; fi
    if [[ -n ${db:-} ]]; then docker rm -fv "$db" >/dev/null; fi
    if [[ -n ${net:-} ]]; then docker network rm "$net" >/dev/null; fi
}
wp= db= net=
trap cleanup EXIT
trap 'exit 1' HUP INT TERM
net=$(docker network create --internal "pta-test-$$-$RANDOM")
db=$(docker create --pull=never --network "$net" --network-alias db \
    --tmpfs /var/lib/mysql -e MARIADB_RANDOM_ROOT_PASSWORD=1 \
    -e MARIADB_DATABASE=pta_fixture -e MARIADB_USER=fixture -e MARIADB_PASSWORD=fixture \
    "$db_image")
docker start "$db" >/dev/null

wp=$(docker create --pull=never --network "$net" \
    --mount "type=bind,source=$root/Azure Plugin,target=/plugin,readonly" \
    --mount "type=bind,source=$here,target=/tests,readonly" \
    -e WORDPRESS_DB_HOST=db -e WORDPRESS_DB_NAME=pta_fixture \
    -e WORDPRESS_DB_USER=fixture -e WORDPRESS_DB_PASSWORD=fixture \
    -w /usr/src/wordpress --entrypoint sh "$wp_image" -ec '
        cp wp-config-docker.php wp-config.php
        cp -R /plugin "wp-content/plugins/Azure Plugin"
        for step in install seed upgrade menu-editor menu-writer menu-finance menu-admin menu-hidden; do
            php -d memory_limit=512M /tests/pta-access.php "$step"
            # Even an early exit(0) in WordPress must not count as a pass.
            test -f "/tmp/passed-$step" || { echo "Incomplete step: $step" >&2; exit 1; }
        done
    ')
for ((i=0; i<60; i++)); do
    if docker exec "$db" healthcheck.sh --connect --innodb_initialized >/dev/null 2>&1; then
        docker start -a "$wp"
        exit "$(docker wait "$wp")"
    fi
    sleep 1
done
echo 'Fixture MariaDB did not become ready in 60 seconds.' >&2
exit 1
