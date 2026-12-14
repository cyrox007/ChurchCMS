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

В текущем SQL-контуре PDO используется в репозиториях, подготовленные запросы обязательны. Целевой контракт #238–241 изолирует драйверы в адаптерах; предметные сервисы не получают PDO.

Целевые самостоятельные основные хранилища: PostgreSQL, MySQL, MariaDB, MongoDB, Redis. Существующий SQL-контур остаётся рабочей реализацией; #239–241 добавляют нативные адаптеры. Нельзя считать запись в реестре поддержкой СУБД.

## Контракты хранилищ (#238)

DatabaseBackend — единый типизированный каталог доступности, расширений, портов и параметров. DatabaseManager остаётся точкой сборки существующего SQL-адаптера, объединяет соединение установщика и приложения, реализует StorageRuntime (выбор, предварительная проверка, диагностика, атомарная операция без передачи PDO). Контракты StorageMigrations, StorageBackup и StorageRestore реализованы текущими MigrationRunner, BackupManager и DatabaseRestoreManager; файловое восстановление проверяет совпадение типа базы. Новые адаптеры подключаются к этим узким операциям, не наследуются от универсального SQL-класса.

В модулях saints и ministries зависимости от хранилищ объявлены интерфейсами SaintStore и MinistryStore, реализованными существующими репозиториями. Фильтры организации и сайта сохранены. publishedPage принимает типизированные границы страницы (1–200 записей), возвращает записи и next_offset, использует стабильный порядок в пределах неизменного набора данных. Публичные адреса и старый метод чтения не меняются; курсор и конкурентная семантика страниц относятся к #233. Предметные ID, область организации, видимость и статус остаются неизменными. Деньги целыми минимальными единицами или точным decimal с валютой, время UTC, единственная атомарная граница основной БД; сценарии конфликтов и outbox развиваются в #233–234. Никаких распределённых транзакций и универсального SQL→NoSQL преобразования.

Анализатор tools/module-architecture-audit.php инвентаризирует ссылки на PDO, mysqli, MongoDB и Redis, запрещает их вне репозиториев и миграций строгих модулей. Для наследуемых модулей и общего кода выдаёт диагностику: это список для дальнейшего поэтапного перехода, а не утверждение, что вся система уже независима от PDO. Анализ статических имён не доказывает отсутствие динамических вызовов.

Порядок установки, ограничения TLS и защита привязки типа базы описаны в docs/INSTALLATION.md. Реализация новых драйверов, полномасштабных транзакций, проверки топологии, нативного резервирования и переноса распределена между #233, #239–242. Отдельная база для кэша не является основной.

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


## Модульные границы (#232)

Решение: самостоятельные вертикальные модули, без базовых классов, цепочек обёрток и обязательного внешнего контейнера. Эталонные модули — `saints` и `ministries`. Их классы загружаются существующим RuntimeAutoloader по явным префиксам PSR-4; ручные списки подключений удалены. Их `runtime.php` связывает конкретные репозитории, сервисы, контроллеры и существующий ThemeRenderer. Router вызывает фабрику только после проверок входа, создаёт новый контроллер и его зависимости для вызова; сами сервисы не получают реестр или чужой репозиторий. Существующие статические фабрики оставлены на границах сборки и для совместимости CLI. Переход на универсальные адаптеры хранения выполняется в #238–241.

```
HTTP → Router → контроллер → сервис / репозиторий своего модуля
                                   ↓
                         публичный контракт организаций
```

Публичные классы определяются `exports` в `module.json`; потребитель объявляет `dependencies`. Для `architecture: 1` обязательны версия, возможности, маршруты и права, признак допустимости отключения. Реестр проверяет отсутствующие зависимости и циклы, загружает зависимости раньше потребителей. Router сверяет объявления с регистрацией, требует аутентификацию и CSRF для изменяющих административных запросов, проверяет заявленное право; предметные ограничения организаций остаются внутри сценариев. `modules.disabled` в `config/local.php` позволяет отключать только явно поддерживаемые модули: маршруты, меню и возможности не регистрируются. Миграции и данные сохраняются. SiteProfileCatalog остаётся единственным каталогом идентификаторов и подписей профилей; административная навигация использует его нормализацию. Полная матрица профилей относится к #197, права и отзыв полномочий — к #201.

`php tools/module-architecture-audit.php` строит граф ссылок на классы всех модулей, проверяет публичные границы и циклы строгих модулей, сообщает наследуемые нарушения отдельно. Анализ использует PHP-токены и одноимённые файлы классов; динамические строки, SQL-связи и вызовы через события требуют отдельного анализа. Не считать отчёт наследия доказательством отсутствия всех циклов. Новые межмодульные обращения используют явные полные имена публичных классов; групповые импорты внешних модулей не используются в строгом контракте. Два эталонных модуля не меняют существующие публичные адреса, данные и права.

Альтернативы: общий BaseController/BaseService/BaseRepository и глобальный контейнер отклонены, так как скрывают зависимости и усложняют замену хранилищ. Сохраняются существующие RuntimeAutoloader, ModuleRegistry, ModuleRuntimeLoader и ThemeRenderer; по мере перехода новых модулей применяется тот же контракт без перестройки всего проекта. Не заявляется полное соответствие сторонним PSR без контрактных проверок.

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
