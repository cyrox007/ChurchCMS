<?php

declare(strict_types=1);

namespace ChurchCMS\App\Services;

use ChurchCMS\Core\AdminPasswordResetRepository;
use ChurchCMS\Core\AdminPasswordResetStore;
use ChurchCMS\Core\Config;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

final class AdminPasswordResetService
{
    private const TOKEN_BYTES = 32;

    public function __construct(
        private readonly AdminPasswordResetStore $store,
        private readonly PasswordResetTransport $transport,
        private readonly string $baseUrl,
        private readonly int $ttlSeconds = 1800,
    ) {
    }

    public static function fromConfig(): self
    {
        return new self(
            AdminPasswordResetRepository::fromDatabase(),
            PasswordResetTransportFactory::fromConfig(),
            rtrim(
                (string) Config::get(
                    'app.url',
                    'http://localhost',
                ),
                '/',
            ),
            max(
                300,
                min(
                    86400,
                    (int) Config::get(
                        'security.password_reset.ttl_seconds',
                        1800,
                    ),
                ),
            ),
        );
    }

    public function requestReset(string $email): bool
    {
        $email = self::normalizeEmail($email);
        if ($email === null) {
            return false;
        }

        $user = $this->store->findActiveUserByEmail($email);
        if ($user === null) {
            return false;
        }

        $token = self::token();
        $tokenHash = hash('sha256', $token);
        $createdAt = gmdate('Y-m-d H:i:s');
        $expiresAt = gmdate(
            'Y-m-d H:i:s',
            time() + $this->ttlSeconds,
        );

        $this->store->issueToken(
            (int) $user['id'],
            $tokenHash,
            $createdAt,
            $expiresAt,
        );

        try {
            $this->transport->deliver(
                new PasswordResetMessage(
                    email: (string) $user['email'],
                    displayName: (string) $user['display_name'],
                    resetUrl: $this->resetUrl($token),
                    expiresAt: $expiresAt,
                ),
            );

            return true;
        } catch (Throwable $error) {
            $this->store->invalidateTokenHash(
                $tokenHash,
                gmdate('Y-m-d H:i:s'),
            );

            throw new RuntimeException(
                'Не удалось доставить ссылку восстановления.',
                0,
                $error,
            );
        }
    }

    public function tokenIsValid(string $token): bool
    {
        $hash = self::tokenHash($token);
        if ($hash === null) {
            return false;
        }

        return $this->store->tokenIsValid(
            $hash,
            gmdate('Y-m-d H:i:s'),
        );
    }

    public function resetPassword(
        string $token,
        string $newPassword,
        string $confirmation,
    ): void {
        $tokenHash = self::tokenHash($token);

        if ($tokenHash === null) {
            throw new InvalidArgumentException(
                'Ссылка восстановления недействительна.'
            );
        }

        self::validatePassword(
            $newPassword,
            $confirmation,
        );

        $this->store->resetPassword(
            $tokenHash,
            gmdate('Y-m-d H:i:s'),
            static function (string $currentPasswordHash) use (
                $newPassword,
            ): string {
                if (password_verify(
                    $newPassword,
                    $currentPasswordHash,
                )) {
                    throw new InvalidArgumentException(
                        'Новый пароль должен отличаться от текущего.'
                    );
                }

                $passwordHash = password_hash(
                    $newPassword,
                    PASSWORD_DEFAULT,
                );

                if (
                    !is_string($passwordHash)
                    || $passwordHash === ''
                ) {
                    throw new RuntimeException(
                        'Не удалось безопасно подготовить новый пароль.'
                    );
                }

                return $passwordHash;
            },
        );
    }

    private function resetUrl(string $token): string
    {
        return $this->baseUrl
            . '/admin/password/reset?token='
            . rawurlencode($token);
    }

    private static function token(): string
    {
        return rtrim(
            strtr(
                base64_encode(
                    random_bytes(self::TOKEN_BYTES)
                ),
                '+/',
                '-_',
            ),
            '=',
        );
    }

    private static function tokenHash(
        string $token,
    ): ?string {
        $token = trim($token);

        if (
            preg_match(
                '/^[A-Za-z0-9_-]{43}$/D',
                $token,
            ) !== 1
        ) {
            return null;
        }

        return hash('sha256', $token);
    }

    private static function normalizeEmail(
        string $email,
    ): ?string {
        $email = trim($email);

        if (
            $email === ''
            || strlen($email) > 255
            || filter_var(
                $email,
                FILTER_VALIDATE_EMAIL,
            ) === false
        ) {
            return null;
        }

        return $email;
    }

    private static function validatePassword(
        string $password,
        string $confirmation,
    ): void {
        if (
            strlen($password) < 8
            || strlen($password) > 4096
        ) {
            throw new InvalidArgumentException(
                'Новый пароль должен содержать не менее 8 символов.'
            );
        }

        if (!hash_equals(
            $password,
            $confirmation,
        )) {
            throw new InvalidArgumentException(
                'Новый пароль и подтверждение не совпадают.'
            );
        }
    }
}