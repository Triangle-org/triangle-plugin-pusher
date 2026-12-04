# Triangle Pusher

Triangle Pusher is a single-process realtime server for Triangle applications. It implements a documented subset of the Pusher Channels WebSocket protocol v7 and the Pusher HTTP event trigger endpoint, so existing Pusher Channels clients and server libraries can connect by using the app key, host, port, and TLS configuration described below.

The current release is [`1.0.0`](https://github.com/Triangle-org/triangle-plugin-pusher/releases/tag/v1.0.0). It implements the protocol subset listed below; review the explicit limitations before deployment.

This is an implementation of protocol compatibility, not a hosted Pusher service. Channel authorization remains the application’s responsibility. The server keeps subscriptions in process memory and requires exactly one worker; it does not provide cross-process or multi-instance fan-out.

The package is not registered on Packagist. Install it from its GitHub VCS repository; repository access is required.

## Requirements and installation

- PHP 8.1 or newer
- Triangle Engine 9.x, which uses Localzet Server 7.x
- Composer

```sh
composer config repositories.triangle-pusher vcs https://github.com/Triangle-org/triangle-plugin-pusher
composer require triangle/pusher:^1.0
```

The plugin configuration is copied from `src/Pusher/Config` by the Triangle plugin installer. Keep `enable` set to `false` until credentials and the application authorization handler are configured.

## Configuration

Set credentials in the service environment. There are no built-in or placeholder credentials.

```dotenv
PUSHER_LISTEN=tcp://127.0.0.1:3131
PUSHER_APP_ID=42
PUSHER_APP_KEY=replace-with-public-app-key
PUSHER_APP_SECRET=replace-with-a-long-random-secret
```

Then enable the plugin in the host application’s copied config. Keep the listener on loopback or a private network and terminate TLS at a trusted reverse proxy. Forward WebSocket upgrades and HTTP `POST /apps/{app_id}/events` requests to the same listener. The plugin intentionally has one listener so HTTP event requests and WebSocket subscriptions share one in-memory channel registry.

`max_message_bytes` is limited to 10,000 bytes, the complete HTTP request body is limited to 30,000 bytes, `max_connections` defaults to 1,000, and each connection can subscribe to at most 100 channels. Presence is also bounded by 1,024 encoded bytes of `user_info`, 500 active subscriptions per presence channel, 10,000 active presence subscriptions per process, and 16 MiB of signed `channel_data` per process. The worker count must stay at exactly one. Tune these limits against the host’s memory and traffic profile.

Configure the presence limits with `max_presence_user_info_bytes`, `max_presence_subscriptions_per_channel`, `max_presence_subscriptions`, and `max_presence_state_bytes` in the copied app config. Older copied configs without these keys use the defaults.

## Supported protocol

| Area | Supported behavior |
| --- | --- |
| WebSocket endpoint | `/app/{app_key}`; protocol query parameter must be `7`; standard WebSocket upgrade and JSON text frames |
| Connection | `pusher:connection_established`, numeric `socket_id`, activity timeout, `pusher:ping` / `pusher:pong` |
| Channels | Public subscriptions; signed `private-` and `presence-` subscriptions; unsubscribe; presence snapshot, member added and member removed events |
| Client events | `client-*` events on authorized private/presence channels, disabled by default and enabled only with `allow_client_events` |
| HTTP event trigger | Signed `POST /apps/{app_id}/events`; one event name and one or more channels (up to 100); optional `socket_id` exclusion |
| Bounds | 10,000-byte event data and WebSocket message; 1,024-byte encoded presence `user_info`; 500 presence subscriptions per channel; 10,000 per process; 16 MiB of aggregate signed `channel_data`; 164-byte channel name; 200-byte event name; 100 subscriptions per connection |

Channel names follow Pusher’s ASCII character set `[A-Za-z0-9_-=@,.;]`. Event names use ASCII letters, numbers, underscore, and hyphen. System-reserved `pusher:` and `pusher_` event names cannot be published through the HTTP trigger or as client events.

### Private and presence authorization

The host application must authenticate its user and construct the authorization response. For a private channel, return JSON with an `auth` property. The value is:

```text
auth = {app_key} + ":" + hex(HMAC-SHA256(app_secret, socket_id + ":" + channel_name))
```

For a presence channel, include the exact JSON string sent as `channel_data` in the signature input:

```text
auth = {app_key} + ":" + hex(HMAC-SHA256(app_secret, socket_id + ":" + channel_name + ":" + channel_data))
```

`channel_data` must be JSON with a string or integer `user_id`; an optional `user_info` object is included in the presence roster. The server verifies signatures with a constant-time comparison. It does not provide a generic application auth route, because only the host application can make the access-control decision. `Triangle\Pusher\Signature::channelAuthorization()` can create the signature after that decision.

### HTTP event trigger signing

Send a JSON request body to `POST /apps/{app_id}/events`. The body contains `name`, either `channel` or `channels`, and `data`. `data` may be a JSON value or a JSON string; string values are forwarded as-is (for example, `"hello"` becomes event data `hello`). Include query parameters `auth_key`, `auth_timestamp`, `auth_version=1.0`, `body_md5` (lowercase MD5 hex of the exact request body), and `auth_signature`.

The signature is lowercase hexadecimal HMAC-SHA256 over:

```text
POST\n/apps/{app_id}/events\n{sorted query parameters except auth_signature}
```

Query parameter names are normalized to lowercase and sorted lexicographically; values are decoded once and included without URL re-encoding. Requests more than 600 seconds from server time are rejected. The signature is not one-time: a captured signed request can be replayed during that window. Use TLS, avoid logging full query strings, and make downstream event handling idempotent when duplicate delivery matters. The implementation accepts a single event request and does not implement batch triggering.

## Explicit limitations

- In-memory subscriptions require one worker and one server instance. There is no shared state, durable delivery, or cluster fan-out.
- Encrypted channels, cache channels, user sign-in, user authentication endpoints, webhooks, batch event triggers, and other Pusher APIs are not implemented.
- Presence identity and private-channel access are only as trustworthy as the host application’s authorization handler and secret management.
- TLS, origin policy, rate limiting, and network exposure must be configured at the host/reverse proxy. Do not expose an unauthenticated listener publicly.
- This compatibility subset is tested locally; it does not claim conformance to every client option or feature supported by the hosted Pusher service.

## Development and checks

```sh
composer install
composer lint
composer test
composer validate --no-check-publish
```

The integration suite starts a local Server 7 process and tests WebSocket connection establishment, private and presence authorization, HTTP event delivery, client events, ping/pong, unsubscribe, forged signatures, malformed endpoints, oversized payloads, presence resource limits and counter release, and process cleanup.

## References

- [Pusher WebSocket protocol](https://pusher.com/docs/channels/library_auth_reference/pusher-websockets-protocol/)
- [Pusher authentication signatures](https://pusher.com/docs/channels/library_auth_reference/auth-signatures/)
- [Pusher REST API](https://pusher.com/docs/channels/library_auth_reference/rest-api/)
- [Pusher HTTP API](https://pusher.com/docs/channels/server_api/http-api/)

---

# Triangle Pusher

Triangle Pusher — realtime-сервер для приложений на Triangle. Он реализует документированную часть WebSocket-протокола Pusher Channels v7 и HTTP API отправки событий. Существующий клиент или серверная библиотека Pusher может подключиться с указанными ниже ключом приложения, адресом, портом и настройками TLS.

Текущий выпуск — [`1.0.0`](https://github.com/Triangle-org/triangle-plugin-pusher/releases/tag/v1.0.0). Он реализует только перечисленную ниже часть протокола; перед развёртыванием проверьте ограничения.

Это реализация совместимого протокола, а не облачный сервис Pusher. Доступ к каналам проверяет само приложение. Подписки хранятся в памяти процесса, поэтому сервис требует ровно один worker и не рассылает события между процессами или экземплярами.

Пакет не зарегистрирован в Packagist. Устанавливайте его из GitHub VCS-репозитория; для этого нужен доступ к репозиторию.

## Требования и установка

- PHP 8.1 или новее
- Triangle Engine 9.x, использующий Localzet Server 7.x
- Composer

```sh
composer config repositories.triangle-pusher vcs https://github.com/Triangle-org/triangle-plugin-pusher
composer require triangle/pusher:^1.0
```

Конфигурацию плагина Triangle копирует из `src/Pusher/Config`. Оставьте `enable` равным `false`, пока не настроены реальные учётные данные и обработчик авторизации приложения.

## Настройка

Передайте секреты через окружение процесса. В проекте нет встроенных или демонстрационных учётных данных.

```dotenv
PUSHER_LISTEN=tcp://127.0.0.1:3131
PUSHER_APP_ID=42
PUSHER_APP_KEY=замените-на-публичный-ключ
PUSHER_APP_SECRET=замените-длинным-случайным-секретом
```

После этого включите плагин в скопированной конфигурации host-приложения. Оставьте listener на loopback или во внутренней сети, а TLS завершайте на доверенном reverse proxy. Прокси должен передавать WebSocket Upgrade и HTTP-запросы `POST /apps/{app_id}/events` на один listener. Это необходимо, чтобы HTTP-издатели и WebSocket-подписчики использовали общий реестр каналов в памяти.

Предел `max_message_bytes` — 10 000 байт, полное тело HTTP-запроса ограничено 30 000 байтами, `max_connections` по умолчанию равен 1 000, одно соединение может подписаться максимум на 100 каналов. Presence дополнительно ограничен 1 024 байтами JSON-кодированного `user_info`, 500 активными подписками на presence-канал, 10 000 активными presence-подписками на процесс и 16 МиБ суммарного подписанного `channel_data` на процесс. Число workers должно оставаться равным одному. Подбирайте лимиты с учётом памяти и трафика host-приложения.

Настройки presence задаются ключами `max_presence_user_info_bytes`, `max_presence_subscriptions_per_channel`, `max_presence_subscriptions` и `max_presence_state_bytes` в скопированной конфигурации приложения. В старых скопированных конфигурациях без этих ключей используются значения по умолчанию.

## Поддерживаемый протокол

| Область | Поддерживаемое поведение |
| --- | --- |
| WebSocket endpoint | `/app/{app_key}`; параметр `protocol` должен быть равен `7`; стандартный WebSocket upgrade и JSON text frames |
| Соединение | `pusher:connection_established`, числовой `socket_id`, таймаут активности, `pusher:ping` / `pusher:pong` |
| Каналы | Публичные подписки; подписки `private-` и `presence-` с подписью; отписка; снимок presence и события добавления/удаления участника |
| Клиентские события | `client-*` в авторизованных private/presence-каналах; выключены по умолчанию и включаются через `allow_client_events` |
| HTTP отправка событий | Подписанный `POST /apps/{app_id}/events`; одно имя события и от одного до 100 каналов; опциональное исключение `socket_id` |
| Ограничения | 10 000 байт на данные события и WebSocket-сообщение; 1 024 байта на JSON-кодированный presence `user_info`; 500 presence-подписок на канал; 10 000 на процесс; 16 МиБ суммарного подписанного `channel_data`; 164 байта на имя канала; 200 байт на имя события; 100 подписок на соединение |

Допустимые ASCII-символы канала: `[A-Za-z0-9_-=@,.;]`. Имя события может содержать ASCII-буквы, цифры, подчёркивание и дефис. Системные события с префиксами `pusher:` и `pusher_` нельзя отправлять через HTTP API или как клиентские.

### Авторизация private- и presence-каналов

Host-приложение должно проверить пользователя и сформировать ответ авторизации. Для private-канала верните JSON со свойством `auth`. Его значение:

```text
auth = {app_key} + ":" + hex(HMAC-SHA256(app_secret, socket_id + ":" + channel_name))
```

Для presence-канала в строку подписи включается точная JSON-строка `channel_data`, переданная клиентом:

```text
auth = {app_key} + ":" + hex(HMAC-SHA256(app_secret, socket_id + ":" + channel_name + ":" + channel_data))
```

`channel_data` должен быть JSON с текстовым или числовым `user_id`; необязательный объект `user_info` отображается в списке участников. Сервер проверяет подписи сравнением с постоянным временем. Универсального route авторизации нет: решение о доступе может принять только host-приложение. После принятия решения подпись можно сформировать через `Triangle\Pusher\Signature::channelAuthorization()`.

### Подпись HTTP-запроса отправки событий

Отправьте JSON в `POST /apps/{app_id}/events`. Тело содержит `name`, поле `channel` или `channels` и `data`. Поле `data` может быть JSON-значением или JSON-строкой; строки передаются как есть (например, `"hello"` становится данными события `hello`). Добавьте параметры запроса `auth_key`, `auth_timestamp`, `auth_version=1.0`, `body_md5` (нижний регистр MD5 от точного тела запроса) и `auth_signature`.

Подпись — lowercase hex HMAC-SHA256 от строки:

```text
POST\n/apps/{app_id}/events\n{отсортированные параметры запроса, кроме auth_signature}
```

Имена параметров приводятся к нижнему регистру и сортируются лексикографически; значения декодируются один раз и включаются без повторного URL-кодирования. Запросы с расхождением времени более 600 секунд отклоняются. Подпись не одноразовая: перехваченный запрос можно повторить в течение этого окна. Используйте TLS, не записывайте полные query-строки в журналы и делайте обработчики событий идемпотентными, если важны дубли доставки. Пакетная отправка событий не реализована.

## Ограничения реализации

- Подписки в памяти требуют одного worker и одного экземпляра сервера. Общего хранилища, гарантированной доставки и рассылки по кластеру нет.
- Не реализованы encrypted-каналы, cache-каналы, вход пользователя, endpoint авторизации, webhooks, batch API и другие API Pusher.
- Безопасность presence-идентификатора и private-канала зависит от обработчика авторизации host-приложения и хранения секрета.
- TLS, политика Origin, ограничение частоты запросов и сетевой доступ настраиваются в host-приложении или reverse proxy. Не публикуйте listener без аутентификации.
- Локальные тесты покрывают этот набор совместимости, но не подтверждают поддержку всех параметров клиентов и функций облачного Pusher.

## Разработка и проверки

```sh
composer install
composer lint
composer test
composer validate --no-check-publish
```

Интеграционные тесты запускают локальный процесс Server 7 и проверяют установление WebSocket-соединения, private/presence авторизацию, HTTP-доставку событий, клиентские события, ping/pong, отписку, поддельные подписи, ошибочные endpoint, слишком большие данные, лимиты presence-состояния и освобождение счётчиков, а также завершение процесса.

## Ссылки

- [WebSocket-протокол Pusher](https://pusher.com/docs/channels/library_auth_reference/pusher-websockets-protocol/)
- [Подписи авторизации Pusher](https://pusher.com/docs/channels/library_auth_reference/auth-signatures/)
- [REST API Pusher](https://pusher.com/docs/channels/library_auth_reference/rest-api/)
- [HTTP API Pusher](https://pusher.com/docs/channels/server_api/http-api/)
