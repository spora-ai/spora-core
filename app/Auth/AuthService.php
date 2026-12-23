<?php

declare(strict_types=1);

namespace Spora\Auth;

use Delight\Auth\Auth;
use Delight\Auth\EmailNotVerifiedException;
use Delight\Auth\InvalidEmailException;
use Delight\Auth\InvalidPasswordException;
use Delight\Auth\SecondFactorRequiredException as DelightSecondFactorRequiredException;
use Delight\Auth\Status;
use Delight\Auth\TooManyRequestsException as DelightTooManyRequestsException;
use Delight\Auth\UserAlreadyExistsException;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Spora\Auth\Exceptions\AccountUnverifiedException;
use Spora\Auth\Exceptions\EmailTakenException;
use Spora\Auth\Exceptions\InvalidCredentialsException;
use Spora\Auth\Exceptions\SecondFactorRequiredException;
use Spora\Auth\Exceptions\TooManyRequestsException;
use Spora\Models\User;
use Spora\Services\MailerInterface;

/**
 * Thin facade over delight-im/auth exposing a typed, vendor-agnostic API.
 * All delight-im exceptions are caught here and re-thrown as Spora domain exceptions
 * so no other class needs to import delight-im types.
 *
 * Concerns are split across two collaborators:
 *  - {@see AuthEmailFlow} — change email, password reset, email verification, welcome email
 *  - {@see AuthRoleAdmin} — role and user-account administration
 *
 * This class is the entry point used by HTTP controllers; the collaborators are
 * not part of the public API. Splitting keeps this facade under the S1448
 * (≤20 methods) limit (php:S1448).
 *
 * Not declared `final` because Mockery needs to construct a named mock
 * for HTTP-handler tests (e.g. {@see \Tests\Feature\AssetControllerTest}).
 * Subclassing is still discouraged — instantiate via the container.
 */
class AuthService
{
    private readonly AuthEmailFlow $emailFlow;
    private readonly AuthRoleAdmin $roleAdmin;

    public function __construct(
        private readonly Auth $auth,
        string $appUrl = '',
        string $appPrefix = '/spora',
        ?LoggerInterface $logger = null,
        private readonly string $defaultRole = 'console',
    ) {
        $this->emailFlow = new AuthEmailFlow($auth, $appUrl, $appPrefix, $logger);
        $this->roleAdmin = new AuthRoleAdmin($auth);
    }

    public function setSystemMailer(MailerInterface $systemMailer): void
    {
        $this->emailFlow->setSystemMailer($systemMailer);
    }

    /**
     * Register a new user and return their new user ID.
     *
     * @param bool $markAsVerified when true, bypass email verification and persist `verified = 1`
     *                             in the same write — for bootstrap/system accounts.
     * @param (callable(callable(): void): void)|null $scheduleVerification Optional delivery scheduler.
     *
     * @throws InvalidArgumentException if the email or password is invalid
     * @throws EmailTakenException       if a user with that email already exists
     */
    public function register(
        string $email,
        string $password,
        string $displayName,
        bool $markAsVerified = false,
        ?callable $scheduleVerification = null,
    ): int {
        try {
            $verifyCallback = $markAsVerified
                ? null
                : $this->emailFlow->buildVerificationCallback($email, schedule: $scheduleVerification);

            $userId = (int) $this->auth->register($email, $password, null, $verifyCallback);

            $user = User::find($userId);
            if ($user !== null) {
                $user->name = $displayName;
                if ($this->defaultRole === 'console') {
                    $user->roles_mask = ((int) $user->roles_mask) | UserRole::DEFAULT_BUNDLE;
                }
                $user->save();
            }

            return $userId;
        } catch (UserAlreadyExistsException) {
            throw new EmailTakenException('A user with that email address already exists.');
        } catch (InvalidEmailException) {
            throw new InvalidArgumentException('The provided email address is invalid.');
        } catch (InvalidPasswordException) {
            throw new InvalidArgumentException('The provided password does not meet the minimum requirements.');
        }
    }

