<?php

declare(strict_types=1);

use Delight\Auth\Auth;
use Delight\Auth\Role;
use Delight\Auth\Status;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\QueryException;
use Pdo\Sqlite;
use Spora\Auth\AuthService;
use Spora\Auth\UserInvitations;
use Spora\Core\Kernel;
use Spora\Core\Paths;
use Spora\Http\UserController;
use Spora\Models\GroupMembership;
use Spora\Security\CsrfTokenService;
use Spora\Services\GroupService;
use Spora\Services\MailerInterface;
use Spora\Services\UserServiceInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function (): void {
    $this->paths = new Paths(sys_get_temp_dir() . '/spora-admin-create-' . bin2hex(random_bytes(6)));
    $this->oldEnv = array_intersect_key($_ENV, array_flip(['SPORA_SECRET_KEY', 'SPORA_APP_ENV']));
    $_ENV['SPORA_SECRET_KEY'] = base64_encode(random_bytes(32));
    $_ENV['SPORA_APP_ENV'] = 'testing';
});

afterEach(function (): void {
    unset($_ENV['SPORA_SECRET_KEY'], $_ENV['SPORA_APP_ENV']);
    $_ENV += $this->oldEnv;
    (new Filesystem())->remove($this->paths->base());
});

function adminCreationRequest(Paths $paths, string $route, array $body, ?string $csrf = null): Response
{
    return (new Kernel($paths))->handle(jsonRequest('POST', $route, $body, $csrf !== null ? ['X-CSRF-Token' => $csrf] : []));
}

function adminCreationAdmin(): array
{
    $auth = bootAuthLayer();
    $id = $auth->register('admin-create@example.com', 'AdminPassword9!', 'Admin', true);
    $auth->grantRole($id, Role::ADMIN);
    simulateLoggedInSession($id, 'admin-create@example.com');
    return [$id, (new CsrfTokenService())->generate()];
}

function adminCreationResponse(Response $response, int $status): array
{
    expect($response->getStatusCode())->toBe($status, (string) $response->getContent());
    return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
}

function adminCreationMailer(): object
{
    return new class implements MailerInterface {
        public int $verificationCount = 0;
        public bool $fail = false;
        public bool $returnFalse = false;
        public function sendPasswordResetEmail(string $email, string $resetUrl): bool
        {
            return true;
        }
        public function sendVerificationEmail(string $email, string $verificationUrl): bool
        {
            ++$this->verificationCount;
            if ($this->fail) {
                throw new RuntimeException('Delivery failed.');
            }
            return !$this->returnFalse;
        }
        public function sendEmailChangeVerificationEmail(string $email, string $verificationUrl): bool
        {
            return true;
        }
        public function sendWelcomeEmail(int $userId, string $email): bool
        {
            return true;
        }
    };
}

