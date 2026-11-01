# Triangle Pusher — incomplete prototype

`triangle/pusher` is not a usable push service. The package declares its Triangle Engine and Router dependencies and uses Triangle namespaces/config keys, but the process handler is empty and the route code refers to an `Api` class that is not provided. Its copied config is disabled by default and binds loopback addresses.

Do not enable the plugin or expose its routes until the Pusher protocol, request authorization, and event handling are implemented and tested.

## Status

The package is an unfinished prototype, not a production service. Installing it does not enable the process config; enabling it will still not provide working push behavior.

---

# Triangle Pusher — незавершённый прототип

`triangle/pusher` пока не является рабочим push-сервисом. Пакет объявляет зависимости Triangle Engine и Router и использует namespace/config-ключи Triangle, но обработчик процесса пуст, а код маршрутов обращается к классу `Api`, которого нет в пакете или его зависимостях. Скопированная конфигурация отключена по умолчанию и использует loopback-адреса.

Не включайте плагин и не открывайте его маршруты, пока не реализованы и не проверены Pusher-протокол, авторизация запросов и обработка событий.

Установка пакета не запускает process config; включение всё равно не даст работающее push-поведение.
