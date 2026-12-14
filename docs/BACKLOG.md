# Backlog ChurchCMS

Приоритет указан внутри каждого раздела.

## P0 — Текущий фундамент

- [x] Схема БД публикаций.
- [x] Репозиторий и сервис публикаций.
- [x] Публичные страницы публикаций.
- [x] Публичный API публикаций.
- [x] Partner API/scopes публикаций с инкрементальной синхронизацией `updated_since`.
- [x] Провайдер синдикации публикаций.
- [x] Хранение и сервис целей распространения публикаций.
- [x] Проверка миграций через CLI.
- [x] Реализованы автоматические проверки PHP, тем, ядра и миграций PostgreSQL/MySQL; минимальная версия платформы обновляется до PHP 8.6 в #231.

## P0 — Организационная структура и федерация

- [x] расширяемый каталог профилей установки до уровня митрополии;
- [x] локальное дерево organizations и site root;
- [x] постоянная идентичность ChurchCMS-узла;
- [x] persistence federation links `parent/child/peer`;
- [x] отдельные inbound/outbound scopes и encrypted outbound credential;
- [x] безопасный public discovery endpoint без секретов;
- [x] Admin CRUD дерева организаций, отделов и комиссий;
- [x] pairing wizard между ChurchCMS-узлами с discovery, подтверждением и отзывом доверия;
- [x] organization scopes в RBAC и проверяемое наследование вниз по дереву;
- [x] привязка Publications/Pages к organization owner;
  - [x] Publications: nullable migration/backfill, default site-root owner, проверка site boundary и stable public ID в API;
  - [x] Publications: выбор owner в Admin Shell с organization-scoped RBAC;
  - [x] Pages: nullable migration/backfill, default site-root owner и проверка site boundary в domain/service;
  - [x] Pages: Admin/public/API vertical slice с organization-scoped RBAC;
    - [x] безопасный publish/unpublish поддерева и public API projection с `organization_owner_id`;
    - [x] выбор owner, дерево и publish/unpublish в Admin Shell с organization-scoped RBAC;
    - [x] публичный HTML по canonical path;
- [x] привязка People/назначений, Worship, Events, Media и Documents к organization unit;
  - [x] People/назначения: основа схемы и доменного слоя, обязательный владелец-организация карточки и отдельная ссылка на организацию каждого назначения;
  - [x] Worship: схема и доменный слой с обязательным organization owner, site-root по умолчанию и cross-site защитой;
  - [x] Events: схема и доменный слой с обязательным organization owner, site-root по умолчанию и cross-site защитой;
  - [x] Media: foundation метаданных с обязательным organization owner, site-root по умолчанию и cross-site защитой;
  - [x] Documents: foundation карточки с обязательным organization owner, site-root по умолчанию и cross-site защитой;
- [x] incremental federation sync с canonical owner и tombstones;
  - [x] Publications: устойчивый tombstone при снятии ранее опубликованного материала с target `diocese` и отдельный partner endpoint;
  - [x] remote projections и применение tombstone на принимающем узле;
  - [x] Publications: фоновый обработчик синхронизации с раздельными составными курсорами для публикаций/tombstones, безопасным повторным запуском, CLI для cron и отдельным состоянием ошибки sync;
  - [x] единый coordinator/CLI вызывает зарегистрированные sync worker и изолирует сбой одного типа данных;
  - [x] sync state разделён по federation link + worker ID; Publications мигрирован с legacy cursor, revoke/reconnect очищают все worker-состояния;
  - [x] Events source-side: publish/withdraw/cancel lifecycle, безопасная partner projection, incremental endpoint и tombstones;
  - [x] добавить принимающий sync worker Events с отдельным worker-state, remote projection и tombstones;
  - [x] Worship source-side: безопасная partner projection, incremental endpoint, cancelled-состояние и tombstones при withdraw;
  - [x] добавить принимающий sync worker Worship с отдельным worker-state, remote projection и tombstones;
  - [x] определить явную public/federation visibility для Media/Documents: новые записи private по умолчанию, Documents требуют публикации перед public/federated, federation-репозитории возвращают только явно разрешённые записи;
  - [x] добавить source/worker для Media/Documents и их tombstones после определения этой границы;
    - [x] Documents source-side: только `published/federated`, bounded incremental endpoint, безопасная projection без файла/пути и tombstones при уходе из federation;
    - [x] Documents: принимающий worker с отдельным состоянием, remote projection и tombstones;
    - [x] Media source-side: только явно разрешённые `federated` неархивные метаданные, безопасная projection без исходного имени/пути/blob и tombstones при смене видимости или архивировании;
    - [x] Media: принимающий worker с отдельным состоянием, remote projection и tombstones;
