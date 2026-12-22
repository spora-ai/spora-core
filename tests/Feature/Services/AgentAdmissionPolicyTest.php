<?php

declare(strict_types=1);

use Spora\AgentTemplates\AgentTemplate;
use Spora\AgentTemplates\AgentTemplateAgentCreator;
use Spora\Models\Agent;
use Spora\Models\Group;
use Spora\Models\GroupMembership;
use Spora\Services\AgentAdmissionPolicy;
use Spora\Services\AgentService;
use Spora\Services\Exceptions\AgentAdmissionDeniedException;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;

it('preserves the single transaction attempt unless an admission policy is configured', function (): void {
    $default = new AgentAdmissionPolicy();
    $configured = new AgentAdmissionPolicy(static fn(): ?string => null);
    expect($default->isEnabled())->toBeFalse()
        ->and($default->attempts())->toBe(1)
        ->and($configured->isEnabled())->toBeTrue()
        ->and($configured->attempts())->toBe(3);
});

it('denies both ordinary creation and template imports through the admission policy', function (): void {
    $userId = bootAuthLayer()->register('admission-create@example.com', 'Password1!', 'Admission');
    $principalId = createUserPrincipalPublic($userId);
    $policy = new AgentAdmissionPolicy(static fn(int $id, string $operation, ?int $agent): string => 'Denied');
    $service = new AgentService(admission: $policy);
    $creator = new AgentTemplateAgentCreator(admission: $policy);

    expect(fn() => $service->createAgent($userId, ['name' => 'Blocked'], $principalId))
        ->toThrow(AgentAdmissionDeniedException::class, 'Denied')
        ->and(fn() => $creator->create($principalId, new AgentTemplate(['id' => 'test', 'name' => 'Blocked'])))
        ->toThrow(AgentAdmissionDeniedException::class, 'Denied');
    expect(Agent::where('principal_id', $principalId)->count())->toBe(0);
});

it('checks only real reactivations in patch and archive operations', function (): void {
    $userId = bootAuthLayer()->register('admission-restore@example.com', 'Password1!', 'Admission');
    $agentId = $this->makeAgentWithPrincipal(['is_archived' => 1], $userId);
    $calls = [];
    $policy = new AgentAdmissionPolicy(static function (int $principal, string $operation, ?int $agent) use (&$calls): string {
        $calls[] = [$principal, $operation, $agent];
        return 'Denied';
    });
    $service = new AgentService(admission: $policy);

    $service->updateAgent($agentId, $userId, ['name' => 'Renamed']);
    expect($calls)->toBe([])
        ->and(fn() => $service->updateAgent($agentId, $userId, ['is_archived' => false]))
        ->toThrow(AgentAdmissionDeniedException::class)
        ->and(fn() => $service->setArchived($userId, $agentId, false))
        ->toThrow(AgentAdmissionDeniedException::class)
        ->and($calls)->toHaveCount(2)
        ->and($calls[0][1])->toBe(AgentAdmissionPolicy::REACTIVATE)
        ->and((bool) Agent::findOrFail($agentId)->is_archived)->toBeTrue();
});

it('checks transfer into the destination after ownership authorization', function (): void {
    $userId = bootAuthLayer()->register('admission-transfer@example.com', 'Password1!', 'Admission');
    $agentId = $this->makeAgentWithPrincipal([], $userId);
    $group = Group::create(['name' => 'Admission group', 'created_by_user_id' => $userId]);
    GroupMembership::create(['group_id' => $group->id, 'user_id' => $userId, 'role' => GroupMembership::ROLE_OWNER]);
    $principal = (new PrincipalService(new PrincipalResolver()))->ensureGroupPrincipal((int) $group->id);
    $calls = [];
    $policy = new AgentAdmissionPolicy(static function (int $id, string $operation, ?int $agent) use (&$calls): string {
        $calls[] = [$id, $operation, $agent];
        return 'Denied';
    });
    $service = new PrincipalService(new PrincipalResolver(), $policy);
    expect(fn() => $service->transferAgent($agentId, (int) $principal->id, $userId))
        ->toThrow(AgentAdmissionDeniedException::class);
    expect($calls)->toBe([[(int) $principal->id, AgentAdmissionPolicy::TRANSFER_IN, $agentId]])
        ->and((int) Agent::findOrFail($agentId)->principal_id)->toBe(createUserPrincipalPublic($userId));
});

final class AdmissionDeniedTestController
{
    public function handle(): Symfony\Component\HttpFoundation\Response
    {
        throw new AgentAdmissionDeniedException('Admission denied.');
    }
}

it('returns a structured forbidden response for admission refusals', function (): void {
    $container = (new DI\ContainerBuilder())->build();
    $container->set(AdmissionDeniedTestController::class, new AdmissionDeniedTestController());
    $router = new Spora\Core\Router($container, static function ($routes): void {
        $routes->addRoute('POST', '/agent', [AdmissionDeniedTestController::class, 'handle']);
    });
    $response = $router->dispatch(Symfony\Component\HttpFoundation\Request::create('/agent', 'POST'));
    expect($response->getStatusCode())->toBe(403)
        ->and(json_decode((string) $response->getContent(), true)['error']['code'])->toBe('AGENT_ADMISSION_DENIED');
});
