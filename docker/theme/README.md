# Разработка темы в Docker Desktop

Общее описание окружений, портов и образов — в [docker/README.md](../README.md). Файл Compose теперь называется `compose.yml` (раньше `docker-compose.yml`), команды ниже не изменились.

В проекте opencart есть три сервиса Vite. В Docker Desktop разверните проект и используйте Start или Stop у нужных сервисов. При старте по одному сначала включите базу, затем магазин и Vite. Команда Compose сама запустит зависимости.

| Витрина | Сервисы в порядке запуска | Админка |
| --- | --- | --- |
| [OpenCart 4.1.0.4 и AI Simple](http://localhost:5176/), прежний магазин на внешних томах | theme-db → theme-shop → theme-vanilla | [8097](http://localhost:8097/admin/) |
| [OpenCart из тега и AI Simple](http://localhost:5177/), магазин ставится сам | vanilla-db → vanilla-shop → vanilla-vite | [8089](http://localhost:8089/admin/) |
| [Russian Edition](http://localhost:5173/) | mysql → opencart → theme-re | [8088](http://localhost:8088/admin/) |

Из корня проекта можно запустить только один вариант или оба сразу.

```powershell
docker compose up -d theme-vanilla
docker compose up -d theme-re
docker compose up -d theme-vanilla theme-re
docker compose up -d vanilla-vite
```

Чтобы остановить обе витрины разработки и демонстрационный магазин, сохранив основную сборку на 8088, выполните следующую команду.

```powershell
docker compose stop theme-vanilla theme-re theme-shop theme-db
```

Сервисы входят в профили theme-vanilla (он же vanilla-legacy), theme-re и vanilla. Общий профиль theme включает theme-vanilla и theme-re. Обычный запуск без профилей не требует демобазы. Не запускайте одновременно локальный npm run dev на тех же портах.

## Данные и обновление файлов

Магазин профиля vanilla при первом запуске скачивает ядро тега `VANILLA_CORE` (4.1.0.4), ставит его в свои тома и включает AI Simple из `ocn/theme/build/staging`, поэтому сначала соберите тему (`php ocn/theme/build.php`). Прежний оригинальный магазин использует уже подготовленные внешние тома ocn-vanilla4104_shop и ocn-vanilla4104_data. На новом компьютере требуется восстановить их из копий. Пустой том не содержит магазина. Старый проект ocn-vanilla4104 оставьте остановленным. Его MySQL работает с тем же каталогом данных.

Оба сервиса Vite подменяют ресурсы AI Simple только при наличии разметки этой темы. В Russian Edition сохраняется тема, выбранная администратором. Для просмотра AI Simple на 5173 она должна быть установлена и включена в этом магазине.

Изменения src видны через Vite. Для PHP и Twig обоих оригинальных магазинов обновите каталог сборки. Из корня проекта выполните команды ниже. Для полной сборки нужны установленные зависимости темы.

```powershell
Set-Location ocn/theme
npm ci
npm run build:combined
php build.php
```

После изменений package-lock.json пересоберите образ `ocn-node` из корня проекта командой `docker compose up -d --build theme-vanilla theme-re`. Зависимости Linux устанавливаются в образ, отдельно от node_modules в Windows.