- [x] агрегированные ленты вышестоящих узлов без потери источника;
  - [x] Publications: публичный API `/api/v1/publications/aggregated` объединяет локальные материалы и active remote projections только от `child`-связей с разрешённым входящим scope;
  - [x] агрегированный элемент сохраняет source `instance_id`, organization owner, имя и canonical URL и не выдаёт сырой remote `body_html`;
  - [x] подключить remote Publications к общему RSS с сохранением исходного узла через стандартный RSS `source`;
  - [x] подключить агрегированную Publications-ленту к публичному блоку главной страницы с явным источником;
  - [x] Events: объединять ближайшие локальные события и active remote projections только от `child`-связей с `content.read`, сохраняя `instance_id`, organization owner, имя и canonical URL источника;
  - [x] Events: публичный `GET /api/v1/events/aggregated` не отдаёт сырой `description_html`, исключает tombstone/peer/parent/no-scope и сортирует по времени начала;
  - [x] Worship: объединять ближайшие локальные `scheduled/cancelled` записи и active remote projections только от `child`-связей с `content.read`, сохраняя источник и не отдавая `description_html`;
  - [x] Worship: публичный `GET /api/v1/worship/aggregated` исключает tombstone/peer/parent/no-scope и сохраняет `cancelled` как видимое состояние;
  - [x] расширить тот же контракт агрегации на Media/Documents после определения их публичной видимости;
    - [x] Documents: `GET /api/v1/documents/aggregated` объединяет локальные `published/public` карточки и active remote projections только от `child`-связей с `content.read`, сохраняя источник и исключая tombstone/peer/parent/no-scope;
    - [x] Media: `GET /api/v1/media/aggregated` объединяет локальные `public` metadata-карточки и active remote projections только от `child`-связей с `content.read`, сохраняет источник и никогда не объявляет blob доступным;
- [x] federation health/retry/conflict UI;
  - [x] сводные метрики активных связей и worker, отдельные success/error/partial/not-started состояния без раскрытия содержимого sync cursor.

## P0 — Установка и работа оператора

- [x] four-step web installer;
- [x] automatic environment/self-check;
- [x] automatic site URL/profile detection/defaults;
- [x] automatic DB creation where permitted;
- [x] automatic migrations;
- [x] first-superadmin creation;
- [x] atomic local configuration write;
- [x] installer lock after success;
- [x] friendly recovery messages;
- [x] installation healthcheck;
- [x] updater/backup workflow after installer MVP;
  - [x] безопасный каталог резервных копий вне публичного корня;
  - [x] манифест и SHA-256 проверка целостности;
  - [x] CLI-снимок config/local.php, uploads и логического дампа PostgreSQL/MySQL через PDO;
  - [x] PostgreSQL smoke-проверка создания/проверки резервной копии в CI;
  - [x] восстановление данных и проверка восстановления;
    - [x] транзакционное восстановление БД из проверенного снимка с проверкой схемы, строк и PostgreSQL sequence / MySQL auto_increment;
    - [x] безопасное восстановление config/local.php и storage/uploads с откатом файловой части;
  - [x] staging/проверка пакета обновления;
  - [x] доверенный источник/аутентичность релизного пакета до автоматической сетевой загрузки;
    - [x] цифровая подпись манифеста OpenSSL + SHA-256 и обязательная проверка перед staging/inspect/apply;
    - [x] набор закреплённых публичных ключей по `key_id`, отказ неподписанных/неизвестных пакетов и инструмент подписи с приватным ключом вне репозитория;
    - [x] защищённая HTTPS-загрузка по локально закреплённому URL: без redirects/credentials/query, с DNS/IP-проверкой, лимитами, подписью до payload и SHA-256 каждого файла;
  - [x] обязательная резервная копия перед миграциями/заменой файлов и сценарий отката;
    - [x] code-only apply: повторная проверка staging → обязательный backup → откатываемая замена/добавление/удаление файлов → PHP syntax/version/healthcheck;
    - [x] автоматический файловый rollback при ошибке code-only обновления;
    - [x] schema-changing apply: безопасный возврат старой схемы и данных после миграций;
      - [x] контракт обратимых миграций `ReversibleMigration::down()` и предварительно проверяемый откат выбранного набора в обратном порядке;
      - [x] updater применяет только новые `ReversibleMigration`, откатывает схему и восстанавливает данные из pre-update backup; необратимые/заменяемые/удаляемые миграции блокируются до изменения установки;
  - [x] мастер обновления/резервного копирования в Admin Shell;
    - [x] экран «Система» с installation healthcheck без ввода серверных путей;
    - [x] создание, список и повторная проверка резервных копий;
    - [x] список staging-пакетов и подтверждаемое применение code-only или безопасных schema-changing обновлений;
    - [x] единый безопасный restore БД + config/uploads из Admin Shell с аварийным снимком и автоматическим возвратом при ошибке;
    - [x] получение и проверка доверенного релизного пакета без ручного staging;
