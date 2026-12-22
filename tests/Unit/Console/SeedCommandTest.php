<?php

declare(strict_types=1);

use Delight\Auth\Role;
use Spora\AgentTemplates\AgentTemplateImporter;
use Spora\Auth\AuthService;
use Spora\Auth\UserRole;
use Spora\Console\Commands\SeedCommand;
use Spora\Core\Config;
use Spora\Core\Database;
use Spora\Core\Paths;
use Spora\Plugins\PluginLoader;
use Spora\Services\EmailTemplateLoader;
use Spora\Services\Mail\MailTemplateRenderer;
use Spora\Services\Mail\MailTemplateSyncService;
use Spora\Services\MailTemplateService;
use Spora\Services\ToolConfigService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function makeSeedTester(?Closure $authFactoryOverride = null, ?Spora\Services\AgentAdmissionPolicy $admission = null): CommandTester
{
    // The connection is already booted by tests/Pest.php beforeEach; do NOT
    // resetBootState() here, that would create a fresh in-memory SQLite that
    // the factory closure's Auth can't see.
    $db = new Database(new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => ':memory:']));
    $db->bootDatabaseConnectionOnly(); // no-op: already booted

    $templateLoader = new EmailTemplateLoader(new Paths(BASE_PATH));
    $mailService    = new MailTemplateService(MailTemplateRenderer::createDefault());
    $mailSync       = new MailTemplateSyncService($templateLoader, $mailService);
    $authFactory    = $authFactoryOverride ?? static fn(): AuthService => bootAuthLayer();

    $key      = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $security = new Spora\Core\SecurityManager($key);
    $logger   = new Monolog\Logger('test');
    $toolConfig = new ToolConfigService($security, $logger, [
        Spora\Tools\TimeTool::class,
        Spora\Tools\CalculatorTool::class,
        Spora\Tools\ReadUrlTool::class,
        Spora\Tools\PrincipalInfoTool::class,
        Spora\Tools\SubAgentTool::class,
    ]);
    $importer = new AgentTemplateImporter(
        $toolConfig,
        new PluginLoader([]),
        new Spora\AgentTemplates\AgentTemplateScanner(
            new Paths(BASE_PATH)->agentTemplateRoots(),
        ),
        new Spora\AgentTemplates\AgentTemplateToolsApplier($toolConfig),
        new Spora\AgentTemplates\AgentTemplateAgentCreator(admission: $admission ?? new Spora\Services\AgentAdmissionPolicy()),
        new Spora\AgentTemplates\AgentTemplateAgentUpdater(),
    );

    $command = new SeedCommand($db, $authFactory, $mailSync, $importer, new Paths(BASE_PATH), settingsAwareContainer());
    $command->setName('db:seed');

    return new CommandTester($command);
}

it('reports a denied core template and allows an explicit seed retry', function (): void {
    TestDatabaseFactory::freshDatabase();
    // The fresh connection is outside the suite's rollback transaction.
    TestDatabaseFactory::markWorkerDbDirty();
    $policy = new Spora\Services\AgentAdmissionPolicy(static fn(): string => 'Limit reached');
    $tester = makeSeedTester(admission: $policy);
    $tester->execute([]);
    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('db:seed')->toContain('Limit reached')
        ->and(str_contains($tester->getDisplay(), 'Seeding finished successfully.'))->toBeFalse();
    expect(Spora\Models\Agent::count())->toBe(0);

    $tester = makeSeedTester(admission: new Spora\Services\AgentAdmissionPolicy(static fn(): ?string => null));
    $tester->execute([]);
    expect($tester->getStatusCode())->toBe(Command::SUCCESS)
        ->and(Spora\Models\Agent::count())->toBe(1);
});

it('runs the seeder and reports success', function (): void {
    Spora\Models\User::where('email', 'admin@spora.local')->delete();

    $tester = makeSeedTester();
    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS);
    expect($tester->getDisplay())
        ->toContain('Starting database seeder...')
        ->toContain('Seeding finished successfully.');
    // Side effect: the admin user was created.
    $user = Spora\Models\User::where('email', 'admin@spora.local')->firstOrFail();
    expect($user->verified)->toBe(1)
        ->and($user->roles_mask)->toBe(Role::ADMIN | UserRole::DEFAULT_BUNDLE);
});

it('generates a fresh storage/secret.key on first run', function (): void {
    Spora\Models\User::where('email', 'admin@spora.local')->delete();

    $keyFile = BASE_PATH . '/storage/secret.key';
    $existed = is_file($keyFile);
    $existedContents = $existed ? file_get_contents($keyFile) : null;

    if ($existed) {
        @unlink($keyFile);
    }

    try {
        $tester = makeSeedTester();
        $tester->execute([]);

        expect($tester->getStatusCode())->toBe(Command::SUCCESS);
        expect($tester->getDisplay())->toContain('Generated new secret key at');
        expect(is_file($keyFile))->toBeTrue();
        expect(filesize($keyFile))->toBe(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    } finally {
        if (! $existed) {
            @unlink($keyFile);
        } else {
            file_put_contents($keyFile, $existedContents);
        }
    }
});

it('reports failure and exits with FAILURE when the factory throws', function (): void {
    // The factory closure is invoked AFTER bootDatabaseConnectionOnly, so a
    // throwing factory exercises the catch (Throwable) branch in SeedCommand::execute.
    $db = new Database(new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => ':memory:']));
    $db->bootDatabaseConnectionOnly();

    $templateLoader = new EmailTemplateLoader(new Paths(BASE_PATH));
    $mailService    = new MailTemplateService(MailTemplateRenderer::createDefault());
    $mailSync       = new MailTemplateSyncService($templateLoader, $mailService);
    $authFactory = static function (): AuthService {
        throw new RuntimeException('factory exploded');
    };

    $key      = random_bytes(SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    $security = new Spora\Core\SecurityManager($key);
    $logger   = new Monolog\Logger('test');
    $toolConfig = new ToolConfigService($security, $logger, []);
    $importer = new AgentTemplateImporter(
        $toolConfig,
        new PluginLoader([]),
        new Spora\AgentTemplates\AgentTemplateScanner(),
        new Spora\AgentTemplates\AgentTemplateToolsApplier($toolConfig),
        new Spora\AgentTemplates\AgentTemplateAgentCreator(),
        new Spora\AgentTemplates\AgentTemplateAgentUpdater(),
    );

    $command = new SeedCommand($db, $authFactory, $mailSync, $importer, new Paths(BASE_PATH), settingsAwareContainer());
    $command->setName('db:seed');
    $tester = new CommandTester($command);

    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(Command::FAILURE);
    expect($tester->getDisplay())
        ->toContain('Seeding failed: factory exploded');
});
