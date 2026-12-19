# ocn-kit

Общий код пакетов OCN для OpenCart 4.1. Не отдельное расширение и не зависимость: копия kit встраивается в каждый пакет под его пространством имён и маршрутами `extension/<код>/...`. Один ZIP — одно работающее расширение, порядок установки пакетов не важен, удаление одного не ломает другие.

Будущий репозиторий: `ruOpenCart/ocn-kit`. Версия kit — в [kit.json](kit.json), по SemVer, независимо от пакетов. Первый пакет на kit — [слайдер](../slider/README.md). Выделение модулей из темы по его образцу описано в [EXTRACTING.md](EXTRACTING.md).

## Что внутри

Исходники лежат в `src/` в тех же путях, что и в пакете. В исходниках пространство имён `OcnKit` и код `ocn_kit`; при встраивании они заменяются на пространство имён и код пакета.

| Файл в пакете | Что делает |
| --- | --- |
| `system/library/kit/version.php` | `Version`: SemVer 2.0 с предварительными выпусками (`1.0.0-beta.2 < 1.0.0-beta.11 < 1.0.0-rc.1 < 1.0.0`) и числовое сравнение версий OpenCart и PHP |
| `system/library/kit/package.php` | `Package::current()`: `install.json` своего пакета — код, версия, блок `compatibility`, настройки `ocn.release` и `ocn.menu`. `check()` сравнивает требования с работающими OpenCart и PHP |
| `system/library/kit/release.php` | `Release`: список выпусков GitHub по репозиторию и имени архива, теги `v<SemVer>`, загрузка с проверкой SHA-256 |
| `system/library/kit/kit.json` | Версия встроенного kit и SHA-256 каждого файла копии. Создаёт `embed.php` |
| `admin/model/kit/setup.php` | Установка и удаление: таблицы истории, перенос старых строк, событие меню, версия в записи установщика. `ensure()` доводит настройку после замены файлов |
| `admin/model/kit/settings_history.php` | История изменений и подписанные резервные копии настроек модуля или группы настроек |
| `admin/model/kit/version.php` | Вкладка «Версия»: версия пакета, совместимость, проверка и установка обновлений |
| `admin/model/kit/update.php` | Замена файлов пакета проверенным архивом выпуска с откатом при ошибке |
| `admin/controller/kit/menu.php` | Событие `admin/view/common/column_left/before`: пункт пакета в разделе «OCN» |
| `admin/view/javascript/kit/*.js`, `stylesheet/kit/*.css`, `template/kit/*.twig`, `language/*/kit/*.php` | Панель предпросмотра, история и копии, вкладка «Версия», переводы RU/EN |

Витринной части у kit нет: витрина каждого пакета работает без jQuery и без общих файлов.

## Как подключить к пакету

1. В `install.json` пакета укажите версию SemVer, требования и настройки OCN:

   ```json
   {
     "code": "ocn_slider",
     "version": "1.0.0-beta.1",
     "compatibility": {
       "opencart_min": "4.1.0.4",
       "opencart_tested": ["4.1.0.4"],
       "php_min": "8.1"
     },
     "ocn": {
       "release": {"repository": "ruOpenCart/ocn-slider", "asset": "ocn_slider.ocmod.zip"},
       "menu": {"route": "extension/ocn_slider/module/slider", "module": "ocn_slider.slider", "icon": "fa-solid fa-images", "sort_order": 10}
     }
   }
   ```

   `menu.module` — код экземпляров для модулей макетов: пункт меню покажет их список и «Добавить». Для пакета с одной страницей настроек его не указывайте. Название пункта берётся из `text_ocn_menu` языкового файла маршрута, иначе из `heading_title` без «OCN: ».

2. Встройте kit:

   ```text
   php ocn/kit/embed.php ocn/slider/ocn_slider.ocmod --live upload/extension/ocn_slider
   ```

   `--live` создаёт жёсткие ссылки на файлы kit в живой копии. Без него kit пишется только в исходники.

3. В контроллере пакета вызовите модели kit своего пакета (пример — `ocn/slider/ocn_slider.ocmod/admin/controller/module/slider.php`):

   ```php
   // install(): таблицы, перенос старых строк истории, событие меню
   $this->load->model('extension/ocn_slider/kit/setup');
   $this->model_extension_ocn_slider_kit_setup->install(['legacy_kinds' => ['slider']]);
   // uninstall(): своё событие и свои строки истории
   $this->model_extension_ocn_slider_kit_setup->uninstall();
   // index(): довести настройку после обновления заменой файлов
   $this->model_extension_ocn_slider_kit_setup->ensure(['legacy_kinds' => ['slider']]);
   // вкладка «Версия» и её обработчик release()
   $data['version_panel'] = $this->model_extension_ocn_slider_kit_version->panel('extension/ocn_slider/module/slider');
   $this->model_extension_ocn_slider_kit_version->endpoint('extension/ocn_slider/module/slider');
   // история: обработчик settingsHistory(), запись при сохранении
   $source = ['type' => 'module', 'code' => 'ocn_slider.slider'];
   $this->model_extension_ocn_slider_kit_settings_history->handle('slider', $source);
   $before = $this->model_extension_ocn_slider_kit_settings_history->read('slider', $id, $source);
   $this->model_extension_ocn_slider_kit_settings_history->record('slider', $id, $before, $source);
   ```

   Для группы настроек: `['type' => 'setting', 'group' => 'module_example', 'stores' => true]`. Дополнительно можно передать `ignore` (ключи вне истории), `validate` (проверка перед восстановлением) и `write` (своё сохранение).

