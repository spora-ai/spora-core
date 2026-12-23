<?php

declare(strict_types=1);

namespace Spora\Auth;

use Delight\Auth\Auth;
use Delight\Auth\ConfirmationRequestNotFound;
use Delight\Auth\EmailNotVerifiedException;
use Delight\Auth\InvalidEmailException;
use Delight\Auth\NotLoggedInException;
use Delight\Auth\UserAlreadyExistsException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SensitiveParameter;
use Spora\Models\User;
use Spora\Services\MailerInterface;
use Throwable;

/**
 * Owns the delight-im callbacks that send transactional emails for
 * registration, email change, password reset, and resend verification.
 * The public base URL and path prefix arrive via the constructor (DI wires
 * them from `config.app_url` / `config.app_prefix` at boot).
 */
final class AuthEmailFlow
{
    public function __construct(
        private readonly Auth $auth,
        private readonly string $appUrl = '',
        private string $appPrefix = '/spora',
        ?LoggerInterface $logger = null,
    ) {
        $this->appPrefix = self::normalizePrefix($appPrefix);
        $this->logger    = $logger ?? new NullLogger();
    }

    public function setSystemMailer(MailerInterface $systemMailer): void
    {
        $this->systemMailer = $systemMailer;
    }

    /**
     * Build a verification-email callback for delight-im/auth. Returns null when
     * no system mailer is wired up, letting the upstream caller skip the callback
     * (delight-im treats a null callback as "no email sent").
     *
     * @param (callable(callable(): bool): void)|null $schedule Deferred delivery scheduler, when supplied.
     * @return (callable(string, string): bool)|null
     */
    public function buildVerificationCallback(string $email, ?string $customVerifyPath = '/auth/verify/', ?callable $schedule = null): ?callable
    {
        if ($this->systemMailer === null) {
            return null;
        }

        $callback = $this->buildCallbackFor(
            $customVerifyPath,
            fn(string $url): bool => $this->systemMailer->sendVerificationEmail($email, $url),
        );
        if ($schedule === null) {
            return $callback;
        }

        return function (string $selector, #[SensitiveParameter] string $token) use ($callback, $schedule): bool {
            $schedule(function () use ($callback, $selector, $token): bool {
                try {
                    $sent = $callback($selector, $token);
                    if (!$sent) {
                        $this->logger->error('Verification email could not be sent');
                    }
                    return $sent;
                } catch (Throwable $e) {
                    // The account is already committed. Log delivery failure without
                    // exposing the verification URL or implying registration failed.
                    $this->logger->error('Verification email could not be sent', ['exception_class' => get_class($e)]);
                    return false;
                }
            });
            return true;
        };
    }

    /**
     * Build an email-change confirmation callback for delight-im/auth. Mirrors
     * {@see buildVerificationCallback()} but renders the change recipient
     * template ({@code email_change_verification}) so the recipient sees
     * change-specific wording instead of "if you did not create an account".
     *
     * @return (callable(string, string): bool)|null
     */
    public function buildChangeEmailConfirmationCallback(string $email, ?string $customVerifyPath = '/auth/verify/'): ?callable
    {
        if ($this->systemMailer === null) {
            return null;
        }

        return $this->buildCallbackFor(
            $customVerifyPath,
            fn(string $url): bool => $this->systemMailer->sendEmailChangeVerificationEmail($email, $url),
        );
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
        $emails = $this->auth->confirmEmail($selector, $token);
        $oldEmail = $emails[0] ?? null;
        $newEmail = $emails[1] ?? '';

        $sendWelcomeEmail = (bool) ($_ENV['SPORA_SEND_WELCOME_EMAIL'] ?? false);
        if ($sendWelcomeEmail && $this->systemMailer !== null && $newEmail !== '' && $oldEmail === null) {
            $user = User::where('email', $newEmail)->first();
            if ($user !== null) {
                $this->systemMailer->sendWelcomeEmail((int) $user->id, $newEmail);
            }
        }

        return [$oldEmail, $newEmail];
    }

    /**
     * Request an email address change for the currently authenticated user.
     * Sends a confirmation email to the NEW address via the provided callback.
     *
     * @throws InvalidEmailException if the new email is invalid
     * @throws UserAlreadyExistsException if the new email is already taken
     * @throws NotLoggedInException if no user is logged in
     * @throws EmailNotVerifiedException if the current email is not verified
     */
    public function changeEmail(string $newEmail): void
    {
        if ($this->systemMailer === null) {
            // No system mailer wired up — delight-im's changeEmail() still needs
            // a callback to fire, but we explicitly don't want to send a
            // verification email. An empty closure is the documented way to
            // skip that step without disabling the change itself.
            $this->auth->changeEmail($newEmail, static function (): void {
                // intentionally empty — see comment above
            });
            return;
        }

        $this->auth->changeEmail($newEmail, $this->buildChangeEmailConfirmationCallback($newEmail));
    }

    /**
     * Initiate a password reset for the given email address.
     *
     * The link is built on `$baseUrl` rather than on the detected origin: it
     * carries the reset credential, so the host it names decides who gets it.
     */
    public function forgotPassword(string $email, string $baseUrl): void
    {
        $this->auth->forgotPassword($email, function (string $selector, string $token) use ($email, $baseUrl): void {
            if ($this->systemMailer === null) {
                return;
            }

            $resetUrl = "{$baseUrl}{$this->appPrefix}/auth/reset-password/{$selector}?token=" . urlencode($token);

            try {
                $this->systemMailer->sendPasswordResetEmail($email, $resetUrl);
            } catch (Throwable $e) {
                // A broken transport must not answer differently for an
                // account that exists than for one that does not: the
                // caller answers the same generic 200 either way, and this
                // log is the only signal that the mail never went out.
                $this->logger->error('Password reset email could not be sent', [
                    'exception_class' => get_class($e),
                    'message'         => $e->getMessage(),
                ]);
            }
        });
    }

    public function resetPassword(string $selector, string $token, string $newPassword): void
    {
        $this->auth->resetPassword($selector, $token, $newPassword);
    }

    /**
     * Silently returns if there is no pending confirmation request for the email.
     */
    public function resendVerificationEmail(string $email): void
    {
        if ($this->systemMailer === null) {
            return;
        }

        try {
            $callback = $this->buildVerificationCallback($email);
            if ($callback !== null) {
                $this->auth->resendConfirmationForEmail($email, $callback);
            }
        } catch (ConfirmationRequestNotFound) {
            // No pending confirmation — nothing to resend; silently return
        }
    }

    /**
     * @param callable(string): bool $sender invoked with the rendered verify URL
     * @return callable(string, string): bool
     */
    private function buildCallbackFor(?string $customVerifyPath, callable $sender): callable
    {
        return function (string $selector, string $token) use ($customVerifyPath, $sender): bool {
            $baseUrl = rtrim($this->appUrl !== '' ? $this->appUrl : 'http://localhost', '/');
            $verifyUrl = "{$baseUrl}{$this->appPrefix}{$customVerifyPath}{$selector}?token=" . urlencode($token);
            return $sender($verifyUrl);
        };
    }

    private static function normalizePrefix(string $prefix): string
    {
        $normalized = '/' . trim($prefix, '/');
        return $normalized === '/' ? '' : $normalized;
    }

    private ?MailerInterface $systemMailer = null;

    private readonly LoggerInterface $logger;
}
