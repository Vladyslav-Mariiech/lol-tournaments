.DEFAULT_GOAL := help
.PHONY: help up down logs test test-raw test-doc cov test-html

help: ## Показать список всех команд проекта
	@grep -E '^[a-zA-Z_-]+:.*?## .*$$' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-14s\033[0m %s\n", $$1, $$2}'

up: ## Поднять все контейнеры (backend, frontend, database, mercure)
	docker compose up -d

down: ## Остановить контейнеры проекта
	docker compose down

logs: ## Смотреть логи backend-контейнера
	docker compose logs -f backend

test: ## Запустить PHPUnit с русскими описаниями (TestDox)
	docker compose exec -T backend composer test

test-raw: ## Запустить PHPUnit с английскими именами классов и методов
	docker compose exec -T backend composer test:raw

test-doc: ## Обновить Markdown-спецификацию тестов (backend/docs/TESTS.md)
	docker compose exec -T backend composer test:doc

cov: ## Показать покрытие кода (PCOV) в консоли и собрать HTML-отчёт
	docker compose exec -T backend composer test:cov

test-html: ## Сгенерировать HTML-спецификацию тестов (backend/tests/_reports/spec.html)
	docker compose exec -T backend composer test:html
