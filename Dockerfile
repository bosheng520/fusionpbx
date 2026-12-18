# syntax=docker/dockerfile:1

# FusionPBX web application container.
#
# The image only contains the FusionPBX web interface (PHP + Apache) and its
# PHP extensions. FreeSWITCH itself, PostgreSQL and HTTPS termination are
# expected to run outside of this container (see docker-compose.yml).

FROM php:8.3-apache

# ---------------------------------------------------------------------------
# PHP extensions required by FusionPBX
#   gd        captcha images, contact pictures
#   intl      locale / time zone handling
#   ldap      optional LDAP authentication plugin
#   mbstring  multi byte strings
#   opcache   PHP bytecode cache
#   pdo_pgsql PostgreSQL access (the only supported production database)
# ---------------------------------------------------------------------------
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		libfreetype6-dev \
		libjpeg62-turbo-dev \
		libpng-dev \
		libicu-dev \
		libldap2-dev \
		libonig-dev \
		libpq-dev \
		unzip \
		which \
		zip; \
	docker-php-ext-configure gd --with-freetype --with-jpeg; \
	docker-php-ext-install -j"$(nproc)" \
		gd \
		intl \
		ldap \
		mbstring \
		opcache \
		pdo_pgsql; \
	apt-get clean; \
	rm -rf /var/lib/apt/lists/*

# ---------------------------------------------------------------------------
# Apache: rewrite rules are needed for device provisioning and the REST API,
# the document root is the FusionPBX project root and .htaccess must be read
# because it contains the php_value upload/memory limits.
# ---------------------------------------------------------------------------
COPY docker/apache.conf /etc/apache2/sites-available/000-default.conf
RUN set -eux; \
	a2enmod rewrite headers;

# ---------------------------------------------------------------------------
# PHP runtime configuration
# ---------------------------------------------------------------------------
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-fusionpbx.ini

# ---------------------------------------------------------------------------
# Container entrypoint and first run initialisation
# ---------------------------------------------------------------------------
COPY docker/docker-entrypoint.sh /usr/local/bin/docker-entrypoint.sh
COPY docker/fusionpbx-init.php /usr/local/bin/fusionpbx-init.php

# ---------------------------------------------------------------------------
# FusionPBX application code
# ---------------------------------------------------------------------------
COPY . /var/www/fusionpbx

# Create the runtime directory tree used by the generated config.conf and make
# everything writable for the Apache user (theme imports, firmware uploads and
# the file cache all write below the application and runtime directories).
RUN set -eux; \
	rm -rf /var/www/fusionpbx/docker /var/www/fusionpbx/docker-compose.yml; \
	mkdir -p \
		/etc/fusionpbx \
		/etc/freeswitch \
		/etc/freeswitch/languages \
		/var/cache/fusionpbx \
		/var/lib/freeswitch/db \
		/var/lib/freeswitch/recordings \
		/var/lib/freeswitch/storage/voicemail \
		/usr/share/freeswitch/sounds \
		/usr/share/freeswitch/scripts \
		/var/lib/php/sessions; \
	chown -R www-data:www-data \
		/etc/fusionpbx \
		/etc/freeswitch \
		/var/cache/fusionpbx \
		/var/lib/freeswitch \
		/var/lib/php/sessions \
		/usr/share/freeswitch \
		/var/www/fusionpbx; \
	chmod 0755 /usr/local/bin/docker-entrypoint.sh; \
	chmod 0644 /usr/local/bin/fusionpbx-init.php

WORKDIR /var/www/fusionpbx

# The web interface is served on port 80 inside the container.
EXPOSE 80

ENTRYPOINT ["/usr/local/bin/docker-entrypoint.sh"]
CMD ["apache2-foreground"]
