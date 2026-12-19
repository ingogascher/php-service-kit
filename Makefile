# php-service-kit — Quality Gate des Kit-Repos (Composer-Paket ingogascher/php-service-kit, ein Symfony-Bundle).
#
#   quality    = cs → audit → tests   (billig vor teuer; make bricht beim ersten Fehler ab)
#   quality-ci = dasselbe Gate, wie es die CI fährt: veraltete Abhängigkeiten warnen nur
#   cs-fast    = alles aus cs, das nicht kompiliert — die schnelle Prüfung zwischendurch, nie ein Gate-Schritt
#
# Jeder composer- und php-Aufruf und jede Prüfung läuft im Dev-Container (`dev-up`), nie mit lokalem PHP. Vorbild:
# entity-api in my-entertainment, verkleinert auf ein Bundle ohne App — keine Datenbank, kein Laufzeit-Image.

DEV_IMAGE       := php-service-kit-build
DEV_CONTAINER   := php-service-kit-dev
COMPOSER_VOLUME := php-service-kit-composer
DEV_EXEC        := docker exec $(DEV_CONTAINER)
COMPOSER        := $(DEV_EXEC) composer

# Image-Builds nutzen nie den Docker-Build-Cache: er wird vor dem Build geleert und danach wieder — auch wenn der
# Build scheitert; es zählt dessen Exit-Code. Gebaut wird im eigenen Builder (Speicherlimit BUILDER_MEMORY), geleert
# nur dieser — nie der Standard-Builder „default“ von Docker. --pull: das Basis-Image immer frisch.
BUILDER        ?= bau-php-service-kit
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

entfaellt = @echo "  $@: entfällt — $(1)"

.PHONY: help quality quality-ci cs cs-fast audit tests lint format typecheck complexity dead-code duplication \
	architecture policy deps-audit secrets outdated test-unit test-integration test-contract test-e2e coverage \
	dev-ensure dev-up dev-down dev-shell install update

help: ## Diese Hilfe
	@grep -E '^[a-zA-Z0-9_-]+:.*?## .*$$' $(MAKEFILE_LIST) \
		| awk 'BEGIN {FS = ":.*?## "}; {printf "  \033[36m%-16s\033[0m %s\n", $$1, $$2}'

# --- Gate ---------------------------------------------------------------------------------------

quality: cs audit tests ## Komplettes Gate — vor jedem Push und jedem Tag

quality-ci: export GATE_CI := 1
quality-ci: cs audit tests ## Dasselbe Gate, wie es die CI fährt (outdated nur Warnung)

# Nichts davon kompiliert; die Typprüfungen (phpstan, psalm) bleiben draußen.
cs-fast: lint complexity duplication architecture ## Schnelle Prüfung ohne Typprüfung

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

# Braucht das Netz. In der CI (GATE_CI) nur Warnung.
outdated: dev-ensure ## Direkte Abhängigkeiten hinter der neuesten Version (composer outdated)
	@$(COMPOSER) outdated --direct --strict --no-interaction \
		|| { [ "$(GATE_CI)" = 1 ] && echo "Warnung: veraltete Abhängigkeiten (CI)" >&2; }

# --- Tests: offline und deterministisch; die Suite läuft je Gate einmal, coverage liest diesen Lauf ----------

tests: test-unit test-integration test-contract test-e2e coverage ## Alle Tests

test-unit: dev-ensure ## Tests ohne Broker und Datenbank (schreibt die Abdeckung)
	$(DEV_EXEC) vendor/bin/phpunit --testsuite unit --coverage-php $(COVERAGE_DIR)/unit.cov

test-integration:
	$(call entfaellt,noch kein Messaging — der Wegwerf-Broker kommt mit dem Vorhaben dazu)

test-contract:
	$(call entfaellt,noch keine Events)

test-e2e:
	$(call entfaellt,Bibliothek ohne laufende Anwendung)

coverage: dev-ensure ## Zeilenabdeckung je Namespace aus dem Lauf oben; rot unter der Untergrenze in bin/coverage-by-package
	$(DEV_EXEC) php bin/coverage-by-package $(COVERAGE_DIR)/unit.cov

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
