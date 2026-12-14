# ChurchCMS architecture

## Baseline

ChurchCMS targets PHP 8.6+ and intentionally has no mandatory third-party runtime dependencies.

The core architecture follows the proven standalone patterns used in the Notes project while removing Notes-specific workspace, licensing and application-domain concerns.

## Layers

```
index.php
  -> core.php
     -> RuntimeAutoloader
     -> Config
     -> ModuleRegistry
     -> ModuleRuntimeLoader
     -> routes
     -> Router
        -> middleware
        -> controller
        -> services/models
        -> DatabaseManager (PDO)
```

## Directory model

```
app/
  controllers/
  middlewares/
  models/
  services/

core/
  runtime infrastructure

modules/
  <module>/
    module.json
    runtime.php
    controllers/
    services/
    views/
    assets/

config/
  app.php
  local.php (untracked)
  routes.php

database/
  migrations/

storage/
  cache/
  logs/
  sessions/
  uploads/
```

## Dependency policy

Runtime code must use PHP standard functionality and required PHP extensions only.

No Composer/vendor dependency is required to boot the application.

## Database

PDO is the only database access primitive. Emulated prepares are disabled. Application queries must use prepared statements for values.

Primary database target: PostgreSQL.

Compatibility target: MySQL 8 where practical.

## Modules

A module is discovered through `module.json`.

A module may expose a runtime provider. Runtime entrypoints are resolved with realpath checks and may not escape their module directory.

Profiles such as Parish, Cathedral and Education are compositions of modules, not forks of the CMS.

## Security defaults

- PHP 8.6 minimum.
- Front controller routing.
- No passwords or credentials in source control.
- Prepared SQL.
- Output escaping at rendering boundary.
- CSRF middleware for state-changing browser requests.
- Session hardening.
- Explicit upload allowlists.
- Module path traversal protection.
- No executable user uploads.


## Theme layer

Presentation is isolated in `themes/`.

Controllers and modules address logical template contracts rather than files. `ThemeRenderer` resolves those contracts through the active theme and its optional parent chain.

Theme code is presentation-only. SQL, permissions, content mutations and domain rules remain in core/modules.

See `docs/THEMES.md`.


## External API layer

External consumers such as diocesan websites integrate through a versioned HTTP API, never by direct database access.

Public endpoints expose only published content. Trusted partner endpoints use high-entropy Bearer tokens stored by hash, explicit scopes, origin policy and rate limits.

Outbound entities are explicit `ApiResource` projections; domain models/database rows are never serialized directly.

See `docs/API.md`.


## Стандарт языка PHP 8.6

Минимальная версия — 8.6.0; используем актуальное исправляющее обновление ветки 8.6. Общий ранний барьер PlatformRequirements применяется до автозагрузки, конфигурации и работы с данными. Файлы точек входа и самого барьера сохраняют синтаксис, читаемый PHP 8.3–8.5, только для корректного сообщения об отказе.

| Возможности | Решение |
|---|---|
| Строгие типы, типизированные свойства/параметры/результаты, constructor promotion, match, nullsafe, union/intersection/DNF, never, enums, readonly-модели, генераторы, first-class callable | Использовать по смыслу контракта; не ослаблять проверку типов и инварианты |
| Randomizer, random_bytes, password_hash | Криптографически стойкий источник для секретов; существующий random_bytes сохраняется |
| PHP 8.3: Override, json_validate | Override уместен для реализуемых/переопределяемых методов; json_validate только для проверки без последующего декодирования |
| PHP 8.4: property hooks, асимметричная видимость, lazy objects, Dom\\HTMLDocument, array_find/find_key/any/all | По необходимости; не прятать I/O, не заменять очистку HTML парсером, не переписывать рабочий код ради синтаксиса |
| PHP 8.5: clone-with, pipe, NoDiscard, Override свойств, URI | По необходимости, с сохранением инвариантов, проверкой результата и отдельной защитой SSRF |
| PHP 8.6: частичное применение функций, Duration, clamp, SortDirection, readonly defaults, Override констант, DocComments параметров, __debugInfo enum | По необходимости; Duration для интервалов, SortDirection с белым списком полей, диагностический вывод без секретов |
| StreamException/StreamError, Io\\Poll, PDO_PGSQL ATTR_CHUNK_SIZE, CURLOPT_SEEKFUNCTION/CURLINFO_SIZE_DELIVERED, IntlNumberRangeFormatter, новые проверки Unicode | Использовать только в соответствующих сценариях и после проверки доступности расширения/библиотеки; блокирующий PDO не выдавать за асинхронный |
| TLS session resumption, 0-RTT, удалённый Fileinfo | 0-RTT не применять к изменяющим состояние запросам; удалённый Fileinfo без проверенного транспорта и SSRF-защиты не использовать |

Не вводить обязательные расширения для ещё не реализованных адаптеров. Сейчас требуется драйвер фактически выбранной SQL-БД; остальные контракты относятся к #238–242. Для внешних интеграций, производных изображений и других дополнительных возможностей проверяются соответствующие расширения и библиотеки.

Автоматические проверки PHP 8.6 выявляют ошибки синтаксиса и устаревшие конструкции. PHP 8.3–8.5 используются в отдельном сценарии только для проверки отказа. Запрещены глобальное скрытие E_DEPRECATED, неявно nullable-параметры, новые динамические свойства без явной модели и return внутри finally. Объекты cURL и GD освобождаются без устаревших функций закрытия. При изменении кода учитывать официальные руководства https://www.php.net/manual/en/migration84.php , https://www.php.net/manual/en/migration85.php и https://www.php.net/manual/en/migration86.php .
