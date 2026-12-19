# Разработка темы в Docker Desktop

Общее описание окружений, портов и образов — в [docker/README.md](../README.md). Перед первым запуском скопируйте `.env.example` в `.env`.

В проекте два сервиса Vite. В Docker Desktop разверните проект и используйте Start или Stop у нужных сервисов. Команда Compose сама запустит базу и магазин.

| Витрина через Vite | Сервисы в порядке запуска | Магазин и админка |
| --- | --- | --- |
| [OpenCart 4.1.0.4 и AI Simple](http://localhost:4125/) | theme-db → theme-shop → theme-vanilla | [4120](http://localhost:4120/admin/) |
| [Russian Edition](http://localhost:4105/) | mysql → opencart → theme-re | [4100](http://localhost:4100/admin/) |

Из корня проекта можно запустить один вариант или оба сразу.

```powershell
docker compose up -d theme-vanilla
docker compose up -d theme-re
docker compose up -d theme-vanilla theme-re
```

Чтобы остановить обе витрины и оригинальный магазин, сохранив Russian Edition на 4100, выполните следующую команду.

```powershell
docker compose stop theme-vanilla theme-re theme-shop theme-db
```

Сервисы входят в профили theme-vanilla и theme-re. Общий профиль theme включает оба. Не запускайте одновременно локальный npm run dev на тех же портах.

## Данные и обновление файлов

Магазин theme-shop при первом запуске скачивает ядро тега `OPENCART_CORE` (4.1.0.4) и ставит его в тома `theme-shop` и `theme-data`. Затем он ставит и включает AI Simple из `ocn/theme/build/staging`, поэтому сначала соберите тему командой `php ocn/theme/build.php`. Сборка очищает содержимое каталога и сохраняет сам каталог, поэтому магазин видит новые файлы без перезапуска.

Оба сервиса Vite подменяют ресурсы AI Simple только при наличии разметки этой темы. В Russian Edition сохраняется тема, выбранная администратором. Для просмотра AI Simple на 4105 она должна быть установлена и включена в этом магазине.

Изменения src видны через Vite. После правок PHP и Twig обновите каталог сборки. Из корня проекта выполните команды ниже. Для полной сборки нужны установленные зависимости темы.

```powershell
Set-Location ocn/theme
npm ci
npm run build:combined
php build.php
```

После изменений package-lock.json пересоберите образ `ocn-node` из корня проекта командой `docker compose up -d --build theme-vanilla theme-re`. Зависимости Linux устанавливаются в образ, отдельно от node_modules в Windows.
