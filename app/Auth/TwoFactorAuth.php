<?php

declare(strict_types=1);

namespace Spora\Auth;

use Delight\Auth\Auth;
use Delight\Auth\InvalidOneTimePasswordException;
use Delight\Auth\NotLoggedInException;
use Delight\Auth\Status;
use Delight\Auth\TwoFactorMechanismNotInitializedException;
use Delight\Cookie\Session;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Query\Builder;
use Spora\Auth\Exceptions\InvalidCredentialsException;
use Spora\Core\Config;
use Spora\Models\User;
use Throwable;

/** Integrates Delight's TOTP operations with Spora's account and session lifecycle. */
final class TwoFactorAuth
{
    private const CHALLENGE_VERSION = 'spora_two_factor_challenge_version';
    private const SETUP_ID = 'spora_two_factor_setup_id';

    public function __construct(
        private readonly Auth $auth,
        private readonly Config $config,
    ) {}

    public static function clearSessionState(): void
    {
        self::clearChallenge();
        unset($_SESSION[self::SETUP_ID]);
    }

    public static function clearChallenge(): void
    {
        unset(
            $_SESSION[self::CHALLENGE_VERSION],
            $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_USER_ID],
            $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_UNTIL],
            $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_REMEMBER_DURATION],
        );
    }

    public static function recordChallenge(Auth $auth, User $user): void
    {
        $expires = $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_UNTIL];
        $auth->logOut();
        self::clearChallenge();
        Session::regenerate(true);

        $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_USER_ID] = $user->id;
        $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_UNTIL] = $expires;
        // A password reset or a change to 2FA invalidates the first factor.
        $_SESSION[self::CHALLENGE_VERSION] = (int) $user->force_logout;
    }

    public function completeLogin(string $code): void
    {
        $userId = (int) ($_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_USER_ID] ?? 0);
        $version = $_SESSION[self::CHALLENGE_VERSION] ?? null;
        if ($this->auth->isLoggedIn() || !$this->auth->isWaitingForSecondFactor() || $version === null) {
            self::clearChallenge();
            throw new NotLoggedInException();
        }

        $invalidCode = $this->transaction(function () use ($userId, $version, $code): InvalidOneTimePasswordException|NotLoggedInException|null {
            $user = User::query()->lockForUpdate()->find($userId);
            if ($user === null || (int) $user->status === Status::SUSPENDED || (int) $user->verified !== 1 || (int) $user->force_logout !== $version) {
                self::clearChallenge();
                return new NotLoggedInException();
            }

            try {
                $this->auth->provideOneTimePasswordAsSecondFactor($code);
            } catch (InvalidOneTimePasswordException $e) {
                // Commit the attempt to preserve Delight's throttling across requests.
                return $e;
            }

            // Delight retains used TOTP records for 15 minutes to reject replay.
            $this->otpRecords($userId)->where('expires_at', '<', time() - 15 * 60)->delete();

            return null;
        });

        if ($invalidCode !== null) {
            throw $invalidCode;
        }

        self::clearChallenge();
    }

    public function isEnabled(): bool
    {
        return $this->auth->hasTwoFactorViaTotp();
    }

    /** @return array{secret: string, uri: string} */
    public function setup(string $password): array
    {
        return $this->changeConfiguration($password, function (int $userId): array {
            [$uri, $secret] = $this->auth->prepareTwoFactorViaTotp($this->config->getString('SPORA_APP_NAME', 'Spora'));
            $_SESSION[self::SETUP_ID] = (int) $this->configuration($userId)->value('id');

            return ['secret' => $secret, 'uri' => $uri];
        });
    }

    /** @return list<string> */
    public function enable(string $code): array
    {
        $result = $this->changeConfiguration(null, function (int $userId) use ($code): array|InvalidOneTimePasswordException {
            $setupId = $_SESSION[self::SETUP_ID] ?? null;
            if ($setupId === null || !$this->configuration($userId)->where('id', $setupId)->exists()) {
                throw new TwoFactorMechanismNotInitializedException();
            }

            try {
                $codes = $this->auth->enableTwoFactorViaTotp($code);
            } catch (InvalidOneTimePasswordException $e) {
                return $e;
            }

            $this->revokeOtherSessions($userId);

            return $codes;
        });

        if ($result instanceof InvalidOneTimePasswordException) {
            throw $result;
        }

        unset($_SESSION[self::SETUP_ID]);

        return $result;
    }

    public function disable(string $password): void
    {
        $this->changeConfiguration($password, function (int $userId): void {
            if (!$this->isEnabled()) {
                return;
            }

            $this->auth->disableTwoFactorViaTotp();
            $this->otpRecords($userId)->delete();
            $this->revokeOtherSessions($userId);
        });
    }

    /** Remove auth material after a user is deleted, within the caller's transaction. */
    public static function deleteCredentials(int $userId): void
    {
        Capsule::table('users_2fa')->where('user_id', $userId)->delete();
        Capsule::table('users_otps')->where('user_id', $userId)->delete();
    }

    /**
     * Serialize changes and verification for an account so recovery codes and
     * their active configuration are committed together.
     *
     * @template T
     * @param callable(int): T $operation
     * @return T
     */
    private function changeConfiguration(?string $password, callable $operation): mixed
    {
        $userId = (int) $this->auth->getUserId();
        if ($password !== null && !$this->auth->reconfirmPassword($password)) {
            throw new InvalidCredentialsException('The current password is incorrect.');
        }

        return $this->transaction(function () use ($userId, $operation): mixed {
            $user = User::query()->lockForUpdate()->find($userId);
            if ($user === null || (int) $user->status === Status::SUSPENDED
                || (int) $user->force_logout !== (int) ($_SESSION[Auth::SESSION_FIELD_FORCE_LOGOUT] ?? 0)) {
                throw new NotLoggedInException();
            }

            return $operation($userId);
        });
    }

    /**
     * Restore session state if a DB failure rolls back an operation that already changed it in Delight.
     *
     * @template T
     * @param callable(): T $operation
     * @return T
     */
    private function transaction(callable $operation): mixed
    {
        $session = $_SESSION;
        try {
            return Capsule::connection()->transaction($operation);
        } catch (Throwable $e) {
            $_SESSION = $session;
            throw $e;
        }
    }

    private function configuration(int $userId): Builder
    {
        return Capsule::table('users_2fa')->where('user_id', $userId)->where('mechanism', Auth::TWO_FACTOR_MECHANISM_TOTP);
    }

    private function otpRecords(int $userId): Builder
    {
        return Capsule::table('users_otps')->where('user_id', $userId)->where('mechanism', Auth::TWO_FACTOR_MECHANISM_TOTP);
    }

    private function revokeOtherSessions(int $userId): void
    {
        $this->auth->logOutEverywhereElse();
        // Delight may reissue the current browser's old remember directive.
        Capsule::table('users_remembered')->where('user', $userId)->delete();
    }
}
