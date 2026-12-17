<?php

declare(strict_types=1);

use ChurchCMS\Core\DatabaseBackend;
use ChurchCMS\Core\DatabaseManager;
use ChurchCMS\Core\StorageRuntime;
use ChurchCMS\Core\Migration;
use ChurchCMS\Core\MigrationExecutor;
use ChurchCMS\Core\MigrationRunner;
use ChurchCMS\Core\ReversibleMigration;
use ChurchCMS\Core\AdminUserStore;
use ChurchCMS\Core\AdminAuthorizationStore;
use ChurchCMS\Core\AdminPasswordResetStore;
use ChurchCMS\Core\AuditLog;
use ChurchCMS\Core\AuditLogStore;
use ChurchCMS\Core\DistributionEventListener;
use ChurchCMS\Core\DistributionEventRegistry;
use ChurchCMS\Core\Config;
use ChurchCMS\Core\Request;
use ChurchCMS\Core\SessionSecurity;
use ChurchCMS\App\Services\AdminAuthService;
use ChurchCMS\App\Services\AuthorizationService;
use ChurchCMS\App\Services\AdminPasswordResetService;
use ChurchCMS\App\Services\PasswordResetMessage;
use ChurchCMS\App\Services\PasswordResetTransport;
use ChurchCMS\Modules\Documents\DocumentCategoryRepository;
use ChurchCMS\Modules\Documents\DocumentCategoryStore;
use ChurchCMS\Modules\Documents\DocumentFileVersion;
use ChurchCMS\Modules\Documents\DocumentFileVersionRepository;
use ChurchCMS\Modules\Documents\DocumentFileVersionStore;
use ChurchCMS\Modules\Documents\DocumentPartnerTombstoneRepository;
use ChurchCMS\Modules\Documents\DocumentPartnerTombstoneStore;
use ChurchCMS\Modules\Documents\DocumentRecord;
use ChurchCMS\Modules\Documents\DocumentRepository;
use ChurchCMS\Modules\Documents\DocumentStore;

$root = dirname(__DIR__);
require_once $root . '/core/DatabaseBackend.php';
require_once $root . '/core/StorageRuntime.php';
require_once $root . '/core/DatabaseManager.php';
require_once $root . '/core/Migration.php';
require_once $root . '/core/ReversibleMigration.php';
require_once $root . '/core/MigrationExecutor.php';
require_once $root . '/core/StorageMigrations.php';
require_once $root . '/core/MigrationRunner.php';
require_once $root . '/core/Config.php';
require_once $root . '/core/SessionSecurity.php';
require_once $root . '/core/Csrf.php';
require_once $root . '/core/Request.php';
require_once $root . '/core/DistributionEventListener.php';
require_once $root . '/core/DistributionEventRegistry.php';
require_once $root . '/core/AuditLogStore.php';
require_once $root . '/core/AuditLog.php';
require_once $root . '/core/AdminUserStore.php';
require_once $root . '/core/AdminAuthorizationStore.php';
require_once $root . '/core/AdminPasswordResetStore.php';
require_once $root . '/app/services/AdminAuthService.php';
require_once $root . '/app/services/AuthorizationService.php';
require_once $root . '/app/services/PasswordResetMessage.php';
require_once $root . '/app/services/PasswordResetTransport.php';
require_once $root . '/app/services/AdminPasswordResetService.php';
require_once $root . '/modules/documents/DocumentRecord.php';
require_once $root . '/modules/documents/DocumentFileVersion.php';
require_once $root . '/modules/documents/DocumentStore.php';
require_once $root . '/modules/documents/DocumentCategoryStore.php';
require_once $root . '/modules/documents/DocumentFileVersionStore.php';
require_once $root . '/modules/documents/DocumentPartnerTombstoneStore.php';
require_once $root . '/modules/documents/DocumentRepository.php';
require_once $root . '/modules/documents/DocumentCategoryRepository.php';
require_once $root . '/modules/documents/DocumentFileVersionRepository.php';
require_once $root . '/modules/documents/DocumentPartnerTombstoneRepository.php';

