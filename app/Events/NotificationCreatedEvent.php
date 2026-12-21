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
 * A failure before acceptance leaves delivery to the built-in mailer.
 */
final class NotificationCreatedEvent
{
    private bool $scheduledEmailHandled = false;

    public function __construct(private readonly Notification $notification) {}

    public function notification(): Notification
    {
        return $this->notification;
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
