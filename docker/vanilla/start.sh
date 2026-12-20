#!/bin/bash
# Запуск магазинов на оригинальном OpenCart (vanilla-shop, theme-shop, modules-shop в compose.yml).
#
# Первый запуск: ядро тега OPENCART_CORE с github.com/opencart/opencart (архив кэшируется в томе opencart-core),
# установка install/cli_install.php (admin / admin). Каждый запуск: пакеты из ocn/ (смонтирован в /opt/ocn только
# для чтения) подключаются символическими ссылками extension/<код>, тема и пакеты из SHOP_PACKAGES ставятся,
# если ещё не стоят (install-extensions.php).
#
# SHOP_DB_HOST       сервис базы
# SHOP_HTTP_SERVER   адрес магазина с хоста, например http://localhost:4120/
# SHOP_THEME         basic (штатная) или ai_simple (сборка ocn/theme/build/staging)
# SHOP_LINK_PACKAGES 1 — подключить все каталоги ocn/*/ocn_*.ocmod, 0 — только тему при SHOP_THEME=ai_simple
# SHOP_PACKAGES      коды пакетов для установки через пробел, по порядку, например «ocn_privacy ocn_slider»
set -euo pipefail

cd /var/www/html

if [ ! -f index.php ]; then
	archive="/opt/core/opencart-${OPENCART_CORE}.tar.gz"

	if [ ! -s "$archive" ]; then
		echo "OpenCart ${OPENCART_CORE}: загрузка ядра"
		# Том общий для всех магазинов, они могут качать одновременно: у каждого свой временный файл.
		download="$(mktemp /opt/core/download.XXXXXX)"
		curl -fsSL -o "$download" "https://github.com/opencart/opencart/archive/refs/tags/${OPENCART_CORE}.tar.gz"
		mv -f "$download" "$archive"
	fi

	tmp="$(mktemp -d)"
	tar -xzf "$archive" -C "$tmp"
	cp -a "$tmp"/opencart-*/upload/. /var/www/html/
	rm -rf "$tmp"
fi

link_package() {
	local code="$1" source="$2"

	if [ -d "extension/$code" ] && [ ! -L "extension/$code" ]; then
		echo "extension/$code — обычный каталог, ссылка на $source не создана"
	else
		ln -sfn "$source" "extension/$code"
	fi
}

if [ "${SHOP_THEME}" = ai_simple ] || [ "${SHOP_LINK_PACKAGES:-0}" = 1 ]; then
	if [ -d /opt/ocn/theme/build/staging/admin ]; then
		link_package ocn_theme_ai_simple /opt/ocn/theme/build/staging
	else
		echo "Нет сборки темы ocn/theme/build/staging: выполните php ocn/theme/build.php"
	fi
fi

if [ "${SHOP_LINK_PACKAGES:-0}" = 1 ]; then
	for dir in /opt/ocn/*/ocn_*.ocmod; do
		code="$(basename "$dir" .ocmod)"
		# Тема ставится только из сборки build/staging, каталог пакета без модулей неполный.
		[ "$code" = ocn_theme_ai_simple ] || link_package "$code" "$dir"
	done
fi

# Ссылки на пакеты, которых больше нет в ocn/.
find extension -maxdepth 1 -xtype l -print -delete

if [ ! -f install.lock ]; then
	wait-for-it "${SHOP_DB_HOST}:3306" -t 180
	cp config-dist.php config.php
	cp admin/config-dist.php admin/config.php
	php install/cli_install.php install \
		--username admin --password admin --email email@example.com \
		--http_server "${SHOP_HTTP_SERVER}" \
		--db_driver mysqli --db_hostname "${SHOP_DB_HOST}" --db_username root --db_password opencart \
		--db_database opencart --db_port 3306 --db_prefix oc_ | tee /tmp/install.log
	grep -q SUCCESS /tmp/install.log
	# Ссылки на ocn/ (только для чтения) не трогаются, остальное — владельцу Apache.
	find . -type l -prune -o -exec chown www-data:www-data {} +
	touch install.lock
fi

if [ "${SHOP_THEME}" = ai_simple ] || [ "${SHOP_LINK_PACKAGES:-0}" = 1 ] || [ -n "${SHOP_PACKAGES:-}" ]; then
	apache2ctl start
	php /opt/ocn-docker/install-extensions.php || echo "Не всё установлено: проверьте Extensions в админке"
	apache2ctl stop

	for i in $(seq 1 50); do
		[ -f /var/run/apache2/apache2.pid ] || break
		sleep 0.2
	done
fi

exec apache2-foreground
