# OCN: Приватность для OpenCart 4.1

Расширение «Приватность» (Расширения → Расширения, тип «Другие») для OpenCart 4.1.0.4. Связь с opencart.com, согласие на обработку персональных данных по 152-ФЗ, баннер о cookie и предупреждение о зарубежных счётчиках. Всё работает на событиях, ядро и шаблоны темы не меняются.

## Требования

- OpenCart 4.1.0.4 и новее в ветке 4.1, PHP 8.1 и новее. Проверено на OpenCart 4.1.0.4.
- Установка через «Расширения → Установщик» на оригинальном OpenCart. Работает со штатной темой и с AI Simple.
- В Russian Edition предустановлено.

Расширение подменяет маршрут в событии `…/before`: закрытие связи с opencart.com (маркетплейс, блок рекламы, «Инструменты → Обновление») и отказ формы без согласия на обработку персональных данных. Так оно работает с 4.1.0.4. В 4.1.0.3 загрузчик (`system/engine/loader.php`) вызывает такое событие после того, как контроллер уже выбран, и подмена маршрута не действует.

## Связь с opencart.com

Пока настройка «Связь с opencart.com» выключена (так по умолчанию), админка ничего не отправляет на opencart.com:

| Что | Без связи |
|---|---|
| Маркетплейс (`marketplace/marketplace`) | страница с предупреждением, AJAX-запросы получают ошибку |
| Рекламный блок в списках расширений (`marketplace/promotion`) | не загружается, кеш блока очищается при сохранении настроек |
| Инструменты → Обновление (`tool/upgrade`) | страница с предупреждением |

Расширения из zip ставятся через «Расширения → Установщик» и без связи.

| Событие | Триггер | Действие |
|---|---|---|
| `ocn_privacy_marketplace` | `admin/controller/marketplace/marketplace*/before` | `privacy.block` |
| `ocn_privacy_promotion` | `admin/controller/marketplace/promotion/before` | `privacy.promotion` |
| `ocn_privacy_upgrade` | `admin/controller/tool/upgrade*/before` | `privacy.block` |

Обработчик события подменяет маршрут на `privacy.notice`, `privacy.error` или `privacy.nothing`, поэтому исходный контроллер не запускается.

## Согласие на обработку персональных данных

Отдельная галочка, по умолчанию не отмеченная, со ссылками на страницу согласия и на политику обработки ПДн (открываются в окне). Без неё форма не отправляется. Каждое принятое согласие записывается в журнал.

| Форма | Шаблон | Куда отправляется |
|---|---|---|
| Регистрация | `account/register` | `account/register.register` |
| Оформление заказа (и гостем) | `checkout/register` | `checkout/register.save` |
| Обратная связь | `information/contact` | `information/contact.send` |
| Отзыв о товаре | `product/review` | `product/review.write` |
| Возврат товара | `account/returns_form` | `account/returns.save` |

На каждую форму три события (`ocn_privacy_consent_<форма>_view`, `_check`, `_log`):

- `catalog/view/<шаблон>/after` — вставляет галочку в HTML формы: перед последним якорем (по умолчанию `<div class="text-end">`) перед кнопкой отправки или прямо перед кнопкой. Тема может переложить шаблон, поэтому шаблон узнаётся по концу маршрута;
- `catalog/controller/<маршрут>/before` — без `ocn_consent` подменяет маршрут на `consent.error`, форма получает ошибку под галочкой;
- `catalog/controller/<маршрут>/after` — если форма принята (в ответе нет `error`), пишет согласие в журнал. Повторная отправка той же формы с теми же данными в одной сессии новой записи не даёт.

Если галочку не удалось вставить (тема с другой разметкой), форма принимается без неё, пока в кеше стоит отметка об этом, а в журнал ошибок раз в период кеша пишется предупреждение. Если галочка была показана посетителю, без согласия форма не пройдёт.

