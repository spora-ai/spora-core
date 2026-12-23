<?php

declare(strict_types=1);

use Delight\Auth\Auth;
use Delight\Auth\Role;
use Delight\Auth\Status;
use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Auth\UserRole;
use Spora\Core\Kernel;
use Spora\Core\Paths;
use Spora\Models\User;
use Spora\Security\CsrfTokenService;
use Spora\Services\DbRateLimiter;
use Spora\Services\RateLimiter;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Response;

const ISSUE_INVITATION = '/api/v1/users/invitations';
const ACCEPT_INVITATION = '/api/v1/auth/invitations/accept';
const INVITATION_EMAIL = 'guest@example.com';
const INVITATION_PASSWORD = 'Guest-Password-9';

beforeEach(function (): void {
    $this->paths = new Paths(sys_get_temp_dir() . '/spora-invitations-' . bin2hex(random_bytes(6)));
    $this->previousEnv = array_intersect_key($_ENV, array_flip(['SPORA_SECRET_KEY', 'SPORA_APP_ENV', 'SPORA_ALLOW_REGISTRATION']));
    $_ENV['SPORA_SECRET_KEY'] = base64_encode(random_bytes(32));
    $_ENV['SPORA_APP_ENV'] = 'testing';
    $_ENV['SPORA_ALLOW_REGISTRATION'] = 'false';
    RateLimiter::resetAll();
});

afterEach(function (): void {
    RateLimiter::resetAll();
    unset($_ENV['SPORA_SECRET_KEY'], $_ENV['SPORA_APP_ENV'], $_ENV['SPORA_ALLOW_REGISTRATION']);
    $_ENV += $this->previousEnv;
    (new Filesystem())->remove($this->paths->base());
});

function sendInvitationRequest(Paths $paths, string $method, string $route, array $body = [], ?string $csrf = null): Response
{
    $kernel = new Kernel($paths);

    return $kernel->handle(jsonRequest($method, $route, $body, $csrf !== null ? ['X-CSRF-Token' => $csrf] : []));
}

function invitationResponse(Response $response, int $status): array
{
    expect($response->getStatusCode())->toBe($status, (string) $response->getContent());

    return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
}

function signInInvitationAdmin(): string
{
    $auth = bootAuthLayer();
    $userId = bootAuth($auth, 'invitations-admin@example.com', 'Admin-Password-9');
    $auth->grantRole($userId, Role::ADMIN);

    return (new CsrfTokenService())->generate();
}

function acceptInvitationRequest(Paths $paths, string $token, array $overrides = []): Response
{
    return sendInvitationRequest($paths, 'POST', ACCEPT_INVITATION, $overrides + [
        'token' => $token,
        'display_name' => 'Invited Guest',
        'password' => INVITATION_PASSWORD,
        'confirm_password' => INVITATION_PASSWORD,
    ]);
}

test('only an administrator with a CSRF token can invite someone', function (): void {
    $body = ['email' => INVITATION_EMAIL];
    invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, $body), 401);
    bootAuth(bootAuthLayer(), 'inviter-without-role@example.com');
    $csrf = (new CsrfTokenService())->generate();
    invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, $body, $csrf), 403);
    $csrf = signInInvitationAdmin();
    invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, $body), 403);
    invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, ['email' => ['invalid']], $csrf), 422);
    expect(Capsule::table('user_invitations')->count())->toBe(0);
});

test('rejects invitation issuance from an administrator session revoked since its last sync', function (int $status): void {
    $csrf = signInInvitationAdmin();
    $_SESSION[Auth::SESSION_FIELD_LAST_RESYNC] = time();
    $_SESSION[Auth::SESSION_FIELD_STATUS] = Status::NORMAL;
    $_SESSION[Auth::SESSION_FIELD_FORCE_LOGOUT] = 0;
    Capsule::table('users')->where('id', $_SESSION[Auth::SESSION_FIELD_USER_ID])->update([
        'status' => $status,
        'force_logout' => 1,
    ]);

    $response = sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, ['email' => INVITATION_EMAIL], $csrf);
    expect(invitationResponse($response, 403)['error']['code'])->toBe('FORBIDDEN')
        ->and(Capsule::table('user_invitations')->count())->toBe(0);
})->with([Status::NORMAL, Status::SUSPENDED]);

