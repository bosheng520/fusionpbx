# syntax=docker/dockerfile:1

# FreeSWITCH media server for the FusionPBX docker compose stack.
#
# FreeSWITCH is compiled from source because the prebuilt packages require a
# SignalWire access token. The build uses the same layout as the Debian
# packages (/etc/freeswitch, /usr/share/freeswitch, /var/lib/freeswitch) which
# is what FusionPBX expects: the web interface writes /etc/fusionpbx/config.conf
# with switch.conf.dir=/etc/freeswitch and switch.scripts.dir=/usr/share/...
# and the Lua XML handler of FreeSWITCH reads the same paths.
#
# Only the modules FusionPBX needs are built (see freeswitch-modules.conf),
# which keeps the build time and the image size reasonable.

FROM debian:12-slim

ARG FREESWITCH_VERSION=1.10.12
ARG SOFIA_SIP_VERSION=v1.13.20
ARG SPANDSP_VERSION=v3.1.2

ENV DEBIAN_FRONTEND=noninteractive

# ---------------------------------------------------------------------------
# Build dependencies.
#   liblua5.2-dev  mod_lua, FusionPBX lua scripts target lua 5.2
#   libpq-dev      freeswitch.Dbh("pgsql://...") used by the FusionPBX
#                  directory/dialplan lua scripts
#   libspandsp     built below, Debian only ships 0.0.6 (FreeSWITCH needs 3.x)
#   sofia-sip      built below, Debian only ships 1.12.11 (needs >= 1.13.17)
# ---------------------------------------------------------------------------
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		ca-certificates \
		curl \
		xz-utils \
		build-essential \
		autoconf \
		automake \
		libtool \
		libtool-bin \
		pkg-config \
		m4 \
		libssl-dev \
		libcurl4-openssl-dev \
		libexpat1-dev \
		libpq-dev \
		libpcre2-dev \
		libpcre3-dev \
		libspeex-dev \
		libspeexdsp-dev \
		libsndfile1-dev \
		libedit-dev \
		libldns-dev \
		libtiff-dev \
		libjpeg62-turbo-dev \
		libsqlite3-dev \
		uuid-dev \
		libtpl-dev \
		libopus-dev \
		liblua5.2-dev \
		zlib1g-dev \
		libncurses-dev; \
	rm -rf /var/lib/apt/lists/*; \
	mkdir -p /usr/src

# ---------------------------------------------------------------------------
# sofia-sip (SIP stack used by mod_sofia)
# ---------------------------------------------------------------------------
RUN set -eux; \
	cd /usr/src; \
	curl -fsSL --retry 5 "https://codeload.github.com/freeswitch/sofia-sip/tar.gz/refs/tags/${SOFIA_SIP_VERSION}" -o sofia-sip.tar.gz; \
	mkdir sofia-sip; \
	tar -xzf sofia-sip.tar.gz -C sofia-sip --strip-components=1; \
	cd sofia-sip; \
	./bootstrap.sh; \
	./configure --prefix=/usr --with-glib=no --disable-stun; \
	make -j"$(nproc)"; \
	make install; \
	ldconfig; \
	cd /usr/src; \
	rm -rf sofia-sip sofia-sip.tar.gz

# ---------------------------------------------------------------------------
# spandsp (fax / tone detection used by mod_spandsp)
# ---------------------------------------------------------------------------
RUN set -eux; \
	cd /usr/src; \
	curl -fsSL --retry 5 "https://codeload.github.com/freeswitch/spandsp/tar.gz/refs/tags/${SPANDSP_VERSION}" -o spandsp.tar.gz; \
	mkdir spandsp; \
	tar -xzf spandsp.tar.gz -C spandsp --strip-components=1; \
	cd spandsp; \
	./bootstrap.sh; \
	./configure --prefix=/usr --disable-doc; \
	make -j"$(nproc)"; \
	make install; \
	ldconfig; \
	cd /usr/src; \
	rm -rf spandsp spandsp.tar.gz

# ---------------------------------------------------------------------------
# FreeSWITCH
#
# docker/freeswitch-modules.conf contains only the modules that are compiled.
# It must not contain comments: FreeSWITCH converts every line into a make
# target, a line with a colon breaks the generated modules.inc.
# mod_spandsp is intentionally absent, FreeSWITCH 1.10 needs the spandsp 3.0
# API while only spandsp 3.1 is published (only fax/tone detection is lost).
# ---------------------------------------------------------------------------
COPY docker/freeswitch-modules.conf /usr/src/modules.conf

RUN set -eux; \
	cd /usr/src; \
	curl -fsSL --retry 5 "https://codeload.github.com/signalwire/freeswitch/tar.gz/refs/tags/v${FREESWITCH_VERSION}" -o freeswitch.tar.gz; \
	mkdir freeswitch; \
	tar -xzf freeswitch.tar.gz -C freeswitch --strip-components=1; \
	cd freeswitch; \
	./bootstrap.sh -j; \
	cp /usr/src/modules.conf build/modules.conf; \
	cp /usr/src/modules.conf modules.conf; \
	./configure \
		--prefix=/usr \
		--sysconfdir=/etc \
		--localstatedir=/var \
		--enable-fhs \
		--disable-libyuv \
		--disable-libvpx; \
	make -j"$(nproc)"; \
	make install; \
	ldconfig; \
	cd /usr/src; \
	rm -rf freeswitch freeswitch.tar.gz modules.conf

# ---------------------------------------------------------------------------
# Remove the build tool chain again. The runtime libraries are installed
# explicitly so that "autoremove" cannot take them away.
# ---------------------------------------------------------------------------
RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		libssl3 \
		libcurl4 \
		libexpat1 \
		libpq5 \
		libpcre2-8-0 \
		libpcre3 \
		libspeex1 \
		libspeexdsp1 \
		libsndfile1 \
		libedit2 \
		libldns3 \
		libtiff6 \
		libjpeg62-turbo \
		libsqlite3-0 \
		uuid-runtime \
		libtpl0 \
		libopus0 \
		liblua5.2-0 \
		zlib1g \
		libncurses6 \
		libtinfo6 \
		netbase \
		procps; \
	apt-get purge -y --auto-remove \
		build-essential \
		autoconf \
		automake \
		libtool \
		libtool-bin \
		pkg-config \
		m4 \
		libssl-dev \
		libcurl4-openssl-dev \
		libexpat1-dev \
		libpq-dev \
		libpcre2-dev \
		libpcre3-dev \
		libspeex-dev \
		libspeexdsp-dev \
		libsndfile1-dev \
		libedit-dev \
		libldns-dev \
		libtiff-dev \
		libjpeg62-turbo-dev \
		libsqlite3-dev \
		uuid-dev \
		libtpl-dev \
		libopus-dev \
		liblua5.2-dev \
		zlib1g-dev \
		libncurses-dev \
		xz-utils; \
	rm -rf /var/lib/apt/lists/*

# ---------------------------------------------------------------------------
# Runtime directory layout.
#
# /etc/freeswitch is intentionally left empty: the configuration is generated
# by the web container (docker/fusionpbx-init.php) and mounted into this
# container, so the web interface stays the single source of truth.
# ---------------------------------------------------------------------------
RUN set -eux; \
	rm -rf /etc/freeswitch; \
	mkdir -p \
		/etc/freeswitch \
		/var/lib/freeswitch/db \
		/var/lib/freeswitch/recordings \
		/var/lib/freeswitch/storage/voicemail \
		/var/lib/freeswitch/storage/fax \
		/var/log/freeswitch \
		/var/run/freeswitch \
		/var/cache/fusionpbx \
		/usr/share/freeswitch/scripts \
		/usr/share/freeswitch/sounds/en/us/callie \
		/usr/share/freeswitch/grammar \
		/usr/share/freeswitch/htdocs \
		/usr/share/freeswitch/storage; \
	chown -R www-data:www-data \
		/var/lib/freeswitch \
		/var/log/freeswitch \
		/var/run/freeswitch \
		/var/cache/fusionpbx; \
	ldconfig

COPY docker/freeswitch-entrypoint.sh /usr/local/bin/freeswitch-entrypoint.sh
RUN chmod 0755 /usr/local/bin/freeswitch-entrypoint.sh

# SIP (udp/tcp), SIP over TLS, ESL and the RTP port range published by compose
EXPOSE 5060/udp 5060/tcp 5080/udp 5080/tcp 5061/tcp 8021/tcp 16384-16484/udp

ENTRYPOINT ["/usr/local/bin/freeswitch-entrypoint.sh"]
CMD ["freeswitch"]
