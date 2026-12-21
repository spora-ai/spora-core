<?php

declare(strict_types=1);

use Illuminate\Support\Carbon;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use Spora\Core\Config;
use Spora\Core\Paths;
use Spora\Events\NotificationCreatedEvent;
use Spora\Models\Agent;
use Spora\Models\Group;
use Spora\Models\GroupMembership;
use Spora\Models\MailTemplate;
use Spora\Models\Notification;
use Spora\Models\NotificationSubscription;
use Spora\Models\Principal;
use Spora\Models\Task;
use Spora\Models\User;
use Spora\Services\NotificationService;
use Spora\Services\NotificationSubscriptionService;
use Spora\Services\SystemMailer;
use Spora\Settings\SettingDefinition;
use Spora\Settings\SettingsRegistry;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Tests\Support\TestCapturingMercure;

defined('NOTIF_TEST_PASSWORD') || define('NOTIF_TEST_PASSWORD', 'Password1!');

function makeNotificationServiceWithUser(): array
{
    $mercure = new TestCapturingMercure();
    $service = new NotificationService(
        $mercure,
        new Spora\Services\PrincipalResolver(),
        new Config(),
        null,
        new NotificationSubscriptionService(),
    );

    $auth = bootAuthLayer();
    static $seq = 0;
    $seq++;
    $userId = bootAuth($auth, "notif-svc-{$seq}@example.com", NOTIF_TEST_PASSWORD);

    return [$service, $mercure, $userId];
}

function makeTaskForUser(int $userId): Task
{
    $agent = Agent::create([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'      => 'NotifTestAgent',
        'max_steps' => 5,
        'is_active' => true,
    ]);

    return Task::create([
        'agent_id'    => $agent->id,
        'principal_id' => createUserPrincipalPublic($userId),
        'trigger_user_id' => $userId,
        'status'      => 'COMPLETED',
        'user_prompt' => 'Hello world',
        'final_response' => 'Hi back',
        'max_steps'   => 5,
        'step_count'  => 1,
    ]);
}

it('dispatches the saved notification and tolerates a failing listener', function (): void {
    [, , $userId] = makeNotificationServiceWithUser();
    $task = makeTaskForUser($userId);
    $dispatcher = new EventDispatcher();
    $seen = [];
    $dispatcher->addListener(NotificationCreatedEvent::class, function (NotificationCreatedEvent $event) use (&$seen): void {
        $notification = $event->notification();
        $seen[] = [$notification->id, Notification::find($notification->id)?->user_id];
        $notification->title = 'Listener-local title';
        throw new RuntimeException('Listener failed');
    });
    $mercure = new TestCapturingMercure();
    $logger = new class extends Psr\Log\AbstractLogger {
        public function log(mixed $level, string|Stringable $message, array $context = []): void
        {
            throw new RuntimeException('Log unavailable');
        }
    };
    $service = new NotificationService($mercure, new Spora\Services\PrincipalResolver(), new Config(), dispatcher: $dispatcher, logger: $logger);

    $service->notifyTaskCompleted($task);

    expect($seen)->toHaveCount(1)
        ->and($seen[0][0])->toBeInt()
        ->and($seen[0][1])->toBe($userId)
        ->and($mercure->userEvents[0]['data']['notification']['title'])->toBe('Task completed')
        ->and(Notification::where('user_id', $userId)->count())->toBe(1);
});

describe('NotificationService::getNotifications', function (): void {

    it('returns an empty paginated result for a new user', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        $result = $service->getNotifications($userId, 10, false);

        expect($result['data'])->toBe([]);
        expect($result['pagination']['total'])->toBe(0);
    });

    it('returns only the requested user’s notifications', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        $auth = bootAuthLayer();
        $otherUserId = bootAuth($auth, 'notif-other@example.com', NOTIF_TEST_PASSWORD);

        Notification::create(['user_id' => $userId,     'type' => 'task_completed', 'title' => 'Mine',   'created_at' => '2025-01-01 00:00:00']);
        Notification::create(['user_id' => $otherUserId, 'type' => 'task_completed', 'title' => 'Theirs', 'created_at' => '2025-01-02 00:00:00']);

        $result = $service->getNotifications($userId, 10, false);
        expect($result['data'])->toHaveCount(1);
        expect($result['data'][0]['title'])->toBe('Mine');
    });

    it('filters unread-only when requested', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        Notification::create(['user_id' => $userId, 'type' => 'task_completed', 'title' => 'Read',   'read_at' => '2025-01-01 00:00:00']);
        Notification::create(['user_id' => $userId, 'type' => 'task_completed', 'title' => 'Unread', 'read_at' => null]);

        $result = $service->getNotifications($userId, 10, true);
        expect($result['data'])->toHaveCount(1);
        expect($result['data'][0]['title'])->toBe('Unread');
    });
});

