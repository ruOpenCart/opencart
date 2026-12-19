# PHP и Apache для OpenCart 4.1: магазины из compose.yml и стенды ocn/re/install-test.php.
# Версии задаёт .env.example (PHP_VERSION, DEBIAN_RELEASE); compose.yml и install-test.php передают их сами.
# Сборка вручную:
#
#   docker build -t ocn-php:8.1 --target base --build-arg PHP_VERSION=8.1 --build-arg DEBIAN_RELEASE=trixie docker/php
#   docker build -t ocn-php:8.1-dev --build-arg PHP_VERSION=8.1 --build-arg DEBIAN_RELEASE=trixie docker/php
#
# Расширения: требования установщика 4.1.0.4 (mysqli или pdo_mysql, gd, curl, openssl, zlib, zip, mbstring
# или iconv; curl, openssl, zlib и iconv уже есть в официальном образе), плюс opcache и intl. Ядро OpenCart
# вызывает mb_* напрямую, поэтому mbstring нужен обязательно.
ARG PHP_VERSION
ARG DEBIAN_RELEASE

FROM php:${PHP_VERSION}-apache-${DEBIAN_RELEASE} AS base

RUN set -eux; \
	savedAptMark="$(apt-mark showmanual)"; \
	apt-get update; \
	apt-get install -y --no-install-recommends \
		libfreetype6-dev \
		libicu-dev \
		libjpeg62-turbo-dev \
		libonig-dev \
		libpng-dev \
		libwebp-dev \
		libzip-dev; \
	docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
	docker-php-ext-install -j"$(nproc)" gd intl mysqli pdo_mysql zip; \
	# С PHP 8.5 OPcache входит в ядро и отдельно не собирается; mbstring в образах PHP 8.6 уже не встроен.
	php -m | grep -qx 'Zend OPcache' || docker-php-ext-install opcache; \
	php -m | grep -qx mbstring || docker-php-ext-install -j"$(nproc)" mbstring; \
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
	for ext in curl gd intl mbstring mysqli openssl pdo_mysql zip zlib 'Zend OPcache'; do php -m | grep -qx "$ext"; done

COPY ocn.ini /usr/local/etc/php/conf.d/ocn.ini

# Разработка: composer, клиент MySQL и Xdebug (выключен; включается переменной XDEBUG_MODE=debug).
FROM base AS dev

ARG COMPOSER_VERSION=2.11.4
ARG XDEBUG_VERSION=3.5.3

RUN set -eux; \
	apt-get update; \
	apt-get install -y --no-install-recommends default-mysql-client git $PHPIZE_DEPS; \
	curl -fsSL -o /usr/local/bin/composer "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar"; \
	echo "$(curl -fsSL "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar.sha256sum" | cut -d' ' -f1)  /usr/local/bin/composer" | sha256sum -c -; \
	chmod +x /usr/local/bin/composer; \
	# Xdebug из исходников: в новых образах PHP нет pecl. Если выпуск ещё не поддерживает эту версию PHP
	# (3.5.3 и PHP 8.6), образ собирается без Xdebug.
	mkdir /tmp/xdebug; \
	curl -fsSL "https://xdebug.org/files/xdebug-${XDEBUG_VERSION}.tgz" | tar -xz -C /tmp/xdebug --strip-components=1; \
	cd /tmp/xdebug; \
	phpize; \
	if ./configure; then \
		make -j"$(nproc)"; \
		make install; \
		docker-php-ext-enable xdebug; \
	else \
		echo "Xdebug ${XDEBUG_VERSION} не поддерживает PHP ${PHP_VERSION}: образ без Xdebug"; \
	fi; \
	cd /; \
	apt-get purge -y --auto-remove $PHPIZE_DEPS; \
	rm -rf /var/lib/apt/lists/* /tmp/xdebug

COPY xdebug.ini /usr/local/etc/php/conf.d/zz-xdebug.ini
RUN php -m | grep -qx xdebug || rm /usr/local/etc/php/conf.d/zz-xdebug.ini
