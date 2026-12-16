.PHONY: up down reset logs seed psql test

up:        ## Build and start Postgres + API with demo data (http://localhost:8000)
	docker compose up --build -d
	@echo "API: http://localhost:8000  (docs at /docs)"

down:      ## Stop the stack, keep the data
	docker compose down

reset:     ## Stop the stack and delete the database, then start fresh
	docker compose down -v
	docker compose up --build -d

logs:      ## Follow API logs
	docker compose logs -f api

seed:      ## Wipe and reload demo data in the running stack
	docker compose exec api python -m app.seed --reset

psql:      ## Open a SQL shell on the database
	docker compose exec db psql -U smart_inventory -d smart_inventory

test:      ## Run the test suite locally
	pytest
