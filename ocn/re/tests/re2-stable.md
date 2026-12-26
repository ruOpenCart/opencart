# Подготовка стабильных пакетов RE2

Проверка охватывает 26 расширений, тему и русский язык. В таблице указаны цели подготовки. До публикации и проверки финального ZIP они не считаются выпущенными.

| Пакет | Стабильная версия на GitHub при сверке | Локальная версия | Решение |
| --- | --- | --- | --- |
| [Backup](https://github.com/ruOpenCart/ocn-backup/releases/tag/v1.1.0) | 1.1.0 | 1.1.0 | URL и SHA-256 закреплены. Установка по выбору |
| [Exchange](https://github.com/ruOpenCart/ocn-exchange/releases/tag/v1.1.0) | 1.1.0 | 1.1.0 | Для RE1 пройти через 1.0.1, сверить миграцию и данные |
| [AI Simple](https://github.com/ruOpenCart/theme-ai-simple/releases) | 1.1.0 | 1.1.0 | Закреплён официальный ZIP. Проверен переход с 1.0.0 и возврат. Отдельно повторить переход с RC |
| [Русский язык](https://github.com/ruOpenCart/opencart-language-russian-4/releases) | 4.1.0.4.RE11 | 4.1.0.4.RE13 | Проверить переход с RE11 и RE12, самостоятельное обновление, конфликты локальных правок и совпадение тега с подмодулем |
| [Admin](https://github.com/ruOpenCart/ocn-admin/releases/tag/v1.1.0) | 1.1.0 | 1.1.0 | Проверены патч RE1 и публичный ZIP |
| [SEO](https://github.com/ruOpenCart/ocn-seo/releases/tag/v1.1.0) | 1.1.0 | 1.1.0 | Проверены публичный ZIP и переход с 1.0.0. Повторить проверку ЧПУ, H1 и метаданных на публичном архиве |
| [Updater](https://github.com/ruOpenCart/ocn-updater/releases/tag/v1.0.0) | 1.0.0 | 1.0.0 | Репозиторий открыт, загрузка проверена без авторизации |
| 21 расширение ниже | 1.0.1 | 1.0.1 | [Опубликованы и закреплены](#публичные-пакеты-1-0-1) |

## Пакеты 1.0.1

- Интеграции и защита — `privacy`, `currency_cbr`, `captcha_yandex`, `metrika`, `yml`, `cdek`, `pochta`, `security`.
- Витрина — `wall`, `popular`, `slider`, `benefits`, `collections`, `footer`, `menu_builder`, `feedback`, `quick_order`, `search`, `promotions`, `filters`, `restock`.

`python -B ocn/re/tests/stable21.py` проверил 21 локальный пакет на исходной RE1, PHP 8.1.34 и MariaDB 11.4. Сетевые ответы имитировались. С версий 1.0.0 и beta.2 прошли 42 предпросмотра, 42 обновления и 42 отката с проверкой файлов, ZIP, регистрации, настроек, экземпляров, макетов, событий и прав. Результаты проверки оригинала и RE приведены ниже. На вкладке версии проверить предупреждения, подсказки Kit, ссылки на репозитории и статьи. Не менять теги старых выпусков.

## Что проверено

- `php -d extension=zip ocn/re/local-packages.php` сверил 28 локальных архивов с исходниками и проверил вложенный Kit и описания переходов. Это проверка пакетов до установки.
- На 4360 в светлой и тёмной админке проверена таблица «Компоненты и версии». 29 строк включают сборку и 28 пакетов. Автопроверка не устанавливает обновления. Применение нескольких пакетов возможно после их предпросмотра. Для перехода между сборками и самообновления центра используются отдельные операции.
- Единый каталог на opencart.name заменил запросы к каждому репозиторию. Прямая проверка GitHub нужна при скачивании пакетов. Недоступность каталога не стирает прежние результаты.
- Backup обновляется из собственной вкладки «Версия» с блокировкой активных задач. В общей таблице показаны версии и ссылка на Backup.

## Проверенные архивы

| Компонент | SHA-256 ZIP |
| --- | --- |
| Admin 1.1.0 | `b996dd23171ab22587e222d6b41391b21fe26887231a90d31d03bd5c7a58c4c0` |
| SEO 1.1.0 | `974d8b24e772594304e063049084987b63290244613188aed737470f2d536412` |
| Updater 1.0.0 | `7bcfce032a1773f5c346e01d7c7cf6c3fe26b177d5f776bc006c1461b2eb734d` |
| [AI Simple 1.1.0](https://github.com/ruOpenCart/theme-ai-simple/releases/tag/v1.1.0) | `426e6b1637c15ca86fce3f66f813624634609c14e66c8a4f0e8d49da1654ed8f` |

Все четыре ZIP побайтно совпадают с вложениями локальной RE2 `2a27cfb99a2c2348ada90bd41aead1c786f7faf92186c38946b8c6f5733ce49f`. Теперь все четыре ZIP доступны публично и закреплены в release.json. При проверке следующих 21 пакетов использовался режим `--local-ocn`.

- `stable-upgrade.py` на PHP 8.1 и MariaDB 11.4 проверяет на RE1 через HTTP архивы Admin, SEO и темы 1.0.0 → 1.1.0 → 1.0.0. Ответы каталога и GitHub имитируются. Проверены файлы, регистрация, XML, редакторы, витрина и настройки. При откате Admin удаляется обработчик отсутствующего контроллера бокового меню. Остальные события и прежние настройки сохраняются. Три новые настройки меню остаются в БД.
- При изменении XML в общем центре отключите модификатор AI Simple и обновите кеш модификаций перед обновлением или откатом. Затем верните прежнее состояние и снова обновите кеш. При активном XML обе операции блокируются.
- `upgrade6.py` на MySQL 8.4.13 проверяет 81 изменение, контроль 2433 файлов, обнаружение подмены, откат без различий с исходным состоянием и повторное применение.
- `ocn/updater/tests/self.ps1 -Artifacts` на PHP 8.1.34 с MariaDB 11.4 и PHP 8.6.1 с MySQL 8.4.13 проверяет ZIP beta.22 → 1.0.0, отказ при активном несовместимом патче, автоматический и ручной откат, прерывание записи и восстановление через CLI. На 4360 сохранена прежняя точка отката.

## Чистая установка и интерфейс

На PHP 8.1.34 и MariaDB 11.4 прошла установка всех 28 пакетов. Витрина и админка ответили HTTP 200, журнал PHP пуст. В обоих языках проверены 4009 файлов, права чтения, уведомления, очистка кеша и планировщик.

В браузере проверены версии Admin, SEO и Updater, предупреждения RU/EN и ссылки на Kit в светлом и тёмном режиме. Проверена ширина 390 пикселей. Статьи Admin, SEO, Updater и Kit отвечают HTTP 200 с соответствующими заголовками. Руководство Updater открылось в отдельной вкладке. Карточка MacBook на AI Simple открылась в обоих оформлениях, H1 соответствует товару, два блока JSON-LD разбираются без ошибок.

При первоначальной проверке до выпуска трёх пакетов общий каталог содержал 29 позиций и ещё показывал версию темы 1.0.0. Установленная 1.1.0 распознана как более новая, понижение не предлагается. У Updater ожидаемый статус «Выпуск не найден». Результат повторного прогона после публикации приведён ниже.

## Обновление из публичного каталога

После [синхронизации](https://github.com/ruOpenCart/opencart.name/actions/runs/51947241670) проверены [каталог](https://opencart.name/updates/v1.json) и загрузка с GitHub без имитации сети. Для повтора нужен официальный архив RE1, сохранённый Updater beta.22, порт 4386 и запас публичной квоты GitHub API для предпросмотра и установки. Запустите `python -B ocn/re/tests/live-catalog.py`. Для осмотра в браузере задайте одноразовый пароль в RE_INSPECT вне репозитория и добавьте `--inspect`.

На PHP 8.1.34 и MariaDB 11.4 исходная RE1 в светлой и тёмной админке показала четыре обновления. При первом предпросмотре GitHub вернул HTTP 403 из-за лимита запросов. После сброса квоты на чистой копии последовательно установлены Updater 1.0.0 с beta.22, Admin, SEO и AI Simple 1.1.0 с 1.0.0. Проверены четыре предпросмотра, четыре установки, журналы, SHA-256, файлы, регистрация и точки отката. Использован только публичный ZIP AI Simple 1.1.0.

В обоих оформлениях показан статус «Актуальная версия». При повторном запросе каталога сохранились четыре действия отката. На ширине 390 пикселей не было горизонтальной прокрутки страницы. После проверки включённого OCMOD темы его отключили для отката. Возврат всех четырёх пакетов прошёл, сохранены исходные настройки и события. Работают редакторы и витрина. Тест не меняет версию ядра RE1. Временные контейнеры и сети удалены.

## Локальная RE2 с 21 кандидатом

Архив с SHA-256 `c2193c0c8a8c82404c33d96363b1edda8d7090bbe3a062e7cbe51d36e700af4f` содержит 5992 файла. Вложенные архивы всех 21 кандидатов совпали с dist/1.0.1 каждого модуля. Для Admin, SEO, Updater, Backup, Exchange и AI Simple подтверждены опубликованные SHA-256. Локальный русский язык RE13 ещё требует сверки с выпуском. После публикации публичная конфигурация переведена на 1.0.1.

После сборки выполните `pwsh -NoProfile -File ocn/re/tests/service7.ps1 -Stable21` на свободных портах 4396 и 4397. На PHP 8.1.34 и MariaDB 11.4 прошли чистая установка, проверка 28 регистраций и 4009 файлов, тесты уведомлений, прав, кеша и cron. В HTML 21 редактора на двух языках проверены предупреждения, номера модуля и Kit, подсказки, адреса GitHub и статей, атрибуты безопасности и доступные подписи ссылок. Эта проверка не выполняет сохранение форм и визуальную проверку всех экранов.

## Приёмка 21 модуля

Проверяемые модули перечислены в разделе «Пакеты 1.0.1». Тесты используют PHP 8.1.34, MariaDB 11.4 и отдельные проекты Docker.

- `python -B ocn/re/tests/accept21-vanilla.py` берёт исходный OpenCart из тега 4.1.0.4 и устанавливает архивы через HTTP. Для AI Simple нужен именно опубликованный ZIP 1.1.0 с проверкой контрольной суммы. Оригинальный OpenCart со штатной темой и с AI Simple прошёл 84 проверки форм и 24 проверки страниц витрины.
- `pwsh -NoProfile -File ocn/re/tests/accept21-re.ps1` использует локальный архив RE2 со штатной витриной на порту 4420. Ключ `-AI` выбирает AI Simple на порту 4422. Вторая локаль добавляется через админку. На двух чистых установках RE2 прошли 84 проверки форм и 24 проверки страниц. С AI Simple включён модификатор темы и обновлён кеш модификаций. Диагностика PHP в журнале не обнаружена.
- Для каждого языка проверяются открытие, сохранение, результат в БД и повторное открытие. На витрине проверяются главная с семью экземплярами, категория, товар, поиск, корзина и контакты. Проверка локальных параметров интеграций не включает отправку запросов в боевые службы.
- В браузере на RE2 со светлой и тёмной админкой проверены 21 вкладка версии EN, версия 1.0.1, Kit 0.2.0 и ширина страницы. На экране 390 пикселей нет горизонтального переполнения страницы. Вкладка версии показывает имя пакета из install.json, поэтому, например, в английском редакторе YML у строки пакета русское название.

## Публичные пакеты 1.0.1

[Публикация каталога](https://github.com/ruOpenCart/opencart.name/actions/runs/51950671918) прошла успешно. Все 21 тега совпали с проверенными коммитами. Анонимно скачанные ZIP и файлы SHA-256 побайтно совпали с проверенными экземплярами. В release.json закреплены URL и суммы. [Общий каталог](https://opencart.name/updates/v1.json) и локальная сборка c2193c0 содержат те же 27 опубликованных компонентов, включая AI Simple 1.1.0.

| Модуль | Выпуск | Установочный архив | SHA-256 |
| --- | --- | --- | --- |
| OCN: Benefits | [1.0.1](https://github.com/ruOpenCart/ocn-benefits/releases/tag/v1.0.1) | [ocn_benefits.ocmod.zip](https://github.com/ruOpenCart/ocn-benefits/releases/download/v1.0.1/ocn_benefits.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-benefits/releases/download/v1.0.1/ocn_benefits.ocmod.zip.sha256) |
| OCN: Yandex SmartCaptcha | [1.0.1](https://github.com/ruOpenCart/ocn-captcha-yandex/releases/tag/v1.0.1) | [ocn_captcha_yandex.ocmod.zip](https://github.com/ruOpenCart/ocn-captcha-yandex/releases/download/v1.0.1/ocn_captcha_yandex.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-captcha-yandex/releases/download/v1.0.1/ocn_captcha_yandex.ocmod.zip.sha256) |
| OCN: Доставка СДЭК | [1.0.1](https://github.com/ruOpenCart/ocn-cdek/releases/tag/v1.0.1) | [ocn_cdek.ocmod.zip](https://github.com/ruOpenCart/ocn-cdek/releases/download/v1.0.1/ocn_cdek.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-cdek/releases/download/v1.0.1/ocn_cdek.ocmod.zip.sha256) |
| OCN: Product Collections | [1.0.1](https://github.com/ruOpenCart/ocn-collections/releases/tag/v1.0.1) | [ocn_collections.ocmod.zip](https://github.com/ruOpenCart/ocn-collections/releases/download/v1.0.1/ocn_collections.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-collections/releases/download/v1.0.1/ocn_collections.ocmod.zip.sha256) |
| OCN: Курсы ЦБ РФ | [1.0.1](https://github.com/ruOpenCart/ocn-currency-cbr/releases/tag/v1.0.1) | [ocn_currency_cbr.ocmod.zip](https://github.com/ruOpenCart/ocn-currency-cbr/releases/download/v1.0.1/ocn_currency_cbr.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-currency-cbr/releases/download/v1.0.1/ocn_currency_cbr.ocmod.zip.sha256) |
| OCN: Reviews and Questions | [1.0.1](https://github.com/ruOpenCart/ocn-feedback/releases/tag/v1.0.1) | [ocn_feedback.ocmod.zip](https://github.com/ruOpenCart/ocn-feedback/releases/download/v1.0.1/ocn_feedback.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-feedback/releases/download/v1.0.1/ocn_feedback.ocmod.zip.sha256) |
| OCN: Advanced Filters | [1.0.1](https://github.com/ruOpenCart/ocn-filters/releases/tag/v1.0.1) | [ocn_filters.ocmod.zip](https://github.com/ruOpenCart/ocn-filters/releases/download/v1.0.1/ocn_filters.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-filters/releases/download/v1.0.1/ocn_filters.ocmod.zip.sha256) |
| OCN: Footer | [1.0.1](https://github.com/ruOpenCart/ocn-footer/releases/tag/v1.0.1) | [ocn_footer.ocmod.zip](https://github.com/ruOpenCart/ocn-footer/releases/download/v1.0.1/ocn_footer.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-footer/releases/download/v1.0.1/ocn_footer.ocmod.zip.sha256) |
| OCN: Menu Builder | [1.0.1](https://github.com/ruOpenCart/ocn-menu-builder/releases/tag/v1.0.1) | [ocn_menu_builder.ocmod.zip](https://github.com/ruOpenCart/ocn-menu-builder/releases/download/v1.0.1/ocn_menu_builder.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-menu-builder/releases/download/v1.0.1/ocn_menu_builder.ocmod.zip.sha256) |
| OCN: Яндекс Метрика | [1.0.1](https://github.com/ruOpenCart/ocn-metrika/releases/tag/v1.0.1) | [ocn_metrika.ocmod.zip](https://github.com/ruOpenCart/ocn-metrika/releases/download/v1.0.1/ocn_metrika.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-metrika/releases/download/v1.0.1/ocn_metrika.ocmod.zip.sha256) |
| OCN: Почта России | [1.0.1](https://github.com/ruOpenCart/ocn-pochta/releases/tag/v1.0.1) | [ocn_pochta.ocmod.zip](https://github.com/ruOpenCart/ocn-pochta/releases/download/v1.0.1/ocn_pochta.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-pochta/releases/download/v1.0.1/ocn_pochta.ocmod.zip.sha256) |
| OCN: Popular Categories | [1.0.1](https://github.com/ruOpenCart/ocn-popular/releases/tag/v1.0.1) | [ocn_popular.ocmod.zip](https://github.com/ruOpenCart/ocn-popular/releases/download/v1.0.1/ocn_popular.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-popular/releases/download/v1.0.1/ocn_popular.ocmod.zip.sha256) |
| OCN: Приватность | [1.0.1](https://github.com/ruOpenCart/ocn-privacy/releases/tag/v1.0.1) | [ocn_privacy.ocmod.zip](https://github.com/ruOpenCart/ocn-privacy/releases/download/v1.0.1/ocn_privacy.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-privacy/releases/download/v1.0.1/ocn_privacy.ocmod.zip.sha256) |
| OCN: Promotions | [1.0.1](https://github.com/ruOpenCart/ocn-promotions/releases/tag/v1.0.1) | [ocn_promotions.ocmod.zip](https://github.com/ruOpenCart/ocn-promotions/releases/download/v1.0.1/ocn_promotions.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-promotions/releases/download/v1.0.1/ocn_promotions.ocmod.zip.sha256) |
| OCN: Quick Order | [1.0.1](https://github.com/ruOpenCart/ocn-quick-order/releases/tag/v1.0.1) | [ocn_quick_order.ocmod.zip](https://github.com/ruOpenCart/ocn-quick-order/releases/download/v1.0.1/ocn_quick_order.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-quick-order/releases/download/v1.0.1/ocn_quick_order.ocmod.zip.sha256) |
| OCN: Back in Stock | [1.0.1](https://github.com/ruOpenCart/ocn-restock/releases/tag/v1.0.1) | [ocn_restock.ocmod.zip](https://github.com/ruOpenCart/ocn-restock/releases/download/v1.0.1/ocn_restock.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-restock/releases/download/v1.0.1/ocn_restock.ocmod.zip.sha256) |
| OCN: Search | [1.0.1](https://github.com/ruOpenCart/ocn-search/releases/tag/v1.0.1) | [ocn_search.ocmod.zip](https://github.com/ruOpenCart/ocn-search/releases/download/v1.0.1/ocn_search.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-search/releases/download/v1.0.1/ocn_search.ocmod.zip.sha256) |
| OCN: Security | [1.0.1](https://github.com/ruOpenCart/ocn-security/releases/tag/v1.0.1) | [ocn_security.ocmod.zip](https://github.com/ruOpenCart/ocn-security/releases/download/v1.0.1/ocn_security.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-security/releases/download/v1.0.1/ocn_security.ocmod.zip.sha256) |
| OCN: Slider | [1.0.1](https://github.com/ruOpenCart/ocn-slider/releases/tag/v1.0.1) | [ocn_slider.ocmod.zip](https://github.com/ruOpenCart/ocn-slider/releases/download/v1.0.1/ocn_slider.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-slider/releases/download/v1.0.1/ocn_slider.ocmod.zip.sha256) |
| OCN: Category Wall | [1.0.1](https://github.com/ruOpenCart/ocn-wall/releases/tag/v1.0.1) | [ocn_wall.ocmod.zip](https://github.com/ruOpenCart/ocn-wall/releases/download/v1.0.1/ocn_wall.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-wall/releases/download/v1.0.1/ocn_wall.ocmod.zip.sha256) |
| OCN: YML для Яндекс Маркета и Директа | [1.0.1](https://github.com/ruOpenCart/ocn-yml/releases/tag/v1.0.1) | [ocn_yml.ocmod.zip](https://github.com/ruOpenCart/ocn-yml/releases/download/v1.0.1/ocn_yml.ocmod.zip) | [Сумма](https://github.com/ruOpenCart/ocn-yml/releases/download/v1.0.1/ocn_yml.ocmod.zip.sha256) |

## Проверка обновления и отката 21 модуля

Запуск из корня — `python -B ocn/re/tests/live21.py`. Требуются официальный ZIP RE1, Updater 1.0.0, проверенные архивы в dist/1.0.1 для вычисления сумм и свободный порт 4386. Для пауз на осмотр задайте одноразовый пароль в переменной окружения RE_INSPECT и добавьте `--inspect`. В контейнер для целевых пакетов передаются только контрольные суммы. Установщик получает версии и адреса с opencart.name, проверяет выпуски в GitHub API и скачивает ZIP с GitHub.

На стенде RE1 с PHP 8.1.34 и MariaDB 11.4 выполнены 21 предпросмотр, 21 обновление с 1.0.0 до 1.0.1 и 21 откат. Для полного цикла потребовалось 42 обращения к публичному API GitHub. Из-за исчерпанной квоты первая инспекция доступных обновлений прошла до сброса лимита, установка и откат проведены на свежей копии после сброса. В интерфейсе проверялись оба оформления на каждом этапе одного цикла.

| Этап | Установлено | Предпросмотр | Откат |
| --- | --- | --- | --- |
| До обновления | 21 × 1.0.0 | 21 | 0 |
| После обновления | 21 × 1.0.1 | 0 | 21 |
| После отката | 21 × 1.0.0 | 21 | 0 |

Сверены SHA-256, файлы, регистрация, история операций, настройки, экземпляры, привязки к макетам, события и права. После отката совпали исходные ZIP и данные, незавершённых операций нет. На исходной RE1 обновления Admin, SEO, Exchange и AI Simple не входили в этот цикл. Проверка выполнена без изменений постоянного стенда 4360.

## Контроль перед сборкой

Запустить из корня `python ocn/re/tests/stable-packages.py` с настроенным GitHub CLI. Проверка ничего не скачивает из файлов выпуска и не меняет магазин. Она сверяет метаданные Latest, адрес, версию и SHA-256, проверяет существующий кеш ZIP и соответствие локального тега перевода закреплённому коммиту. Код 1 означает блокировку либо необходимость ручной сверки. Код 2 означает ошибку проверки.

После публикации каждого пакета получить его публичный архив, проверить содержимое и контрольную сумму, обновить release.json и повторить проверку. Затем выполнить [сборку](../RELEASE.md) и `php -d extension=zip ocn/re/check.php --release --archive`. Повторить чистую установку, переход с RE1, откат и повторную установку на окончательном архиве. Не распространять архив из режима --local-ocn.