    /**
     * Authenticate a user by email and password.
     * On success the session is populated by delight-im/auth.
     *
     * A suspended account is refused before the credentials are checked, so a
     * suspension cannot be undone by logging in again.
     *
     * @param bool $rememberMe when true, keeps the user logged in across browser restarts
     *
     * @throws InvalidCredentialsException  if the email or password is incorrect, or the account is suspended
     * @throws AccountUnverifiedException   if the account requires email verification
     * @throws SecondFactorRequiredException if the login needs to be completed with a second factor
     * @throws TooManyRequestsException     if the email or IP login budget is exhausted
     */
    public function login(string $email, string $password, bool $rememberMe = false): void
    {
        TwoFactorAuth::clearSessionState();
        // Delight trims the email before looking it up.
        $user = User::where('email', trim($email))->first();
        if ($user !== null && (int) $user->status === Status::SUSPENDED) {
            self::rejectInvalidCredentials();
        }

        $rememberDuration = $rememberMe ? (int) (60 * 60 * 24 * 365.25) : null;

        try {
            $this->auth->login($email, $password, $rememberDuration);
        } catch (InvalidEmailException | InvalidPasswordException) {
            self::rejectInvalidCredentials();
        } catch (EmailNotVerifiedException) {
            throw new AccountUnverifiedException('Please verify your email address before logging in.');
        } catch (DelightSecondFactorRequiredException $e) {
            if ($e->hasTotpOption() && $user !== null && (int) $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_USER_ID] === $user->id) {
                TwoFactorAuth::recordChallenge($this->auth, $user);
                throw new SecondFactorRequiredException();
            }

            TwoFactorAuth::clearChallenge();
            self::rejectInvalidCredentials();
        } catch (DelightTooManyRequestsException $e) {
            // delight-im passes the estimated wait in seconds as the exception code.
            throw new TooManyRequestsException((int) $e->getCode());
        }
    }

    private static function rejectInvalidCredentials(): never
    {
        throw new InvalidCredentialsException('The email address or password is incorrect.');
    }

    public function logout(): void
    {
        TwoFactorAuth::clearSessionState();
        $this->auth->logOut();
    }

    public function currentUserId(): ?int
    {
        if (!$this->isLoggedIn()) {
            return null;
        }

        return (int) $this->auth->getUserId();
    }

    /**
     * Return true if a user is currently logged in.
     *
     * A session whose account was suspended in the meantime does not count:
     * the session is closed and the caller is treated as anonymous. The
     * account state in the session is the one the auth library refreshes
     * from the database on its resync interval, so a suspension takes effect
     * within that window — the same window the revocation counter uses.
     */
    public function isLoggedIn(): bool
    {
        if (!$this->auth->isLoggedIn()) {
            return false;
        }

        if ($this->auth->isSuspended()) {
            $this->auth->logOut();

            return false;
        }

        return true;
    }

    public function currentUserEmail(): ?string
    {
        if (!$this->auth->isLoggedIn()) {
            return null;
        }

        return $this->auth->getEmail();
    }

    public function isAdmin(): bool
    {
        $userId = $this->currentUserId();
        if ($userId === null) {
            return false;
        }

        $user = (new User())->find($userId);
        return $user !== null && $user->isAdmin();
    }

    /**
     * Change the password of the currently authenticated user.
     *
     * @throws \Delight\Auth\NotLoggedInException if the user is not logged in
     * @throws InvalidPasswordException if the new password is invalid
     * @throws \Delight\Auth\AuthError if the old password is incorrect
     */
    public function changePassword(string $oldPassword, string $newPassword): void
    {
        $this->auth->changePassword($oldPassword, $newPassword);
    }

    /**
     * Request an email address change for the currently authenticated user.
     *
     * @throws InvalidEmailException if the new email is invalid
     * @throws UserAlreadyExistsException if the new email is already taken
     * @throws \Delight\Auth\NotLoggedInException if no user is logged in
     * @throws EmailNotVerifiedException if the current email is not verified
     */
    public function changeEmail(string $newEmail): void
    {
        $this->emailFlow->changeEmail($newEmail);
    }

    /**
     * Confirm an email address using a selector/token pair.
     * After successful confirmation, sends the welcome email if SPORA_SEND_WELCOME_EMAIL is enabled.
     *
     * @return array{0: ?string, 1: string} [old_email, new_email] — `old_email` is `null` for an initial signup
     *                                              and the previous address for an email change.
     */
    public function confirmEmail(string $selector, string $token): array
    {
        return $this->emailFlow->confirmEmail($selector, $token);
    }

    /**
     * Initiate a password reset for the given email address.
     *
     * @param string $baseUrl The origin the reset link is built on. It must be
     *                        the operator's own origin: the link carries the
     *                        credential, and a request-supplied host would hand
     *                        it to whoever chose that host.
     */
    public function forgotPassword(string $email, string $baseUrl): void
    {
        $this->emailFlow->forgotPassword($email, $baseUrl);
    }

    public function resetPassword(string $selector, string $token, string $newPassword): void
    {
        $this->emailFlow->resetPassword($selector, $token, $newPassword);
    }

    /**
     * Silently returns if there is no pending confirmation request for the email.
     */
    public function resendVerificationEmail(string $email): void
    {
        $this->emailFlow->resendVerificationEmail($email);
    }

    public function grantRole(int $userId, int $role): void
    {
        $this->roleAdmin->grantRole($userId, $role);
    }

    public function revokeRole(int $userId, int $role): void
    {
        $this->roleAdmin->revokeRole($userId, $role);
    }

    public function userHasRole(int $userId, int $role): bool
    {
        return $this->roleAdmin->userHasRole($userId, $role);
    }

    public function deleteUser(int $userId): void
    {
        $this->roleAdmin->deleteUser($userId);
    }
}