function verify(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function denied(callable $action, string $message): void
{
    try {
        $action();
    } catch (InvalidArgumentException|RuntimeException) {
        return;
    }
    throw new RuntimeException($message);
}

verify(
    is_subclass_of(DocumentRepository::class, DocumentStore::class),
    'SQL-адаптер документов не реализует предметный контракт.',
);
verify(
    is_subclass_of(DocumentCategoryRepository::class, DocumentCategoryStore::class),
    'SQL-адаптер рубрик документов не реализует предметный контракт.',
);
verify(
    is_subclass_of(DocumentFileVersionRepository::class, DocumentFileVersionStore::class),
    'SQL-адаптер версий файлов не реализует предметный контракт.',
);
verify(
    is_subclass_of(DocumentPartnerTombstoneRepository::class, DocumentPartnerTombstoneStore::class),
    'SQL-адаптер tombstone документов не реализует предметный контракт.',
);
echo "Предметные контракты хранилищ документов связаны с SQL-адаптерами." . PHP_EOL;

$authSessionDirectory = sys_get_temp_dir() . '/churchcms-admin-auth-' . bin2hex(random_bytes(6));
mkdir($authSessionDirectory, 0700, true);
$previousSessionPath = session_save_path();
session_save_path($authSessionDirectory);
Config::load($root . '/config/app.php');
SessionSecurity::configure();

try {
    $oldPassword = 'Auth-store-smoke-123';
    $initialHash = password_hash(
        $oldPassword,
        PASSWORD_BCRYPT,
        ['cost' => 4],
    );

    $memoryAdminUsers = new class($initialHash) implements AdminUserStore {
        public array $user;
        public ?string $lastLoginAt = null;

        public function __construct(string $passwordHash)
        {
            $this->user = [
                'id' => 1,
                'public_id' => '40000000-0000-4000-8000-000000000099',
                'username' => 'auth-smoke',
                'password_hash' => $passwordHash,
                'display_name' => 'Проверка хранилища учётных записей',
                'email' => null,
                'status' => 'active',
                'auth_version' => 1,
            ];
        }

        public function findByUsername(string $username): ?array
        {
            return $this->user['username'] === $username
                ? $this->user
                : null;
        }

        public function findById(int $id): ?array
        {
            if ((int) $this->user['id'] !== $id) {
                return null;
            }

            $user = $this->user;
            unset($user['password_hash']);

            return $user;
        }

        public function findCredentials(int $id): ?array
        {
            if ((int) $this->user['id'] !== $id) {
                return null;
            }

            return [
                'password_hash' => $this->user['password_hash'],
                'auth_version' => $this->user['auth_version'],
            ];
        }

        public function updatePasswordHash(
            int $id,
            string $passwordHash,
            string $updatedAt,
        ): void {
            $this->user['password_hash'] = $passwordHash;
            $this->user['updated_at'] = $updatedAt;
        }

        public function recordLogin(int $id, string $timestamp): void
        {
            $this->lastLoginAt = $timestamp;
            $this->user['last_login_at'] = $timestamp;
            $this->user['updated_at'] = $timestamp;
        }

        public function updatePassword(
            int $id,
            string $passwordHash,
            int $authVersion,
            string $updatedAt,
        ): void {
            $this->user['password_hash'] = $passwordHash;
            $this->user['auth_version'] = $authVersion;
            $this->user['updated_at'] = $updatedAt;
        }
    };

    $request = new Request();
    $auth = new AdminAuthService($memoryAdminUsers);
    $authenticated = $auth->authenticate(
        $request,
        'auth-smoke',
        $oldPassword,
    );

    verify(
        is_array($authenticated) && (int) $authenticated['id'] === 1,
        'Подменное хранилище не позволило выполнить вход.',
    );
    verify(
        $request->session('admin_authenticated', false) === true
            && (int) $request->session('admin_auth_version', 0) === 1,
        'Вход не создал прежние параметры административной сессии.',
    );
    verify(
        $memoryAdminUsers->user['password_hash'] !== $initialHash
            && password_verify($oldPassword, $memoryAdminUsers->user['password_hash']),
        'Не обновлён устаревший хеш пароля.',
    );
    verify(
        $memoryAdminUsers->lastLoginAt !== null,
        'Не записано время успешного входа.',
    );
    verify(
        $auth->authenticate($request, 'auth-smoke', 'wrong-password') === null,
        'Неверный пароль принят.',
    );

    $memoryAdminUsers->user['status'] = 'inactive';
    verify(
        $auth->authenticate($request, 'auth-smoke', $oldPassword) === null,
        'Неактивная учётная запись принята.',
    );
    $memoryAdminUsers->user['status'] = 'active';

    verify($auth->current($request) !== null, 'Текущая административная сессия не распознана.');
    $request->setSession('admin_auth_version', 2);
    verify($auth->current($request) === null, 'Устаревшая версия сессии не отклонена.');
    $request->setSession('admin_auth_version', 1);

    $newPassword = 'Auth-store-smoke-456';
    verify(
        $auth->rotatePassword(
            $request,
            $oldPassword,
            $newPassword,
            $newPassword,
        ) === 2,
        'Смена пароля не увеличила версию авторизации.',
    );
    verify(
        (int) $memoryAdminUsers->user['auth_version'] === 2
            && password_verify($newPassword, $memoryAdminUsers->user['password_hash'])
            && $auth->current($request) !== null,
        'Новое значение пароля или версия сессии не сохранены.',
    );

    $auth->logout();
    echo "Предметный контракт учётной записи администратора проверен на подменном хранилище." . PHP_EOL;
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_destroy();
    }
    foreach (glob($authSessionDirectory . '/*') ?: [] as $sessionFile) {
        unlink($sessionFile);
    }
    rmdir($authSessionDirectory);
    if (is_string($previousSessionPath)) {
        session_save_path($previousSessionPath);
    }
}

$memoryAuthorization = new class implements AdminAuthorizationStore {
    public array $calls = [];
    public bool $permissionResult = false;
    public ?array $scopeResult = [];
    public array $roleResult = [];

    public function hasPermission(int $userId, string $permission): bool
    {
        $this->calls[] = ['permission', $userId, $permission];

        return $this->permissionResult;
    }

    public function permissionScopeKeys(
        int $userId,
        string $permission,
        string $siteKey,
        string $scopeType,
    ): ?array {
        $this->calls[] = [
            'scope',
            $userId,
            $permission,
            $siteKey,
            $scopeType,
        ];

        return $this->scopeResult;
    }

    public function roles(int $userId): array
    {
        $this->calls[] = ['roles', $userId];

        return $this->roleResult;
    }
};

