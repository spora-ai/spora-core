<?php

declare(strict_types=1);

use Delight\Auth\Role;
use Spora\AgentTemplates\AgentTemplateImporter;
use Spora\Auth\UserRole;
use Spora\Console\Commands\SetupCommand;
use Spora\Core\Config;
use Spora\Core\Database;
use Spora\Core\DatabaseSchemaInstaller;
use Spora\Core\Paths;
use Spora\Plugins\PluginLoader;
use Spora\Services\EmailTemplateLoader;
use Spora\Services\Mail\MailTemplateRenderer;
use Spora\Services\Mail\MailTemplateSyncService;
use Spora\Services\MailTemplateService;
use Spora\Services\ToolConfigService;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

function makeSetupTester(?Spora\Services\AgentAdmissionPolicy $admission = null): CommandTester
{
    // The connection is already booted by tests/Pest.php beforeEach. Don't
    // resetBootState() — that would create a fresh in-memory SQLite that the
    // Auth (which is on the original connection) can't see.
    $db = new Database(new Config(['SPORA_DB_DRIVER' => 'sqlite', 'SPORA_DB_PATH' => ':memory:']));
    $db->bootDatabaseConnectionOnly(); // no-op: already booted

    $authService    = bootAuthLayer();
    $templateLoader = new EmailTemplateLoader(new Paths(BASE_PATH));
    $mailService    = new MailTemplateService(MailTemplateRenderer::createDefault());
    $mailSync       = new MailTemplateSyncService($templateLoader, $mailService);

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

    $command = new SetupCommand(
        $db,
        new DatabaseSchemaInstaller(null, null),
        $authService,
        $mailSync,
        $importer,
    );
    $command->setName('spora:setup');

    return new CommandTester($command);
}

it('seeds on a fresh install', function (): void {
    // Per-test fresh schema. The SetupCommand gates the fresh-seeder
    // Per-test fresh DB — the setup branch only fires on an empty schema, which MariaDB's persisting counters would otherwise block.
    TestDatabaseFactory::freshDatabase();

    $tester = makeSetupTester();
    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS);
    expect($tester->getDisplay())
        ->toContain('Running Spora database migrations')
        ->toContain('Schema is up to date')
        ->toContain('Fresh installation — running seeder...');

    $user = Spora\Models\User::where('email', 'admin@spora.local')->firstOrFail();
    expect($user->verified)->toBe(1)
        ->and($user->roles_mask)->toBe(Role::ADMIN | UserRole::DEFAULT_BUNDLE)
        ->and($user->status)->toBe(1);
});

it('rolls back a denied fresh seed and can retry setup after the policy is fixed', function (): void {
    TestDatabaseFactory::freshDatabase();
    TestDatabaseFactory::markWorkerDbDirty();
    $principalCount = Spora\Models\Principal::count();
    $mailTemplateCount = Spora\Models\MailTemplate::count();
    // DatabaseSeeder echoes credentials outside Symfony's command output.
    $runAndCaptureSeedOutput = static function (CommandTester $tester): string {
        ob_start();
        try {
            $tester->execute([]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return $output;
    };

    $policy = new Spora\Services\AgentAdmissionPolicy(static fn(): string => 'Limit reached');
    $tester = makeSetupTester($policy);
    $deniedOutput = $runAndCaptureSeedOutput($tester);
    expect($tester->getStatusCode())->toBe(Command::FAILURE)
        ->and($tester->getDisplay())->toContain('db:seed')->toContain('Limit reached')
        ->and(str_contains($tester->getDisplay(), 'Created Admin User'))->toBeFalse()
        ->and(str_contains($deniedOutput, 'Created Admin User'))->toBeFalse();
    expect(Spora\Models\User::count())->toBe(0)
        ->and(Spora\Models\Agent::count())->toBe(0)
        ->and(Spora\Models\Principal::count())->toBe($principalCount)
        ->and(Spora\Models\MailTemplate::count())->toBe($mailTemplateCount);

    $tester = makeSetupTester(admission: new Spora\Services\AgentAdmissionPolicy(static fn(): ?string => null));
    $seedOutput = $runAndCaptureSeedOutput($tester);
    expect($tester->getStatusCode())->toBe(Command::SUCCESS)
        ->and($seedOutput)->toContain('Created Admin User')->toContain('Created Spora Core Agent');
    expect(Spora\Models\User::count())->toBe(1)
        ->and(Spora\Models\Agent::count())->toBe(1)
        ->and(Spora\Models\Principal::count())->toBe($principalCount + 1)
        ->and(Spora\Models\MailTemplate::count())->toBeGreaterThan($mailTemplateCount);
});

it('skips seeding on a second run when users and agents exist', function (): void {
    TestDatabaseFactory::freshDatabase();

    $auth = bootAuthLayer();
    $userId = $auth->register('existing@example.com', 'Password1!', 'Existing');

    Spora\Models\Agent::create([
        'principal_id' => $this->createUserPrincipal($userId),
        'name'      => 'Existing Agent',
        'max_steps' => 5,
        'is_active' => true,
    ]);

    $tester = makeSetupTester();
    $tester->execute([]);

    expect($tester->getStatusCode())->toBe(Command::SUCCESS);
    expect($tester->getDisplay())
        ->toContain('Schema is up to date')
        ->toContain('Existing installation detected. Skipping seeding.')
        ->toContain('db:repair-admin');
});
