# Production WordPress image for wilderptsa.net on Azure Container Apps.
#
# The image is immutable: WordPress core comes from the official base, and
# wp-content (theme, plugins, repository mu-plugins) is baked in at build time. Uploads are
# NOT in the image — they live on an Azure Files share mounted at
# wp-content/uploads, because the blob media offload on App Service was a
# platform feature with no equivalent in a plain container.
#
# Because the filesystem is immutable, OPcache runs with validate_timestamps=0.
# That matters more than it looks: this site loads ~1,800-2,300 PHP files per
# request, and skipping revalidation removes that many stat() calls from every
# hit.

# Core version is set here and nowhere else. Updating from wp-admin cannot
# persist — core lives in this image layer, not on the uploads share — so bumping
# the core stage tag is how the site's WordPress version changes.
#
# PHP and WordPress come from separate stages because Docker Hub stops
# rebuilding a wordpress:<version> tag once a newer core ships, so an older
# core's tag never receives PHP security releases. The runtime stage tracks the
# newest core's tag for its PHP; the core stage supplies the WordPress files the
# database schema expects. Keep both on the same PHP minor.
FROM wordpress:7.0.2-php8.4-apache AS core

FROM wordpress:7.1.3-php8.4-apache

# The entrypoint copies /usr/src/wordpress into the document root at every
# start, so replacing it here is what pins the running core.
RUN rm -rf /usr/src/wordpress
COPY --from=core /usr/src/wordpress /usr/src/wordpress
ENV WORDPRESS_VERSION=7.0.2

# unzip is needed by WordPress for plugin/theme operations; the rest of the
# base image already carries the required PHP extensions. mariadb-client
# provides mysqldump for the backup module's consistent (--single-transaction)
# database dump; without it backups fall back to a slower PHP export.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends unzip less curl ca-certificates mariadb-client; \
    rm -rf /var/lib/apt/lists/*

# phpredis backs the object cache drop-in. The build toolchain is installed only
# to compile it and is removed again so it does not ship in the final image.
RUN set -eux; \
    apt-get update; \
    apt-get install -y --no-install-recommends $PHPIZE_DEPS; \
    pecl install redis-6.1.0; \
    docker-php-ext-enable redis; \
    apt-get purge -y --auto-remove $PHPIZE_DEPS; \
    rm -rf /var/lib/apt/lists/* /tmp/pear; \
    php -m | grep -qx redis

COPY php-opcache.ini /usr/local/etc/php/conf.d/zz-opcache.ini
COPY php-wordpress.ini /usr/local/etc/php/conf.d/zz-wordpress.ini
COPY apache-wp.conf /etc/apache2/conf-enabled/zz-wordpress.conf

# wp-content is supplied by the build (see build.sh, which unpacks the export
# from the migration container). Only themes and plugins — uploads and the
# export's mu-plugins are excluded deliberately.
COPY --chown=www-data:www-data wp-content/themes/     /var/www/html/wp-content/themes/
COPY --chown=www-data:www-data wp-content/plugins/    /var/www/html/wp-content/plugins/

# mu-plugins come only from infra/wp-image/mu-plugins in the repository. WordPress
# loads everything in that directory, so nothing from the live site goes in.
COPY --chown=www-data:www-data mu-plugins/ /var/www/html/wp-content/mu-plugins/

# The plugin ships from this repository rather than from the exported site, so
# the released version wins over whatever the source install happened to run.
# JSON form is required: the destination contains a space, which the shell form
# of COPY cannot express.
COPY --chown=www-data:www-data ["azure-plugin/", "/var/www/html/wp-content/plugins/Azure Plugin/"]

# The official WordPress image declares VOLUME /var/www/html. RUN changes
# under that path are discarded by the builder (verified: Stripe / Redis /
# Multiple Roles unzipped during the 3.147.81 build, then vanished from the
# pushed image). Required plugins are therefore staged by build.sh and
# arrive only via COPY. Mirror them under /usr/src/wordpress so the
# entrypoint copy on boot cannot drop them.
COPY --chown=www-data:www-data wp-content/object-cache.php /var/www/html/wp-content/object-cache.php
COPY --chown=www-data:www-data wp-content/object-cache.php /usr/src/wordpress/wp-content/object-cache.php
COPY --chown=www-data:www-data wp-content/plugins/ /usr/src/wordpress/wp-content/plugins/
COPY --chown=www-data:www-data ["azure-plugin/", "/usr/src/wordpress/wp-content/plugins/Azure Plugin/"]

# verify-image-plugins.sh runs this in the final image against the checkout's
# manifest digest and PTA Tools version, after the builder commits the layers.
COPY plugin-checks.sh required-plugins.conf /usr/local/share/wp-image/
RUN set -eux; \
    test -f /var/www/html/wp-content/plugins/woocommerce-payments/woocommerce-payments.php; \
    test -f /var/www/html/wp-content/plugins/templatespare/templatespare.php; \
    test -f /var/www/html/wp-content/plugins/woocommerce-gateway-stripe/woocommerce-gateway-stripe.php; \
    test -f /var/www/html/wp-content/plugins/redis-cache/redis-cache.php; \
    test -f /var/www/html/wp-content/plugins/multiple-roles/multiple-roles.php; \
    test -f /var/www/html/wp-content/plugins/woocommerce/woocommerce.php; \
    test -f /usr/src/wordpress/wp-content/plugins/woocommerce-gateway-stripe/woocommerce-gateway-stripe.php; \
    test -f /var/www/html/wp-content/object-cache.php

# Keep one core theme so WordPress has something to fall back to if the active
# theme raises a fatal error. Without it a broken theme means a blank site with
# no route back into wp-admin. Taken from the base image rather than the export,
# which only carried the active theme.
RUN set -eux; \
    cp -R /usr/src/wordpress/wp-content/themes/twentytwentyfive \
          /var/www/html/wp-content/themes/twentytwentyfive

# Belt-and-suspenders: Mac resource-fork files must never ship. A
# mu-plugins/._*.php sidecar is treated as a real plugin and printed on
# every request (visible as "Mac OS X … com.apple.provenance" in the header).
RUN find /var/www/html/wp-content \( -name '._*' -o -name '.DS_Store' \) -delete

# Create the mount point so Apache has a valid uploads path even before the
# Azure Files share attaches.
RUN set -eux; \
    mkdir -p /var/www/html/wp-content/uploads; \
    printf '<?php\n// Silence is golden.\n' > /var/www/html/wp-content/index.php; \
    printf '<?php\n// Silence is golden.\n' > /var/www/html/wp-content/plugins/index.php; \
    printf '<?php\n// Silence is golden.\n' > /var/www/html/wp-content/themes/index.php; \
    chown -R www-data:www-data /var/www/html/wp-content; \
    a2enmod rewrite expires headers

# Report readiness without invoking PHP, so the probe stays cheap.
COPY healthz.php /var/www/html/healthz.php

EXPOSE 80