$authorization = new AuthorizationService($memoryAuthorization);
verify(
    !$authorization->hasPermission(0, 'publications.read')
        && !$authorization->hasPermission(7, ''),
    'Проверка разрешения приняла пустые входные данные.',
);
verify(
    $memoryAuthorization->calls === [],
    'Проверка некорректных данных обратилась к хранилищу.',
);

$memoryAuthorization->permissionResult = true;
verify(
    $authorization->hasPermission(7, 'publications.read'),
    'Сервис не передал проверку разрешения хранилищу.',
);

$memoryAuthorization->scopeResult = ['org-a', 'org-z'];
verify(
    $authorization->permissionScopeKeys(
        7,
        ' publications.edit ',
        ' default ',
        ' organization ',
    ) === ['org-a', 'org-z'],
    'Сервис изменил результат проверки ограниченной области.',
);
$lastScopeCall = $memoryAuthorization->calls[array_key_last($memoryAuthorization->calls)];
verify(
    $lastScopeCall === [
        'scope',
        7,
        'publications.edit',
        'default',
        'organization',
    ],
    'Параметры области доступа не нормализованы перед обращением к хранилищу.',
);

$memoryAuthorization->scopeResult = null;
verify(
    $authorization->permissionScopeKeys(
        7,
        'publications.edit',
        'default',
        'organization',
    ) === null,
    'Потеряна семантика глобального разрешения.',
);
$memoryAuthorization->scopeResult = [];
verify(
    $authorization->permissionScopeKeys(
        7,
        'publications.edit',
        'default',
        'organization',
    ) === [],
    'Потеряна семантика отсутствия разрешения.',
);

$callsBeforeInvalidScope = count($memoryAuthorization->calls);
verify(
    $authorization->permissionScopeKeys(
        7,
        'publications.edit',
        '',
        'organization',
    ) === []
        && count($memoryAuthorization->calls) === $callsBeforeInvalidScope,
    'Некорректная область доступа передана хранилищу.',
);

$memoryAuthorization->roleResult = ['editor'];
verify(
    $authorization->roles(7) === ['editor'],
    'Список ролей не возвращён из предметного хранилища.',
);
echo "Предметный контракт административных разрешений проверен на подменном хранилище." . PHP_EOL;

$memoryPasswordResetStore = new class implements AdminPasswordResetStore {
    public array $calls = [];
    public array $tokens = [];
    public array $user = [
        'id' => 17,
        'email' => 'reset@example.invalid',
        'display_name' => 'Тестовый администратор',
        'status' => 'active',
    ];
    public string $passwordHash;
    public int $authVersion = 3;

    public function __construct()
    {
        $hash = password_hash(
            'Current-password-123',
            PASSWORD_BCRYPT,
            ['cost' => 4],
        );
        if (!is_string($hash)) {
            throw new RuntimeException('Не создан тестовый хеш пароля.');
        }
        $this->passwordHash = $hash;
    }

    public function findActiveUserByEmail(string $email): ?array
    {
        $this->calls[] = ['find', $email];

        if (
            $this->user['status'] !== 'active'
            || strtolower((string) $this->user['email']) !== strtolower($email)
        ) {
            return null;
        }

        return [
            'id' => $this->user['id'],
            'display_name' => $this->user['display_name'],
            'email' => $this->user['email'],
        ];
    }

    public function issueToken(
        int $userId,
        string $tokenHash,
        string $createdAt,
        string $expiresAt,
    ): void {
        $this->calls[] = ['issue', $userId, $tokenHash];

        foreach ($this->tokens as &$token) {
            if (
                $token['user_id'] === $userId
                && $token['used_at'] === null
            ) {
                $token['used_at'] = $createdAt;
            }
        }
        unset($token);

        $this->tokens[$tokenHash] = [
            'user_id' => $userId,
            'expires_at' => $expiresAt,
            'used_at' => null,
        ];
    }

    public function tokenIsValid(string $tokenHash, string $now): bool
    {
        $token = $this->tokens[$tokenHash] ?? null;

        return is_array($token)
            && $token['used_at'] === null
            && $token['expires_at'] > $now
            && $this->user['status'] === 'active'
            && (int) $token['user_id'] === (int) $this->user['id'];
    }

    public function invalidateTokenHash(
        string $tokenHash,
        string $usedAt,
    ): void {
        $this->calls[] = ['invalidate', $tokenHash];

        if (isset($this->tokens[$tokenHash])) {
            $this->tokens[$tokenHash]['used_at'] = $usedAt;
        }
    }

    public function resetPassword(
        string $tokenHash,
        string $now,
        callable $passwordHashFactory,
    ): void {
        $this->calls[] = ['reset', $tokenHash];

        if (!$this->tokenIsValid($tokenHash, $now)) {
            throw new InvalidArgumentException(
                'Ссылка восстановления недействительна или истекла.'
            );
        }

        $previousHash = $this->passwordHash;
        $previousVersion = $this->authVersion;
        $previousTokens = $this->tokens;

        try {
            $newHash = $passwordHashFactory($this->passwordHash);
            if ($newHash === '') {
                throw new RuntimeException('Пустой хеш пароля.');
            }

            $this->passwordHash = $newHash;
            $this->authVersion = max(1, $this->authVersion + 1);

            foreach ($this->tokens as &$token) {
                if (
                    (int) $token['user_id'] === (int) $this->user['id']
                    && $token['used_at'] === null
                ) {
                    $token['used_at'] = $now;
                }
            }
            unset($token);
        } catch (Throwable $error) {
            $this->passwordHash = $previousHash;
            $this->authVersion = $previousVersion;
            $this->tokens = $previousTokens;
            throw $error;
        }
    }
};

