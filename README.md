# php-service-kit

Symfony-Bundle `ingogascher/php-service-kit` mit den Bausteinen der PHP-Services aus den Microservice-Projekten von
`my-claude-template` — das PHP-Gegenstück zu `go-service-kit`. Geplant: Messaging (RabbitMQ, Aufbau nach der
Registry eines Vertrags-Repos) und Observability (OpenTelemetry). Bisher steht nur das Gerüst: das Bundle
`Ingogascher\PhpServiceKit\PhpServiceKitBundle` ohne eigene Dienste. Lizenz: MIT (`LICENSE`).

PHP ≥ 8.5.12, Symfony 8.2.

## Einbinden

Das Paket liegt nicht auf Packagist; ein Service holt es per Composer direkt aus dem Git-Repo, in einer Version
`vX.Y.Z`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/ingogascher/php-service-kit.git" }
    ],
    "require": {
        "ingogascher/php-service-kit": "^0.1"
    }
}
```

Dann in `config/bundles.php`:

```php
Ingogascher\PhpServiceKit\PhpServiceKitBundle::class => ['all' => true],
```

## Quality Gate

Alles läuft im Dev-Container (`make dev-up` baut ihn, `make dev-down` entfernt ihn), nie mit lokalem PHP.

| Befehl | Was |
|---|---|
| `make quality` | komplettes Gate: cs → audit → tests — vor jedem Push und jedem Tag |
| `make quality-ci` | dasselbe Gate wie in der CI: veraltete Abhängigkeiten warnen nur |
| `make cs-fast` | schnelle Prüfung ohne Typprüfung und Tests (lint, complexity, duplication) |
| `make format` | Coding-Standard korrigieren (phpcbf) |
| `make help` | alle Ziele |

Die Schritte: `lint` (phpcs PSR-12 + strict_types, hadolint), `typecheck` (phpstan, psalm), `complexity` (phpmd),
`duplication` (jscpd; neue Kopien rot, angenommene stünden in `jscpd-baseline.json`), `deps-audit`
(composer audit), `secrets` (gitleaks über die Historie), `outdated` (composer outdated), `test-unit` (phpunit mit
Abdeckung), `coverage` (Untergrenze in `bin/coverage-by-package`). `dead-code`, `architecture`, `policy`,
`test-integration`, `test-contract` und `test-e2e` entfallen vorerst; `make` nennt je den Grund.

Die CI (`.github/workflows/ci.yml`) fährt `make quality-ci` beim Versions-Tag (`v*`) und von Hand.
