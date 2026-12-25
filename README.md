# php-service-kit

Symfony-Bundle `ingogascher/php-service-kit` mit den Bausteinen der PHP-Services aus den Microservice-Projekten von
`my-claude-template` — das PHP-Gegenstück zu `go-service-kit`. Das Bundle `Ingogascher\PhpServiceKit\PhpServiceKitBundle`
bringt Messaging (Events über RabbitMQ nach der Registry eines Vertrags-Repos, Abschnitt *Messaging*) und
Observability (Logzeilen nach dem Log-Vertrag, Trace über RabbitMQ; Abschnitt *Observability*). Lizenz: MIT (`LICENSE`).

PHP ≥ 8.5.12 mit `ext-amqp` und `ext-mbstring`, Symfony 8.2, Monolog 3, OpenTelemetry-API 1.

## Einbinden

Das Paket liegt nicht auf Packagist; ein Service holt es per Composer direkt aus dem Git-Repo, in einer Version
`vX.Y.Z`:

```json
{
    "repositories": [
        { "type": "vcs", "url": "https://github.com/ingogascher/php-service-kit.git" }
    ],
    "require": {
        "ingogascher/php-service-kit": "^0.5"
    }
}
```

Dann in `config/bundles.php`:

```php
Ingogascher\PhpServiceKit\PhpServiceKitBundle::class => ['all' => true],
```

## Messaging

Events zwischen Services über RabbitMQ nach der Registry des Vertrags-Repos, wie `go-service-kit/messaging` (v0.6.0):
Topologie, Benutzer und Rechte legt `rabbitmq-setup` (go-service-kit) beim Start des Stacks an — der Service legt nichts
an und darf es auch nicht. Das Kit bringt dazu einen Transport für Symfony Messenger mit
(`symfony/amqp-messenger`, braucht `ext-amqp`).

| Was | Wie |
|---|---|
| Anmelden | DSN `registry+amqp://<service>:<passwort>@<host>:5672/%2f` — der Benutzer ist der Name des Service in der Registry |
| Empfangen | je abonniertem Event die Queue `<service>.<event>`, ein Dauer-Consumer mit höchstens `prefetch` (10) unbestätigten Events je Queue; Bestätigung erst, wenn der Handler fertig ist |
| Zuordnung | über die Queue des Abonnements: ihr `EventDecoder` macht aus dem Body (JSON des Schemas) die Nachricht des Service — kein PHP-Klassenname im Header |
| Wiederholung | nach dem Plan (Standard 5 Versuche, Pausen 30 s, 1, 2, 4 min): das unveränderte Event mit `x-attempt` an `events.retry` in die Warte-Queue `<service>.<event>.wait.<n>`; nach dem letzten Versuch oder sofort, wenn es unlesbar oder schemawidrig ist (`UnreadableEventException`), lehnt der Worker es ab und RabbitMQ legt es in `<service>.<event>.dlq` |
| Senden | eine Nachricht, die `PublishableEvent` umsetzt (z. B. `Event::create($name, $payload)`), an den Exchange `events`: Routing-Key und `type` = Name, `message_id`, `timestamp`, `user_id` = Service, persistent; der Aufrufer erhält einen Fehler, wenn RabbitMQ nicht bestätigt (Publisher Confirms) — keine Outbox |
| Verbindung | geht sie verloren, verbindet der Worker sich nach `reconnect_interval_ms` neu; jeder gescheiterte Versuch ist eine Logzeile (`event.name` = `messaging.connection_failed`) |
| Trace | der Worker verarbeitet jedes Event in einem Span `process <event>` (Art consumer); sein Elternteil ist der W3C-Trace-Kontext aus dem Header `traceparent` der Nachricht, ohne Header beginnt ein neuer Trace. Das Senden ist ein Span `send <event>` (Art producer) im Trace der Anfrage oder des Handlers, in dem der Service sendet, ohne beides in einem neuen; jeder Empfang steht unter dem Senden. Den Sender nennt der Span des Empfangs im Attribut `messaging.sender`, aus der `user_id` der Nachricht, die RabbitMQ gegen den angemeldeten Benutzer prüft; fehlt sie, fehlt das Attribut. Ein erneuter Versuch behält Trace und Sender (Header `x-sender` in der Warte-Queue des Empfängers). Der Span des Empfangs reicht vom Empfang bis der Worker wieder in seiner Schleife ist (Handler, Bestätigung, Wiederholung); ein gescheiterter Handler setzt ihn auf Fehler, ohne den Text der Ausnahme. Die Fortsetzung beim Empfang unterstützt nur die sync-Strategie von Messenger ohne Batch-Handler (ein Span pro Worker) |
| Log | Zeilen zu Versand, Wiederholung und Fehler-Warteschlange nennen Name und Kennung des Events, nie seinen Inhalt; die Zeilen zu Wiederholung und Fehler-Warteschlange tragen die Ursache im PSR-3-Schlüssel `exception` |

