# Правки ядра в сборке

На первом шаге русский языковой файл `upload/install/language/ru-ru/install/step_1.php` показывает локальный `LICENSE.ru.txt` и позволяет развернуть английский оригинал. При английском интерфейсе работает файл en-gb. Переключение не загружает материалы с внешних сайтов.

Здесь перечислены все изменения в файлах ванильного OpenCart, которых нельзя было избежать с помощью событий и расширений. Принцип описан в [PLAN.md](PLAN.md).

Полный список отличий от ванили показывает команда:

```text
git diff upstream/4.x.x.x...4.x.x.x-ru -- upload
```

| Файл | Что изменено | Почему не событием | PR в upstream |
|---|---|---|---|
| `upload/install/ocn_install.php`, `cli_install.php`, контроллер, языки и шаблон шага 3, `install.js`, `install.css` | Отдельный список из шести необязательных штатных расширений. В CLI — `--exclude_default`. После импорта SQL убираются выбранные регистрации, статусы и привязки демоблоков. Файлы сохраняются | Магазин ещё не запущен. События расширений недоступны | — |
| `upload/admin/controller/marketplace/extension.php`, `upload/admin/view/template/marketplace/extension.twig` | Первый разрешённый тип по умолчанию — Модули. После успешной загрузки тип записывается в адрес текущей страницы | Тип проверяется до вызова контроллера списка. Выбор должен работать и без пакетов OCN | — |
| `upload/admin/view/template/common/header.twig`, `upload/admin/view/javascript/common.js`, `upload/admin/view/stylesheet/stylesheet.css` | Кнопка меню на компьютере и телефоне. Настройка компьютера хранится по пути админки в браузере | Штатная кнопка и обработчик общие для всех экранов. Применяем настройку до первого отображения страницы, в том числе без пакетов OCN | — |
| `upload/system/startup.php` | константа `OCN_RE_VERSION` — версия сборки | константа нужна раньше любого события, во всех точках входа (витрина, админка, установщик) | не нужен |
| `upload/install/opencart-ru-ru.sql` | новый файл: русская установка | установщик выбирает SQL по коду языка | — |
| `upload/install/language/ru-ru/` | новый каталог: перевод установщика | установщик не поддерживает расширения | — |
| `upload/system/config/install.php` | язык установщика по умолчанию — `ru-ru` | установщик не поддерживает расширения и события | не нужен |
| `upload/install/ocn_install.php` | новый файл: включённые страны (Россия и СНГ, только Россия, все), удаление демо-данных, включение ЧПУ с созданием `.htaccess` и выбор пакетов OCN (скопировать, установить) после загрузки SQL | то же | — |
| `upload/admin/controller/ocn/install.php` | новый файл: при первом открытии панели администратора ставит модули, выбранные в установщике, штатным `extension/<тип>.install`. Вызывается событием `ocn_install`, которое пишет установщик и которое само себя удаляет | код установки модулей требует вошедшего администратора, а пакет, где лежал бы обработчик, можно не выбрать | не нужен |
| `upload/install/model/install/install.php`, `upload/install/cli_install.php` | вызов `ocn_install_apply()` после загрузки SQL. В CLI язык по умолчанию `ru-ru` и ключи `--countries`, `--demo`, `--seo_url` | то же | не нужен |
| `upload/install/controller/install/step_3.php`, `view/template/install/step_3.twig`, `language/{en-gb,ru-ru}/install/step_3.php` | блок «3. Выберите настройки магазина»: включённые страны, переключатели «Установить демо-данные» (включён) и «Включить ЧПУ» (включён на Apache и LiteSpeed). Блок «4. Выберите тему и модули»: у каждого пакета галочки «Скопировать» и «Установить»; без `install/ocn_packages.php` (установка из репозитория) блока нет | то же | не нужен |
| `upload/install/controller/install/step_4.php`, `view/template/install/step_4.twig`, `language/{en-gb,ru-ru}/install/step_4.php`; удалён `controller/install/promotion.php` | на последнем шаге нет запроса к opencart.com за промо-блоком, ссылок на магазин расширений, рассылку, Facebook и партнёров. Вместо них — форум ruOpenCart и GitHub | то же | не нужен |

| `upload/install/view/template/` (`common/*`, `install/step_1`–`step_4`, `upgrade/upgrade`, `error/not_found`), `controller/common/header.php`, `language/{en-gb,ru-ru}/common/header.php`; новые `view/stylesheet/ocn/` и `view/javascript/ocn/install.js` | установщик в оформлении темы AI Simple: Bootstrap 6 (CSS из выпуска темы), шапка с версией сборки, шаги установки, светлый и тёмный режимы по системе, отправка шагов и обновление без jQuery, ошибки у полей с фокусом на первом | то же | не нужен |

Французский установщик в ветке остался без новых строк шагов 3 и 4: в архив он не попадает. Старые ресурсы установщика (Bootstrap 5, jQuery, `common.js`, `stylesheet.css`, картинки) остались в ветке ради слияний с upstream, из архива их убирает `remove` в `release.json`.

## Что меняется только в архиве релиза

Этого нет в ветке. Это делает `ocn/re/build.php` при сборке zip, список задан в [release.json](release.json):

- в `system/storage/marketplace/` кладутся архивы пакетов OCN, поэтому они сразу видны в «Расширения → Установщик»;
- тема AI Simple (`ocn_theme_ai_simple`) до первого стабильного выпуска собирается из подмодуля `ocn/theme`. Перед публичным выпуском RE закрепите в `release.json` версию, URL и SHA-256 готового ZIP по [правилам выпуска](RELEASE.md).
- пакеты с `"preinstall": true` раскладываются в `extension/<код>/`, а в `install/opencart-*.sql` дописываются их строка `oc_extension_install` и пути `oc_extension_path`. Модификаторы пакета (`ocmod/*.ocmod.xml`), как у «Установщика», не копируются, а записываются в `oc_modification` выключенными. Магазин ставится уже с установленным пакетом;
- у пакета с `enable` расширение ещё и включено, как после «Установить» в списке расширений: в SQL дописываются строка `oc_extension`, права группы Administrator на `extension/<пакет>/<тип>/<код>`, события, записи `oc_startup` и настройки из файла пакета, указанного в `enable.config`, или из самого `enable`. Тема с `"default": true` ещё и выбрана темой магазина (`config_theme`), штатная `basic` остаётся установленной;
- `install/ocn_packages.php` — список пакетов для блока «4. Выберите тему и модули» и ключей `--copy`, `--install` из `choice` в `release.json`;
- из архива убираются примеры `oc_*_example.ocmod.zip`, французский установщик (`install/language/fr-fr`, `install/opencart-fr-fr.sql`), неиспользуемые ресурсы установщика и `robots.txt`: его отдаёт `ocn_seo` по шаблону из настроек.