$memoryPasswordResetTransport = new class implements PasswordResetTransport {
    public array $messages = [];
    public bool $fail = false;

    public function deliver(PasswordResetMessage $message): void
    {
        $this->messages[] = $message;

        if ($this->fail) {
            throw new RuntimeException('Тестовый отказ доставки.');
        }
    }
};

$passwordReset = new AdminPasswordResetService(
    $memoryPasswordResetStore,
    $memoryPasswordResetTransport,
    'https://church.example/',
    600,
);
$findCallsBeforeInvalidEmail = count($memoryPasswordResetStore->calls);
verify(
    !$passwordReset->requestReset('не-адрес')
        && count($memoryPasswordResetStore->calls) === $findCallsBeforeInvalidEmail,
    'Некорректный email передан хранилищу восстановления.',
);
verify(
    !$passwordReset->requestReset('unknown@example.invalid')
        && $memoryPasswordResetTransport->messages === [],
    'Неизвестный email получил письмо восстановления.',
);
verify(
    $passwordReset->requestReset(' RESET@example.invalid '),
    'Сервис не выпустил токен для активной учётной записи.',
);

$resetTokenFromMessage = static function (PasswordResetMessage $message): string {
    $query = parse_url($message->resetUrl, PHP_URL_QUERY);
    if (!is_string($query)) {
        return '';
    }
    parse_str($query, $parameters);

    return is_string($parameters['token'] ?? null)
        ? $parameters['token']
        : '';
};
$memoryToken = $resetTokenFromMessage(
    $memoryPasswordResetTransport->messages[0],
);
$memoryTokenHash = hash('sha256', $memoryToken);
verify(
    preg_match('/^[A-Za-z0-9_-]{43}$/D', $memoryToken) === 1
        && isset($memoryPasswordResetStore->tokens[$memoryTokenHash])
        && !isset($memoryPasswordResetStore->tokens[$memoryToken]),
    'Сервис сохранил открытый токен вместо его хеша.',
);
verify(
    $passwordReset->tokenIsValid($memoryToken),
    'Сервис не делегировал проверку токена хранилищу.',
);

$resetCallsBeforeMismatch = count($memoryPasswordResetStore->calls);
denied(
    fn() => $passwordReset->resetPassword(
        $memoryToken,
        'New-password-123',
        'different-confirmation',
    ),
    'Несовпадающее подтверждение пароля принято.',
);
verify(
    count($memoryPasswordResetStore->calls) === $resetCallsBeforeMismatch
        && $passwordReset->tokenIsValid($memoryToken),
    'Ошибка проверки пароля погасила токен или обратилась к хранилищу.',
);
denied(
    fn() => $passwordReset->resetPassword(
        $memoryToken,
        'Current-password-123',
        'Current-password-123',
    ),
    'Текущий пароль ошибочно принят как новый.',
);
verify(
    $passwordReset->tokenIsValid($memoryToken)
        && $memoryPasswordResetStore->authVersion === 3,
    'Отказ смены пароля не сохранил токен и версию авторизации.',
);

$passwordReset->resetPassword(
    $memoryToken,
    'New-password-456',
    'New-password-456',
);
verify(
    password_verify(
        'New-password-456',
        $memoryPasswordResetStore->passwordHash,
    )
        && $memoryPasswordResetStore->authVersion === 4
        && !$passwordReset->tokenIsValid($memoryToken),
    'Смена пароля не обновила хеш, версию сессии и статус токена.',
);

$memoryPasswordResetTransport->fail = true;
denied(
    fn() => $passwordReset->requestReset('reset@example.invalid'),
    'Ошибка доставки письма не была передана вызывающему коду.',
);
$failedMemoryToken = $resetTokenFromMessage(
    $memoryPasswordResetTransport->messages[1],
);
verify(
    $failedMemoryToken !== ''
        && !$passwordReset->tokenIsValid($failedMemoryToken),
    'Токен неудачной доставки остался действительным.',
);
echo "Предметный контракт восстановления пароля проверен на подменном хранилище." . PHP_EOL;

$memoryAuditStore = new class implements AuditLogStore {
    /** @var list<array<string,mixed>> */
    public array $records = [];

    public function record(
        string $eventType,
        string $severity,
        ?int $actorUserId,
        ?string $subjectType,
        ?string $subjectId,
        ?string $clientIp,
        ?string $userAgent,
        string $metadataJson,
        string $createdAt,
    ): void {
        $this->records[] = compact(
            'eventType',
            'severity',
            'actorUserId',
            'subjectType',
            'subjectId',
            'clientIp',
            'userAgent',
            'metadataJson',
            'createdAt',
        );
    }
};

$distributionEvents = new class implements DistributionEventListener {
    /** @var list<array{eventType:string,payload:array<string,mixed>}> */
    public array $events = [];

    public function enqueue(string $eventType, array $payload): void
    {
        $this->events[] = [
            'eventType' => $eventType,
            'payload' => $payload,
        ];
    }
};
DistributionEventRegistry::register($distributionEvents);
AuditLog::setStore($memoryAuditStore);

