# Docker для разработки

Все окружения описаны в `compose.yml` в корне проекта, переменные — в `.env.example`. Скопируйте его в `.env` при новой установке. Пароли в нём тестовые: admin / admin для админки и opencart для базы. Команды ниже выполняются в PowerShell из корня проекта.

## Образы

| Образ | Откуда | Назначение |
| --- | --- | --- |
| `ocn-php:<версия>` | `docker/php/Dockerfile`, цель `base` | PHP 8.1–8.4 и Apache с расширениями OpenCart 4.1, opcache и intl. Для стендов `install-test.php`. |
| `ocn-php:<версия>-dev` | то же, цель `dev` | Добавлены composer, клиент MySQL, git и Xdebug. Xdebug выключен. Используется в магазинах из `compose.yml`. |
| `ocn-node:<версия>` | `docker/theme/Dockerfile` с контекстом `ocn/theme` | Node и зависимости Vite темы AI Simple. |

Compose и `install-test.php` собирают образы сами при первом запуске. Вручную образ собирается так:

```powershell
docker build -t ocn-php:8.4 --target base --build-arg PHP_VERSION=8.4 docker/php
docker build -t ocn-php:8.4-dev --build-arg PHP_VERSION=8.4 docker/php
```

Версия PHP магазинов задаётся переменной `PHP_VERSION` в `.env`, после изменения выполните `docker compose up -d --build`. Чтобы включить Xdebug, задайте `XDEBUG_MODE=debug` в `.env` и выполните `docker compose up -d opencart`. Отладчик подключается к `host.docker.internal:9003`.

## Окружения

| Окружение | Запуск | Адреса |
| --- | --- | --- |
| Russian Edition из `upload/` | `docker compose up -d` | магазин `OPENCART_HTTP_PORT` (у владельца 8088), Adminer 8081, MySQL `MYSQL_PORT` |
| Vite темы поверх RE | `docker compose up -d theme-re` | 5173 |
| Оригинальный OpenCart для темы | `docker compose up -d vanilla-vite` | магазин 8089, Vite 5177 |
| Прежний оригинальный магазин на внешних томах | `docker compose up -d theme-vanilla` | магазин 8097, Vite 5176 |
| Одноразовые стенды модулей и сборки | `php ocn/re/install-test.php …` | 8095 или `--port` |

Профили: без профиля работает RE, `theme-re`, `vanilla`, `vanilla-legacy` (старые имена `theme-vanilla` и `theme` сохранены), `extra`. Сервис, названный в команде, включает свой профиль сам. Подробности о Vite — в [theme/README.md](theme/README.md).

Остановка без удаления данных выполняется командой `docker compose stop` с именами сервисов или без них. Не выполняйте `docker compose down -v` в этом проекте. Команда удаляет анонимный том базы RE и тома магазина `vanilla`.

### Оригинальный OpenCart для темы (vanilla)

При первом запуске сервис `vanilla-shop` скачивает ядро тега `VANILLA_CORE` (4.1.0.4) с GitHub в том `vanilla-shop` и ставит магазин. Затем он ставит и включает тему AI Simple из `ocn/theme/build/staging`, поэтому сначала соберите тему командой `php ocn/theme/build.php`. База `VANILLA_DB_IMAGE` (по умолчанию `mysql:8.4`) хранится в томе `vanilla-data`. После правок PHP и Twig темы снова выполните `php ocn/theme/build.php`. Изменения `src` Vite подхватывает сам.

Начать магазин заново можно так. Тома других окружений эти команды не трогают.

```powershell
docker compose rm -s -f vanilla-vite vanilla-shop vanilla-db
docker volume rm opencart_vanilla-shop opencart_vanilla-data
docker compose up -d vanilla-vite
```

Префикс `opencart_` — имя проекта, то есть имя каталога. Точные имена томов показывает `docker volume ls`.

### Стенды модулей и сборки

