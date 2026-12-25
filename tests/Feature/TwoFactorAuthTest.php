<?php

declare(strict_types=1);

use Delight\Auth\Auth;
use Delight\Otp\Otp;
use Illuminate\Database\Capsule\Manager as Capsule;
use Spora\Core\Kernel;
use Spora\Core\Paths;
use Spora\Services\RateLimiter;
use Spora\Services\UserServiceInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

const TWO_FACTOR_PASSWORD = 'Correct-Horse-9';
const TWO_FACTOR_EMAIL = 'two-factor@example.com';
const TWO_FACTOR_LOGIN = '/api/v1/auth/login';
const TWO_FACTOR_STATUS = '/api/v1/auth/two-factor';

beforeEach(function (): void {
    $this->paths = new Paths(sys_get_temp_dir() . '/spora-two-factor-' . bin2hex(random_bytes(6)));
    $_ENV['SPORA_SECRET_KEY'] = base64_encode(random_bytes(32));
    $_ENV['SPORA_APP_ENV'] = 'testing';
    RateLimiter::resetAll();
    $this->userId = bootAuthLayer()->register(TWO_FACTOR_EMAIL, TWO_FACTOR_PASSWORD, 'Two Factor', markAsVerified: true);
});

afterEach(function (): void {
    RateLimiter::resetAll();
    unset($_ENV['SPORA_SECRET_KEY'], $_ENV['SPORA_APP_ENV']);
    (new Symfony\Component\Filesystem\Filesystem())->remove($this->paths->base());
});

function sendTwoFactorRequest(Paths $paths, string $method, string $route, array $body = [], ?string $csrf = null): Response
{
    $kernel = new Kernel($paths);

    return $kernel->handle(jsonRequest($method, $route, $body, $csrf !== null ? ['X-CSRF-Token' => $csrf] : []));
}

function twoFactorResponse(Response $response, int $status = Response::HTTP_OK): array
{
    expect($response->getStatusCode())->toBe($status, (string) $response->getContent());

    return json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
}

function beginTwoFactorLogin(Paths $paths, array $overrides = []): Response
{
    return sendTwoFactorRequest($paths, 'POST', TWO_FACTOR_LOGIN, $overrides + ['email' => TWO_FACTOR_EMAIL, 'password' => TWO_FACTOR_PASSWORD]);
}

function enrollTwoFactor(Paths $paths, string $csrf): array
{
    $setupResponse = sendTwoFactorRequest($paths, 'POST', TWO_FACTOR_STATUS . '/setup', ['password' => TWO_FACTOR_PASSWORD], $csrf);
    $setup = twoFactorResponse($setupResponse)['data'];
    expect($setupResponse->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($setup['uri'])->toStartWith('otpauth://totp/');

    $enabled = sendTwoFactorRequest($paths, 'POST', TWO_FACTOR_STATUS . '/enable', ['code' => Otp::generateTotp($setup['secret'])], $csrf);
    $codes = twoFactorResponse($enabled)['data']['recovery_codes'];
    expect($enabled->headers->hasCacheControlDirective('no-store'))->toBeTrue()
        ->and($codes)->toHaveCount(6);

    return [$setup['secret'], $codes];
}

test('rejects non-object and malformed JSON for login completion and protected settings', function (): void {
    $csrf = twoFactorResponse(beginTwoFactorLogin($this->paths))['data']['csrf_token'];
    $routes = [TWO_FACTOR_LOGIN . '/two-factor', TWO_FACTOR_STATUS . '/setup', TWO_FACTOR_STATUS . '/enable', TWO_FACTOR_STATUS . '/disable'];

    foreach ($routes as $route) {
        foreach (['null', '"text"', '42', 'true', '[]', '{'] as $body) {
            $request = Request::create($route, 'POST', server: [
                'CONTENT_TYPE' => 'application/json',
                'HTTP_X_CSRF_TOKEN' => $csrf,
            ], content: $body);
            $response = (new Kernel($this->paths))->handle($request);
            $malformed = $body === '{';
            $data = twoFactorResponse($response, $malformed ? 400 : 422);
            expect($data['error']['code'])->toBe($malformed ? 'INVALID_JSON' : 'VALIDATION_ERROR');
        }
    }
});

test('enrolls an authenticator and requires a second factor before issuing a session and CSRF token', function (): void {
    $csrf = twoFactorResponse(beginTwoFactorLogin($this->paths, ['remember_me' => true]))['data']['csrf_token'];
    expect(Capsule::table('users_remembered')->where('user', $this->userId)->count())->toBe(1);
    expect(twoFactorResponse(sendTwoFactorRequest($this->paths, 'GET', TWO_FACTOR_STATUS))['data'])->toBe(['enabled' => false]);

    $password = ['password' => TWO_FACTOR_PASSWORD];
    twoFactorResponse(sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_STATUS . '/setup', $password), 403);
    $badPassword = sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_STATUS . '/setup', ['password' => 'wrong'], $csrf);
    expect(twoFactorResponse($badPassword, 422)['error']['code'])->toBe('INVALID_PASSWORD');
    [$secret] = enrollTwoFactor($this->paths, $csrf);
    expect(Capsule::table('users_remembered')->where('user', $this->userId)->count())->toBe(0);
    expect(twoFactorResponse(sendTwoFactorRequest($this->paths, 'GET', TWO_FACTOR_STATUS))['data'])->toBe(['enabled' => true]);

    // The password step is still anonymous even when the browser had a session.
    $challenge = twoFactorResponse(beginTwoFactorLogin($this->paths, ['remember_me' => true]), 202);
    expect($challenge['data'])->toBe(['two_factor_required' => true]);
    twoFactorResponse(sendTwoFactorRequest($this->paths, 'GET', '/api/v1/auth/me'), 401);
    twoFactorResponse(sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_STATUS . '/disable', $password, $csrf), 401);

    $invalid = sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', ['code' => 'WRONG']);
    expect(twoFactorResponse($invalid, 422)['error']['code'])->toBe('INVALID_TWO_FACTOR_CODE');
    $completed = sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', ['code' => Otp::generateTotp($secret)]);
    $data = twoFactorResponse($completed)['data'];
    expect($data['user']['id'])->toBe($this->userId)->and($data['csrf_token'])->not->toBe($csrf);
    expect(twoFactorResponse(sendTwoFactorRequest($this->paths, 'GET', '/api/v1/auth/me'))['data']['csrf_token'])->toBe($data['csrf_token']);
    expect(Capsule::table('users_remembered')->where('user', $this->userId)->count())->toBe(0);
});