$auditRequest = new Request(server: [
    'REMOTE_ADDR' => '203.0.113.7',
    'HTTP_USER_AGENT' => str_repeat('A', 300),
]);
AuditLog::emit(
    'publication.scheduled_published',
    'warning',
    7,
    'publication',
    'audit-smoke-publication',
    [
        'visible' => 'значение',
        'password' => 'не сохранять',
        'nested' => [
            'api_token' => 'не сохранять',
            'visible' => 42,
        ],
        'unsupported' => new stdClass(),
    ],
    $auditRequest,
);

$auditRecord = $memoryAuditStore->records[0] ?? null;
verify(is_array($auditRecord), 'Фасад не передал запись предметному хранилищу.');
$auditMetadata = json_decode(
    (string) $auditRecord['metadataJson'],
    true,
    64,
    JSON_THROW_ON_ERROR,
);
verify(
    $auditRecord['eventType'] === 'publication.scheduled_published'
        && $auditRecord['severity'] === 'warning'
        && $auditRecord['actorUserId'] === 7
        && $auditRecord['subjectType'] === 'publication'
        && $auditRecord['subjectId'] === 'audit-smoke-publication',
    'Фасад изменил тип, уровень или субъект события.',
);
verify(
    $auditRecord['clientIp'] === '203.0.113.7'
        && $auditRecord['userAgent'] === str_repeat('A', 255),
    'Фасад изменил IP-адрес или ограничение длины User-Agent.',
);
verify(
    is_array($auditMetadata)
        && ($auditMetadata['visible'] ?? null) === 'значение'
        && !isset($auditMetadata['password'])
        && !isset($auditMetadata['unsupported'])
        && ($auditMetadata['nested']['visible'] ?? null) === 42
        && !isset($auditMetadata['nested']['api_token']),
    'Очистка метаданных не скрыла чувствительные или неподдерживаемые значения.',
);
verify(
    preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D', $auditRecord['createdAt']) === 1,
    'Время события имеет неожиданный формат.',
);
verify(
    ($distributionEvents->events[0] ?? null) === [
        'eventType' => 'publication.published',
        'payload' => ['public_id' => 'audit-smoke-publication'],
    ],
    'Событие отложенной публикации не передано в распространение.',
);

AuditLog::emit(
    'admin.account.updated',
    'info',
    null,
    null,
    null,
);
$nullableAuditRecord = $memoryAuditStore->records[1] ?? null;
verify(
    is_array($nullableAuditRecord)
        && $nullableAuditRecord['actorUserId'] === null
        && $nullableAuditRecord['subjectType'] === null
        && $nullableAuditRecord['subjectId'] === null
        && $nullableAuditRecord['clientIp'] === null
        && $nullableAuditRecord['userAgent'] === null
        && count($distributionEvents->events) === 1,
    'Фасад нарушил nullable-поля или отправил постороннее событие.',
);

$previousErrorLog = (string) ini_get('error_log');
$fallbackLog = sys_get_temp_dir()
    . '/churchcms-audit-fallback-'
    . bin2hex(random_bytes(6))
    . '.log';
if (file_put_contents($fallbackLog, '') === false) {
    throw new RuntimeException('Не удалось создать временный журнал fallback.');
}

try {
    if (ini_set('error_log', $fallbackLog) === false) {
        throw new RuntimeException('Не удалось перенаправить журнал fallback.');
    }

    $failingAuditStore = new class implements AuditLogStore {
        public function record(
            string $eventType,
            string $severity,
            ?int $actorUserId,
            ?string $subjectType,
            ?string $subjectId,
            ?string $clientIp,
            ?string $userAgent,
            string $metadataJson,
            string $createdAt,
        ): void {
            throw new RuntimeException('audit-store-smoke-failure');
        }
    };
    AuditLog::setStore($failingAuditStore);
    AuditLog::emit(
        'publication.withdrawn',
        'error',
        null,
        'publication',
        'audit-fallback-publication',
    );

    $fallbackContent = file_get_contents($fallbackLog);
    verify(
        is_string($fallbackContent)
            && str_contains($fallbackContent, 'ChurchCMS audit fallback:')
            && str_contains($fallbackContent, 'event=publication.withdrawn')
            && str_contains($fallbackContent, 'audit-store-smoke-failure'),
        'Ошибка записи не попала в системный журнал.',
    );
    verify(
        ($distributionEvents->events[1] ?? null) === [
            'eventType' => 'publication.withdrawn',
            'payload' => ['public_id' => 'audit-fallback-publication'],
        ],
        'Ошибка записи заблокировала распространение события публикации.',
    );
} finally {
    AuditLog::setStore(null);
    ini_set('error_log', $previousErrorLog);
    @unlink($fallbackLog);
}

echo "Предметный контракт журнала действий проверен на подменном хранилище." . PHP_EOL;

verify(array_map(static fn(DatabaseBackend $backend): string => $backend->value, DatabaseBackend::cases())
    === ['pgsql', 'mysql', 'mariadb', 'mongodb', 'redis'], 'Каталог основных баз неполон.');
verify(DatabaseBackend::PostgreSQL->defaultPort() === 5432, 'Неверный порт PostgreSQL.');
verify(DatabaseBackend::MySQL->defaultPort() === 3306, 'Неверный порт MySQL.');
verify(DatabaseBackend::MariaDB->extension() === 'pdo_mysql', 'Неверное расширение MariaDB.');
verify(DatabaseBackend::MongoDB->defaultPort() === 27017 && DatabaseBackend::Redis->defaultPort() === 6379, 'Неверный порт нереляционной БД.');
verify(DatabaseBackend::PostgreSQL->available() === extension_loaded('pdo_pgsql'), 'Неверная диагностика драйвера PostgreSQL.');
verify(DatabaseBackend::MySQL->available() === extension_loaded('pdo_mysql'), 'Неверная диагностика драйвера MySQL.');

