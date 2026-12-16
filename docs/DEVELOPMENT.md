# Локальная разработка и инфраструктура

## 1. Сервисы и порты Docker Compose

| Сервис | Адрес | Назначение |
| :--- | :--- | :--- |
| Frontend (Vite) | `http://localhost:5173` | SPA-клиент и админ-панель (проксирует `/api` на `backend:8000`) |
| Backend API | `http://127.0.0.1:8000` | REST API на Symfony |
| PostgreSQL 17 | `127.0.0.1:5433` | Основная БД (`lol_tournaments`, пользователь `lol`) |
| Mercure Hub | Внутри Docker-сети | Публикация live-событий (`TournamentEventPublisher`) |

## 2. Команды управления (`Makefile`)

Вывод справки по всем доступным командам в корне проекта:

    make

Основные цели:

- `make up` / `make down` — запуск и остановка контейнеров в фоне
- `make logs` — просмотр логов `backend`-контейнера в реальном времени
- `make test` — запуск PHPUnit с русскими описаниями (`#[TestDox]`)
- `make test-raw` — запуск PHPUnit с английскими именами классов и методов
- `make test-doc` — пересборка спецификации `backend/docs/TESTS.md`
- `make cov` — отчёт о покрытии кода (PCOV) в консоли и HTML (`backend/tests/_reports/coverage/index.html`)
- `make test-html` — HTML-спецификация тестов (`backend/tests/_reports/spec.html`)

## 3. Переменные окружения и секреты

- Секреты (`DISCORD_CLIENT_ID`, `DISCORD_CLIENT_SECRET`, `RIOT_API_KEY`, ключи Mercure) задаются в `backend/.env.local` и не попадают в Git.
- Личные заметки по деплою и серверам можно хранить в файлах `*.local.md` — они игнорируются Git.

## 4. Полезные команды внутри контейнера

Сверка актуальных HTTP-маршрутов:

    docker compose exec -T backend php bin/console debug:router

Применение миграций Doctrine:

    docker compose exec -T backend php bin/console doctrine:migrations:migrate