Журнал — таблицы `oc_ocn_consent` (форма, имя, e-mail, телефон, покупатель, IP, браузер, дата) и `oc_ocn_consent_text` (подпись у галочки, заголовок и текст страницы согласия, каждый вариант один раз). Таблицы создаются при первом обращении: установщик OpenCart выполняет только `INSERT`. При удалении расширения журнал остаётся. В админке на вкладке «Журнал согласий» — фильтр, выгрузка в CSV и просмотр текста, на который дано согласие.

## Cookie

Баннер о cookie в OpenCart 4.1.0.4 уже есть (`common/cookie`): он показывается, пока в «Настройки → Опции → Политика cookies» выбрана страница и посетитель не сделал выбор, а `common/header` подключает расширения аналитики только после согласия (cookie `policy` = 1). Расширение не меняет эту логику:

- событие `ocn_privacy_cookie` (`catalog/view/common/cookie/before`) подставляет текст: что хранится и что счётчики подключаются только после «Принять все», и кнопки «Принять все» / «Только необходимые»;
- `extension/ocn_privacy/other/cookie.reset` удаляет cookie `policy` и ведёт на главную, где баннер появится снова. Ссылка на него стоит на странице о cookie в русской сборке;
- на вкладке «Согласие на обработку ПДн» видно, включён ли баннер.

## Зарубежные счётчики

Админка ищет зарубежные счётчики, пиксели и менеджеры тегов (Google Analytics / Tag Manager, Google Ads, Meta Pixel, Hotjar, Microsoft Clarity, TikTok Pixel, LinkedIn, Segment, Mixpanel, Amplitude, HubSpot, Cloudflare Web Analytics) по адресу их скрипта. Проверяются включённые расширения аналитики (ещё по коду расширения и по id тега Google в настройках), настройки, включённые модули, информационные страницы, шаблоны из редактора тем и файлы шаблонов витрины (`catalog/view/template` и `extension/*/catalog/view/template`). Российские сервисы, например Яндекс Метрика, не отмечаются.

Если что-то нашлось, события `ocn_privacy_counters_dashboard` (`admin/view/common/dashboard/after`) и `ocn_privacy_counters_analytics` (`admin/view/extension/analytics/after`) показывают предупреждение: по ст. 12 152-ФЗ трансграничная передача требует уведомления Роскомнадзора. Результат проверки хранится в кеше сутки, вкладка «Зарубежные счётчики» в настройках проверяет заново и показывает, что и где найдено. Счётчики не блокируются.

## Настройки

Код `other_privacy`:

| Ключ | Что |
|---|---|
| `other_privacy_status` | расширение включено |
| `other_privacy_opencart` | связь с opencart.com разрешена |
| `other_privacy_consent_status` | спрашивать согласие |
| `other_privacy_consent_information_id` | страница согласия, без неё галочки нет |
| `other_privacy_policy_information_id` | страница политики, необязательно |
| `other_privacy_consent_form` | формы, список кодов |

Формы, события и настройки по умолчанию лежат в `system/config/privacy.php`. Оттуда их берут расширение и сборка `ocn/re/build.php`, которая в русской сборке пишет те же строки в установочные SQL: расширение установлено и включено сразу, страницы 5 (согласие) и 3 (политика) — из русских данных установки. При установке через «Расширения → Другие» на другом магазине страницы не выбраны и согласие выключено, пока их не выбрать в настройках.

## Файлы

```
ocn_privacy.ocmod/
  install.json
  system/config/privacy.php
  admin/controller/other/privacy.php
  admin/model/other/privacy.php
  admin/language/{ru-ru,en-gb}/other/privacy.php
  admin/view/template/other/privacy.twig
  admin/view/template/other/privacy_consent.twig
  admin/view/template/other/privacy_notice.twig
  admin/view/template/other/privacy_text.twig
  catalog/controller/other/consent.php
  catalog/controller/other/cookie.php
  catalog/model/other/consent.php
  catalog/language/{ru-ru,en-gb}/other/consent.php
  catalog/language/{ru-ru,en-gb}/other/cookie.php
  catalog/view/template/other/consent.twig
```

Архив для «Расширения → Установщик»: содержимое `ocn_privacy.ocmod/` в zip с именем `ocn_privacy.ocmod.zip`.