test('consumes recovery codes once and revokes remaining codes on password-confirmed deactivation', function (): void {
    $csrf = twoFactorResponse(beginTwoFactorLogin($this->paths))['data']['csrf_token'];
    [, $codes] = enrollTwoFactor($this->paths, $csrf);
    clearSession();

    twoFactorResponse(beginTwoFactorLogin($this->paths), 202);
    $body = ['code' => $codes[0]];
    twoFactorResponse(sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', $body));
    clearSession();
    twoFactorResponse(beginTwoFactorLogin($this->paths), 202);
    expect(twoFactorResponse(sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', $body), 422)['error']['code'])->toBe('INVALID_TWO_FACTOR_CODE');
    $response = sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', ['code' => $codes[1]]);
    $csrf = twoFactorResponse($response)['data']['csrf_token'];

    $disabled = sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_STATUS . '/disable', ['password' => TWO_FACTOR_PASSWORD], $csrf);
    expect(twoFactorResponse($disabled)['data'])->toBe(['enabled' => false]);
    expect(Capsule::table('users_otps')->where('user_id', $this->userId)->count())->toBe(0);
    clearSession();
    expect(twoFactorResponse(beginTwoFactorLogin($this->paths))['data']['user']['id'])->toBe($this->userId);
});

test('rejects expired, superseded and revoked login challenges', function (): void {
    $csrf = twoFactorResponse(beginTwoFactorLogin($this->paths))['data']['csrf_token'];
    [, $codes] = enrollTwoFactor($this->paths, $csrf);
    clearSession();
    $complete = fn(): Response => sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', ['code' => $codes[0]]);

    expect(twoFactorResponse($complete(), 422)['error']['code'])->toBe('TWO_FACTOR_CHALLENGE_EXPIRED');
    twoFactorResponse(beginTwoFactorLogin($this->paths), 202);
    $_SESSION[Auth::SESSION_FIELD_AWAITING_2FA_UNTIL] = time() - 1;
    expect(twoFactorResponse($complete(), 422)['error']['code'])->toBe('TWO_FACTOR_CHALLENGE_EXPIRED');

    twoFactorResponse(beginTwoFactorLogin($this->paths), 202);
    twoFactorResponse(beginTwoFactorLogin($this->paths, ['password' => 'wrong']), 401);
    expect(twoFactorResponse($complete(), 422)['error']['code'])->toBe('TWO_FACTOR_CHALLENGE_EXPIRED');

    twoFactorResponse(beginTwoFactorLogin($this->paths), 202);
    Capsule::table('users')->where('id', $this->userId)->increment('force_logout');
    expect(twoFactorResponse($complete(), 422)['error']['code'])->toBe('TWO_FACTOR_CHALLENGE_EXPIRED');
    twoFactorResponse(sendTwoFactorRequest($this->paths, 'GET', '/api/v1/auth/me'), 401);
});

test('persists invalid code attempts and removes two-factor credentials with the user', function (): void {
    $csrf = twoFactorResponse(beginTwoFactorLogin($this->paths))['data']['csrf_token'];
    enrollTwoFactor($this->paths, $csrf);
    clearSession();
    twoFactorResponse(beginTwoFactorLogin($this->paths), 202);

    $_ENV['SPORA_APP_ENV'] = 'production';
    for ($attempt = 0; $attempt < 6; $attempt++) {
        $response = sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', ['code' => 'WRONG']);
        expect(twoFactorResponse($response, 422)['error']['code'])->toBe('INVALID_TWO_FACTOR_CODE');
    }
    $response = sendTwoFactorRequest($this->paths, 'POST', TWO_FACTOR_LOGIN . '/two-factor', ['code' => 'WRONG']);
    expect(twoFactorResponse($response, 429)['error']['code'])->toBe('TOO_MANY_REQUESTS')
        ->and((int) $response->headers->get('Retry-After'))->toBeGreaterThan(0);

    $kernel = new Kernel($this->paths);
    expect($kernel->getContainer()->get(UserServiceInterface::class)->deleteUser($this->userId))->toBeTrue()
        ->and(Capsule::table('users_2fa')->where('user_id', $this->userId)->count())->toBe(0)
        ->and(Capsule::table('users_otps')->where('user_id', $this->userId)->count())->toBe(0);
});