describe('NotificationService::markAsRead', function (): void {

    it('returns null when the notification does not exist', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();
        expect($service->markAsRead(9999, $userId))->toBeNull();
    });

    it('returns null for another user’s notification', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        $auth = bootAuthLayer();
        $otherUserId = bootAuth($auth, 'notif-mark@example.com', NOTIF_TEST_PASSWORD);

        $n = Notification::create(['user_id' => $otherUserId, 'type' => 'task_completed', 'title' => 'Foreign']);

        expect($service->markAsRead($n->id, $userId))->toBeNull();
    });

    it('marks the notification as read and returns the resource', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        $n = Notification::create(['user_id' => $userId, 'type' => 'task_completed', 'title' => 'Read me']);

        $result = $service->markAsRead($n->id, $userId);
        expect($result)->not->toBeNull();
        expect($result['read_at'])->not->toBeNull();
    });
});

describe('NotificationService::markAllAsRead', function (): void {

    it('marks all of the user’s unread notifications as read', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        Notification::create(['user_id' => $userId, 'type' => 'task_completed', 'title' => 'A', 'read_at' => null]);
        Notification::create(['user_id' => $userId, 'type' => 'task_completed', 'title' => 'B', 'read_at' => null]);

        $service->markAllAsRead($userId);

        $unread = Notification::where('user_id', $userId)->whereNull('read_at')->count();
        expect($unread)->toBe(0);
    });
});

describe('NotificationService::deleteNotification', function (): void {

    it('returns false when the notification does not exist', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();
        expect($service->deleteNotification(9999, $userId))->toBeFalse();
    });

    it('returns false for another user’s notification', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        $auth = bootAuthLayer();
        $otherUserId = bootAuth($auth, 'notif-del@example.com', NOTIF_TEST_PASSWORD);
        $n = Notification::create(['user_id' => $otherUserId, 'type' => 'task_completed', 'title' => 'Theirs']);

        expect($service->deleteNotification($n->id, $userId))->toBeFalse();
    });

    it('deletes the notification and returns true', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        $n = Notification::create(['user_id' => $userId, 'type' => 'task_completed', 'title' => 'Delete me']);
        expect($service->deleteNotification($n->id, $userId))->toBeTrue();
        expect(Notification::find($n->id))->toBeNull();
    });
});

describe('NotificationService::deleteAllForUser', function (): void {

    it('deletes only the requested user’s notifications', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();

        $auth = bootAuthLayer();
        $otherUserId = bootAuth($auth, 'notif-delall@example.com', NOTIF_TEST_PASSWORD);

        Notification::create(['user_id' => $userId,     'type' => 'task_completed', 'title' => 'Mine']);
        Notification::create(['user_id' => $otherUserId, 'type' => 'task_completed', 'title' => 'Theirs']);

        $service->deleteAllForUser($userId);

        expect(Notification::where('user_id', $userId)->count())->toBe(0);
        expect(Notification::where('user_id', $otherUserId)->count())->toBe(1);
    });
});