- [x] единый RC gate 1.0: настоящий web-installer, PostgreSQL backup/restore, подписанный code-only updater, schema-changing update/rollback, MySQL migrations/readiness и итоговый обязательный gate;
- [x] unified Admin Shell;
- [x] persistent/collapsible admin navigation;
- [x] shared admin header with site context and current user;
- [x] global admin search foundation;
- [x] task/notification center for pending moderation, failed sync and editorial work;
- [x] responsive admin shell for tablet/mobile;
- [x] module navigation registration contract;
- [x] unified empty/error/success/loading states across admin screens;
- [x] keyboard/focus/accessibility audit for administration.

## P1 — Безопасность ядра

- [x] hardened session lifecycle;
- [x] CSRF token service/middleware;
- [x] security headers;
- [x] auth rate limit;
- [x] administrator authentication;
- [x] roles/permissions schema and authorization service;
- [x] scope storage schema и enforcement для организационного дерева;
- [x] audit log foundation and publication/comment events;
- [x] password reset/rotation;
  - [x] самостоятельная смена пароля из Admin Shell с проверкой текущего пароля;
  - [x] отзыв старых административных сессий через `auth_version`;
  - [x] forgotten-password/reset flow: одноразовый hashed token, TTL, neutral response, CSRF/rate-limit и подключаемый канал доставки;
- [x] production error handler.

## P1 — Контент

- [x] content tree/pages;
  - [x] PostgreSQL/MySQL schema foundation with stable public IDs, site-scoped canonical paths, parent links and ordered-tree indexes;
  - [x] domain repository/service and safe subtree moves;
  - [x] public/admin/API vertical slice;
- [x] publication categories/tags with site-scoped normalized storage, editor fields, public/API/syndication projections and PostgreSQL/MySQL smoke coverage;
- [x] menus: primary navigation с ordered Page/system-route/HTTPS items, Admin Shell и глобальным theme provider;
- [x] content revisions: общая история Pages/Publications, Admin restore с RBAC и audit;
- [x] worker/cron отложенной публикации;
- [x] canonical URL/SEO metadata foundation;
- [x] Open Graph and Twitter/X social metadata;
- [x] XML sitemap and robots endpoints;
- [x] lightweight social share buttons;
- [x] structured image/video SEO: Article/NewsArticle + ImageObject + gated VideoObject через public Media usage slots;
- [x] redirect manager.

## P1 — Медиа

- [x] safe uploads;
  - [x] приватное content-addressed blob-хранилище вне корня ChurchCMS;
  - [x] organization-scoped управление видимостью Media в Admin Shell;
  - [x] сервисная загрузка файла с атомарным сохранением и лимитом размера;
  - [x] multipart upload в Admin Shell поверх MediaUploadService;
- [x] MIME sniffing по содержимому через Fileinfo;
- [x] SHA-256 checksums фактического blob;
- [x] image metadata: безопасные `pixel_width/pixel_height` из проверенного blob без сохранения EXIF/GPS;
- [x] usage references: атомарный реестр `asset → consumer/type/slot`, capability для модулей и защита от архивации используемого asset;
- [x] derivatives;
- [x] экономичное долговременное хранение Media;
  - [x] content-addressed дедупликация blob по SHA-256;
  - [x] WebP-веб-версии и пакетная оптимизация существующего фотоархива;
  - [x] S3-compatible архив оригиналов с проверкой размера и SHA-256;
  - [x] восстановление архивного blob в локальный cache без изменения публичного URL;
  - [x] dry-run очистки/архивации, отчёт использования и прогноз заполнения диска;
- [x] публичная выдача локальных image/document blob и detail API с hash-versioned URL;
- [x] HTTP Range/streaming для public audio/video;
- [x] resumable binary upload pipeline для outbound YouTube/Rutube;
- [x] galleries;
  - [x] schema/domain foundation + ordered image slots через Media usage references + draft/publish/public lifecycle;
  - [x] Admin Shell и управление порядком оператором;
  - [x] public/API с фильтрацией только public Media и hash-versioned image URLs;
- [x] document catalog: organization-scoped RBAC, Admin Shell, public HTML/API и безопасная связь с Media-файлом;
- [x] document categories/rubrics;
- [x] document file versions/replacements: последовательная история Media-файлов, примечания и просмотр истории в Admin Shell.

## P2 — Приход/собор