/** Use the driver-specific PDO subclass to register a SQLite test function. */
function adminCreationRetryDatabase(Paths $paths): Sqlite
{
    $connection = Capsule::connection();
    // Release the harness transaction so Illuminate can retry a top-level transaction.
    $connection->commit();
    (new Filesystem())->mkdir($paths->base());
    $file = $paths->base('retry.sqlite');
    $connection->statement('VACUUM INTO ' . $connection->getPdo()->quote($file));
    $pdo = PDO::connect('sqlite:' . $file, options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    if (!$pdo instanceof Sqlite) {
        throw new RuntimeException('Expected SQLite connection.');
    }
    $pdo->exec('PRAGMA foreign_keys = ON');
    $connection->setPdo($pdo);
    return $pdo;
}

test('admin can create a verified user in selected groups as a regular member', function (): void {
    [$adminId, $csrf] = adminCreationAdmin();
    $groups = (new Kernel($this->paths))->getContainer()->get(GroupService::class);
    $first = $groups->createGroup($adminId, 'First');
    $second = $groups->createGroup($adminId, 'Second');
    $payload = ['email' => 'created@example.com', 'password' => 'CreatedPassword9!', 'verified' => true,
        'group_ids' => [$second->id, $first->id, $second->id]];

    $result = adminCreationResponse(adminCreationRequest($this->paths, '/api/v1/users', $payload, $csrf), 201);
    $id = $result['data']['user']['id'];
    expect((int) Capsule::table('users')->where('id', $id)->value('verified'))->toBe(1);
    $memberships = Capsule::table('group_memberships')->where('user_id', $id)->orderBy('group_id')->get();
    expect($memberships)->toHaveCount(2)
        ->and($memberships[0]->role)->toBe(GroupMembership::ROLE_MEMBER)
        ->and($memberships[1]->role)->toBe(GroupMembership::ROLE_MEMBER);
    clearSession();
    $login = adminCreationResponse(adminCreationRequest($this->paths, '/api/v1/auth/login', [
        'email' => $payload['email'], 'password' => $payload['password'],
    ]), 200);
    expect($login['data']['user']['id'])->toBe($id);
});

test('direct creation remains admin and CSRF protected', function (): void {
    $body = ['email' => 'blocked@example.com', 'password' => 'Password123!', 'verified' => true];
    adminCreationResponse(adminCreationRequest($this->paths, '/api/v1/users', $body), 401);
    $id = bootAuthLayer()->register('regular@example.com', 'Password123!', 'Regular', true);
    simulateLoggedInSession($id, 'regular@example.com');
    $csrf = (new CsrfTokenService())->generate();
    adminCreationResponse(adminCreationRequest($this->paths, '/api/v1/users', $body, $csrf), 403);
    [, $csrf] = adminCreationAdmin();
    adminCreationResponse(adminCreationRequest($this->paths, '/api/v1/users', $body), 403);
    expect(Capsule::table('users')->where('email', $body['email'])->exists())->toBeFalse();
});

test('invalid optional fields and missing groups leave no account or memberships', function (): void {
    [$adminId, $csrf] = adminCreationAdmin();
    $group = (new Kernel($this->paths))->getContainer()->get(GroupService::class)->createGroup($adminId, 'Valid');
    $base = ['email' => 'invalid-create@example.com', 'password' => 'Password123!'];
    foreach ([
        ['verified' => 'true'], ['verified' => 1], ['verified' => null],
        ['group_ids' => null], ['group_ids' => (object) ['0' => $group->id]],
        ['group_ids' => ['1']], ['group_ids' => [0]], ['group_ids' => [-1]],
        ['group_ids' => [1.5]], ['group_ids' => [$group->id, 999999]],
    ] as $invalid) {
        adminCreationResponse(adminCreationRequest($this->paths, '/api/v1/users', $base + $invalid, $csrf), 422);
    }
    expect(Capsule::table('users')->where('email', $base['email'])->exists())->toBeFalse()
        ->and(Capsule::table('group_memberships')->count())->toBe(1);
});

test('revoked administrators cannot use privileged creation options', function (int $status): void {
    [$adminId, $csrf] = adminCreationAdmin();
    $group = (new Kernel($this->paths))->getContainer()->get(GroupService::class)->createGroup($adminId, 'Group');
    $_SESSION[Auth::SESSION_FIELD_LAST_RESYNC] = time();
    $_SESSION[Auth::SESSION_FIELD_STATUS] = Status::NORMAL;
    $_SESSION[Auth::SESSION_FIELD_FORCE_LOGOUT] = 0;
    Capsule::table('users')->where('id', $adminId)->update(['status' => $status, 'force_logout' => 1]);

    $base = ['email' => 'revoked-create@example.com', 'password' => 'Password123!'];
    foreach ([['verified' => true], ['group_ids' => [$group->id]]] as $options) {
        adminCreationResponse(adminCreationRequest($this->paths, '/api/v1/users', $base + $options, $csrf), 403);
    }
    expect(Capsule::table('users')->where('email', $base['email'])->exists())->toBeFalse()
        ->and(Capsule::table('group_memberships')->count())->toBe(1);
})->with([Status::NORMAL, Status::SUSPENDED]);

test('a membership write failure rolls back the account and earlier memberships', function (): void {
    if (Capsule::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite trigger required to simulate a membership write failure.');
    }

    [$adminId, $csrf] = adminCreationAdmin();
    $groups = (new Kernel($this->paths))->getContainer()->get(GroupService::class);
    $first = $groups->createGroup($adminId, 'First');
    $second = $groups->createGroup($adminId, 'Second');
    Capsule::statement("CREATE TRIGGER reject_test_membership BEFORE INSERT ON group_memberships WHEN NEW.group_id = {$second->id} BEGIN SELECT RAISE(ABORT, 'test membership failure'); END");
    $response = adminCreationRequest($this->paths, '/api/v1/users', [
        'email' => 'rollback@example.com', 'password' => 'Password123!', 'verified' => true,
        'group_ids' => [$first->id, $second->id],
    ], $csrf);
    adminCreationResponse($response, 500);
    expect(Capsule::table('users')->where('email', 'rollback@example.com')->exists())->toBeFalse()
        ->and(Capsule::table('group_memberships')->count())->toBe(2);
});

test('verification bypass sends no verification mail and missing groups are checked before mail', function (): void {
    [$adminId] = adminCreationAdmin();
    $kernel = new Kernel($this->paths);
    $container = $kernel->getContainer();
    $auth = $container->get(AuthService::class);
    $mailer = adminCreationMailer();
    $auth->setSystemMailer($mailer);
    $groups = $container->get(GroupService::class);
    $controller = new UserController($auth, $container->get(UserServiceInterface::class), $groups);
    $response = $controller->store(jsonRequest('POST', '/api/v1/users', [
        'email' => 'verified@example.com', 'password' => 'Password123!', 'verified' => true,
    ]));
    expect($response->getStatusCode())->toBe(201)->and($mailer->verificationCount)->toBe(0);
    $response = $controller->store(jsonRequest('POST', '/api/v1/users', [
        'email' => 'missing-group@example.com', 'password' => 'Password123!', 'group_ids' => [999999],
    ]));
    expect($response->getStatusCode())->toBe(422)->and($mailer->verificationCount)->toBe(0);
    $response = $controller->store(jsonRequest('POST', '/api/v1/users', [
        'email' => 'normal@example.com', 'password' => 'Password123!',
    ]));
    expect($response->getStatusCode())->toBe(201)->and($mailer->verificationCount)->toBe(1);
});

test('default admin creation defers verification delivery and reports failed delivery', function (): void {
    adminCreationAdmin();
    $container = (new Kernel($this->paths))->getContainer();
    $auth = $container->get(AuthService::class);
    $mailer = adminCreationMailer();
    $auth->setSystemMailer($mailer);
    $controller = new UserController($auth, $container->get(UserServiceInterface::class), $container->get(GroupService::class));

    $success = adminCreationResponse($controller->store(jsonRequest('POST', '/api/v1/users', [
        'email' => 'default-admin-create@example.com', 'password' => 'Password123!',
    ])), 201);
    $successId = $success['data']['user']['id'];
    expect($success['data'])->not->toHaveKey('verification_email_sent')
        ->and($mailer->verificationCount)->toBe(1)
        ->and((int) Capsule::table('users')->where('id', $successId)->value('verified'))->toBe(0);

    $mailer->returnFalse = true;
    $failedDelivery = adminCreationResponse($controller->store(jsonRequest('POST', '/api/v1/users', [
        'email' => 'default-admin-false@example.com', 'password' => 'Password123!',
    ])), 201);
    expect($failedDelivery['data']['verification_email_sent'])->toBeFalse()
        ->and(Capsule::table('users')->where('email', 'default-admin-false@example.com')->exists())->toBeTrue();

    $mailer->returnFalse = false;
    $mailer->fail = true;
    $thrownDelivery = adminCreationResponse($controller->store(jsonRequest('POST', '/api/v1/users', [
        'email' => 'default-admin-throw@example.com', 'password' => 'Password123!',
    ])), 201);
    expect($thrownDelivery['data']['verification_email_sent'])->toBeFalse()
        ->and(Capsule::table('users')->where('email', 'default-admin-throw@example.com')->exists())->toBeTrue();
});

test('grouped registration delivers verification only after successful membership writes', function (): void {
    [$adminId] = adminCreationAdmin();
    if (Capsule::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite trigger required to simulate a membership write failure.');
    }
    $container = (new Kernel($this->paths))->getContainer();
    $auth = $container->get(AuthService::class);
    $mailer = adminCreationMailer();
    $auth->setSystemMailer($mailer);
    $groups = $container->get(GroupService::class);
    $group = $groups->createGroup($adminId, 'Group');
    $controller = new UserController($auth, $container->get(UserServiceInterface::class), $groups);
    $payload = ['email' => 'pending@example.com', 'password' => 'Password123!', 'group_ids' => [$group->id]];
    Capsule::statement("CREATE TRIGGER reject_test_membership BEFORE INSERT ON group_memberships WHEN NEW.group_id = {$group->id} BEGIN SELECT RAISE(ABORT, 'test membership failure'); END");
    expect(fn() => $controller->store(jsonRequest('POST', '/api/v1/users', $payload)))->toThrow(QueryException::class);
    expect($mailer->verificationCount)->toBe(0)
        ->and(Capsule::table('users')->where('email', $payload['email'])->exists())->toBeFalse();
    Capsule::statement('DROP TRIGGER reject_test_membership');

    $response = $controller->store(jsonRequest('POST', '/api/v1/users', $payload));
    $data = adminCreationResponse($response, 201);
    $id = $data['data']['user']['id'];
    expect($data['data'])->not->toHaveKey('verification_email_sent');
    expect($mailer->verificationCount)->toBe(1)
        ->and((int) Capsule::table('users')->where('id', $id)->value('verified'))->toBe(0)
        ->and(Capsule::table('group_memberships')->where('user_id', $id)->value('role'))->toBe(GroupMembership::ROLE_MEMBER);

    $mailer->fail = true;
    $payload['email'] = 'delivery-failed@example.com';
    $response = $controller->store(jsonRequest('POST', '/api/v1/users', $payload));
    $data = adminCreationResponse($response, 201);
    expect($data['data']['verification_email_sent'])->toBeFalse();
    expect(Capsule::table('users')->where('email', $payload['email'])->exists())->toBeTrue();
    $mailer->fail = false;
    $mailer->returnFalse = true;
    $payload['email'] = 'delivery-false@example.com';
    $data = adminCreationResponse($controller->store(jsonRequest('POST', '/api/v1/users', $payload)), 201);
    expect($data['data']['verification_email_sent'])->toBeFalse()
        ->and(Capsule::table('users')->where('email', $payload['email'])->exists())->toBeTrue();
});

test('retries locked SQLite writes without delivering mail from a rolled-back attempt', function (): void {
    if (Capsule::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite function and trigger required to simulate a lock conflict.');
    }
    [$adminId] = adminCreationAdmin();
    $groups = (new Kernel($this->paths))->getContainer()->get(GroupService::class);
    $group = $groups->createGroup($adminId, 'Group');
    $attempts = 0;
    adminCreationRetryDatabase($this->paths)->createFunction('test_lock_once', static function () use (&$attempts): int {
        return ++$attempts;
    });
    $container = (new Kernel($this->paths))->getContainer();
    $auth = $container->get(AuthService::class);
    $mailer = adminCreationMailer();
    $auth->setSystemMailer($mailer);
    $groups = $container->get(GroupService::class);
    $controller = new UserController($auth, $container->get(UserServiceInterface::class), $groups);
    Capsule::statement("CREATE TRIGGER lock_first_membership BEFORE INSERT ON group_memberships WHEN test_lock_once() = 1 BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
    $data = adminCreationResponse($controller->store(jsonRequest('POST', '/api/v1/users', [
        'email' => 'retry@example.com', 'password' => 'Password123!', 'group_ids' => [$group->id],
    ])), 201);
    expect($attempts)->toBe(2)
        ->and($mailer->verificationCount)->toBe(1)
        ->and($data['data'])->not->toHaveKey('verification_email_sent')
        ->and(Capsule::table('group_memberships')->where('user_id', $data['data']['user']['id'])->count())->toBe(1);
});

test('invitation issuance retries a locked SQLite write', function (): void {
    if (Capsule::connection()->getDriverName() !== 'sqlite') {
        $this->markTestSkipped('SQLite function and trigger required to simulate a lock conflict.');
    }
    adminCreationAdmin();
    $attempts = 0;
    adminCreationRetryDatabase($this->paths)->createFunction('test_invitation_lock_once', static function () use (&$attempts): int {
        return ++$attempts;
    });
    $invitations = (new Kernel($this->paths))->getContainer()->get(UserInvitations::class);
    Capsule::statement("CREATE TRIGGER lock_first_invitation BEFORE INSERT ON user_invitations WHEN test_invitation_lock_once() = 1 BEGIN SELECT RAISE(ABORT, 'database is locked'); END");
    $result = $invitations->issue('invited-retry@example.com');
    expect($attempts)->toBe(2)
        ->and($result['token'])->toHaveLength(64)
        ->and(Capsule::table('user_invitations')->where('email', 'invited-retry@example.com')->count())->toBe(1);
});
