# Security policy

## Supported versions

Security reports are evaluated against the current default branch. No backport schedule is published for older releases; use the latest compatible release and verify the installed package version.

## Report a vulnerability

Report suspected vulnerabilities privately to [security@localzet.com](mailto:security@localzet.com). Do not publish exploit details in an issue, discussion, or pull request. Include the affected `triangle/pusher` version, PHP and Triangle Engine versions, the WebSocket or HTTP event-trigger path, impact, and a minimal reproduction using synthetic data. Do not send app secrets, signatures, credentials, customer data, or production traffic.

Reports are investigated as availability permits. No response-time or remediation SLA is published. Coordinate public disclosure after a fix or mitigation is available.

## Deployment boundary

This package is a single-process protocol-compatible server, not a hosted service. Application operators remain responsible for channel authorization, credential handling, TLS, trusted proxy configuration, origin policy, request limits, and network exposure. Do not expose app secrets to untrusted clients.

Presence state is bounded by the configured `max_presence_user_info_bytes`, `max_presence_subscriptions_per_channel`, `max_presence_subscriptions`, and `max_presence_state_bytes` limits. The defaults cap encoded `user_info` at 1 KiB, a channel at 500 active subscriptions, the process at 10,000 active presence subscriptions, and signed `channel_data` at 16 MiB total. Increase them only after sizing memory and checking the response-buffer limits of the host runtime.

HTTP event signatures are valid for a 600-second freshness window and are not single-use. A captured signed request can be replayed during that window. Protect requests with TLS, redact query strings from logs, and use idempotent downstream event handling when duplicate delivery would be harmful.

---

# Политика безопасности

## Поддерживаемые версии

Сообщения о безопасности рассматриваются для текущей основной ветки. График переноса исправлений на старые версии не опубликован; используйте совместимый актуальный релиз и проверьте установленную версию пакета.

## Сообщить об уязвимости

Отправьте сообщение конфиденциально на [security@localzet.com](mailto:security@localzet.com). Не публикуйте детали эксплуатации в issue, обсуждении или pull request. Укажите версию `triangle/pusher`, PHP и Triangle Engine, путь WebSocket или HTTP event trigger, влияние проблемы и минимальное воспроизведение на синтетических данных. Не отправляйте app secrets, подписи, учётные данные, данные клиентов или production-трафик.

Сообщения рассматриваются по мере доступности команды; сроки ответа и исправления не обещаются. Согласуйте публичное раскрытие после появления исправления или меры снижения риска.

## Граница ответственности при эксплуатации

Пакет реализует совместимый сервер для одного процесса, а не размещённую услугу. Оператор отвечает за авторизацию каналов, хранение учётных данных, TLS, доверенные прокси, политику Origin, ограничения запросов и сетевую доступность. Не раскрывайте app secrets недоверенным клиентам.

Presence-состояние ограничивают параметры `max_presence_user_info_bytes`, `max_presence_subscriptions_per_channel`, `max_presence_subscriptions` и `max_presence_state_bytes`. По умолчанию JSON-кодированный `user_info` ограничен 1 КиБ, канал — 500 активными подписками, процесс — 10 000 активными presence-подписками, а суммарный подписанный `channel_data` — 16 МиБ. Повышайте эти значения после оценки памяти и лимитов буфера ответов host-runtime.

Подпись HTTP event-запроса действует в окне свежести 600 секунд и не является одноразовой. Перехваченный запрос можно повторить в это время. Используйте TLS, скрывайте query-строки в журналах и делайте последующую обработку событий идемпотентной, если дубли могут навредить.