`ocn/re/install-test.php` поднимает отдельный проект со своими томами и удаляет его после проверки. Ключи `--php` и `--db` выбирают версию PHP и базы, полное описание — в [ocn/re/RELEASE.md](../ocn/re/RELEASE.md).

```powershell
php ocn/re/install-test.php --vanilla --package=ocn/slider/dist/ocn_slider.ocmod.zip --php=8.1 --db=mysql:8.4
php ocn/re/install-test.php --vanilla --package=ocn/slider/dist/ocn_slider.ocmod.zip --php=8.4 --db=mariadb:11.4
php ocn/re/install-test.php --php=8.4 --db=mysql:8.4
```

## Живые копии пакетов

Магазин RE видит `upload/`, но не `ocn/`. Поэтому файлы пакетов попадают в `upload/extension/<код>` жёсткими ссылками. Git при checkout, merge и rebase записывает изменённые файлы заново, и ссылка рвётся. После этих операций выполните перевязку:

```powershell
php ocn/dev/link.php
php ocn/dev/link.php --check
```

Скрипт связывает все пакеты из `ocn/re/release.json` и каталоги `ocn/*/ocn_*.ocmod`, включая тему и русификатор. Он удаляет из живой копии файлы, которых нет в пакете. С `--check` скрипт только сообщает о расхождениях и завершается с кодом 1. Можно указать коды пакетов, например `php ocn/dev/link.php ocn_slider`. Ссылки работают в пределах одного диска.

## Переход существующего проекта на compose.yml

1. Получите изменения. `.env` остаётся прежним. Без `RE_DB_IMAGE` база RE остаётся на `mysql:5.7` с прежними данными.
2. Соберите образы и пересоздайте сервисы:

   ```powershell
   docker compose build opencart
   docker compose up -d
   docker compose up -d theme-re theme-vanilla
   ```

   Пересоздаются только `opencart`, `theme-shop` и сервисы Vite, потому что у них сменился образ. Их данные лежат в `upload/`, в именованных томах кэша и на внешних томах `ocn-vanilla4104_*`. Конфигурация `mysql`, `theme-db` и `adminer` не менялась, поэтому эти контейнеры и их базы Compose не трогает.
3. Выполните `php ocn/dev/link.php`.
4. Старые образы `opencart-opencart`, `opencart-theme-shop`, `opencart-theme-re` и `opencart-theme-vanilla` можно удалить командой `docker image rm`. Сначала удалите остановленные контейнеры прежних стендов, которые на них ссылаются.

## Переход базы RE с MySQL 5.7 на 8.4

MySQL 8.4 не открывает каталог данных 5.7. Перенос выполняется через дамп. Старый анонимный том остаётся на случай отката.

```powershell
docker compose exec -T mysql sh -c 'exec mysqldump -uroot -p"$MYSQL_ROOT_PASSWORD" --single-transaction --routines --triggers --events --databases opencart > /tmp/re.sql'
docker compose cp mysql:/tmp/re.sql .\re-mysql57.sql
docker inspect -f '{{range .Mounts}}{{.Name}}{{end}}' (docker compose ps -q mysql)
docker compose stop opencart mysql
docker compose rm -f mysql
```

Добавьте в `.env` строку `RE_DB_IMAGE=mysql:8.4`, затем выполните следующие команды.

```powershell
docker compose up -d --wait mysql
docker compose cp .\re-mysql57.sql mysql:/tmp/re.sql
docker compose exec -T mysql sh -c 'exec mysql -uroot -p"$MYSQL_ROOT_PASSWORD" < /tmp/re.sql'
docker compose up -d
```

Дамп копируется через `docker compose cp`. Перенаправление `>` в Windows PowerShell 5.1 перекодирует его в UTF-16. Третья команда первого блока печатает имя старого тома. Удаляйте этот том командой `docker volume rm <имя>` только после проверки магазина. Если `DB_DATABASE` отличается от `opencart`, замените имя базы в первой команде.
