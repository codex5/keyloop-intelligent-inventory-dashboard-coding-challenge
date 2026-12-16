.PHONY: up up-obs down reset logs seed psql test

up:        ## Build and start Postgres + API with demo data (http://localhost:8000)
	docker compose up --build -d
	@echo "API: http://localhost:8000  (docs at /docs)"

up-obs:    ## Same as up, plus Jaeger (http://localhost:16686) and Prometheus (http://localhost:9090)
	docker compose -f docker-compose.yml -f docker-compose.observability.yml up --build -d
	@echo "API: http://localhost:8000  Jaeger: http://localhost:16686  Prometheus: http://localhost:9090"

down:      ## Stop the stack (including the observability add-on), keep the data
	docker compose -f docker-compose.yml -f docker-compose.observability.yml down

reset:     ## Stop the stack and delete the database, then start fresh
	docker compose -f docker-compose.yml -f docker-compose.observability.yml down -v
	docker compose up --build -d

logs:      ## Follow API logs
	docker compose logs -f api

seed:      ## Wipe and reload demo data in the running stack
	docker compose exec api python -m app.seed --reset

psql:      ## Open a SQL shell on the database
	docker compose exec db psql -U smart_inventory -d smart_inventory

test:      ## Run the test suite locally
	pytest