$manager = new DatabaseManager();
verify($manager instanceof StorageRuntime, 'Нет контракта хранилища.');
foreach ([DatabaseBackend::MongoDB, DatabaseBackend::Redis] as $backend) {
    verify(!$backend->implemented() && !$backend->available(), 'Не реализованный адаптер отмечен доступным.');
    denied(fn() => $manager->prepareInstallation(['driver' => $backend->value]), 'Недоступный адаптер разрешил установку.');
}

denied(fn() => DatabaseBackend::select('sqlite'), 'Неизвестный тип базы принят.');
denied(fn() => DatabaseBackend::select(['pgsql']), 'Неверный тип идентификатора принят.');

$settings = [
    'driver' => 'pgsql', 'host' => '127.0.0.1', 'port' => 5432,
    'database' => 'churchcms', 'username' => 'churchcms', 'password' => 'synthetic-only',
    'tls' => 'verify-full', 'topology' => 'single-primary',
];
DatabaseBackend::PostgreSQL->validateSettings($settings);
foreach ([
    ['host' => 'localhost;sslmode=disable'],
    ['port' => 0],
    ['port' => 65536],
    ['port' => '5432'],
    ['database' => 'db;drop'],
    ['username' => ''],
    ['tls' => 'unknown'],
    ['topology' => 'multi-primary'],
] as $bad) {
    denied(fn() => DatabaseBackend::PostgreSQL->validateSettings(array_replace($settings, $bad)), 'Небезопасные параметры приняты.');
}
verify(DatabaseBackend::MariaDB->implemented() && DatabaseBackend::MariaDB->available() === extension_loaded('pdo_mysql'), 'Неверная доступность MariaDB.');
verify(DatabaseBackend::MariaDB->sqlDriver() === 'mysql' && DatabaseBackend::MariaDB->value !== DatabaseBackend::MySQL->value, 'Семейство PDO подменяет идентификатор сервера.');
foreach ([
    [DatabaseBackend::PostgreSQL, 'pgsql', '16.4'],
    [DatabaseBackend::MySQL, 'mysql', '8.4.2'],
    [DatabaseBackend::MariaDB, 'mysql', '10.11.8-MariaDB'],
    [DatabaseBackend::MariaDB, 'mysql', '5.5.5-10.11.8-MariaDB'],
] as [$backend, $driver, $version]) {
    $backend->assertServerIdentity($driver, $version);
}
foreach ([
    [DatabaseBackend::PostgreSQL, 'mysql', '8.4.2'],
    [DatabaseBackend::PostgreSQL, 'pgsql', '15.8'],
    [DatabaseBackend::MySQL, 'mysql', '10.11.8-MariaDB'],
    [DatabaseBackend::MariaDB, 'mysql', '8.4.2'],
    [DatabaseBackend::MariaDB, 'mysql', '5.5.5-10.6.8-MariaDB'],
    [DatabaseBackend::MariaDB, 'mysql', 'неизвестная версия'],
] as [$backend, $driver, $version]) {
    denied(fn() => $backend->assertServerIdentity($driver, $version), 'Принят чужой или неподдерживаемый сервер.');
}
foreach ([DatabaseBackend::MySQL, DatabaseBackend::MariaDB] as $backend) {
    denied(fn() => $backend->validateSettings($settings), 'Разрешён проверяемый TLS без CA.');
    denied(fn() => $backend->tlsCa(['tls' => 'verify-full', 'tls_ca' => 'https://example.test/ca.pem']), 'Разрешён внешний путь CA.');
    verify($backend->tlsCa(['tls' => 'disabled']) === null, 'Некорректная конфигурация TLS.');
}
$caFixture = sys_get_temp_dir() . '/churchcms-ca-fixture-' . bin2hex(random_bytes(6));
file_put_contents($caFixture, 'fixture-only');
try {
    foreach ([DatabaseBackend::MySQL, DatabaseBackend::MariaDB, DatabaseBackend::PostgreSQL] as $backend) {
        verify($backend->tlsCa(['tls' => 'verify-full', 'tls_ca' => $caFixture]) === $caFixture, 'Не принят локальный путь CA.');
    }
} finally {
    unlink($caFixture);
}

$fixture = sys_get_temp_dir() . '/churchcms-storage-binding-' . bin2hex(random_bytes(6));
mkdir($fixture . '/storage', 0700, true);
try {
    DatabaseManager::assertInstallationBackend(DatabaseBackend::PostgreSQL, $fixture);
    DatabaseManager::bindInstallationBackend(DatabaseBackend::PostgreSQL, $fixture);
    DatabaseManager::bindInstallationBackend(DatabaseBackend::PostgreSQL, $fixture);
    verify(trim((string) file_get_contents($fixture . '/storage/.database-backend')) === 'pgsql', 'Тип основной базы не зафиксирован.');
    denied(fn() => DatabaseManager::assertInstallationBackend(DatabaseBackend::MySQL, $fixture), 'Разрешена смена основной базы.');
    denied(fn() => DatabaseManager::bindInstallationBackend(DatabaseBackend::Redis, $fixture), 'Разрешена перезапись привязки.');
    file_put_contents($fixture . '/storage/.database-backend', 'corrupted');
    denied(fn() => DatabaseManager::assertInstallationBackend(DatabaseBackend::PostgreSQL, $fixture), 'Принята повреждённая привязка.');
} finally {
    unlink($fixture . '/storage/.database-backend');
    rmdir($fixture . '/storage');
    rmdir($fixture);
}
require_once $root . '/core/Clock.php';
require_once $root . '/core/ConcurrentModification.php';

