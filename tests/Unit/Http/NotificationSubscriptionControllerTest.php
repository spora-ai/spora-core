<?php

declare(strict_types=1);

use Spora\Core\Config;
use Spora\Http\NotificationSubscriptionController;
use Spora\Services\NotificationSubscriptionService;
use Symfony\Component\HttpFoundation\Request;

beforeEach(function (): void {
    TestDatabaseFactory::boot();
});

afterEach(fn() => Spora\Core\Database::resetBootState());

function makeSubscriptionControllerUnit(Config $config = new Config()): array
{
    $authService = bootAuthLayer();
    $subscriptions = new NotificationSubscriptionService();
    $controller = new NotificationSubscriptionController($authService, $subscriptions, $config);

    return [$controller, $authService, $subscriptions];
}

function seedSubscriptionUserUnit(Spora\Auth\AuthService $authService, string $email = 'sub@example.com'): int
{
    static $seq = 0;
    $seq++;
    $userEmail = "{$seq}{$email}";
    $userId = $authService->register($userEmail, 'Password1!', 'SubUser');
    simulateLoggedInSession($userId, $userEmail);

    return $userId;
}

/**
 * An agent the given user owns — a target they are allowed to subscribe to.
 */
function seedVisibleAgentUnit(int $userId): int
{
    return (int) Illuminate\Database\Capsule\Manager::table('agents')->insertGetId([
        'principal_id' => createUserPrincipalPublic($userId),
        'name'         => 'SubAgent-' . $userId,
        'max_steps'    => 10,
        'is_active'    => 1,
    ]);
}

// index

test('index() returns an empty list when the user has no subscriptions', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    seedSubscriptionUserUnit($authService);

    $response = $controller->index();

    expect($response->getStatusCode())->toBe(200);
    $body = json_decode($response->getContent(), true);
    expect($body['data']['subscriptions'])->toBe([]);
});

test('index() returns every subscription the user holds', function (): void {
    [$controller, $authService, $subscriptions] = makeSubscriptionControllerUnit();
    $userId = seedSubscriptionUserUnit($authService);

    $subscriptions->subscribeUserToTarget($userId, Spora\Models\NotificationSubscription::TARGET_PRINCIPAL, 12);
    $subscriptions->subscribeUserToTarget($userId, Spora\Models\NotificationSubscription::TARGET_AGENT, 42);

    $response = $controller->index();

    expect($response->getStatusCode())->toBe(200);
    $body = json_decode($response->getContent(), true);
    expect($body['data']['subscriptions'])->toHaveCount(2);
    expect(array_column($body['data']['subscriptions'], 'target_id'))->toEqualCanonicalizing([12, 42]);
});

test('index() includes the caller\'s user_principal_id so the SPA can render the "My personal agents" row', function (): void {
    [$controller, $authService, $subscriptions] = makeSubscriptionControllerUnit();
    $userId = seedSubscriptionUserUnit($authService);

    // bootAuth (via seedSubscriptionUserUnit) doesn't materialise a
    // user-principal — the real sign-in path does, via AuthWorkflow.
    $userPrincipalId = createUserPrincipalPublic($userId);
    expect($userPrincipalId)->toBeGreaterThan(0);

    $response = $controller->index();
    $body = json_decode($response->getContent(), true);
    expect($body['data']['user_principal_id'])->toBe($userPrincipalId);
});

test('index() returns null user_principal_id when the user has no user-principal row yet', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    seedSubscriptionUserUnit($authService);

    // No user-principal exists yet — `seedSubscriptionUserUnit()` only
    // inserts into `users`, not `principals`. The controller must resolve
    // `user_principal_id` to null without crashing (the previous version
    // tried to wipe user-principals to set up this state, but the
    // `agents.principal_id → principals.id` RESTRICT FK made the wipe
    // fragile across engines and the assertion doesn't actually need it —
    // `resolveUserPrincipalId()` already filters by `user_id`).

    $response = $controller->index();
    $body = json_decode($response->getContent(), true);
    expect($body['data']['user_principal_id'])->toBeNull();
});

test('index() reports email_enabled=true when SPORA_NOTIFICATIONS_EMAIL_ENABLED is on, so the SPA renders no banner', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit(new Config(['SPORA_NOTIFICATIONS_EMAIL_ENABLED' => true]));
    seedSubscriptionUserUnit($authService);

    $response = $controller->index();
    $body = json_decode($response->getContent(), true);
    expect($body['data']['email_enabled'])->toBeTrue();
});

