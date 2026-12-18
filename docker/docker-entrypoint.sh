#!/bin/sh
#
# Container entrypoint for the FusionPBX web image.
#
# 1. runs the initialisation script as www-data (the user Apache serves as) so
#    that every generated file and cache entry has the correct owner,
# 2. hands over to Apache in the foreground.
#
# Set FUSIONPBX_INIT=0 to skip the initialisation (for example when the
# database schema is managed by an external tool).

set -eu

# ---------------------------------------------------------------------------
# Named volumes are created with the owner of the mounting process (root).
# The initialisation script runs as www-data, so the shared configuration
# directories have to be writable for that user.
# ---------------------------------------------------------------------------
for dir in /etc/fusionpbx /etc/freeswitch /usr/share/freeswitch/scripts; do
	if [ -d "${dir}" ]; then
		chown -R www-data:www-data "${dir}"
	fi
done
if [ -d /var/lib/freeswitch ]; then
	chown www-data:www-data /var/lib/freeswitch
fi

if [ "${FUSIONPBX_INIT:-1}" != "0" ]; then
	if command -v runuser >/dev/null 2>&1; then
		runuser -u www-data -- php /usr/local/bin/fusionpbx-init.php
	else
		su -s /bin/sh www-data -c 'php /usr/local/bin/fusionpbx-init.php'
	fi
fi

exec apache2-foreground
