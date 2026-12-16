# Справочник REST API (`backend`)

Все API-маршруты префиксированы `/api`. На фронтенде запросы идут через относительный путь `/api/...` (Vite dev-сервер проксирует их на `http://backend:8000`).

Актуальный список роутов в контейнере всегда можно сверить командой:

    docker compose exec -T backend php bin/console debug:router

---

## 1. Авторизация и профиль пользователя

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/auth/discord` | `connect_discord_start` | Редирект на Discord OAuth2 |
| `GET` | `/api/auth/discord/check` | `connect_discord_check` | Callback авторизации Discord |
| `GET` | `/api/auth/me` | `app_auth_me` | Текущий авторизованный пользователь и его роли |
| `GET\|POST` | `/api/auth/logout` | `app_auth_logout` | Завершение сессии |
| `GET` | `/api/players/{id}` | `api_player_public_profile` | Публичный профиль игрока, привязанные аккаунты и достижения |
| `GET` | `/api/user/profile` | `api_user_profile_get` | Данные профиля текущего пользователя |
| `PATCH` | `/api/user/profile` | `api_user_profile_update` | Обновление настроек профиля |
| `POST` | `/api/user/profile/background` | `api_user_profile_background_upload` | Загрузка фона профиля |

## 2. Привязка игровых аккаунтов (Riot ID)

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/user/accounts` | `api_user_accounts` | Список привязанных Riot-аккаунтов пользователя |
| `POST` | `/api/user/accounts/link` | `api_user_accounts_link` | Мягкая привязка Riot ID (`GameName#TAG`, регион) |
| `POST` | `/api/user/accounts/{id}/sync` | `api_user_accounts_sync` | Обновление ранга и LP аккаунта через Riot API |
| `POST` | `/api/user/accounts/{id}/unlink` | `api_user_accounts_unlink` | Отвязка аккаунта (с автоповышением запасного при удалении основного) |
| `POST` | `/api/user/accounts/{id}/primary` | `api_user_accounts_primary` | Назначение аккаунта основным |

## 3. Турниры, регистрация и Check-in

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/tournaments` | `api_tournaments_list` | Список всех турниров |
| `GET` | `/api/tournaments/{id}` | `api_tournaments_show` | Детальная карточка турнира, участники и команды |
| `POST` | `/api/tournaments` | `api_tournaments_create` | Создание нового турнира |
| `POST` | `/api/tournaments/upload-banner` | `api_tournaments_upload_banner` | Загрузка баннера турнира |
| `POST` | `/api/tournaments/{id}/register` | `api_tournaments_register` | Регистрация на турнир (основной аккаунт + лёгкие твинки) |
| `PATCH` | `/api/tournaments/{id}/my-registrations/{regId}/captain` | `api_tournaments_toggle_my_captain` | Переключение статуса «готов быть капитаном» |
| `DELETE` | `/api/tournaments/{id}/my-registrations/{regId}` | `api_tournaments_withdraw_my_reg` | Отзыв собственной заявки |
| `POST` | `/api/tournaments/{id}/checkin/open` | `api_tournaments_checkin_open` | Открыть окно check-in (`TOURNAMENT_MANAGE`) |
| `POST` | `/api/tournaments/{id}/checkin/confirm` | `api_tournaments_checkin_confirm` | Подтвердить участие (check-in игрока) |
| `DELETE` | `/api/tournaments/{id}/checkin/confirm` | `api_tournaments_checkin_cancel` | Отменить свой check-in |
| `POST` | `/api/tournaments/{id}/checkin/close` | `api_tournaments_checkin_close` | Закрыть окно check-in (`TOURNAMENT_MANAGE`) |
| `POST` | `/api/tournaments/{id}/checkin/reset` | `api_tournaments_checkin_reset` | Сбросить статусы check-in (`TOURNAMENT_MANAGE`) |
| `GET` | `/api/tournaments/{id}/co-organizers/candidates` | `api_tournaments_coorg_candidates` | Поиск кандидатов в соорганизаторы |
| `POST` | `/api/tournaments/{id}/co-organizers` | `api_tournaments_coorg_add` | Добавить соорганизатора турнира |
| `DELETE` | `/api/tournaments/{id}/co-organizers/{userId}` | `api_tournaments_coorg_remove` | Удалить соорганизатора турнира |

## 4. Командный драфт (Team Draft)

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/tournaments/{id}/draft` | `app_tournament_draft_state` | Полное состояние пула, команд, бюджета и очереди пиков |
| `POST` | `/api/tournaments/{id}/draft/init` | `app_tournament_draft_init` | Инициализация драфта и назначение капитанов |
| `POST` | `/api/tournaments/{id}/draft/advance-rank-check` | `app_tournament_draft_advance_rank_check` | Переход с этапа проверки рангов к жеребьёвке |
| `POST` | `/api/tournaments/{id}/draft/roll` | `app_tournament_draft_roll` | Бросок ролла для определения порядка выбора |
| `POST` | `/api/tournaments/{id}/draft/ready` | `app_tournament_draft_ready` | Подтверждение готовности капитана |
| `POST` | `/api/tournaments/{id}/draft/reorder-seeds` | `app_tournament_draft_reorder_seeds` | Ручная сортировка порядка пиков организатором |
| `POST` | `/api/tournaments/{id}/draft/launch` | `app_tournament_draft_launch` | Старт фазы пиков |
| `POST` | `/api/tournaments/{id}/draft/pick` | `app_tournament_draft_pick` | Выбор игрока из пула в команду |
| `POST` | `/api/tournaments/{id}/draft/teams/{teamId}/assign-role` | `app_tournament_draft_assign_role` | Назначение/перестановка линии игрока внутри команды |
| `POST` | `/api/tournaments/{id}/draft/auto-pick` | `app_tournament_draft_autopick` | Автопик при истечении таймера |
| `DELETE` | `/api/tournaments/{id}/draft/reset` | `app_tournament_draft_reset` | Полный сброс драфта |

