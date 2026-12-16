# Nexus

Веб-платформа для организации любительских турниров по League of Legends с регистрацией через Discord, мягкой привязкой Riot ID, бюджетным и свободным драфтом команд, генерацией турнирных сеток (Single / Double Elimination), live-обновлениями через Mercure и системой достижений.

## Стек

- **Backend:** PHP 8.4, Symfony 7.4, Doctrine ORM 3, PostgreSQL 17
- **Realtime:** Mercure Hub (SSE-уведомления о регистрациях, драфте и матчах)
- **Frontend:** Vue 3, TypeScript, Vite
- **Инфраструктура и тесты:** Docker Compose, PHPUnit 13, PCOV

## Быстрый старт

Запуск окружения и просмотр всех доступных команд:

    make up
    make

## Документация

- [Локальная разработка и инфраструктура](docs/DEVELOPMENT.md)
- [Архитектура и бизнес-правила](docs/ARCHITECTURE.md)
- [Справочник REST API и кодов ошибок](docs/API.md)
- [Спецификация автотестов](backend/docs/TESTS.md)
