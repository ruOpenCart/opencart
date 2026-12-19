# Выделение модуля из AI Simple в самостоятельный пакет

Пошаговый порядок по образцу [слайдера](../slider/README.md). Очерёдность модулей, проверки и требования к переносу — в [плане выделения](../theme/modules/MIGRATION.md) (репозиторий темы). Номера — по [правилам версий](../VERSIONING.md). Общий код — [ocn-kit](README.md).

Ниже `<x>` — короткое имя модуля (`wall`), `ocn_<x>` — код пакета (`ocn_wall`), `Ocn<X>` — пространство имён (`OcnWall`).

## 1. Опись

1. Исходники модуля: `ocn/theme/modules/ocn_<x>/ocn_<x>.ocmod`. Тему не правьте в этой задаче.
2. Найдите всё, что модуль берёт у темы:

   ```text
   grep -rn "ocn_theme_ai_simple\|component/preview_panel\|settings_history\|ThemeVersion\|ThemeRelease" ocn/theme/modules/ocn_<x>
   ```

   И что сборщик темы `ocn/theme/build.php` переписывает при включении модуля: пространства имён, маршруты, имена моделей, коды экземпляров.
3. Запишите, что модуль хранит: экземпляры `oc_module` с кодом `ocn_theme_ai_simple.<x>`, назначения `oc_layout_module`, настройки `oc_setting` с кодом `module_<x>`, свои таблицы, события, права, вид истории (`<x>:<id>`; у конструктора меню экземпляры пишутся как `menu_tree`).

## 2. Пакет

