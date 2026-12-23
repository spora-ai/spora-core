<?php

declare(strict_types=1);

namespace Spora\Auth;

use Illuminate\Database\Capsule\Manager as Capsule;
use SensitiveParameter;
use Spora\Auth\Exceptions\EmailTakenException;
use Spora\Auth\Exceptions\InvalidInvitationException;
use Spora\Models\User;

/** Issues email-bound account invitations and consumes them atomically with registration. */
final class UserInvitations
{
    private const TABLE = 'user_invitations';
    private const LIFETIME_SECONDS = 7 * 86400;

    public function __construct(private readonly AuthService $authService) {}

    /** @return array{token: string, expires_at: string} */
    public function issue(string $email): array
    {
        $email = strtolower(trim($email));
        $this->requireUnusedEmail($email);

        $token = bin2hex(random_bytes(32));
        $now = time();
        $expires = $now + self::LIFETIME_SECONDS;
        Capsule::table(self::TABLE)->where('expires_at', '<=', $now)->delete();
        Capsule::table(self::TABLE)->upsert([
            'email' => $email,
            'token_digest' => hash('sha256', $token),
            'expires_at' => $expires,
        ], ['email'], ['token_digest', 'expires_at']);

        return ['token' => $token, 'expires_at' => gmdate(DATE_ATOM, $expires)];
    }

    /** @return array{id: int, email: string} */
    public function accept(#[SensitiveParameter] string $token, string $displayName, #[SensitiveParameter] string $password): array
    {
        return Capsule::connection()->transaction(function () use ($token, $displayName, $password): array {
            $invitation = Capsule::table(self::TABLE)->where('token_digest', hash('sha256', $token));
            // Claim with a write before reading. This serializes redemption on SQLite and InnoDB.
            $claimed = (clone $invitation)->where('expires_at', '>', time())->update(['expires_at' => 0]);
            if ($claimed !== 1) {
                throw new InvalidInvitationException();
            }

            $email = (string) $invitation->value('email');
            $this->requireUnusedEmail($email);
            // The issuing administrator is responsible for privately delivering the link to the intended recipient.
            $userId = $this->authService->register($email, $password, $displayName, markAsVerified: true);
            $invitation->delete();

            return ['id' => $userId, 'email' => $email];
        });
    }

    private function requireUnusedEmail(string $email): void
    {
        if (User::query()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw new EmailTakenException('A user with that email address already exists.');
        }
    }
}