## 5. Турнирная сетка и матчи (Bracket)

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/tournaments/{id}/bracket` | `app_tournament_bracket_state` | Состояние сетки, раундов и матчей |
| `POST` | `/api/tournaments/{id}/bracket/seeding` | `app_tournament_bracket_seeding` | Сохранение посева команд перед стартом |
| `POST` | `/api/tournaments/{id}/bracket/generate` | `app_tournament_bracket_generate` | Генерация матчей (Single / Double Elimination, авто-BYE) |
| `POST` | `/api/tournaments/{id}/bracket/matches/{matchId}/report` | `app_tournament_bracket_report` | Ввод результата серии и продвижение победителя |
| `PATCH` | `/api/tournaments/{id}/bracket/matches/{matchId}` | `app_tournament_bracket_match_config` | Настройка формата серии (`bestOf`) или расписания матча |
| `POST` | `/api/tournaments/{id}/bracket/reset` | `app_tournament_bracket_reset` | Сброс турнирной сетки |
| `GET` | `/api/tournaments/{id}/bracket/matches/{matchId}/drafter` | `app_tournament_match_drafter_get` | Получить привязанную сессию пиков/банов матча |
| `POST` | `/api/tournaments/{id}/bracket/matches/{matchId}/drafter` | `app_tournament_match_drafter` | Создать/привязать сессию пиков/банов к матчу |

## 6. Пик/бан драфтер чемпионов (LoL Champion Drafter)

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/drafter/sessions` | `app_drafter_create` | Создать комнату пиков и банов (Standard / Fearless) |
| `GET` | `/api/drafter/sessions/{slug}` | `app_drafter_show` | Состояние комнаты драфтера |
| `POST` | `/api/drafter/sessions/{slug}/seat` | `app_drafter_seat` | Занять место капитана/драфтера стороны |
| `POST` | `/api/drafter/sessions/{slug}/side` | `app_drafter_side` | Выбор стороны (Blue / Red) |
| `POST` | `/api/drafter/sessions/{slug}/ready` | `app_drafter_ready` | Подтверждение готовности стороны |
| `POST` | `/api/drafter/sessions/{slug}/hover` | `app_drafter_hover` | Предвыбор (hover) чемпиона |
| `POST` | `/api/drafter/sessions/{slug}/lock` | `app_drafter_lock` | Фиксация (lock-in) пика или бана |
| `POST` | `/api/drafter/sessions/{slug}/bot` | `app_drafter_attach_bot` | Подключить бота-соперника для теста/тренировки |
| `POST` | `/api/drafter/sessions/{slug}/bot-step` | `app_drafter_bot_step` | Выполнить ход бота |

