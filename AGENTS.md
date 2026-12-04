# Plugin Pusher

## Пакет

Composer-пакет `triangle/pusher`, PHP `^8.1`. Сохраняй совместимость Pusher Channels protocol и подписей с объявленными Triangle Engine и Router.

## Проверки

```sh
composer lint
composer test
```

`lint` проверяет синтаксис PHP в `src/` и `tests/`; `test` запускает PHPUnit с `tests/phpunit.xml`. CI валидирует Composer, устанавливает зависимости без scripts, проверяет PHP-синтаксис и запускает `composer test --no-interaction`.

## Ограничения

Не считай тесты протокола и подписей доказательством совместимости со всеми внешними Pusher-клиентами. Не меняй формат подписей или wire protocol без соответствующих тестов.
