#!/bin/bash
# Запуск сервиса vanilla-shop (compose.yml, профиль vanilla).
# Первый запуск: ядро тега VANILLA_CORE из github.com/opencart/opencart в том vanilla-shop,
# установка install/cli_install.php (admin / admin), тема AI Simple из ocn/theme/build/staging ставится и включается.
set -euo pipefail

cd /var/www/html

if [ ! -f install.lock ]; then
	if [ ! -f index.php ]; then
		echo "OpenCart ${VANILLA_CORE}: загрузка ядра"
		tmp="$(mktemp -d)"
		curl -fsSL "https://github.com/opencart/opencart/archive/refs/tags/${VANILLA_CORE}.tar.gz" | tar -xz -C "$tmp"
		cp -a "$tmp"/opencart-*/upload/. /var/www/html/
		rm -rf "$tmp"
	fi

	wait-for-it vanilla-db:3306 -t 180
	cp config-dist.php config.php
	cp admin/config-dist.php admin/config.php
	php install/cli_install.php install \
		--username admin --password admin --email email@example.com \
		--http_server "${VANILLA_HTTP_SERVER}" \
		--db_driver mysqli --db_hostname vanilla-db --db_username root --db_password opencart \
		--db_database opencart --db_port 3306 --db_prefix oc_ | tee /tmp/install.log
	grep -q SUCCESS /tmp/install.log

	# Подключённая тема только для чтения, остальное — владельцу Apache.
	find . -path ./extension/ocn_theme_ai_simple -prune -o -exec chown www-data:www-data {} +

	if [ -f extension/ocn_theme_ai_simple/admin/controller/theme/ai_simple.php ]; then
		apache2ctl start
		php /opt/ocn/install-theme.php || echo "Тему включите в админке: Extensions → Themes"
		apache2ctl stop
		sleep 2
	else
		echo "Нет сборки темы ocn/theme/build/staging (php ocn/theme/build.php): магазин без AI Simple"
	fi

	touch install.lock
fi

exec apache2-foreground
