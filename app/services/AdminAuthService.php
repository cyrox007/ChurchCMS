<?php

declare(strict_types=1);

namespace ChurchCMS\App\Services;

use ChurchCMS\Core\AdminUserRepository;
use ChurchCMS\Core\AdminUserStore;
use ChurchCMS\Core\Csrf;
use ChurchCMS\Core\Request;
use ChurchCMS\Core\SessionSecurity;

final class AdminAuthService
{
    public function __construct(
        private readonly AdminUserStore $users,
    ) {
    }

    public static function fromDatabase(): self
    {
        return new self(AdminUserRepository::fromDatabase());
    }

    /**
     * @return array{id:int,public_id:string,username:string,display_name:string,email:?string}|null
     */
    public function authenticate(Request $request, string $username, string $password): ?array
    {
        $username = trim($username);
        if ($username === '' || $password === '') {
            return null;
        }

        $user = $this->users->findByUsername($username);

        if (
            !is_array($user)
            || (string) ($user['status'] ?? '') !== 'active'
            || !password_verify($password, (string) ($user['password_hash'] ?? ''))
        ) {
            return null;
        }

        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash(
                (int) $user['id'],
                password_hash($password, PASSWORD_DEFAULT),
                gmdate('Y-m-d H:i:s'),
            );
        }

        SessionSecurity::regenerate();
        $request->setSession('admin_authenticated', true);
        $request->setSession('admin_user_id', (int) $user['id']);
        $request->setSession('admin_user_public_id', (string) $user['public_id']);
        $request->setSession('admin_auth_version', (int) ($user['auth_version'] ?? 1));
        $request->setSession('admin_authenticated_at', time());
        Csrf::rotate();

        $now = gmdate('Y-m-d H:i:s');
        $this->users->recordLogin((int) $user['id'], $now);

        return [
            'id' => (int) $user['id'],
            'public_id' => (string) $user['public_id'],
            'username' => (string) $user['username'],
            'display_name' => (string) $user['display_name'],
            'email' => isset($user['email']) ? (string) $user['email'] : null,
        ];
    }

    /**
     * @return array{id:int,public_id:string,username:string,display_name:string,email:?string}|null
     */
    public function current(Request $request): ?array
    {
        if ($request->session('admin_authenticated', false) !== true) {
            return null;
        }

        $id = (int) $request->session('admin_user_id', 0);
        if ($id <= 0) {
            return null;
        }

        $user = $this->users->findById($id);

        if (!is_array($user) || (string) $user['status'] !== 'active') {
            return null;
        }

        $sessionAuthVersion = (int) $request->session('admin_auth_version', 0);
        $databaseAuthVersion = (int) ($user['auth_version'] ?? 0);

        if (
            $sessionAuthVersion <= 0
            || $databaseAuthVersion <= 0
            || $sessionAuthVersion !== $databaseAuthVersion
        ) {
            return null;
        }

        return [
            'id' => (int) $user['id'],
            'public_id' => (string) $user['public_id'],
            'username' => (string) $user['username'],
            'display_name' => (string) $user['display_name'],
            'email' => isset($user['email']) ? (string) $user['email'] : null,
        ];
    }

    public function rotatePassword(
        Request $request,
        string $currentPassword,
        string $newPassword,
        string $confirmation,
    ): int {
        $user = $this->current($request);
        if ($user === null) {
            throw new \RuntimeException(
                'Сессия устарела. Войдите в систему заново.'
            );
        }

        if ($currentPassword === '') {
            throw new \InvalidArgumentException(
                'Укажите текущий пароль.'
            );
        }

        if (strlen($newPassword) < 8) {
            throw new \InvalidArgumentException(
                'Новый пароль должен содержать не менее 8 символов.'
            );
        }

        if (!hash_equals($newPassword, $confirmation)) {
            throw new \InvalidArgumentException(
                'Новый пароль и подтверждение не совпадают.'
            );
        }

        $credentials = $this->users->findCredentials((int) $user['id']);

        if (
            !is_array($credentials)
            || !password_verify(
                $currentPassword,
                (string) ($credentials['password_hash'] ?? ''),
            )
        ) {
            throw new \InvalidArgumentException(
                'Текущий пароль указан неверно.'
            );
        }

        if (
            password_verify(
                $newPassword,
                (string) $credentials['password_hash'],
            )
        ) {
            throw new \InvalidArgumentException(
                'Новый пароль должен отличаться от текущего.'
            );
        }

        $newVersion = max(
            1,
            (int) ($credentials['auth_version'] ?? 1) + 1,
        );
        $passwordHash = password_hash(
            $newPassword,
            PASSWORD_DEFAULT,
        );

        if (!is_string($passwordHash) || $passwordHash === '') {
            throw new \RuntimeException(
                'Не удалось безопасно подготовить новый пароль.'
            );
        }

        $this->users->updatePassword(
            (int) $user['id'],
            $passwordHash,
            $newVersion,
            gmdate('Y-m-d H:i:s'),
        );

        SessionSecurity::regenerate();
        $request->setSession('admin_auth_version', $newVersion);
        $request->setSession('admin_authenticated_at', time());
        Csrf::rotate();

        return $newVersion;
    }

    public function logout(): void
    {
        SessionSecurity::destroy();
    }
}