test('index() reports email_enabled=false when the Config does not carry the setting', function (): void {
    // `Config::getBool()` answers false for a key it does not hold, so a
    // caller that builds a Config without the setting shows the banner even
    // though `SettingsRegistry` declares the default to be on. The shipped
    // value arrives from `ConfigFactory`, not from this call site.
    [$controller, $authService] = makeSubscriptionControllerUnit();
    seedSubscriptionUserUnit($authService);

    $response = $controller->index();
    $body = json_decode($response->getContent(), true);
    expect($body['data']['email_enabled'])->toBeFalse();
});

test('index() reports email_enabled=false when the operator opted out via config', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit(new Config(['SPORA_NOTIFICATIONS_EMAIL_ENABLED' => false]));
    seedSubscriptionUserUnit($authService);

    $response = $controller->index();
    $body = json_decode($response->getContent(), true);
    expect($body['data']['email_enabled'])->toBeFalse();
});

// subscribe

test('subscribe() creates a new subscription and returns 201', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    $userId = seedSubscriptionUserUnit($authService);
    $principalId = createUserPrincipalPublic($userId);

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'POST',
        content: json_encode(['target_type' => 'principal', 'target_id' => $principalId]),
    );

    $response = $controller->subscribe($request);

    expect($response->getStatusCode())->toBe(201);
    $body = json_decode($response->getContent(), true);
    expect($body['data']['subscribed'])->toBeTrue();
    expect(Spora\Models\NotificationSubscription::query()->where('target_type', 'principal')->where('target_id', $principalId)->count())->toBe(1);
});

test('subscribe() is idempotent — repeat calls do not duplicate the row', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    $userId = seedSubscriptionUserUnit($authService);
    $agentId = seedVisibleAgentUnit($userId);

    $payload = json_encode(['target_type' => 'agent', 'target_id' => $agentId]);
    $controller->subscribe(Request::create('/api/v1/notifications/subscriptions', 'POST', content: $payload));
    $controller->subscribe(Request::create('/api/v1/notifications/subscriptions', 'POST', content: $payload));

    expect(Spora\Models\NotificationSubscription::query()->where('target_type', 'agent')->where('target_id', $agentId)->count())->toBe(1);
});

test('subscribe() refuses a target the caller cannot reach', function (): void {
    // Another user's agent: the subscription would deliver that user's
    // scheduled-task prompts to the caller's own inbox.
    [$controller, $authService] = makeSubscriptionControllerUnit();
    $otherAuth = bootAuthLayer();
    $otherUserId = $otherAuth->register('other-sub@example.com', 'Password1!', 'Other');
    $otherAgentId = seedVisibleAgentUnit($otherUserId);

    seedSubscriptionUserUnit($authService);

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'POST',
        content: json_encode(['target_type' => 'agent', 'target_id' => $otherAgentId]),
    );

    $response = $controller->subscribe($request);

    expect($response->getStatusCode())->toBe(403);
    expect(Spora\Models\NotificationSubscription::query()->where('target_id', $otherAgentId)->count())->toBe(0);
});

test('subscribe() refuses a principal the caller cannot act for', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    $otherAuth = bootAuthLayer();
    $otherUserId = $otherAuth->register('other-principal@example.com', 'Password1!', 'Other');
    $otherPrincipalId = createUserPrincipalPublic($otherUserId);

    seedSubscriptionUserUnit($authService);

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'POST',
        content: json_encode(['target_type' => 'principal', 'target_id' => $otherPrincipalId]),
    );

    $response = $controller->subscribe($request);

    expect($response->getStatusCode())->toBe(403);
    expect(Spora\Models\NotificationSubscription::query()->where('target_id', $otherPrincipalId)->count())->toBe(0);
});

test('subscribe() returns 400 when target_type is invalid', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    seedSubscriptionUserUnit($authService);

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'POST',
        content: json_encode(['target_type' => 'banana', 'target_id' => 1]),
    );

    $response = $controller->subscribe($request);
    expect($response->getStatusCode())->toBe(400);
});

test('subscribe() returns 400 when target_id is missing or non-positive', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    seedSubscriptionUserUnit($authService);

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'POST',
        content: json_encode(['target_type' => 'agent', 'target_id' => 0]),
    );

    $response = $controller->subscribe($request);
    expect($response->getStatusCode())->toBe(400);
});

