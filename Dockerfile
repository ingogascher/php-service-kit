# syntax=docker/dockerfile:1
# Dev-Container des Kit-Repos (Makefile `dev-up`): PHP und die Werkzeuge des Gates; die Quellen kommen per Bind-Mount,
# vendor/ installiert `make dev-up` im Arbeitsbaum. Das Kit ist ein Bundle — es gibt kein ausgeliefertes Image.
# Dieselben Versionen wie entity-api in my-entertainment (PHP, composer, Werkzeuge); Binärdateien mit Prüfsumme.

# Node.js für jscpd und scripts/jscpd-baseline.mjs aus dem offiziellen Image der aktuellen LTS; nur seine Dateien
# werden kopiert.
FROM node:26.15.1-trixie-slim AS node
RUN DEBIAN_FRONTEND=noninteractive apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y \
 && rm -rf /var/lib/apt/lists/*

# Dasselbe PHP-Image wie die Services, die das Bundle einbinden (FrankenPHP 1.14.2 auf PHP 8.5.14, Debian 13 trixie):
# das volle Tag, jeder Build holt es frisch (`--pull`). Mitgebracht: install-php-extensions.
FROM dunglas/frankenphp:1.14.2-php8.5.14-trixie AS dev
ARG HADOLINT_VERSION=2.17.0
ARG HADOLINT_SHA256=f6b18723466c74b16396a3d9a7018a7822592978a7246ddb6f4e2de1357706b3
ARG GITLEAKS_VERSION=8.30.1
ARG GITLEAKS_SHA256=551f6fc83ea457d62a0d98237cbad105af8d557003051f41f3e7ca7b3f2470eb
ARG JSCPD_VERSION=5.4.4
RUN DEBIAN_FRONTEND=noninteractive apt-get update \
 && DEBIAN_FRONTEND=noninteractive apt-get upgrade -y \
 && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends curl git unzip \
 && rm -rf /var/lib/apt/lists/*
# zip für composer, pcov für die Abdeckung, amqp für Messenger mit RabbitMQ (symfony/amqp-messenger)
RUN mv "$PHP_INI_DIR/php.ini-development" "$PHP_INI_DIR/php.ini" \
 && install-php-extensions zip pcov amqp
COPY --from=composer:2.11.4 /usr/bin/composer /usr/bin/composer
# jscpd auf Node.js aus der node-Stufe; npm wird nur zum Installieren gebraucht und geht wieder.
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN node /usr/local/lib/node_modules/npm/bin/npm-cli.js install -g "jscpd@${JSCPD_VERSION}" \
 && node /usr/local/lib/node_modules/npm/bin/npm-cli.js cache clean --force \
 && rm -rf /usr/local/lib/node_modules/npm
SHELL ["/bin/bash", "-o", "pipefail", "-c"]
RUN curl -fsSL -o /usr/local/bin/hadolint \
        "https://github.com/hadolint/hadolint/releases/download/v${HADOLINT_VERSION}/hadolint-linux-x86_64" \
 && echo "${HADOLINT_SHA256}  /usr/local/bin/hadolint" | sha256sum -c - \
 && chmod 755 /usr/local/bin/hadolint \
 && curl -fsSL -o /tmp/gitleaks.tar.gz \
        "https://github.com/gitleaks/gitleaks/releases/download/v${GITLEAKS_VERSION}/gitleaks_${GITLEAKS_VERSION}_linux_x64.tar.gz" \
 && echo "${GITLEAKS_SHA256}  /tmp/gitleaks.tar.gz" | sha256sum -c - \
 && tar -xzf /tmp/gitleaks.tar.gz -C /usr/local/bin gitleaks \
 && rm /tmp/gitleaks.tar.gz
# Composers Cache liegt in einem benannten Volume hier; der Dev-Container läuft als Benutzer des Hosts.
RUN mkdir -p /composer && chmod 1777 /composer
ENV COMPOSER_HOME=/composer
WORKDIR /app
# Ohne Angabe nie als root; `make dev-up` startet mit dem Benutzer des Hosts.
USER 65534:65534
