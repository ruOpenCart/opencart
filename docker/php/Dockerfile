# PHP и Apache для OpenCart 4.1: магазин разработки, оригинальный магазин для темы и стенды install-test.
#
#   docker build -t ocn-php:8.2 --target base docker/php
#   docker build -t ocn-php:8.2-dev docker/php
#   docker build -t ocn-php:8.4 --target base --build-arg PHP_VERSION=8.4 docker/php
#
# Расширения: требования установщика 4.1.0.4 (mysqli или pdo_mysql, gd, curl, openssl, zlib, zip, mbstring
# или iconv; curl, openssl, zlib, mbstring и iconv уже есть в официальном образе), плюс opcache и intl.
ARG PHP_VERSION=8.2

FROM php:${PHP_VERSION}-apache AS base

RUN set -eux; \
	savedAptMark="$(apt-mark showmanual)"; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		libfreetype6-dev \
		libicu-dev \
		libjpeg62-turbo-dev \
		libpng-dev \
		libwebp-dev \
		libzip-dev; \
	docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
	docker-php-ext-install -j"$(nproc)" gd intl mysqli opcache pdo_mysql zip; \
	# Сборочные пакеты удаляются, библиотеки, нужные расширениям, остаются.
	apt-mark auto '.*' > /dev/null; \
	[ -z "$savedAptMark" ] || apt-mark manual $savedAptMark > /dev/null; \
	find /usr/local -type f -name '*.so' -exec ldd '{}' ';' \
		| awk '/=>/ { so = $(NF-1); if (index(so, "/usr/local/") == 1) { next }; gsub("^/(usr/)?", "", so); printf "*%s\n", so }' \
		| sort -u | xargs -r dpkg-query --search | cut -d: -f1 | sort -u | xargs -r apt-mark manual; \
	apt-get install -y --no-install-recommends unzip wait-for-it; \
	apt-get purge -y --auto-remove -o APT::AutoRemove::RecommendsImportant=false; \
	rm -rf /var/lib/apt/lists/*; \
	a2enmod rewrite; \
	php -m | grep -qixF intl

COPY ocn.ini /usr/local/etc/php/conf.d/ocn.ini

# Разработка: composer, клиент MySQL и Xdebug (выключен; включается переменной XDEBUG_MODE=debug).
FROM base AS dev

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends default-mysql-client git $PHPIZE_DEPS; \
	pecl install xdebug; \
	docker-php-ext-enable xdebug; \
	apt-get purge -y --auto-remove $PHPIZE_DEPS; \
	rm -rf /var/lib/apt/lists/* /tmp/pear

COPY xdebug.ini /usr/local/etc/php/conf.d/zz-xdebug.ini
