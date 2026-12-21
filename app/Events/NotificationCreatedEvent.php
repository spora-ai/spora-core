<?php

declare(strict_types=1);

namespace Spora\Events;

use Spora\Models\Notification;

/**
 * Dispatched once per recipient after the inbox row is saved. Observing this
 * event leaves Mercure and the built-in scheduled mailer unchanged.
 *
 * A delivery provider can accept scheduled mail for this recipient, including
 * an explicit opt-out. Claim it after durable enqueue or a policy decision.
 * If dispatch throws, Core skips fallback for this recipient. An exception
 * cannot distinguish a failed enqueue from a lost acknowledgement after
 * commit. An observer that needs to recover should handle its own errors.
 * Configure one scheduled email provider. Providers must honor the global
 * SPORA_NOTIFICATIONS_EMAIL_ENABLED setting and current subscriptions,
 * because inbox visibility is independent of permission to send email.
 */
final class NotificationCreatedEvent
{
    private bool $scheduledEmailHandled = false;

    public function __construct(private readonly Notification $notification) {}

    public function notification(): Notification
    {
        // Keep the Mercure payload and other listeners isolated from local edits.
        return clone $this->notification;
    }

    /** Call only after accepting responsibility for this recipient's scheduled mail. */
    public function takeOverScheduledEmail(): void
    {
        if ($this->notification->type === 'scheduled_run_completed') {
            $this->scheduledEmailHandled = true;
        }
    }

    public function scheduledEmailHandled(): bool
    {
        return $this->scheduledEmailHandled;
    }
}