test('subscribe() returns 400 when the body is not JSON', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    seedSubscriptionUserUnit($authService);

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'POST',
        content: 'not json',
    );

    $response = $controller->subscribe($request);
    expect($response->getStatusCode())->toBe(400);
});

// unsubscribe

test('unsubscribe() removes the subscription and returns 200', function (): void {
    [$controller, $authService, $subscriptions] = makeSubscriptionControllerUnit();
    $userId = seedSubscriptionUserUnit($authService);

    $subscriptions->subscribeUserToTarget($userId, Spora\Models\NotificationSubscription::TARGET_PRINCIPAL, 9);

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'DELETE',
        content: json_encode(['target_type' => 'principal', 'target_id' => 9]),
    );

    $response = $controller->unsubscribe($request);

    expect($response->getStatusCode())->toBe(200);
    $body = json_decode($response->getContent(), true);
    expect($body['data']['unsubscribed'])->toBeTrue();
    expect(Spora\Models\NotificationSubscription::query()->where('target_type', 'principal')->where('target_id', 9)->count())->toBe(0);
});

test('unsubscribe() is idempotent — repeat calls succeed even when the row is gone', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    seedSubscriptionUserUnit($authService);

    $payload = json_encode(['target_type' => 'agent', 'target_id' => 3]);
    $first  = $controller->unsubscribe(Request::create('/api/v1/notifications/subscriptions', 'DELETE', content: $payload));
    $second = $controller->unsubscribe(Request::create('/api/v1/notifications/subscriptions', 'DELETE', content: $payload));

    expect($first->getStatusCode())->toBe(200);
    expect($second->getStatusCode())->toBe(200);
});

test('unsubscribe() does not store preferences for unknown or inaccessible targets', function (): void {
    [$controller, $authService] = makeSubscriptionControllerUnit();
    $ownerId = seedSubscriptionUserUnit($authService, 'owner@example.com');
    $agentId = seedVisibleAgentUnit($ownerId);
    $userId = seedSubscriptionUserUnit($authService, 'caller@example.com');

    foreach ([['agent', $agentId], ['principal', 999999]] as [$type, $id]) {
        $response = $controller->unsubscribe(Request::create(
            '/api/v1/notifications/subscriptions',
            'DELETE',
            content: json_encode(['target_type' => $type, 'target_id' => $id]),
        ));
        expect($response->getStatusCode())->toBe(200);
    }

    expect(Illuminate\Database\Capsule\Manager::table('notification_subscription_opt_outs')
        ->where('user_id', $userId)->count())->toBe(0);
});

test('unsubscribe() only affects the authenticated user, not other users\' subscriptions', function (): void {
    [$controller, $authService, $subscriptions] = makeSubscriptionControllerUnit();
    $userA = seedSubscriptionUserUnit($authService, 'a@example.com');
    $userB = seedSubscriptionUserUnit($authService, 'b@example.com');

    // Both users subscribe to the same target.
    $subscriptions->subscribeUserToTarget($userA, Spora\Models\NotificationSubscription::TARGET_PRINCIPAL, 4);
    $subscriptions->subscribeUserToTarget($userB, Spora\Models\NotificationSubscription::TARGET_PRINCIPAL, 4);

    // Log in as user A and unsubscribe — user B's row should remain.
    simulateLoggedInSession($userA, '1a@example.com');

    $request = Request::create(
        '/api/v1/notifications/subscriptions',
        'DELETE',
        content: json_encode(['target_type' => 'principal', 'target_id' => 4]),
    );

    $controller->unsubscribe($request);

    expect(Spora\Models\NotificationSubscription::query()->where('user_id', $userA)->where('target_id', 4)->count())->toBe(0);
    expect(Spora\Models\NotificationSubscription::query()->where('user_id', $userB)->where('target_id', 4)->count())->toBe(1);
});

test('unsubscribe() accepts the target as query-string params (DELETE-without-body interop)', function (): void {
    [$controller, $authService, $subscriptions] = makeSubscriptionControllerUnit();
    $userId = seedSubscriptionUserUnit($authService);
    $subscriptions->subscribeUserToTarget($userId, Spora\Models\NotificationSubscription::TARGET_AGENT, 11);

    $request = Request::create(
        '/api/v1/notifications/subscriptions?target_type=agent&target_id=11',
        'DELETE',
    );

    $response = $controller->unsubscribe($request);

    expect($response->getStatusCode())->toBe(200);
    expect(Spora\Models\NotificationSubscription::query()->where('user_id', $userId)->where('target_id', 11)->count())->toBe(0);
});
