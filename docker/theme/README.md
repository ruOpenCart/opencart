# Разработка темы в Docker Desktop

В проекте opencart есть два сервиса Vite. В Docker Desktop разверните проект и используйте Start или Stop у нужных сервисов. При старте по одному сначала включите базу, затем магазин и Vite. Команда Compose сама запустит зависимости.

| Витрина | Сервисы в порядке запуска | Админка |
| --- | --- | --- |
| [OpenCart 4.1.0.4 и AI Simple](http://localhost:5176/) | theme-db → theme-shop → theme-vanilla | [8097](http://localhost:8097/admin/) |
| [Russian Edition](http://localhost:5173/) | mysql → opencart → theme-re | [8088](http://localhost:8088/admin/) |

Из корня проекта можно запустить только один вариант или оба сразу.

```powershell
docker compose up -d theme-vanilla
docker compose up -d theme-re
docker compose up -d theme-vanilla theme-re
```

Чтобы остановить обе витрины разработки и демонстрационный магазин, сохранив основную сборку на 8088, выполните следующую команду.

```powershell
docker compose stop theme-vanilla theme-re theme-shop theme-db
```

Сервисы входят в профили theme-vanilla и theme-re. Общий профиль theme включает оба. Обычный запуск без профилей не требует демобазы. Не запускайте одновременно локальный npm run dev на тех же портах.

## Данные и обновление файлов

Оригинальный магазин использует уже подготовленные внешние тома ocn-vanilla4104_shop и ocn-vanilla4104_data. На новом компьютере требуется восстановить их из копий. Пустой том не содержит магазина. Старый проект ocn-vanilla4104 оставьте остановленным. Его MySQL работает с тем же каталогом данных.

Оба сервиса Vite подменяют ресурсы AI Simple только при наличии разметки этой темы. В Russian Edition сохраняется тема, выбранная администратором. Для просмотра AI Simple на 5173 она должна быть установлена и включена в этом магазине.

Изменения src видны через Vite. Для PHP и Twig оригинального стенда обновите каталог сборки. Из корня проекта выполните команды ниже. Для полной сборки нужны установленные зависимости темы.

```powershell
Set-Location ocn/theme
npm ci
npm run build:combined
php build.php
```

После изменений package-lock.json пересоберите сервисы из корня проекта командой `docker compose up -d --build theme-vanilla theme-re`. Зависимости Linux устанавливаются в образ, отдельно от node_modules в Windows.
