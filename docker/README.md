# Docker для разработки

Окружения описаны в `compose.yml` в корне проекта. Версии образов и порты заданы только в `.env.example`. Перед первым запуском скопируйте его в `.env`, после обновления проекта сверьте `.env` с ним. Все магазины ставятся сами при первом запуске и хранят данные в именованных томах. Пароли тестовые: админка admin / admin, базы root / opencart. Команды выполняются в PowerShell из корня проекта.

```powershell
Copy-Item .env.example .env
docker compose up -d
```

## Порты и окружения

Все порты лежат в блоке 4100–4199 и открыты только на 127.0.0.1. В каждом десятке x0 — сайт, x1 — база, x2 — Adminer, x5 — Vite.

| Окружение | Запуск | Сайт | База | Vite |
| --- | --- | --- | --- | --- |
| Russian Edition из `upload/` | `docker compose up -d` | [4100](http://localhost:4100/) | 4101 | — |
| Vite AI Simple поверх RE | `docker compose up -d theme-re` | — | — | [4105](http://localhost:4105/) |
| Оригинальный OpenCart, штатная тема | `docker compose up -d vanilla-shop` | [4110](http://localhost:4110/) | 4111 | — |
| Оригинальный OpenCart и AI Simple | `docker compose up -d theme-vanilla` | [4120](http://localhost:4120/) | 4121 | [4125](http://localhost:4125/) |
| Оригинальный OpenCart для модулей | `docker compose up -d modules-shop` | [4130](http://localhost:4130/) | 4131 | — |
| Стенды `install-test.php` | `php ocn/re/install-test.php …` | 4140, 4142 … 4198 | следующий порт | — |

[Adminer](http://localhost:4102/) один на все окружения и запускается вместе с RE. В поле «Сервер» укажите `host.docker.internal:<порт базы>`, например `host.docker.internal:4131`.

Профили: без профиля запускается RE с Adminer, `theme-re`, `vanilla`, `theme-vanilla` (магазин, база и Vite), `modules`, `theme` (оба Vite) и `extra`. Сервис, названный в команде, включает свой профиль сам. Подробности о Vite — в [theme/README.md](theme/README.md).

Остановка без удаления данных выполняется командой `docker compose stop`. Команда `docker compose down -v` удаляет тома всех окружений проекта.

## Оригинальные магазины

При первом запуске ядро тега `OPENCART_CORE` скачивается с GitHub в общий том `opencart-core` и ставится. Затем `docker/vanilla/start.sh` подключает пакеты: каталог `ocn/` смонтирован в контейнер только для чтения, а `extension/<код>` указывает на него символической ссылкой. Правки PHP и Twig пакетов видны сразу.

- `vanilla-shop` использует штатную тему, пакеты к нему не подключены.
- `theme-shop` ставит и включает AI Simple из `ocn/theme/build/staging`, где находится только тема. Самостоятельные пакеты в её ZIP не входят. Перед первым запуском и после правок PHP и Twig темы выполните `php ocn/theme/build.php`. Изменения `src` Vite подхватывает сам.
- `modules-shop` подключает самостоятельные пакеты из `ocn/*/ocn_*.ocmod` и русификатор. Для AI Simple используется только `build/staging`. Пакеты из `MODULES_PACKAGES` ставятся сами по порядку, остальные устанавливаются в админке. `MODULES_THEME=ai_simple` ставит и включает AI Simple. Новые значения применяются командой `docker compose up -d modules-shop`, уже установленное не переустанавливается.

Для совместной разработки темы и модулей после сборки темы выполните из корня форка

```powershell
docker compose up -d theme-vanilla modules-shop
docker compose ps
```

Проверьте [витрину Vite](http://localhost:4125/), [клиент Vite](http://localhost:4125/@vite/client), [точку входа](http://localhost:4125/src/main.js), [админку темы](http://localhost:4120/admin/) и [админку модулей](http://localhost:4130/admin/). В исходной конфигурации на 4130 выбрана штатная тема и автоматически ставятся только Приватность и Слайдер. Ссылка на файлы не означает установку, включение или размещение на макете. Для проверки без файлов AI Simple используйте отдельный стенд с `--vanilla --package`.

На стендах темы и модулей скрипт `docker/vanilla/install-extensions.php` добавляет подключённые ссылками пакеты в `oc_extension_install` по их `install.json`. Этот реестр нужен OpenCart для загрузки переводов, классов и шаблонов. При запуске номер пакета по ссылке сверяется с манифестом. Меняется только версия локальной записи без путей штатного установщика. Установку конкретного расширения проверяйте отдельно по `oc_extension`. Если вместо названия виден ключ вроде `ai_simple_heading_title`, после обновления скрипта перезапустите магазины командой `docker compose restart theme-shop modules-shop` и обновите список расширений.

### Полный сброс с потерей данных

Только для одноразового магазина после сохранения нужных данных. При обычном перезапуске эти команды не нужны.

```powershell
docker compose rm -s -f modules-shop modules-db
docker volume rm opencart_modules-shop opencart_modules-data
docker compose up -d modules-shop
```

Префикс `opencart_` — имя проекта, то есть имя каталога. Точные имена томов показывает `docker volume ls`.

## Стенды модулей и сборки

`ocn/re/install-test.php` поднимает отдельный проект со своими томами, проверяет установку и удаляет стенд. Без `--port` скрипт сам берёт первую свободную пару портов из 4140/4141 … 4198/4199. Версии PHP, базы и ядра по умолчанию берутся из `.env.example`, ключи `--php` и `--db` их меняют. Полное описание — в [ocn/re/RELEASE.md](../ocn/re/RELEASE.md).

```powershell
php ocn/re/install-test.php --vanilla --package=ocn/slider/dist/ocn_slider.ocmod.zip --php=8.1
php ocn/re/install-test.php --vanilla --package=ocn/slider/dist/ocn_slider.ocmod.zip --db=mariadb:12.3.4
php ocn/re/install-test.php --db=mysql:9.7.4
```

## Образы

| Образ | Откуда | Назначение |
| --- | --- | --- |
| `ocn-php:<версия>` | `docker/php/Dockerfile`, цель `base` | PHP и Apache на официальном `php:<версия>-apache-trixie` с расширениями OpenCart 4.1, opcache и intl. Используется стендами. |
| `ocn-php:<версия>-dev` | то же, цель `dev` | Добавлены composer, клиент MySQL, git и Xdebug в выключенном состоянии. Используется магазинами `compose.yml`. |
| `ocn-node:<версия>` | `docker/theme/Dockerfile` с контекстом `ocn/theme` | Node и зависимости Vite темы. |

Compose и `install-test.php` собирают образы сами. Чтобы включить Xdebug, задайте `XDEBUG_MODE=debug` в `.env` и пересоздайте сервис. Отладчик подключается к `host.docker.internal:9003`. Xdebug 3.5.3 ещё не поддерживает PHP 8.6, поэтому для отладки задайте `PHP_VERSION=8.5.14`.

Docker Hub ограничивает число анонимных запросов. При ответе 429 войдите командой `docker login` или подождите.

## Смена версий PHP и базы

В `.env.example` рядом с выбранной версией лежат закомментированные альтернативы с пометками: «проверено» — на этой версии прошла матрица стендов, «минимальная» — нижняя поддерживаемая версия, «не проверялось» — матрицу на ней не гоняли. Переключение делается в своём `.env`: закомментируйте действующую строку и раскройте нужную. Версии сразу всех магазинов определяют строки `PHP_VERSION` и `DB_IMAGE`.

Смена PHP не затрагивает данные. Compose соберёт образ `ocn-php:<версия>-dev`, если его ещё нет, и пересоздаст контейнеры магазинов:

```powershell
docker compose build
docker compose up -d
```

Смена базы данные не переносит: новый сервер не читает каталог данных другой СУБД или другой основной версии, поэтому старый том нужно удалить. Чтобы сохранить данные магазина, сначала снимите дамп. Пример для RE, у других магазинов сервисы `vanilla-db`, `theme-db`, `modules-db` и тома `opencart_vanilla-data`, `opencart_theme-data`, `opencart_modules-data`:

```powershell
docker compose exec mysql sh -c "mysqldump -uroot -popencart opencart > /tmp/opencart.sql"
docker compose cp mysql:/tmp/opencart.sql ocn/re/build/backup/opencart.sql
docker compose rm -s -f mysql
docker volume rm opencart_re-db
docker compose up -d
```

В образах MariaDB клиенты называются `mariadb-dump` и `mariadb`. Дамп загружается в новую базу так:

```powershell
docker compose cp ocn/re/build/backup/opencart.sql mysql:/tmp/opencart.sql
docker compose exec mysql sh -c "mysql -uroot -popencart opencart < /tmp/opencart.sql"
```

Дамп MySQL 8 содержит сортировку `utf8mb4_0900_ai_ci`, которой нет в MariaDB. При переходе между MySQL и MariaDB проще поставить магазин заново: удалите том базы и `upload/install.lock` у RE или том магазина у оригинальных магазинов, и он установится при запуске.

Стенду версии задаются без правки `.env`: `php ocn/re/install-test.php --php=8.4.29 --db=mariadb:11.8.10`.

## Живые копии пакетов в RE

Магазин RE видит `upload/`, но не `ocn/`, поэтому файлы пакетов попадают в `upload/extension/<код>` жёсткими ссылками. Git при checkout, merge и rebase записывает изменённые файлы заново, и ссылка рвётся. После этих операций выполните перевязку:

```powershell
php ocn/dev/link.php
php ocn/dev/link.php --check
```

Скрипт связывает все пакеты из `ocn/re/release.json` и каталоги `ocn/*/ocn_*.ocmod`, включая тему и русификатор. Он удаляет из живой копии файлы, которых нет в пакете. С `--check` скрипт только сообщает о расхождениях и завершается с кодом 1. Можно указать коды пакетов, например `php ocn/dev/link.php ocn_slider`. Ссылки работают в пределах одного диска.
