# ChurchCMS product requirements

This document is the durable product memory for decisions made during project initialization.

## Product purpose

ChurchCMS is a reusable CMS for:

- Orthodox parishes and churches;
- cathedrals and large parishes;
- monasteries;
- deaneries;
- dioceses;
- metropolias;
- diocesan departments, commissions and other church organizations;
- theological seminaries and schools;
- mixed church/education organizations.

The product must not be tied to one institution or one visual design.

## Runtime constraints

- Минимальная версия PHP 8.6.
- No mandatory external runtime dependencies.
- No framework dependency.
- No mandatory Composer/vendor tree.
- Standard PHP extensions only.
- PDO for database access.
- PostgreSQL is the primary database target.
- MySQL 8 compatibility should be preserved where reasonable.
- No mandatory npm/build pipeline for the public site.

## Architecture principles

- modular domain architecture;
- business logic separated from presentation;
- themes are replaceable packages;
- modules register capabilities/routes/providers through runtime contracts;
- database access uses prepared statements;
- external integrations never receive direct database access;
- explicit migration subsystem;
- legacy VPDS code is a migration/reference source, not a runtime foundation.

## Product profiles

### Small Parish

- pages;
- news/publications;
- clergy;
- worship schedule;
- media;
- contacts.

### Parish / Cathedral

Adds:

- ministries/departments;
- events;
- shrines;
- saints;
- Sunday school;
- library;
- richer media;
- donations;
- prayer-note/moleben integrations.

### Theological School

Adds:

- educational programs;
- teachers;
- departments/chairs;
- admissions;
- schedules;
- science/publications;
- documents;
- educational-organization disclosure/compliance;
- Moodle integration;
- OJS integration.

### Deanery

Adds:

- deanery profile and contacts;
- dean and assistants;
- churches/parishes of the deanery;
- clergy directory;
- deanery news/events/documents;
- aggregation from connected parish ChurchCMS nodes.

### Diocese

Adds:

- ruling bishop and episcopal service;
- diocesan administration;
- deaneries;
- parishes/churches/chapels;
- monasteries;
- diocesan departments, commissions and councils;
- decrees/orders/official documents;
- clergy and appointments;
- diocesan news plus controlled aggregation from deaneries/parishes;
- organization-scoped editorial access.

### Metropolia

Adds:

- metropolia profile and head;
- subordinate dioceses;
- cross-diocese news aggregation;
- common departments/projects/documents;
- federation with independent diocesan ChurchCMS installations.

### Mixed profile

Can enable parish/cathedral, organization-hierarchy and education capabilities together.

## Организационная иерархия и федерация ChurchCMS

Каждая установка ChurchCMS является самостоятельным узлом и должна полноценно работать без подключения к другим ChurchCMS.

Узел может представлять любой поддерживаемый уровень: приход, собор, монастырь, благочиние, епархию, митрополию, духовную школу или иную церковную организацию.

Обязательные правила:

- у установки есть постоянный публичный `instance_id`;
- у каждого `site_key` есть корневая организация;
- локальная структура хранится как дерево организаций/подразделений;
- тип организации является расширяемой строкой, а не закрытым DB enum;
- профиль установки задаёт рекомендуемый стартовый набор функций, но не ограничивает модули;
- церковная иерархия и техническая связь сайтов — разные сущности;
- удалённые ChurchCMS связываются как `parent`, `child` или `peer`;
- связь с вышестоящим узлом не обязательна для работы сайта;
- разрыв связи не должен лишать локальный сайт собственного контента или управления;
- факт подчинения не выдаёт удалённой стороне административных прав;
- inbound/outbound scopes задаются явно для каждой федеративной связи;
- один сайт может получать данные сверху, отдавать данные наверх и обмениваться выбранными потоками с равными узлами;
- сайт более высокого уровня агрегирует только разрешённые данные, а canonical owner материала остаётся известен;
- одна и та же церковная структура может быть полностью локальной, полностью распределённой по независимым ChurchCMS или смешанной;
- прямой общий доступ к БД между установками запрещён;
- межсайтовый обмен использует versioned HTTP API и стабильные public ID;
- удалённые credentials шифруются at rest;
- discovery metadata не содержит секретов;
- pairing/trust должен быть явным и отзывным;
- future delegated remote write, если появится, проектируется отдельным контрактом и никогда не включается автоматически.

## Themes and design

Every installation may have a unique design.

Requirements:

- themes are isolated from business logic;
- logical template names instead of hard-coded paths;
- child-theme inheritance;
- layouts, partials, components and slots;
- local CSS/JS/images/fonts;
- no required third-party CDN;
- responsive/mobile-first baseline;
- accessible navigation/focus/contrast/reduced motion;
- per-site theme selection for future multi-site usage.