Einschalten (Beispiel einer `config/packages/messenger.yaml` bzw. `php_service_kit.yaml`):

```yaml
php_service_kit:
    messaging:
        subscriptions:                       # Event der Registry => Service-ID seines EventDecoder
            entity.updated.v2: App\Messaging\EntityUpdatedDecoder
        # retry: { first_wait_ms: 30000, attempts: 5 }   # Standard; kürzer warten oder seltener versuchen geht, länger nicht
        # prefetch: 10, reconnect_interval_ms: 5000, confirm_timeout: 10

messenger:
    transports:
        events: '%env(RABBITMQ_DSN)%'          # registry+amqp://entity-api:…@rabbitmq:5672/%2f
    routing:
        Ingogascher\PhpServiceKit\Messaging\PublishableEvent: events
```

Der Worker läuft mit `bin/console messenger:consume events`. Für den Transport des Kits braucht der Service weder
`retry_strategy` noch `failure_transport`: die Wiederholung von Messenger lässt seine Events aus
(`BuiltInRetryOutsideTheRegistry`), die Fehler-Warteschlange ist die DLQ der Registry. `messenger:setup-transports`
legt für ihn nichts an. Mit eingeschaltetem Messaging setzt das Bundle `messenger.reject_redelivered_messages` auf `false`:
ein Event, das RabbitMQ nach einer abgebrochenen Verbindung erneut zustellt, wird normal verarbeitet; eine Schleife
beendet die Zustellgrenze der Queue (`x-delivery-limit`) in der DLQ. Die Einstellung gilt für alle Transporte der App; ein Service kann sie in seiner `messenger.yaml` überschreiben, dann lehnt Messenger solche Events wieder ab. Ein `EventDecoder` prüft das Event gegen sein Schema und wirft sonst `UnreadableEventException`;
`ReceivedEvent::payload()` liefert den Body als JSON-Objekt.

**Beenden:** Der Worker beendet sich auf SIGTERM (`docker stop`, Deploy) erst, wenn das laufende Event fertig ist —
aber nur mit der PHP-Erweiterung `pcntl`. Sie fehlt in den offiziellen PHP-Images; ohne sie überhört der Worker das
Signal, Docker beendet ihn nach 10 s hart, und RabbitMQ stellt das Event erneut zu. Im Dockerfile des Service:
`RUN docker-php-ext-install pcntl`. Der Worker muss das Signal selbst bekommen, also als Exec-Form ohne Shell:
`CMD ["bin/console", "messenger:consume", "events"]`. Dauert ein Handler länger als 10 s, im Compose
`stop_grace_period` höher setzen.

## Observability

Logzeilen nach dem Log-Vertrag `log-entry.v1` (`schemas/logs/` im Vertrags-Repo eines Projekts, Vorlage im Template
`my-claude-template`, `web-microservices/vertrags-vorlage`): je Eintrag eine JSON-Zeile. Der Formatter
`Ingogascher\PhpServiceKit\Observability\LogContractFormatter` für Monolog steht als Service bereit:

```yaml
# config/packages/monolog.yaml
monolog:
    handlers:
        main:
            type: stream
            path: 'php://stdout'
            level: info
            formatter: Ingogascher\PhpServiceKit\Observability\LogContractFormatter
```

