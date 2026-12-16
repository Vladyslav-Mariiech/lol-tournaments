# LoL Tournaments

Веб-платформа для организации любительских турниров по League of Legends с регистрацией через Discord, мягкой привязкой Riot ID, бюджетным/свободным драфтом команд, генерацией сеток (Single / Double Elimination), live-обновлениями через Mercure и системой достижений.

## Стек

- **Backend:** PHP 8.4, Symfony 7.4, Doctrine ORM 3, PostgreSQL 17
- **Realtime:** Mercure Hub (SSE-уведомления о регистрациях, драфте и матчах)
- **Frontend:** Vue 3, TypeScript, Vite
- **Инфраструктура и тесты:** Docker Compose, PHPUnit 13, PCOV

## Локальные сервисы и порты

| Сервис | Адрес | Назначение |
| :--- | :--- | :--- |
| Frontend (Vite) | `http://localhost:5173` | SPA-клиент и админ-панель (проксирует `/api` на backend) |
| Backend API | `http://127.0.0.1:8000` | REST API на Symfony |
| PostgreSQL 17 | `127.0.0.1:5433` | Основная БД (`lol_tournaments`) |
| Mercure Hub | Внутри Docker-сети | Публикация live-событий (`TournamentEventPublisher`) |

## Основные команды

Введи `make` в корне проекта, чтобы увидеть актуальную справку:

- `make up` / `make down` — запуск и остановка Docker-окружения
- `make test` — запуск автотестов с человекочитаемым выводом на русском (`#[TestDox]`)
- `make test-raw` — запуск автотестов со стандартным английским выводом
- `make test-doc` — автогенерация спецификации тестов в [`backend/docs/TESTS.md`](backend/docs/TESTS.md)
- `make cov` — отчёт о покрытии кода (PCOV) в терминале и в `backend/tests/_reports/coverage/index.html`

## Документация

- [Архитектура и бизнес-правила](docs/ARCHITECTURE.md)
- [Спецификация автотестов](backend/docs/TESTS.md)