- [x] people/clergy: Admin/public/API, Media-портреты и lifecycle назначений;
- [x] worship: Admin/public/API, повторяющиеся правила и праздничные шаблоны;
- [x] events: Admin/public/API, календарь, publish/withdraw/cancel и повторяющиеся правила;
- [x] ministries;
- [x] shrines;
- [x] saints;
- [x] Sunday school;
- [x] library;
- [x] donations integration boundary;
- [x] prayer requests integration boundary.

## P2 — Внешнее распространение

- [x] diocesan incremental sync endpoints;
- [x] tombstones/withdrawals;
- [x] syndication export log;
- [x] target-specific title/excerpt/image overrides;
- [x] Rambler validator;
- [x] СМИ2 adapter/profile + validator + административная диагностика;
  - [ ] внешний партнёрский onboarding и сквозная приёмка канала;
- [x] News Mail adapter/profile + validator + административная диагностика;
  - [ ] внешний партнёрский onboarding и сквозная приёмка канала;
- [x] optional webhooks with signed payloads/retry log.

## P2 — Образование

- [x] programs;
- [x] teachers/chairs;
- [x] admissions;
- [x] educational disclosures;
- [x] schedules;
- [x] science;
- [x] Moodle/OJS adapters.

## P3 — Миграция и эксплуатация

- [x] legacy VPDS importer: проверяемый manifest, dry-run, отчёт, Media/SHA-256, URL/redirect, безопасное сопоставление пользователей и идемпотентный повторный запуск;
- [x] installer;
- [x] updater;
- [x] backup/restore;
- [x] health/readiness checks;
- [x] deployment docs;
- [x] observability/log rotation.

## P2 — Комментарии

- [x] optional comments module foundation;
- [x] per-publication comments_enabled storage/domain/service switch;
- [x] editor toggle for comments in publication form;
- [x] premoderation by default;
- [x] moderation queue;
- [x] public comment rate limiting;
- [x] plain-text comments only initially;
- [x] spam/reject/approve workflow;
- [x] close discussion without deleting comments;
- [x] audit moderation actions;
- публичный API комментариев по умолчанию отключён.

## P0 — Производительность и масштабирование

- [x] stateless anonymous public pages;
- [x] dependency-free anonymous full-page cache;
- [x] cache invalidation for publications, SEO and visible comments;
- [x] public Cache-Control / stale-while-revalidate headers;
- [x] immutable versioned theme assets;
- [x] cache sitemap/feed output or materialize periodically;
- [x] database-backed runtime smoke test;
- [x] representative dataset benchmark;
- [x] HTTP load-test scenario for publication list/detail and home page;
- [ ] определить эталонное оборудование и релизные пороги;
  - блокер: выбрать и зафиксировать эталонный Nginx/PHP-FPM + PostgreSQL/MySQL стенд, затем снять реальные HTTP p50/p95/p99/RPS/ошибки; GitHub Actions используется только для smoke и не является эталонным железом;
- [x] verify reverse-proxy Nginx configuration;
- [x] query-plan/index audit with production-scale fixture data.

## P1 — Внешние каналы

- [x] open-ended provider ID model;
- [x] adapter capability contract for social/video channels;
- [x] encrypted credential vault foundation;
- [x] outbound connection/outbox schema;
- [x] inbound external content inbox schema;
- [x] sync cursor/state model;
- [x] polling sync service foundation;
- [x] channel runtime/capability registration;
- [x] outbound dispatcher worker;
- [x] inbox review/admin UI;
  - [x] безопасный импорт входящего материала в draft с выбором organization owner только в рамках organization-scoped RBAC;
  - [x] привязка к существующей публикации также проверяет publication read scope;
- [x] connection setup/testing UI;
- [x] per-publication external channel selector;
- [x] per-channel custom post text;
- [x] Telegram adapter;
- [x] VK adapter;
- [x] MAX adapter;
  - [x] подключение, outbound и dev/fallback long polling;
  - [x] production webhook subscription с отдельным secret и автоматической регистрацией endpoint;
- [x] YouTube adapter;
  - [x] inbound public-channel sync через Data API key + uploads playlist;
  - [x] outbound video upload через OAuth 2.0 и Media resumable binary pipeline;
  - [x] отдельные безопасные настройки API key/OAuth/privacy/category в Admin Shell без обратного вывода сохранённых секретов;
- [x] Rutube adapter — внутренний ChurchCMS-контур;
  - [x] inbound public-channel sync через `/api/video/person/{id}/`;
  - [x] outbound provider/Media validation/очередь/диагностика без скрытых endpoint Rutube Studio;
  - [ ] официальный партнёрский upload-контракт и сквозная внешняя приёмка;
- [x] webhook receiver contract/signature validation;
- [x] loop prevention tests;
- [x] retry/dead-letter UI.