| Feld | Woher |
|---|---|
| `service.name`, `service.version`, `deployment.environment.name` | `OTEL_SERVICE_NAME`, `OTEL_RESOURCE_ATTRIBUTES` (`service.version=…,deployment.environment.name=…`); ohne sie `unknown-service` und `dev` |
| `trace_id`, `span_id`, `trace_flags` | der laufende Span (OpenTelemetry-API) |
| `exception.type`, `exception.message`, `exception.stacktrace` | eine Ausnahme im Kontext-Schlüssel `exception` |
| `event.name`, `messaging.message.id`, `messaging.destination.name`, `user.id`, `http.*`, `url.path`, `service.instance.id`, `code.file.path` | gleichnamige Schlüssel im Kontext, wenn ihr Wert den Typ des Vertrags hat |
| `attributes` | `logger.name` (der Kanal), alle übrigen Schlüssel aus Kontext und `extra` — Text, Zahl, Wahrheitswert, anderes als JSON-Text; ein Name gegen das Muster des Vertrags wird verworfen und in `log.dropped_attributes` gezählt |

Platzhalter wie `{event}` in der Meldung füllt Monologs `PsrLogMessageProcessor` (in MonologBundle Standard). Den
Trace über RabbitMQ setzt der Worker des Messaging fort (Tabelle oben). Spans aufzeichnen und senden kann der Service
erst mit dem OpenTelemetry-SDK (Extension `opentelemetry`, Pakete `open-telemetry/sdk` und ein Exporter); ohne SDK
bleiben die Spans des Kits ohne Wirkung.

### Versand der Spans nach der Antwort

Das SDK sendet in der Anfrage, sobald ein Bündel voll ist (Vorgabe 512 Spans) oder beim Ende eines Spans die Wartezeit um
ist (5 s); der Benutzer wartet dann mit, bei einem langsamen Collector bis zu dessen Zeitgrenze. Listen mit vielen
Datenbankabfragen erreichen das leicht. Für den Web-Container deshalb:

```yaml
environment:
  OTEL_BSP_MAX_QUEUE_SIZE: 2048
  OTEL_BSP_MAX_EXPORT_BATCH_SIZE: 2048   # so groß wie die Warteschlange
  OTEL_BSP_SCHEDULE_DELAY: 60000         # Millisekunden, länger als die längste Anfrage
```

Gesendet wird dann am Ende des Requests; unter PHP-FPM hat Symfony die Antwort da schon abgeschickt. Die Grenze: Erzeugt
eine Anfrage mehr Spans, als die Warteschlange fasst, oder dauert sie länger als die Wartezeit, sendet das SDK wieder
mittendrin. Ein Worker, der dauerhaft läuft, behält die Vorgaben: Dort wartet niemand auf eine Antwort.

## Quality Gate

Alles läuft im Dev-Container (`make dev-up` baut ihn, `make dev-down` entfernt ihn), nie mit lokalem PHP.

| Befehl | Was |
|---|---|
| `make quality` | komplettes Gate: cs → audit → tests — vor jedem Push und jedem Tag |
| `make quality-ci` | dasselbe Gate wie in der CI: veraltete Abhängigkeiten warnen nur |
| `make cs-fast` | schnelle Prüfung ohne Typprüfung und Tests (lint, complexity, duplication) |
| `make test-namen` | Namen je Clone: alles, was `make` anlegt, trägt die Kennung des Clones (ohne Container) |
| `make format` | Coding-Standard korrigieren (phpcbf) |
| `make help` | alle Ziele |

Die Schritte: `lint` (phpcs PSR-12 + strict_types, hadolint), `typecheck` (phpstan, psalm), `complexity` (phpmd),
`duplication` (jscpd; neue Kopien rot, angenommene stünden in `jscpd-baseline.json`), `deps-audit`
(composer audit), `secrets` (gitleaks über die Historie), `outdated` (composer outdated, neuere Versionen ab sieben Tagen Alter), `test-unit` (phpunit mit
Abdeckung), `test-integration` (phpunit gegen ein Wegwerf-RabbitMQ im eigenen Docker-Netz: Topologie und Benutzer
baut `rabbitmq-setup` aus `go-service-kit` v0.6.0 aus der Test-Registry unter `tests/Integration/Messaging/registry`;
das Image baut `make rabbitmq-setup-image` nur, wenn es fehlt), `coverage` (Untergrenze in `bin/coverage-by-package`,
über beide Testläufe). `dead-code`, `architecture`, `policy`, `test-contract` und `test-e2e` entfallen vorerst; `make`
nennt je den Grund.

Die CI (`.github/workflows/ci.yml`) fährt `make quality-ci` beim Versions-Tag (`v*`) und von Hand.