$clock = new \ChurchCMS\Core\Clock(static fn(): DateTimeImmutable => new DateTimeImmutable('2026-12-14T16:00:00+03:00'));
verify($clock->sqlTimestamp() === '2026-12-14 13:00:00', 'Нарушена нормализация времени UTC.');
verify($clock->now()->getTimezone()->getName() === 'UTC', 'Неверный часовой пояс.');
foreach ([1, '1', 2, '2'] as $value) {
    verify(\ChurchCMS\Core\ConcurrentModification::submitted($value, (int) $value) === (int) $value, 'Не принята актуальная версия.');
}
foreach ([null, [], true, false, 0, -1, 'abc', '2', 1.0, '1.2', '99999999999999999999999'] as $value) {
    denied(fn() => \ChurchCMS\Core\ConcurrentModification::submitted($value, 1), 'Принята некорректная или устаревшая версия.');
}
echo "Каталог СУБД, параметры, привязка, часы UTC и версии записей проверены.\n";



// Проверяем, что общий жизненный цикл работает с миграциями без PDO и SQL.
foreach ([
    $root . '/core/Migration.php',
    $root . '/core/ReversibleMigration.php',
    $root . '/core/MigrationExecutor.php',
    $root . '/core/MigrationRunner.php',
    $root . '/core/StorageMigrations.php',
] as $path) {
    $source = file_get_contents($path);
    verify(is_string($source) && !str_contains($source, 'PDO'), 'Общий контракт миграций зависит от PDO: ' . basename($path));
}
verify(
    array_map(
        static fn(ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(Migration::class))->getMethods(),
    ) === ['id'],
    'Нейтральный контракт миграции содержит операции конкретного хранилища.',
);
verify(
    array_map(
        static fn(ReflectionMethod $method): string => $method->getName(),
        (new ReflectionClass(ReversibleMigration::class))->getMethods(),
    ) === ['id'],
    'Общий маркер обратимой миграции содержит операции конкретного хранилища.',
);

$migrationFixture = sys_get_temp_dir() . '/churchcms-migration-lifecycle-' . bin2hex(random_bytes(6));
mkdir($migrationFixture . '/database/migrations', 0700, true);
try {
    file_put_contents(
        $migrationFixture . '/database/migrations/20990101_000000_document_fixture.php',
        <<<'PHP'
<?php

declare(strict_types=1);

return new class implements \ChurchCMS\Core\Migration {
    public function id(): string
    {
        return '20990101_000000_document_fixture';
    }
};
PHP,
    );
    file_put_contents(
        $migrationFixture . '/database/migrations/20990101_000001_document_reversible_fixture.php',
        <<<'PHP'
<?php

declare(strict_types=1);

return new class implements \ChurchCMS\Core\ReversibleMigration {
    public function id(): string
    {
        return '20990101_000001_document_reversible_fixture';
    }
};
PHP,
    );

    $memoryExecutor = new class implements MigrationExecutor {
        /** @var list<string> */
        private array $applied = [];

        public function supports(Migration $migration): bool
        {
            return true;
        }

        public function migrate(array $migrations): array
        {
            $executed = [];
            foreach ($migrations as $migration) {
                if (in_array($migration->id(), $this->applied, true)) {
                    continue;
                }
                $this->applied[] = $migration->id();
                $executed[] = $migration->id();
            }
            return $executed;
        }

        public function appliedIds(): array
        {
            return $this->applied;
        }

        public function applyReversible(array $migrations): array
        {
            $executed = [];
            foreach ($migrations as $migration) {
                if (in_array($migration->id(), $this->applied, true)) {
                    throw new RuntimeException('Миграция уже применена в проверочном адаптере.');
                }
                $this->applied[] = $migration->id();
                $executed[] = $migration->id();
            }
            return $executed;
        }

        public function rollback(array $migrations): array
        {
            $rolledBack = [];
            foreach ($migrations as $migration) {
                $id = $migration->id();
                if (!in_array($id, $this->applied, true)) {
                    throw new RuntimeException('Проверочный адаптер не нашёл применённую миграцию.');
                }
                $this->applied = array_values(array_filter(
                    $this->applied,
                    static fn(string $appliedId): bool => $appliedId !== $id,
                ));
                $rolledBack[] = $id;
            }
            return $rolledBack;
        }
    };

    $migrationRunner = new MigrationRunner($memoryExecutor, $migrationFixture);
    verify(
        $migrationRunner->validate() === [
            '20990101_000000_document_fixture',
            '20990101_000001_document_reversible_fixture',
        ],
        'Обнаружение нейтральных миграций нарушило порядок или потребовало БД.',
    );
    verify(
        $migrationRunner->pendingIds() === [
            '20990101_000000_document_fixture',
            '20990101_000001_document_reversible_fixture',
        ],
        'Не найден список ожидающих нейтральных миграций.',
    );
    verify(
        $migrationRunner->applyReversible(['20990101_000001_document_reversible_fixture'])
            === ['20990101_000001_document_reversible_fixture'],
        'Не применена обратимая миграция через нейтральный адаптер.',
    );
    verify(
        $migrationRunner->rollback(['20990101_000001_document_reversible_fixture'])
            === ['20990101_000001_document_reversible_fixture'],
        'Не выполнен откат нейтральной миграции через адаптер.',
    );
    verify(
        $migrationRunner->migrate() === [
            '20990101_000000_document_fixture',
            '20990101_000001_document_reversible_fixture',
        ],
        'Общий координатор не передал миграции выбранному адаптеру.',
    );
    verify($migrationRunner->pendingIds() === [], 'После применения остались ожидающие миграции.');
} finally {
    foreach (glob($migrationFixture . '/database/migrations/*.php') ?: [] as $file) {
        unlink($file);
    }
    rmdir($migrationFixture . '/database/migrations');
    rmdir($migrationFixture . '/database');
    rmdir($migrationFixture);
}
echo "Нейтральный жизненный цикл миграций проверен без подключения к БД." . PHP_EOL;

