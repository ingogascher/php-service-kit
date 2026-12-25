# php-service-kit — Quality Gate des Kit-Repos (Composer-Paket ingogascher/php-service-kit, ein Symfony-Bundle).
#
#   quality    = cs → audit → tests   (billig vor teuer; make bricht beim ersten Fehler ab)
#   quality-ci = dasselbe Gate, wie es die CI fährt: veraltete Abhängigkeiten warnen nur
#   cs-fast    = alles aus cs, das nicht kompiliert — die schnelle Prüfung zwischendurch, nie ein Gate-Schritt
#
# Jeder composer- und php-Aufruf und jede Prüfung läuft im Dev-Container (`dev-up`), nie mit lokalem PHP. Vorbild:
# entity-api in my-entertainment, verkleinert auf ein Bundle ohne App — keine Datenbank, kein Laufzeit-Image.

# Alle Namen tragen die Kennung dieses Clones (Pfad des Verzeichnisses): zwei Clones teilen keinen Container, kein
# Image, kein Netz und keinen Builder; der Paket-Cache bleibt je Kit geteilt. Werte von der Befehlszeile gehen vor.
KENNUNG := $(shell printf %s "$(CURDIR)" | sha256sum | cut -c1-8)
PREFIX  := php-service-kit-$(KENNUNG)
DEV_IMAGE       := $(PREFIX)-build
DEV_CONTAINER   := $(PREFIX)-dev
COMPOSER_VOLUME := php-service-kit-composer
DEV_EXEC        := docker exec $(DEV_CONTAINER)
COMPOSER        := $(DEV_EXEC) composer

# Image-Builds nutzen nie den Docker-Build-Cache: er wird vor dem Build geleert und danach wieder — auch wenn der
# Build scheitert; es zählt dessen Exit-Code. Gebaut wird im eigenen Builder (Speicherlimit BUILDER_MEMORY), geleert
# nur dieser — nie der Standard-Builder „default“ von Docker. --pull: das Basis-Image immer frisch.
BUILDER        ?= $(PREFIX)-bau
BUILDER_MEMORY ?= 4g
DEV_MEMORY     ?= 2g
ENSURE_BUILDER := docker buildx inspect $(BUILDER) >/dev/null 2>&1 \
	|| docker buildx create --name $(BUILDER) --driver docker-container --driver-opt memory=$(BUILDER_MEMORY) >/dev/null
BUILD := docker buildx build --builder $(BUILDER) --load --no-cache --pull
FREE_BUILD_CACHE := docker buildx prune --builder $(BUILDER) -af >/dev/null || echo "Warnung: Build-Cache nicht geleert" >&2
LABEL_DEV := --label dev-umgebung.projekt=php-service-kit
# Woraus die Dev-Umgebung entsteht: Dockerfile und composer.json/composer.lock (dev-up installiert vendor/ daraus).
# Ihr Hash ist ein Label des Dev-Images; dev-ensure baut neu, wenn der laufende Container ein anderes trägt — so läuft
# keine Prüfung auf einem Image oder vendor/, das älter ist als Dockerfile oder Abhängigkeiten.
DEV_INPUTS       := Dockerfile composer.json composer.lock
DEV_INPUTS_HASH   = $(shell sha256sum $(sort $(wildcard $(DEV_INPUTS))) | sha256sum | cut -c1-16)
LABEL_DEV_INPUTS  = --label dev-umgebung.eingaben=$(DEV_INPUTS_HASH)
# Das Dev-Image vor einem Neubau; dev-up entfernt es, sobald der neue Container läuft (sonst läuft die Platte voll).
DEV_IMAGE_BEFORE = $(shell docker image inspect -f '{{.Id}}' $(DEV_IMAGE) 2>/dev/null)

# Die Abdeckungsdaten der Tests; `coverage` liest sie, ohne die Tests erneut zu fahren.
COVERAGE_DIR := var/coverage