1. Каталог `ocn/<x>/ocn_<x>.ocmod` (будущий репозиторий `ruOpenCart/ocn-<x>`). Историю каталога позже перенести через `git subtree split`, репозиторий подключить подмодулем `ocn/<x>`. Создание репозитория и выпуск — по отдельному поручению владельца.
2. Пространство имён `Opencart\{Admin,Catalog}\{Controller,Model}\Extension\Ocn<X>\...`, маршруты `extension/ocn_<x>/...`, модели `model_extension_ocn_<x>_...`, код экземпляров `ocn_<x>.<x>`. В исходниках модуля они обычно уже такие: это сборщик темы менял их на `ocn_theme_ai_simple`.
3. `install.json`: `code` — `ocn_<x>`, `version` — `1.0.0-beta.1`, блок `compatibility` (минимум и проверенные версии по собственным зависимостям модуля), `ocn.release` и `ocn.menu`. Формат — в [README kit](README.md#как-подключить-к-пакету).
4. Встройте kit: `php ocn/kit/embed.php ocn/<x>/ocn_<x>.ocmod`.
5. Сборщик: возьмите `ocn/slider/build.php` и поменяйте код, список обязательных файлов и проверку версии. Сборщик не читает ничего вне каталога пакета.

## 3. Админка на kit

| Было (тема) | Стало (пакет) |
| --- | --- |
| `extension/ocn_theme_ai_simple/component/preview_panel` (язык) | `extension/ocn_<x>/kit/preview_panel` |
| `{% include 'extension/ocn_<x>/admin/view/template/component/preview_panel.twig' %}` | `{% include 'extension/ocn_<x>/admin/view/template/kit/preview_panel.twig' %}` |
| `admin/view/javascript/preview-panel.js`, `stylesheet/preview-panel.css` | `javascript/kit/preview-panel.js`, `stylesheet/kit/preview-panel.css` |
| Модель `extension/ocn_theme_ai_simple/settings_history`, `handle('<x>')` | `extension/ocn_<x>/kit/settings_history`, `handle('<x>', $source)`; `read()` и `record()` с тем же `$source` |
| Язык `extension/ocn_theme_ai_simple/component/settings_history` | `extension/ocn_<x>/kit/settings_history` |
| `settings-history.js/.css` темы | `javascript/kit/settings-history.js`, `stylesheet/kit/settings-history.css` |
| Версия темы на вкладке «Версия» | `model_extension_ocn_<x>_kit_version->panel($route)` и метод `release()` контроллера |

- Общая CSS панели предпросмотра больше не знает имён модулей. Добавьте контейнерам классы `ocn-layout`, `ocn-actions`, `ocn-tabs` рядом с прежними `<x>-layout`, `<x>-actions`, `<x>-tabs`. Тёмное оформление карточек образца (`#ocn-preview[data-appearance="dark"] .<x>-preview-card` и т. п.) перенесите в CSS модуля.
- Ключ сохранённого положения панели — `ocn.preview.<data-preview-panel>`. Если раньше был другой, укажите его в `data-preview-storage`.
- `settings-history.js` считает экземпляр новым, пока `data-id` пуст. Для группы настроек передавайте номер магазина, в том числе `0`.
- Контроллер: `install()` → `kit/setup->install(['legacy_kinds' => ['<x>']])`, `uninstall()` → `kit/setup->uninstall()`, в `index()` для пользователя с правом изменения — `kit/setup->ensure(...)`. Пункт меню «OCN» пакет добавляет сам: в языке маршрута задайте `text_ocn_menu`.

## 4. Витрина и штатная тема

- Скрипты без jQuery и без помощников темы. Стили и скрипты модуль подключает сам из `extension/ocn_<x>/catalog/view/...` через `document->addStyle()` и `addScript()`, один раз на страницу.
- Разметка — собственные классы `ocn-<x>-*` (или `ocn-<x>__*` по БЭМ, как `ocn-slider__*`) поверх штатных классов Bootstrap 5. Блок выглядит законченным на штатной теме OpenCart 4.1 без AI Simple.
- Переменные темы — только с запасными значениями: `var(--ocn-surface, var(--bs-body-bg, #fff))`.
- Иконки — Font Awesome 6, который есть в штатной теме.
- Проверить на штатной теме: 320, 390, 768 и 1440 px, RU/EN, несколько экземпляров на странице, отсутствие запросов к файлам `ocn_theme_ai_simple`.

## 5. Что остаётся в теме

- Стили классов `ocn-<x>-*` в оформлении AI Simple.
- При необходимости — переопределение шаблона модуля. **Нужна правка темы, отдельной задачей:** сейчас `catalog/controller/startup/plain.php` ищет шаблон расширения без имени пакета: `extension/<пакет>/<путь>` → `ocn_theme_ai_simple/catalog/view/template/<путь>.twig`. Так шаблон темы `module/<x>.twig` подменил бы шаблон любого пакета с тем же путём. Путь переопределения должен включать пакет: `ocn_theme_ai_simple/catalog/view/template/extension/<пакет>/<путь>.twig`. Для штатных модулей `extension/opencart/...` сохранить нынешний поиск или перенести их шаблоны в `extension/opencart/`.
- **Тоже правка темы:** обработчик меню темы (`menu()` в `admin/controller/theme/ai_simple.php`) добавляет раздел «OCN» без поиска существующего. Сейчас он срабатывает раньше пакетов (порядок 0 против 10), и дубля нет. Тема должна искать раздел `id = menu-ocn` так же, как kit, чтобы порядок событий не имел значения.
- После перехода тема не поставляет контроллеры, модели и шаблоны админки модуля и не регистрирует его события. Убирать модуль из сборки темы только вместе с готовым переносом данных (шаг 6).

## 6. Перенос данных старых установок

У модулей из темы код экземпляров меняется: `ocn_theme_ai_simple.<x>` → `ocn_<x>.<x>`. Слайдеру это не требовалось, у него код был свой.

1. В OpenCart 4.1 код модуля в списке расширений уникален: `module` + `<x>`. Два контроллера `<x>` (в теме и в пакете) одновременно ставить нельзя. Перенос выполняет пакет в `install()`/`ensure()` только если в теме больше нет `admin/controller/module/<x>.php`, а запись `oc_extension` для `module`/`<x>` принадлежит теме или отсутствует. Если владелец — стороннее расширение, перенос не выполнять и сообщить.
2. В одной транзакции, сохраняя номера:
   - `oc_module.code`: `ocn_theme_ai_simple.<x>` → `ocn_<x>.<x>`;
   - `oc_layout_module.code`: `ocn_theme_ai_simple.<x>.<id>` → `ocn_<x>.<x>.<id>` (точное совпадение префикса);
   - `oc_extension` (`module`, `<x>`): `extension` → `ocn_<x>`. Настройки `module_<x>_*` в `oc_setting` не меняются: их код не содержит имени пакета;
   - права `oc_user_group.permission`: в группах, где был `extension/ocn_theme_ai_simple/module/<x>`, добавить `extension/ocn_<x>/module/<x>` отдельно для `access` и `modify`. Другим группам новых прав не давать;
   - события темы для модуля удаляет тема, свои события регистрирует пакет;
   - история: `legacy_kinds` пакета забирает строки `<x>:<id>`. Номера экземпляров уникальны во всём магазине, поэтому строки однозначны.
3. Повторный запуск ничего не меняет. Проверить несколько магазинов, включённые и выключенные экземпляры, восстановление старых резервных копий, откат при ошибке.
4. Не предлагать владельцу удалить модуль через «Расширения → Модули»: OpenCart при этом удаляет все экземпляры и назначения на макеты. Пакеты на kit обновляются заменой файлов (вкладка «Версия»). Переход со сборки 4.1.6.0 — заменой файлов по инструкции пакета, как у [слайдера](../slider/README.md#переход-с-архива-4160).

## 7. Проверки и выпуск

1. `php -l` всех PHP, `php ocn/kit/embed.php <пакет> --check`, сборка ZIP из каталога пакета без соседей, состав архива: нет файлов темы, нет `ocn_theme_ai_simple` в коде.
2. Стенды из [плана выделения](../theme/modules/MIGRATION.md#проверки-перед-выпуском-каждого-модуля): оригинальный OpenCart 4.1.0.4 без AI Simple, с AI Simple, Russian Edition. Меню «OCN» без дублей с темой и другими пакетами.
3. По итогам проверок заполнить `opencart_tested`. Локальные коммиты по шагам. Отправка, создание репозитория, выпуск и закрепление в `ocn/re/release.json` — по отдельному поручению.