The default theme modernizes the visual language of the legacy VPDS site:

- deep blue structural color;
- burgundy accent;
- architectural/academic character;
- modern responsive layout;
- larger typography and whitespace;
- no 2000s-era fixed-width/table/GIF UI.

## External API

ChurchCMS must safely expose selected data to external systems such as a diocesan website.

Requirements:

- versioned API namespace;
- public read-only API for already published data;
- trusted partner API with Bearer tokens;
- token hashes stored instead of plaintext tokens;
- scopes;
- revocation/disable;
- optional origin allowlists;
- rate limiting;
- bounded pagination;
- stable public IDs;
- explicit API DTO/resources;
- incremental synchronization;
- withdrawal/tombstone support;
- no raw database-row serialization.

## Publication syndication

Editors must explicitly decide which external channels receive each publication.

Potential targets:

- generic RSS;
- diocesan API;
- Rambler/News;
- СМИ2;
- News Mail and other approved partner platforms.

Default behavior:

- normal site publication follows workflow;
- external syndication is opt-in per publication/target.

The syndication subsystem uses adapters/renderers so external portal requirements do not leak into the Publication storage model.

## Publications

Core publication requirements:

- draft/review/scheduled/published/withdrawn workflow;
- stable public ID;
- slug and canonical URL;
- type (news/article/announcement/sermon/interview/document/etc.);
- title;
- excerpt;
- body;
- author;
- categories/tags later;
- publication date;
- revision/history later;
- first-class SEO metadata and search/social presentation;
- explicit syndication targets;
- external API projection;
- withdrawal support;
- no unpublished content in public feeds/API.

## Worship

Worship schedule is a structured domain model, not an HTML table.

Must support:

- date;
- time;
- service type;
- church/chapel;
- liturgical commemoration;
- notes;
- recurring rules;
- exceptions;
- publication status.

## People

One reusable Person entity should support multiple roles:

- clergy;
- teacher;
- author;
- department head;
- administrator;
- other organization roles.

Avoid duplicate person records per role.

## Media

Media is a first-class subsystem because legacy sites contain tens of thousands of files.

Must support:

- originals;
- derivatives/thumbnails;
- MIME/type;
- checksum;
- dimensions/size;
- metadata;
- captions;
- usage references;
- duplicate detection;
- safe upload allowlists;
- no executable uploads.

## Legacy migration

The VPDS legacy system is used to map:

- content tree;
- content types/templates;
- users/roles where appropriate;
- files/images;
- publications;
- galleries;
- URLs;
- imports;
- search metadata.

Migration must preserve useful historical URLs through redirects.

Legacy credentials and secrets must not be copied into public source control.

## Reference targets

- legacy VPDS CMS (former Voronezh Theological Seminary CMS);
- Vladimir Icon of the Mother of God Cathedral — parish pilot candidate;
- Annunciation Cathedral, Voronezh — large parish/cathedral reference;
- Tambov Theological Seminary — education reference/pilot candidate.

## Non-goals for the first MVP

Do not block initial delivery on:

- LMS replacement;
- OJS replacement;
- complex payment processing;
- full forum/comments platform;
- arbitrary plugin marketplace.

Moodle/OJS should be integrated, not reimplemented.


## Installation and operator UX

ChurchCMS is expected to be administered by people who may have little technical experience.

Installation requirements:

- web installer is the primary fresh-install path;
- installer locks itself after successful setup;
- no Composer or shell access required for fresh install;
- automatic environment checks before asking for data;
- automatic site URL detection;
- automatic database creation when the supplied DB account permits it;
- clear instructions when automatic DB creation is impossible;
- create schema/migrations automatically;
- create the first superadmin automatically;
- select site profile during installation;
- generate configuration atomically;
- never display stack traces/secrets to the operator;
- use human-readable labels instead of technical jargon;
- advanced options should be hidden unless needed.

Administration UX requirements:

- the current dashboard/card prototype is not the final administration UX;
- ChurchCMS must use a unified Admin Shell shared by all administrative modules;
- desktop/tablet layout should provide persistent primary navigation; mobile may collapse it into an accessible drawer;
- the shell should contain a clear site/context header, current-user access, task notifications and room for global search;
- operators should navigate by domain language such as Publications, Comments, Media, People, Services and Settings rather than module/internal terminology;
- the dashboard should surface pending work and shortcuts, not duplicate every navigation item;
- modules integrate into the common shell instead of inventing isolated admin layouts;
- most routine actions should take one or two obvious actions;
- dashboards must prioritize "what do I need to do now?";
- no requirement to know HTML, URLs, file paths, database concepts or CMS internals;
- destructive actions require clear confirmation but should not create repetitive friction;
- sensible defaults everywhere;
- draft autosave is planned for editors;
- publishing should expose a compact checklist rather than multiple technical forms;
- external syndication is presented as simple destination toggles;
- contextual help should explain outcomes, not implementation details;
- mobile/tablet administration should remain usable;
- errors should explain how to recover in plain language.