# Der Wegwerf-Broker von test-integration: RabbitMQ in der Version des Stacks, Aufbau mit rabbitmq-setup aus
# go-service-kit in der Version, die my-entertainment nutzt (Vorhaben 070).
BROKER_IMAGE   := rabbitmq:4.4.1-management
BROKER         := $(PREFIX)-rabbitmq
BROKER_NETWORK := $(PREFIX)-messaging
BROKER_MEMORY  ?= 512m
TEST_REGISTRY  := tests/Integration/Messaging/registry
SETUP_IMAGE    ?= $(PREFIX)-rabbitmq-setup:v0.6.0
SETUP_SOURCE   := https://github.com/ingogascher/go-service-kit.git\#v0.6.0

entfaellt = @echo "  $@: entfällt — $(1)"

.PHONY: help test-namen quality quality-ci cs cs-fast audit tests lint format typecheck complexity dead-code duplication \
	architecture policy deps-audit secrets outdated test-unit test-integration test-contract test-e2e coverage \
	rabbitmq-setup-image dev-ensure dev-up dev-down dev-shell install update

help: ## Diese Hilfe
	@grep -E '^[a-zA-Z0-9_-]+:.*?## .*$$' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2}'

# --- Gate ---------------------------------------------------------------------------------------

quality: cs audit tests ## Komplettes Gate — vor jedem Push und jedem Tag

quality-ci: export GATE_CI := 1
quality-ci: cs audit tests ## Dasselbe Gate, wie es die CI fährt (outdated nur Warnung)

# Nichts davon kompiliert; die Typprüfungen (phpstan, psalm) bleiben draußen.
cs-fast: test-namen lint complexity duplication architecture ## Schnelle Prüfung ohne Typprüfung

cs: lint typecheck complexity dead-code duplication architecture policy ## Statische Prüfung

lint: dev-ensure ## phpcs (PSR-12 + strict_types), hadolint über das Dockerfile
	$(DEV_EXEC) vendor/bin/phpcs
	$(DEV_EXEC) hadolint Dockerfile

format: dev-ensure ## Coding-Standard automatisch korrigieren (phpcbf; Exit 1 heißt „etwas korrigiert“; kein Gate-Schritt)
	$(DEV_EXEC) vendor/bin/phpcbf || [ $$? -eq 1 ]

typecheck: dev-ensure ## phpstan und psalm
	$(DEV_EXEC) vendor/bin/phpstan analyse --no-progress --memory-limit=512M
	$(DEV_EXEC) vendor/bin/psalm --no-progress --no-cache

complexity: dev-ensure ## phpmd (codesize, design, cleancode, naming, unusedcode — phpmd.xml.dist)
	$(DEV_EXEC) vendor/bin/phpmd analyze --no-progress --format text --ruleset phpmd.xml.dist src tests

dead-code:
	$(call entfaellt,Bibliothek: ihre öffentliche API nutzen erst die Services; ungenutzte private Teile meldet phpstan in typecheck)

duplication: dev-ensure ## jscpd über src und tests gegen die Baseline (scripts/jscpd-baseline.mjs)
	$(DEV_EXEC) node scripts/jscpd-baseline.mjs

architecture:
	$(call entfaellt,nur eine Schicht — deptrac prüft erst etwas bei mehreren Teilen in src/)

policy:
	$(call entfaellt,keine eigene Regel)

audit: deps-audit secrets outdated ## Abhängigkeiten und Geheimnisse

# Braucht das Netz (Advisory-Datenbank von Packagist); nicht erreichbar = rot (config.audit.ignore-unreachable).
deps-audit: dev-ensure ## Bekannte Lücken der Abhängigkeiten aus composer.lock (composer audit)
	$(COMPOSER) audit --locked --no-interaction

secrets: dev-ensure ## gitleaks über die ganze Git-Historie
	$(DEV_EXEC) gitleaks git . --no-banner --redact