if (in_array('--sql', $argv, true)) {
    require $root . '/core.php';
    $manager = DatabaseManager::getInstance();
    $backend = $manager->backend();
    verify($backend->value === getenv('CHURCHCMS_TEST_SQL'), 'Подключён не тот сервер, который указан в матрице.');
    $pdo = $manager->connection();
    $backend->assertServerIdentity((string) $pdo->getAttribute(PDO::ATTR_DRIVER_NAME), (string) $pdo->getAttribute(PDO::ATTR_SERVER_VERSION));
    $settings = \ChurchCMS\Core\Config::get('database');
    $manager->preflight($settings);
    if ($backend !== DatabaseBackend::PostgreSQL) {
        $other = $backend === DatabaseBackend::MariaDB ? DatabaseBackend::MySQL : DatabaseBackend::MariaDB;
        denied(fn() => $manager->preflight(array_replace($settings, ['driver' => $other->value])), 'Сервер другого производителя принят.');
    }

    $jsonType = $backend === DatabaseBackend::PostgreSQL ? 'JSONB' : 'JSON';
    $engine = $backend === DatabaseBackend::PostgreSQL ? '' : ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci';
    $pdo->exec("CREATE TEMPORARY TABLE churchcms_sql_smoke (
        id INTEGER PRIMARY KEY,
        label VARCHAR(64) NOT NULL UNIQUE,
        amount DECIMAL(18,2) NOT NULL CHECK (amount >= 0),
        metadata {$jsonType} NOT NULL,
        optional_text VARCHAR(64) NULL,
        moment TIMESTAMP NOT NULL
    ){$engine}");
    try {
        $insert = $pdo->prepare('INSERT INTO churchcms_sql_smoke (id, label, amount, metadata, optional_text, moment)
            VALUES (:id, :label, :amount, :metadata, NULL, :moment)');
        $values = ['id' => 1, 'label' => 'Бета', 'amount' => '1234567890123456.78',
            'metadata' => '{"language":"ru"}', 'moment' => '2026-12-14 13:00:00'];
        $insert->execute($values);
        $insert->execute(array_replace($values, ['id' => 2, 'label' => 'Альфа']));
        $jsonRead = match ($backend) {
            DatabaseBackend::PostgreSQL => "metadata->>'language'",
            DatabaseBackend::MySQL, DatabaseBackend::MariaDB => "JSON_UNQUOTE(JSON_EXTRACT(metadata, '$.language'))",
        };
        $read = $pdo->prepare("SELECT label, amount, optional_text, moment, {$jsonRead} AS language
            FROM churchcms_sql_smoke ORDER BY label LIMIT :limit OFFSET :offset");
        $read->bindValue(':limit', 1, PDO::PARAM_INT);
        $read->bindValue(':offset', 0, PDO::PARAM_INT);
        $read->execute();
        $row = $read->fetch();
        $read->closeCursor();
        verify(is_array($row) && $row['label'] === 'Альфа' && (string) $row['amount'] === $values['amount']
            && $row['optional_text'] === null && $row['language'] === 'ru'
            && str_starts_with((string) $row['moment'], $values['moment']), 'Нарушена семантика сортировки, decimal, JSON, NULL или времени.');
        foreach ([['id' => 3], ['id' => 3, 'label' => 'Гамма', 'amount' => '-0.01'],
            ['id' => 3, 'label' => 'Гамма', 'metadata' => '{broken']] as $bad) {
            try {
                $insert->execute(array_replace($values, $bad));
                throw new LogicException('Сервер не обеспечил ограничение уникальности, CHECK или JSON.');
            } catch (PDOException) {
            }
        }
        try {
            $manager->atomic(function () use ($insert, $values): void {
                $insert->execute(array_replace($values, ['id' => 3, 'label' => 'Гамма']));
                throw new RuntimeException('sql-smoke-rollback');
            });
            throw new LogicException('Исключение атомарного сценария потеряно.');
        } catch (RuntimeException $error) {
            verify($error->getMessage() === 'sql-smoke-rollback', 'Неожиданный сбой транзакции.');
        }
        verify((int) $pdo->query('SELECT COUNT(*) FROM churchcms_sql_smoke')->fetchColumn() === 2, 'Откат не сохранил целостность данных.');
    } finally {
        $pdo->exec('DROP TABLE churchcms_sql_smoke');
    }
    echo 'Нативная проверка сервера: ' . $backend->label() . PHP_EOL;
}