describe('NotificationService::notifyTaskCompleted', function (): void {

    it('creates a notification row and publishes to the user and task channels', function (): void {
        [$service, $mercure, $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $service->notifyTaskCompleted($task);

        $notif = Notification::where('user_id', $userId)->first();
        expect($notif)->not->toBeNull();
        expect($notif->type)->toBe('task_completed');

        expect($mercure->userEvents)->toHaveCount(1);
        expect($mercure->userEvents[0]['data']['type'])->toBe('task_completed');

        expect($mercure->principalEvents)->toHaveCount(1);
        expect($mercure->principalEvents[0]['data']['status'])->toBe('COMPLETED');
    });
});

describe('NotificationService::notifyTaskFailed', function (): void {

    it('creates a task_failed notification and publishes the failure', function (): void {
        [$service, $mercure, $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);
        $task->failure_reason = 'Boom';
        $task->error_code = 'TIMEOUT';
        $task->error_message = 'Timed out';
        $task->save();

        $service->notifyTaskFailed($task);

        $notif = Notification::where('user_id', $userId)->where('type', 'task_failed')->first();
        expect($notif)->not->toBeNull();
        expect($notif->body)->toBe('Boom');

        expect($mercure->userEvents[0]['data']['type'])->toBe('task_failed');
        expect($mercure->principalEvents[0]['data']['status'])->toBe('FAILED');
        expect($mercure->principalEvents[0]['data']['error_code'])->toBe('TIMEOUT');
    });
});

describe('NotificationService::notifyPendingApproval', function (): void {

    it('creates a pending_approval notification and publishes to both channels', function (): void {
        [$service, $mercure, $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $service->notifyPendingApproval($task);

        $notif = Notification::where('user_id', $userId)->where('type', 'pending_approval')->first();
        expect($notif)->not->toBeNull();

        expect($mercure->userEvents[0]['data']['type'])->toBe('pending_approval');
        expect($mercure->principalEvents[0]['data']['event'])->toBe('pending_approval');
    });
});

describe('NotificationService::notifyTaskOrphaned', function (): void {

    it('creates a task_orphaned notification and publishes to the user channel', function (): void {
        [$service, $mercure, $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $service->notifyTaskOrphaned($task);

        $notif = Notification::where('user_id', $userId)->where('type', 'task_orphaned')->first();
        expect($notif)->not->toBeNull();
        expect($mercure->userEvents[0]['data']['type'])->toBe('task_orphaned');
    });

    it('does not send the operator to a manual retry when a retry is already scheduled', function (): void {
        // The reaper arms the retry before it announces the failure, so the
        // row carries `retry_after` by the time the notification is built.
        // Telling the operator to retry the task by hand offered a second
        // way back for a task that was already coming back.
        [$service, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);
        $task->retry_after = Carbon::now()->addMinutes(5);
        $task->save();

        $service->notifyTaskOrphaned($task);

        $notif = Notification::where('user_id', $userId)->where('type', 'task_orphaned')->first();
        expect($notif->body)->toContain('scheduled automatically')
            ->and($notif->body)->not->toContain('manually');
    });

    it('offers the manual retry when nothing is scheduled', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $service->notifyTaskOrphaned($task);

        $notif = Notification::where('user_id', $userId)->where('type', 'task_orphaned')->first();
        expect($notif->body)->toContain('You can retry it manually.');
    });
});

describe('NotificationService::notifyScheduledRunCompleted', function (): void {

    it('uses core email only after a successful unclaimed dispatch', function (string $mode, int $expectedMails): void {
        [, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);
        NotificationSubscription::create([
            'user_id' => $userId, 'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
            'target_id' => (int) $task->principal_id,
        ]);
        MailTemplate::create([
            'name' => 'scheduled_run_completed', 'subject' => 'Run completed',
            'body' => 'Task {{task_id}}', 'body_html' => null,
        ]);
        $handler = new TestHandler();
        $mailer = new SystemMailer(new Config([
            'SPORA_MAIL_DRIVER' => 'log', 'SPORA_MAIL_FROM_NAME' => 'Spora',
        ]), new Logger('test', [$handler]));
        $dispatcher = new EventDispatcher();
        if ($mode !== 'none') {
            $dispatcher->addListener(NotificationCreatedEvent::class, function (NotificationCreatedEvent $event) use ($mode): void {
                if ($mode === 'takeover' || $mode === 'takeover_then_failure') {
                    $event->takeOverScheduledEmail();
                }
            });
        }
        if ($mode === 'takeover_then_failure' || $mode === 'failure') {
            $dispatcher->addListener(NotificationCreatedEvent::class, static function (): void {
                throw new RuntimeException('Listener failed');
            });
        }
        $service = new NotificationService(
            new TestCapturingMercure(),
            new Spora\Services\PrincipalResolver(),
            new Config(['SPORA_NOTIFICATIONS_EMAIL_ENABLED' => true, 'SPORA_APP_NAME' => 'Spora']),
            $mailer,
            new NotificationSubscriptionService(),
            $dispatcher,
        );

        $service->notifyScheduledRunCompleted(42, $task);

        expect($handler->getRecords())->toHaveCount($expectedMails)
            ->and(Notification::where('user_id', $userId)->where('type', 'scheduled_run_completed')->count())->toBe(1);
    })->with([
        'no listener' => ['none', 1],
        'observer only' => ['observe', 1],
        'failure before acceptance' => ['failure', 0],
        'accepted' => ['takeover', 0],
        'accepted before failure' => ['takeover_then_failure', 0],
    ]);

    it('isolates a provider handoff to one recipient', function (bool $lostAcknowledgement): void {
        [, , $firstId] = makeNotificationServiceWithUser();
        $secondId = (int) bootAuth(bootAuthLayer(), 'notif-group-peer@example.com', NOTIF_TEST_PASSWORD);
        createUserPrincipalPublic($secondId);
        $group = Group::create(['name' => 'Notification group', 'created_by_user_id' => $firstId]);
        GroupMembership::create(['group_id' => $group->id, 'user_id' => $firstId, 'role' => GroupMembership::ROLE_OWNER]);
        GroupMembership::create(['group_id' => $group->id, 'user_id' => $secondId, 'role' => GroupMembership::ROLE_MEMBER]);
        $principal = Principal::create(['type' => Principal::TYPE_GROUP, 'group_id' => $group->id]);
        $task = makeTaskForUser($firstId);
        $task->principal_id = $principal->id;
        $task->save();
        foreach ([$firstId, $secondId] as $userId) {
            NotificationSubscription::create([
                'user_id' => $userId, 'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
                'target_id' => (int) $principal->id,
            ]);
        }
        MailTemplate::create([
            'name' => 'scheduled_run_completed', 'subject' => 'Run completed',
            'body' => 'Task {{task_id}}', 'body_html' => null,
        ]);
        $handler = new TestHandler();
        $mailer = new SystemMailer(new Config([
            'SPORA_MAIL_DRIVER' => 'log', 'SPORA_MAIL_FROM_NAME' => 'Spora',
        ]), new Logger('test', [$handler]));
        $dispatcher = new EventDispatcher();
        $queued = [];
        $dispatcher->addListener(NotificationCreatedEvent::class, static function (NotificationCreatedEvent $event) use ($firstId, $lostAcknowledgement, &$queued): void {
            if ($event->notification()->user_id === $firstId) {
                $queued[] = $firstId;
                if ($lostAcknowledgement) {
                    throw new RuntimeException('Queue acknowledgement lost');
                }
                $event->takeOverScheduledEmail();
            }
        });
        $service = new NotificationService(
            new TestCapturingMercure(),
            new Spora\Services\PrincipalResolver(),
            new Config(['SPORA_NOTIFICATIONS_EMAIL_ENABLED' => true, 'SPORA_APP_NAME' => 'Spora']),
            $mailer,
            new NotificationSubscriptionService(),
            $dispatcher,
        );

        $service->notifyScheduledRunCompleted(42, $task);

        $records = $handler->getRecords();
        expect($queued)->toBe([$firstId])
            ->and($records)->toHaveCount(1)
            ->and($records[0]->context['to'])->toContain(User::findOrFail($secondId)->email)
            ->and(Notification::where('type', 'scheduled_run_completed')->count())->toBe(2);
    })->with(['acknowledged' => [false], 'lost acknowledgement after enqueue' => [true]]);

    it('creates a scheduled_run_completed notification with run_id and publishes to the user channel', function (): void {
        [$service, $mercure, $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $service->notifyScheduledRunCompleted(42, $task);

        $notif = Notification::where('user_id', $userId)->where('type', 'scheduled_run_completed')->first();
        expect($notif)->not->toBeNull()
            ->and($notif->title)->toBe('Scheduled run completed')
            ->and($notif->data['run_id'])->toBe(42)
            ->and($notif->data['task_id'])->toBe($task->id)
            ->and($notif->data['agent_id'])->toBe($task->agent_id);

        expect($mercure->userEvents)->toHaveCount(1);
        expect($mercure->userEvents[0]['data']['type'])->toBe('scheduled_run_completed');
        expect($mercure->userEvents[0]['data']['notification']['type'])->toBe('scheduled_run_completed');
        // Scheduled run notifications only publish to the user channel, not the task channel
        expect($mercure->principalEvents)->toBe([]);
    });
});

describe('NotificationService::notifyRetryQueued', function (): void {

    it('creates a task_retry_queued notification with attempt/max/retry_after and publishes to the user channel', function (): void {
        [$service, $mercure, $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);
        // UTC: `tasks.retry_after` is a UTC column, so the stamp has to be
        // one — a local stamp would name a different instant.
        $retryAt = Carbon::now('UTC')->addMinutes(5);
        $task->retry_after = $retryAt;
        $task->save();

        $service->notifyRetryQueued($task, 1, 3);

        $notif = Notification::where('user_id', $userId)->where('type', 'task_retry_queued')->first();
        expect($notif)->not->toBeNull()
            ->and($notif->title)->toBe('Retry scheduled')
            ->and($notif->body)->toBe('Retry 1/3 scheduled.')
            ->and($notif->data['task_id'])->toBe($task->id)
            ->and($notif->data['agent_id'])->toBe($task->agent_id)
            ->and($notif->data['attempt'])->toBe(1)
            ->and($notif->data['max'])->toBe(3)
            ->and($notif->data['retry_after'])->toBe($retryAt->toIso8601String());

        expect($mercure->userEvents)->toHaveCount(1);
        expect($mercure->userEvents[0]['data']['type'])->toBe('task_retry_queued');
        expect($mercure->principalEvents)->toBe([]);
    });
});

describe('NotificationService::notifyTaskRetrying', function (): void {

    it('creates a task_retrying notification with attempt/max and publishes to the user channel', function (): void {
        [$service, $mercure, $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $service->notifyTaskRetrying($task, 2, 3);

        $notif = Notification::where('user_id', $userId)->where('type', 'task_retrying')->first();
        expect($notif)->not->toBeNull()
            ->and($notif->title)->toBe('Retrying task')
            ->and($notif->body)->toBe('Retrying task (attempt 2/3)...')
            ->and($notif->data['task_id'])->toBe($task->id)
            ->and($notif->data['agent_id'])->toBe($task->agent_id)
            ->and($notif->data['attempt'])->toBe(2)
            ->and($notif->data['max'])->toBe(3);

        expect($mercure->userEvents)->toHaveCount(1);
        expect($mercure->userEvents[0]['data']['type'])->toBe('task_retrying');
        expect($mercure->principalEvents)->toBe([]);
    });
});

describe('NotificationService::sendEmailForScheduledRun', function (): void {

    it('returns silently when SPORA_NOTIFICATIONS_EMAIL_ENABLED is false in config', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $testHandler = new TestHandler();
        $logger = new Logger('test', [$testHandler]);
        $systemMailer = new SystemMailer(new Config([
            'SPORA_MAIL_DRIVER'     => 'log',
            'SPORA_MAIL_FROM_NAME' => 'Spora',
        ]), $logger);

        $service = new NotificationService(new TestCapturingMercure(), new Spora\Services\PrincipalResolver(), new Config([
            'SPORA_NOTIFICATIONS_EMAIL_ENABLED' => false,
            'SPORA_APP_NAME'                    => 'Spora',
        ]), $systemMailer);

        $service->sendEmailForScheduledRun($task);

        expect($testHandler->getRecords())->toBe([]);
    });

    it('returns silently when systemMailer is null', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $service = new NotificationService(new TestCapturingMercure(), new Spora\Services\PrincipalResolver(), new Config([
            'SPORA_NOTIFICATIONS_EMAIL_ENABLED' => true,
            'SPORA_APP_NAME'                    => 'Spora',
        ]), null);

        $service->sendEmailForScheduledRun($task);

        expect(Notification::where('user_id', $userId)->count())->toBe(0);
    });

    it('sends the scheduled_run_completed email when the caller is subscribed and the template exists', function (): void {
        [$service, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        MailTemplate::create([
            'name'      => 'scheduled_run_completed',
            'subject'   => 'Run completed: {{agent_name}}',
            'body' => 'Agent {{agent_name}} finished task {{task_id}} (prompt: {{user_prompt}}).',
            'body_html' => null,
        ]);

        // Subscribe the caller to the task's principal so the resolver returns them.
        NotificationSubscription::create([
            'user_id'     => $userId,
            'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
            'target_id'   => (int) $task->principal_id,
        ]);

        $testHandler = new TestHandler();
        $logger = new Logger('test', [$testHandler]);
        $systemMailer = new SystemMailer(new Config([
            'SPORA_MAIL_DRIVER'     => 'log',
            'SPORA_MAIL_FROM_NAME' => 'Spora',
        ]), $logger);

        $service = new NotificationService(
            new TestCapturingMercure(),
            new Spora\Services\PrincipalResolver(),
            new Config([
                'SPORA_NOTIFICATIONS_EMAIL_ENABLED' => true,
                'SPORA_APP_NAME'                    => 'Spora',
            ]),
            $systemMailer,
            new NotificationSubscriptionService(),
        );

        $service->sendEmailForScheduledRun($task);

        $user = User::find($userId);

        expect($testHandler->hasInfoThatContains('Mail sent via log driver'))->toBeTrue();

        $records = $testHandler->getRecords();
        $context = $records[0]->context;
        expect($context['to'])->toContain($user->email);
        expect($context['subject'])->toBe('Run completed: NotifTestAgent');
    });

    it('sends the email when SPORA_NOTIFICATIONS_EMAIL_ENABLED sits at its shipped default', function (): void {
        // `NotificationService` no longer carries a `?? true`: an absent key
        // answers false, so only the registry's declared default keeps email
        // on. Building the Config the way `ConfigFactory` does when `.env` and
        // `config.php` are both silent is what puts that default under test
        // instead of a literal here.
        $config = new Config(array_map(
            static fn(SettingDefinition $d): mixed => $d->default,
            (new SettingsRegistry(new Paths(BASE_PATH)))->all(),
        ));

        expect($config->has('SPORA_NOTIFICATIONS_EMAIL_ENABLED'))
            ->and($config->getBool('SPORA_NOTIFICATIONS_EMAIL_ENABLED'))->toBeTrue();

        MailTemplate::create([
            'name'      => 'scheduled_run_completed',
            'subject'   => 'Run completed: {{agent_name}}',
            'body' => 'Agent {{agent_name}} finished task {{task_id}}.',
            'body_html' => null,
        ]);

        [$service, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        NotificationSubscription::create([
            'user_id'     => $userId,
            'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
            'target_id'   => (int) $task->principal_id,
        ]);

        $testHandler = new TestHandler();
        $logger = new Logger('test', [$testHandler]);
        $systemMailer = new SystemMailer(new Config([
            'SPORA_MAIL_DRIVER'     => 'log',
            'SPORA_MAIL_FROM_NAME' => 'Spora',
        ]), $logger);

        $service = new NotificationService(
            new TestCapturingMercure(),
            new Spora\Services\PrincipalResolver(),
            $config,
            $systemMailer,
            new NotificationSubscriptionService(),
        );

        $service->sendEmailForScheduledRun($task);

        expect($testHandler->hasInfoThatContains('Mail sent via log driver'))->toBeTrue();
    });

    it('does not email a subscriber who cannot act for the task\'s principal', function (): void {
        // The row is a standing opt-in, not a permanent grant: a subscriber
        // who never had (or has lost) access to the task's principal must
        // not receive its prompt.
        MailTemplate::create([
            'name'      => 'scheduled_run_completed',
            'subject'   => 'Run completed: {{agent_name}}',
            'body'      => 'Agent {{agent_name}} finished task {{task_id}}.',
            'body_html' => null,
        ]);

        [$service, , $userId] = makeNotificationServiceWithUser();
        $task = makeTaskForUser($userId);

        $auth = bootAuthLayer();
        $outsiderId = $auth->register('notif-outsider@example.com', NOTIF_TEST_PASSWORD, 'Outsider');

        NotificationSubscription::create([
            'user_id'     => $userId,
            'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
            'target_id'   => (int) $task->principal_id,
        ]);
        NotificationSubscription::create([
            'user_id'     => $outsiderId,
            'target_type' => NotificationSubscription::TARGET_PRINCIPAL,
            'target_id'   => (int) $task->principal_id,
        ]);

        $testHandler = new TestHandler();
        $logger = new Logger('test', [$testHandler]);
        $systemMailer = new SystemMailer(new Config([
            'SPORA_MAIL_DRIVER'     => 'log',
            'SPORA_MAIL_FROM_NAME' => 'Spora',
        ]), $logger);

        $service = new NotificationService(
            new TestCapturingMercure(),
            new Spora\Services\PrincipalResolver(),
            new Config([
                'SPORA_NOTIFICATIONS_EMAIL_ENABLED' => true,
                'SPORA_APP_NAME'                    => 'Spora',
            ]),
            $systemMailer,
            new NotificationSubscriptionService(),
        );

        $service->sendEmailForScheduledRun($task);

        $owner = User::find($userId);
        $outsider = User::find($outsiderId);

        $records = $testHandler->getRecords();
        expect($records)->toHaveCount(1);
        expect($records[0]->context['to'])->toContain($owner->email);
        expect($records[0]->context['to'])->not->toContain($outsider->email);
    });
});