## Обновления и резервное копирование

Требования:

- обычное обновление из админки в будущем не должно требовать Composer или командной строки;
- до изменения файлов приложения или запуска новых миграций должна существовать проверенная резервная копия;
- резервная копия должна включать локальную конфигурацию, пользовательские загрузки и данные БД;
- резервные копии по умолчанию нельзя хранить внутри публичного web-root;
- целостность копии должна проверяться контрольными суммами до начала обновления;
- отсутствие внешних утилит `pg_dump`/`mysqldump` не должно блокировать базовый сценарий резервного копирования;
- пакет обновления должен сначала попадать во staging, проходить проверку совместимости/целостности и только затем применяться;
- после обновления обязательны миграции и healthcheck;
- при ошибке должен существовать понятный путь отката;
- последняя заведомо рабочая резервная копия не должна удаляться автоматически;
- CLI остаётся аварийным/операторским способом, а обычный пользователь получает простой мастер в Admin Shell.

## Publication comments

Comments are an optional module, not hard-wired into Publications.

Requirements:

- comments can be globally disabled;
- comments can be enabled/disabled per publication with a simple editor toggle;
- disabling comments on an existing publication closes new submissions but keeps already approved comments visible unless moderators explicitly hide/remove them;
- moderation modes: disabled / premoderated / open-for-approved-users in future;
- public comments must never accept arbitrary HTML;
- commenter display name, text, timestamps and moderation status;
- optional email field must never be published through public APIs;
- anti-spam/rate limiting;
- moderation queue;
- approve/reject/spam actions;
- ability to close discussion without deleting existing comments;
- publication authors/editors can view comment count/state in the publication editor;
- comments are not included in external syndication feeds by default.


## SEO and discoverability

SEO is a first-class capability for all public content types.

The CMS must support:

- human-readable stable URLs;
- unique page titles;
- meta descriptions;
- canonical URLs;
- robots index/follow controls;
- Open Graph metadata;
- Twitter/X card metadata;
- social preview image/title/description overrides;
- semantic Schema.org markup for applicable content;
- XML Sitemap;
- robots.txt with Sitemap directive;
- publication dates and modification dates;
- author metadata;
- image/video structured metadata as Media/Video modules are added;
- redirect management for moved legacy URLs;
- noindex for drafts, previews, admin and internal endpoints;
- easy defaults so normal editors do not need SEO knowledge.

For Publications, SEO/social fields default to normal publication title/excerpt. Manual overrides are advanced options.

Public pages must expose lightweight share controls without loading third-party SDKs.

## External channels and video platforms

ChurchCMS must support bidirectional integration with arbitrary social networks, messengers and video hosting platforms through adapters.

The provider list is open-ended. VK, Telegram, MAX, YouTube, Rutube, Dzen, OK and future platforms are examples, not a hard-coded whitelist.

Each adapter declares capabilities such as:

- publish text;
- publish links;
- publish images;
- publish video;
- update/delete remote item;
- import posts;
- import video;
- webhook synchronization;
- polling synchronization.

Synchronization rules:

- the official website remains the source of truth for official site publications;
- editors explicitly choose what is sent outward;
- external-only content is allowed to remain external-only;
- inbound external posts/videos go to an Inbox/Review queue;
- inbound content never becomes an official site publication automatically by default;
- imported items keep remote IDs and links to prevent loops/duplicates;
- no last-write-wins conflict merging between site and external platforms;
- credentials are encrypted at rest;
- remote API calls never block public page requests;
- publishing/sync uses queue/outbox workers with retries and logs.

## Performance and scale

ChurchCMS must remain responsive under traffic spikes involving thousands of visitors.

Architecture requirements:

- anonymous public pages are stateless;
- full-page cache for anonymous GET traffic;
- correct public Cache-Control headers for reverse proxy/CDN use;
- cache invalidation when published content/SEO/visible comments change;
- immutable caching for versioned theme assets;
- bounded pagination and bounded APIs;
- indexed public queries;
- no social/API/video network calls in public page requests;
- imports, syndication, media processing and external-channel sync run asynchronously via queue/cron workers;
- graceful stale content is preferable to blocking on third-party services;
- sitemap/feed generation must be cacheable;
- load testing is a release gate before 1.0;
- capacity targets are verified on documented reference hardware rather than guessed.