## 7. Администрирование и модерация

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `GET` | `/api/admin/overview` | `api_admin_overview` | Сводная статистика платформы |
| `GET` | `/api/admin/tournaments` | `api_admin_tournaments_list` | Управление всеми турнирами |
| `POST` | `/api/admin/tournaments` | `api_admin_tournaments_create` | Создание турнира из админ-панели |
| `PATCH` | `/api/admin/tournaments/{id}` | `api_admin_tournaments_update` | Редактирование параметров турнира |
| `DELETE` | `/api/admin/tournaments/{id}` | `api_admin_tournaments_delete` | Удаление турнира (`TOURNAMENT_DELETE`) |
| `GET` | `/api/admin/users` | `api_admin_users_list` | Список пользователей и привязанных Riot ID |
| `PATCH` | `/api/admin/users/{id}/roles` | `api_admin_users_roles` | Изменение системных ролей пользователя (`ROLE_ADMIN` и др.) |
| `DELETE` | `/api/admin/users/{userId}/accounts/{accountId}` | `api_admin_user_unlink_account` | Глобальная принудительная отвязка аккаунта из профиля |
| `GET` | `/api/admin/audit-logs` | `api_admin_audit_logs` | Журнал аудита модераторских действий (`AccountAuditLog`) |
| `GET` | `/api/tournaments/{id}/registrations` | `app_admin_tournament_registrations` | Таблица заявок турнира с детектором конфликтов Riot ID |
| `PATCH` | `/api/admin/registrations/{id}` | `app_admin_registration_patch` | Редактирование заявки (роль, ранг, `customCost`, статус) |
| `DELETE` | `/api/admin/registrations/{id}` | `app_admin_registration_delete` | Удаление заявки из турнира |
| `POST` | `/api/admin/tournaments/{id}/registrations/bulk` | `app_admin_registrations_bulk` | Массовые операции над заявками |
| `POST` | `/api/admin/tournaments/{id}/sync-riot` | `app_admin_tournament_sync_riot` | Массовая синхронизация рангов участников через Riot API |
| `POST` | `/api/admin/tournaments/{id}/unlink-conflict-account` | `app_admin_tournament_unlink_conflict` | Разрешение конфликта: отвязка Riot ID у нарушителя и снятие заявки |

## 8. Dev-утилиты (`APP_ENV=dev`)

| Метод | Путь | Имя роута | Описание |
| :--- | :--- | :--- | :--- |
| `POST` | `/api/dev/set-role` | `app_dev_set_role` | Быстрое переключение роли текущего пользователя для локальной отладки |
| `POST` | `/api/dev/tournaments/{id}/seed-players` | `app_dev_seed_players` | Наполнение турнира тестовыми ботами (`dev_bot_*`) |
| `POST` | `/api/dev/tournaments/{id}/randomize-ranks` | `app_dev_randomize_ranks` | Случайная генерация рангов участникам |
| `DELETE` | `/api/dev/tournaments/{id}/clear-bots` | `app_dev_clear_bots` | Очистка тестовых ботов из турнира |

---

## 9. Формат ошибок API (`ApiException`)

Бизнес-ошибки возвращаются в едином JSON-формате (HTTP `400` / `409` / `422`), который фронтенд использует для локализации сообщений:

    {
      "code": "RIOT_ID_ALREADY_IN_TOURNAMENT",
      "error": "Riot ID Taken#EUW is already registered in this tournament",
      "params": {
        "riotId": "Taken#EUW"
      }
    }

### Коды `ApiException` в кодовой базе

| Код ошибки (`code`) | Источник |
| :--- | :--- |
| `ACCOUNT_LINK_FAILED` | `TournamentRegistrationService.php` |
| `ALREADY_REGISTERED` | `TournamentRegistrationService.php` |
| `INVALID_DATE_FORMAT` | `AdminController.php` |
| `INVALID_DRAFT_MODE` | `AdminController.php` |
| `INVALID_MAX_TEAMS` | `AdminController.php` |
| `INVALID_RIOT_ID_FORMAT` | `TournamentRegistrationService.php` |
| `INVALID_TOURNAMENT_FORMAT` | `AdminController.php` |
| `INVALID_TOURNAMENT_STATUS` | `AdminController.php` |
| `PRIMARY_ACCOUNT_REQUIRED` | `TournamentRegistrationService.php` |
| `REGISTRATION_CLOSED` | `TournamentRegistrationService.php` |
| `RIOT_ID_ALREADY_IN_TOURNAMENT` | `TournamentRegistrationService.php` |
| `TOURNAMENT_NOT_FOUND` | `TournamentRegistrationService.php` |
