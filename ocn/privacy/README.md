# ocn_privacy

Расширение «Приватность» (Расширения → Расширения, тип «Другие») для OpenCart 4.1.0.4.

Пока настройка «Связь с opencart.com» выключена (так по умолчанию), админка ничего не отправляет на opencart.com:

| Что | Без связи |
|---|---|
| Маркетплейс (`marketplace/marketplace`) | страница с предупреждением, AJAX-запросы получают ошибку |
| Рекламный блок в списках расширений (`marketplace/promotion`) | не загружается, кеш блока очищается при сохранении настроек |
| Инструменты → Обновление (`tool/upgrade`) | страница с предупреждением |

Расширения из zip ставятся через «Расширения → Установщик» и без связи.

Работает на событиях, ядро не меняется:

| Событие | Триггер | Действие |
|---|---|---|
| `ocn_privacy_marketplace` | `admin/controller/marketplace/marketplace*/before` | `privacy.block` |
| `ocn_privacy_promotion` | `admin/controller/marketplace/promotion/before` | `privacy.promotion` |
| `ocn_privacy_upgrade` | `admin/controller/tool/upgrade*/before` | `privacy.block` |

Обработчик события подменяет маршрут на `privacy.notice`, `privacy.error` или `privacy.nothing`, поэтому исходный контроллер не запускается.

Настройки (код `other_privacy`): `other_privacy_status` — расширение включено, `other_privacy_opencart` — связь с opencart.com разрешена.

Список событий и настройки по умолчанию лежат в `system/config/privacy.php`. Оттуда их берёт метод `install` расширения и сборка `ocn/re/build.php`, которая в русской сборке пишет те же строки в установочные SQL: расширение установлено и включено сразу.

## Файлы

```
ocn_privacy.ocmod/
  install.json
  system/config/privacy.php
  admin/controller/other/privacy.php
  admin/language/{ru-ru,en-gb}/other/privacy.php
  admin/view/template/other/privacy.twig
  admin/view/template/other/privacy_notice.twig
```

Архив для «Расширения → Установщик»: содержимое `ocn_privacy.ocmod/` в zip с именем `ocn_privacy.ocmod.zip`.
