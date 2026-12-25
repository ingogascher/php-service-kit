# Changelog

## 0.5.0 — 2026-12-25

Events sind im Trace vom Senden bis zum Empfangen zu sehen, wie in `go-service-kit` v0.10.0 (Vorhaben 057 der Workbench).

- Das Senden ist ein Span `send <event>` im Trace der Anfrage oder des Handlers, in dem der Service sendet, ohne beides in einem
  neuen Trace. Die Nachricht trägt ihn im Header `traceparent`; der Empfang steht unter dem Senden (bisher begann er bei einem
  Event aus einem PHP-Service einen eigenen Trace).
- Der Span des Empfangs nennt den Sender im Attribut `messaging.sender`, auch bei einem erneuten Versuch (Header `x-sender` in
  der Warte-Queue des Empfängers). `ReceivedEventStamp` hat dafür das neue, optionale Feld `sender`.
- Gate: `outdated` und `composer update` nehmen eine neuere Version erst ab sieben Tagen Alter (`policy.cooldown`).

### Umstieg

Ein Service hebt in `composer.json` die Version auf `^0.5` (`^0.4` lässt 0.5.0 nicht zu). Am Code ist nichts zu tun. Aufgezeichnet
wird nur mit dem OpenTelemetry-SDK im Service.

## 0.4.1 — 2026-12-25

Doku und Entwicklungswerkzeuge (phpunit 13.5.5, psalm 7.51.0, phpstan) (Vorhaben 053 der Workbench), README: Der Worker braucht `pcntl`, um auf SIGTERM geordnet zu enden; mit welchen
`OTEL_BSP_*` die Spans erst nach der Antwort gesendet werden.

## 0.4.0 — 2026-12-20

- Dev-Container, Image, Wegwerf-Broker, Netz, setup-Image und Builder tragen die Kennung des Clones im Namen
  (`php-service-kit-<kennung>-…`, Kennung: 8 Zeichen sha256 über den Pfad des Clones; `make test-namen`). Zwei Clones auf
  einem Host teilen nichts mehr (Vorhaben 044 der Workbench). Werte von der Befehlszeile gehen weiter vor. Der composer-Cache (`php-service-kit-composer`) bleibt je Kit geteilt.

### Umstieg
Einmalig die Reste unter den alten festen Namen entfernen (fehlt einer, überspringen):

```sh
docker rm -f php-service-kit-dev php-service-kit-rabbitmq
docker network rm php-service-kit-messaging
docker rmi php-service-kit-build php-service-kit-rabbitmq-setup:v0.6.0
docker buildx rm bau-php-service-kit
```

Wird ein Clone verschoben, ändert sich seine Kennung; die alten Reste findet `docker ps -a --filter name=php-service-kit-`.

## 0.3.0 — 2026-12-20

- Observability (my-entertainment, Vorhaben 071): Monolog-Formatter `Observability\LogContractFormatter` nach dem
  Log-Vertrag `log-entry.v1` — Herkunft aus `OTEL_SERVICE_NAME`/`OTEL_RESOURCE_ATTRIBUTES`, Trace des laufenden Spans,
  Ausnahme in den Feldern des Vertrags; vom Bundle als Service registriert. `attributes` hält samt `logger.name`
  höchstens 64 Einträge (`maxProperties` des Vertrags).
- Messaging: die Zeilen zu Wiederholung und Fehler-Warteschlange geben die Ursache im Kontext-Schlüssel `exception`
  weiter statt als `exception.type`/`exception.message`; die Meldung nennt den Text der Ausnahme nicht mehr.
- Messaging: der Worker verarbeitet ein Event in einem Span `process <event>`, dessen Elternteil der `traceparent` der
  Nachricht ist; ohne Header ein neuer Trace.
- Tests prüfen gegen eine Kopie des Log-Vertrags aus der Vertrags-Vorlage von `my-claude-template` (v2.17.0).

### Umstieg

- Neu in `require`: `monolog/monolog` ^3, `open-telemetry/api` ^1, `ext-mbstring`.

## 0.2.1 — 2026-12-20

- Dev-Container (`Dockerfile`): das Aktualisieren der Systempakete ist wieder die erste Anweisung nach `FROM`; die
  `ARG`-Zeilen stehen danach (Prüfung der Systempakete aus my-claude-template, `pruefe-systempakete.sh`).

## 0.2.0 — 2026-12-19

- Messaging nach der Registry, wie `go-service-kit/messaging` v0.6.0 (my-entertainment, Vorhaben 070): Transport
  `registry+amqp://<service>:<passwort>@…` für Symfony Messenger (`symfony/amqp-messenger`, `ext-amqp`), der nichts
  anlegt; Dauer-Consumer mit höchstens 10 unbestätigten Events, Bestätigung nach dem Handler; Zuordnung über die Queue
  des Abonnements (`php_service_kit.messaging.subscriptions`, `EventDecoder`); Wiederholung nach dem Plan (5 Versuche,
  30 s, 1, 2, 4 min) über `events.retry`, danach oder bei einem unlesbaren Event die DLQ; Senden mit Publisher
  Confirms (`PublishableEvent`, `Event::create`), ohne Outbox; Neuverbinden mit einer Logzeile je gescheitertem
  Versuch; keine Logzeile nennt den Inhalt eines Events.
- Ein Decoder, der mit einem anderen Fehler als `UnreadableEventException` scheitert, beendet den Worker nicht: das
  Event geht wie ein unlesbares in die DLQ. Kopien in einen `failure_transport` des Service entstehen nicht.
- Neues Gate-Ziel `test-integration` gegen ein Wegwerf-RabbitMQ, Topologie aus `rabbitmq-setup` (go-service-kit
  v0.6.0); Dev-Image mit `ext-amqp`.

### Umstieg

- `ext-amqp` ist jetzt Pflicht, auch ohne Messaging: das Paket verlangt es samt `symfony/messenger`,
  `symfony/amqp-messenger` und `symfony/event-dispatcher` in `require`. Das Image des Service braucht die Extension.

## 0.1.1 — 2026-12-19

- Repo öffentlich; die CI läuft jetzt auch beim Versions-Tag (`v*`), nicht nur von Hand. Einbinden im README per
  HTTPS statt SSH.

## 0.1.0 — 2026-12-19

Gerüst des Kits: Composer-Paket `ingogascher/php-service-kit` (Symfony-Bundle), `PhpServiceKitBundle` ohne eigene
Dienste, ein Test, der das Bundle in einem Kernel bootet, Quality Gate im Dev-Container und CI von Hand.