4. В шаблоне редактора подключите скрипты и стили kit из своего пакета: `../extension/<код>/admin/view/javascript/kit/settings-history.js`, `preview-panel.js`, `stylesheet/kit/settings-history.css` и при общей панели предпросмотра `preview-panel.css`. Разметка — как в шаблоне слайдера: `section[data-settings-history]` с `data-url`, `data-kind`, `data-id` и `data-labels="{{ history_labels }}"`, `section[data-settings-backups]`, `dialog[data-preview-panel]`.

5. В сборщике пакета проверяйте `system/library/kit/kit.json`: каждый файл на месте и совпадает по SHA-256 (переводы строк не учитываются). Пример — `verifyKit()` в `ocn/slider/build.php`.

## Встроенная копия хранится в исходниках пакета

Решение: копия kit коммитится в репозиторий пакета, а не создаётся при сборке.

- Репозиторий пакета собирается сам, без ocn-kit рядом.
- Живые копии для разработки — жёсткие ссылки `upload/extension/<код>` на исходники. Копия, созданная только при сборке, не попала бы в живую копию, и админка на стенде не работала бы.
- Обновление kit в пакете видно отдельным изменением в истории пакета.

Файлы `*/kit/*` в пакете не правят вручную. Изменения вносят в ocn-kit, повышают его версию и встраивают заново. `embed.php` откажется перезаписать файл, изменённый вручную, без `--force`, а `embed.php <пакет> --check` сообщит, если копия отстала от kit. Сборщик пакета отклонит изменённую копию.

`embed.php` записывает изменения в существующие файлы, поэтому жёсткие ссылки живой копии сохраняются. Новые файлы kit связывает ключ `--live`.

## Правила таблиц

- Общие таблицы: `oc_ocn_settings_history` (история и резервные копии) и `oc_ocn_backup_key` (ключ подписи выгрузок). Их же использует AI Simple 4.1.6.0.
- Только `CREATE TABLE IF NOT EXISTS` и добавление столбцов (`SHOW COLUMNS` → `ALTER TABLE ... ADD COLUMN`). Не удалять, не переименовывать и не менять тип существующих столбцов.
- Каждая строка истории несёт код пакета в столбце `package`. Пакет читает, удаляет и экспортирует только свои строки. Область `scope` — `<вид>:<id>`, где id — номер экземпляра модуля или магазина.
- Строки, записанные до появления столбца (`package = ''`), пакет забирает себе по своим видам (`legacy_kinds`). Номера экземпляров модулей уникальны во всём магазине, поэтому `wall:11` относится к одному экземпляру.
- При удалении пакет удаляет только свои строки. Таблицы и ключ подписи не удаляются: ими пользуются другие пакеты и тема.
- Ключ подписи один на магазин. Выгрузки, сделанные темой до выделения пакета, импортируются в пакет.

## Меню «OCN»

Каждый пакет регистрирует своё событие `<код>_ocn_menu` на `admin/view/common/column_left/before` с порядком 10. Обработчик ищет раздел с `id = menu-ocn`. Если раздела нет, создаёт его. Свой пункт (`id = menu-<код>`) добавляет один раз и сортирует пункты по `sort_order` и названию. Пункт виден, только если у пользователя есть доступ к маршруту пакета.

AI Simple 4.1.6.0 добавляет раздел «OCN» событием с порядком 0 и не ищет существующий. Пакеты срабатывают после темы и добавляют пункты в её раздел, поэтому раздел не дублируется. Тема должна перейти на тот же поиск раздела, см. [EXTRACTING.md](EXTRACTING.md).

## Правила совместимости

- Номер продукта — `version` в `install.json` по SemVer. Номера старой схемы (`4.1.6.0`) не считаются версией продукта и не сравниваются с новыми. Обновление из админки для них недоступно.
- Требования — блок `compatibility`: `opencart_min`, список `opencart_tested`, `php_min`.
- OpenCart и PHP сравниваются по числовым компонентам, недостающие считаются нулями (`8.1` = `8.1.0`). Суффиксы дистрибутивов PHP отбрасываются.
- Результат для OpenCart: «ниже минимума», «проверено» (версия есть в списке), «не проверено» (выше минимума, но не в списке, включая будущие ветки), «не указано». Для PHP: «ниже минимума» или «соответствует».
- Обновление ставится только из выпуска с тегом `v<SemVer>`, архивом с заданным именем и SHA-256 в данных GitHub. Архив, чьи требования выше работающих OpenCart или PHP, не ставится. Понижение версии требует отдельного подтверждения.
- Обновление заменяет каталог пакета целиком и в одной транзакции обновляет запись установщика и список путей. Пакеты с OCMOD, файлами в `image/` и `system/storage/` так не обновляются.

## Проверки

```text
php ocn/kit/tests/run.php
php ocn/kit/embed.php ocn/slider/ocn_slider.ocmod --check
```