test('accepts a single-use invitation while public registration is closed', function (): void {
    $csrf = signInInvitationAdmin();
    $response = sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, ['email' => INVITATION_EMAIL], $csrf);
    $data = invitationResponse($response, 201)['data'];
    expect($data['token'])->toMatch('/\A[0-9a-f]{64}\z/')
        ->and(strtotime($data['expires_at']))->toBeGreaterThan(time())
        ->and($response->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and(Capsule::table('user_invitations')->value('token_digest'))->toBe(hash('sha256', $data['token']))
        ->and(User::where('email', INVITATION_EMAIL)->exists())->toBeFalse();

    clearSession();
    invitationResponse(sendInvitationRequest($this->paths, 'POST', '/api/v1/auth/register', ['email' => INVITATION_EMAIL]), 403);
    $response = acceptInvitationRequest($this->paths, $data['token'], ['email' => 'ignored@example.com', 'roles_mask' => Role::ADMIN]);
    $user = User::find(invitationResponse($response, 201)['data']['user']['id']);
    expect($user->email)->toBe(INVITATION_EMAIL)
        ->and($user->name)->toBe('Invited Guest')
        ->and((int) $user->verified)->toBe(1)
        ->and((int) $user->roles_mask)->toBe(UserRole::DEFAULT_BUNDLE);
    invitationResponse(sendInvitationRequest($this->paths, 'GET', '/api/v1/auth/me'), 401);
    expect(invitationResponse(acceptInvitationRequest($this->paths, $data['token']), 422)['error']['code'])->toBe('INVALID_INVITATION');
    $login = ['email' => INVITATION_EMAIL, 'password' => INVITATION_PASSWORD];
    expect(invitationResponse(sendInvitationRequest($this->paths, 'POST', '/api/v1/auth/login', $login), 200)['data']['user']['id'])->toBe($user->id);
});

test('replaces invitations and expires them without consuming a valid link on input errors', function (): void {
    $csrf = signInInvitationAdmin();
    $first = invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, ['email' => INVITATION_EMAIL], $csrf), 201)['data']['token'];
    $replacement = invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, ['email' => strtoupper(INVITATION_EMAIL)], $csrf), 201)['data']['token'];
    clearSession();

    expect(invitationResponse(acceptInvitationRequest($this->paths, $first), 422)['error']['code'])->toBe('INVALID_INVITATION');
    expect(invitationResponse(acceptInvitationRequest($this->paths, $replacement, ['confirm_password' => 'different']), 422)['error']['code'])->toBe('VALIDATION_ERROR');
    expect(Capsule::table('user_invitations')->where('token_digest', hash('sha256', $replacement))->value('expires_at'))->toBeGreaterThan(time());

    Capsule::table('user_invitations')->where('email', INVITATION_EMAIL)->update(['expires_at' => time()]);
    expect(invitationResponse(acceptInvitationRequest($this->paths, $replacement), 422)['error']['code'])->toBe('INVALID_INVITATION');
    expect(User::where('email', INVITATION_EMAIL)->exists())->toBeFalse();
});

test('never overwrites an account created after the invitation was issued', function (): void {
    $csrf = signInInvitationAdmin();
    $token = invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, ['email' => INVITATION_EMAIL], $csrf), 201)['data']['token'];
    $existingId = bootAuthLayer()->register(strtoupper(INVITATION_EMAIL), 'Existing-Password-9', 'Existing User', markAsVerified: true);
    expect(invitationResponse(sendInvitationRequest($this->paths, 'POST', ISSUE_INVITATION, ['email' => INVITATION_EMAIL], $csrf), 409)['error']['code'])->toBe('EMAIL_TAKEN');
    clearSession();
    expect(invitationResponse(acceptInvitationRequest($this->paths, $token), 409)['error']['code'])->toBe('EMAIL_TAKEN')
        ->and(User::find($existingId)->name)->toBe('Existing User')
        ->and(Capsule::table('user_invitations')->value('expires_at'))->toBeGreaterThan(time());
});

test('throttles repeated redemption attempts with a retry header', function (): void {
    $bucket = 'invite:accept:' . (jsonRequest('POST', ACCEPT_INVITATION)->getClientIp() ?? 'unknown');
    $limiter = new DbRateLimiter();
    for ($i = 0; $i < 30; $i++) {
        $limiter->attempt($bucket, 30, 60);
    }

    $response = acceptInvitationRequest($this->paths, str_repeat('a', 64));
    expect(invitationResponse($response, 429)['error']['code'])->toBe('TOO_MANY_REQUESTS')
        ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);
});