# Braucht das Netz. Eine neuere Version zählt erst ab sieben Tagen Alter (policy.cooldown in composer.json, gilt auch für
# composer update); in der CI (GATE_CI) nur Warnung.
outdated: dev-ensure ## Direkte Abhängigkeiten hinter der neuesten Version ab sieben Tagen (composer outdated)
	@$(COMPOSER) outdated --direct --strict --no-interaction \
		|| { [ "$(GATE_CI)" = 1 ] && echo "Warnung: veraltete Abhängigkeiten (CI)" >&2; }

# --- Tests: offline und deterministisch; die Suite läuft je Gate einmal, coverage liest diesen Lauf ----------

tests: test-namen test-unit test-integration test-contract test-e2e coverage ## Alle Tests

test-namen: ## Namen je Clone (tests/clone-namen.sh, auf dem Host, ohne Container)
	@bash tests/clone-namen.sh

test-unit: dev-ensure ## Tests ohne Broker und Datenbank (schreibt die Abdeckung)
	$(DEV_EXEC) vendor/bin/phpunit --testsuite unit --coverage-php $(COVERAGE_DIR)/unit.cov

# Ein Wegwerf-RabbitMQ in einem eigenen Netz, Topologie und Benutzer wie im Stack: rabbitmq-setup aus go-service-kit
# baut sie aus der Test-Registry (tests/Integration/Messaging/registry). Der Dev-Container tritt dem Netz bei, die Tests
# melden sich als kit-test und kit-statistics an (ohne Anlegerecht); Passwörter je Lauf zufällig. Broker und Netz gehen danach wieder weg,
# auch wenn die Tests scheitern — es zählt deren Exit-Code.
test-integration: dev-ensure rabbitmq-setup-image ## Tests gegen einen Wegwerf-RabbitMQ mit der Topologie aus der Test-Registry
	@admin=$$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n'); service=$$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n'); \
	docker rm -fv $(BROKER) >/dev/null 2>&1; docker network rm $(BROKER_NETWORK) >/dev/null 2>&1; \
	docker network create $(LABEL_DEV) $(BROKER_NETWORK) >/dev/null \
	&& docker run -d --name $(BROKER) $(LABEL_DEV) --memory=$(BROKER_MEMORY) --network $(BROKER_NETWORK) \
		--network-alias rabbitmq -e RABBITMQ_DEFAULT_USER=admin -e RABBITMQ_DEFAULT_PASS=$$admin $(BROKER_IMAGE) >/dev/null \
	&& docker run --rm $(LABEL_DEV) --network $(BROKER_NETWORK) -v "$(CURDIR)/$(TEST_REGISTRY):/registry:ro" \
		-e RABBITMQ_MANAGEMENT_URL=http://rabbitmq:15672 -e RABBITMQ_DEFAULT_USER=admin -e RABBITMQ_DEFAULT_PASS=$$admin \
		-e EVENT_REGISTRY=/registry/event-registry.yaml -e RABBITMQ_STACK_SERVICES="kit-test kit-statistics" \
		-e KIT_TEST_RABBITMQ_PASSWORD=$$service -e KIT_STATISTICS_RABBITMQ_PASSWORD=$$service -e RABBITMQ_SETUP_TIMEOUT=120s -e OTEL_SERVICE_NAME=rabbitmq-setup \
		-e OTEL_RESOURCE_ATTRIBUTES=deployment.environment.name=test -e OTEL_TRACES_EXPORTER=none $(SETUP_IMAGE) \
	&& docker network connect $(BROKER_NETWORK) $(DEV_CONTAINER) \
	&& docker exec -e KIT_RABBITMQ_HOST=rabbitmq -e KIT_RABBITMQ_ADMIN_USER=admin -e KIT_RABBITMQ_ADMIN_PASSWORD=$$admin \
		-e KIT_RABBITMQ_PASSWORD=$$service $(DEV_CONTAINER) \
		vendor/bin/phpunit --testsuite integration --coverage-php $(COVERAGE_DIR)/integration.cov; \
	status=$$?; docker network disconnect $(BROKER_NETWORK) $(DEV_CONTAINER) >/dev/null 2>&1; \
	docker rm -fv $(BROKER) >/dev/null 2>&1; docker network rm $(BROKER_NETWORK) >/dev/null 2>&1; exit $$status

# Das Image von rabbitmq-setup für test-integration: einmal aus dem Tag von go-service-kit gebaut (ohne Cache, räumt auf
# wie jeder Build), danach wiederverwendet.
rabbitmq-setup-image: ## Image von rabbitmq-setup (go-service-kit) für die Tests bauen, wenn es fehlt
	@docker image inspect $(SETUP_IMAGE) >/dev/null 2>&1 || { $(ENSURE_BUILDER); $(FREE_BUILD_CACHE); \
		$(BUILD) $(LABEL_DEV) --target runtime -f cmd/rabbitmq-setup/Dockerfile -t $(SETUP_IMAGE) '$(SETUP_SOURCE)'; \
		status=$$?; $(FREE_BUILD_CACHE); exit $$status; }

test-contract:
	$(call entfaellt,noch keine Events)

test-e2e:
	$(call entfaellt,Bibliothek ohne laufende Anwendung)

coverage: dev-ensure ## Zeilenabdeckung je Namespace aus den Läufen oben; rot unter der Untergrenze in bin/coverage-by-package
	$(DEV_EXEC) php bin/coverage-by-package $(COVERAGE_DIR)/unit.cov $(COVERAGE_DIR)/integration.cov

install: dev-ensure ## composer install
	$(COMPOSER) install --no-interaction

update: dev-ensure ## composer update (in den Grenzen von composer.json)
	$(COMPOSER) update --no-interaction

# --- Dev-Container ------------------------------------------------------------------------------
# Läuft als Benutzer des Hosts; vendor/ liegt im Arbeitsbaum (Bind-Mount), Composers Cache in einem benannten Volume.

dev-ensure: ## Dev-Container (neu) starten, wenn er fehlt oder sein Image veraltet ist
	@docker ps --filter name=^/$(DEV_CONTAINER)$$ --filter label=dev-umgebung.eingaben=$(DEV_INPUTS_HASH) \
		--format '{{.Names}}' | grep -q . \
		|| $(MAKE) dev-up

dev-up: ## Dev-Container bauen und (neu) starten, composer-Abhängigkeiten installieren
	$(ENSURE_BUILDER); $(FREE_BUILD_CACHE); $(BUILD) $(LABEL_DEV) $(LABEL_DEV_INPUTS) -t $(DEV_IMAGE) .; \
		status=$$?; $(FREE_BUILD_CACHE); exit $$status
	-docker rm -fv $(DEV_CONTAINER) 2>/dev/null
	docker volume create $(LABEL_DEV) $(COMPOSER_VOLUME) >/dev/null
	docker run -d --name $(DEV_CONTAINER) --memory=$(DEV_MEMORY) --security-opt no-new-privileges $(LABEL_DEV) \
		--user "$$(id -u):$$(id -g)" -e HOME=/tmp -v $(COMPOSER_VOLUME):/composer \
		-v "$(CURDIR)":/app -w /app $(DEV_IMAGE) sleep infinity
	$(COMPOSER) install --no-interaction --no-progress
	@before='$(DEV_IMAGE_BEFORE)'; now=$$(docker image inspect -f '{{.Id}}' $(DEV_IMAGE)); \
		if [ -n "$$before" ] && [ "$$before" != "$$now" ]; then \
			docker rmi "$$before" >/dev/null && echo "vorheriges Dev-Image $$before entfernt" \
				|| echo "vorheriges Dev-Image $$before bleibt (noch in Gebrauch)"; \
		fi
	@echo "Dev-Container '$(DEV_CONTAINER)' läuft — weiter mit: make quality"

dev-down: ## Dev-Container entfernen (Composers Cache bleibt)
	-docker rm -fv $(DEV_CONTAINER) 2>/dev/null

dev-shell: dev-ensure ## Shell im Dev-Container
	docker exec -it $(DEV_CONTAINER) bash
