<?php

declare(strict_types=1);

namespace Spora\Core;

use Delight\Auth\Role;
use RuntimeException;
use Spora\AgentTemplates\AgentTemplateImporter;
use Spora\Auth\AuthService;
use Spora\Auth\UserRole;
use Spora\Models\User;
use Spora\Services\Exceptions\AgentAdmissionDeniedException;
use Spora\Services\Mail\MailTemplateSyncService;
use Spora\Services\PrincipalResolver;
use Spora\Services\PrincipalService;

/**
 * Seeds the database with a default Admin user and an integrated Agent.
 * Useful for bootstrapping the local development environment for the frontend.
 *
 * The "Spora Core Agent" is no longer hard-coded — it's installed from the
 * built-in `core/core-assistant` template so the seed stays in sync with whatever
 * the upstream template declares. Update the template to evolve the seed.
 * The id is namespaced by source (`core/...`) so it can never collide
 * with a plugin template.
 */
final class DatabaseSeeder
{
    /**
     * Template id installed by {@see run()} when no Spora Core Agent exists
     * yet. The template must be shippable from one of the directories
     * {@see Paths::agentTemplateRoots()} reports.
     */
    public const CORE_AGENT_TEMPLATE_ID = 'core/core-assistant';

    public function __construct(
        private readonly AuthService $authService,
        private readonly MailTemplateSyncService $mailTemplateSync,
        private readonly AgentTemplateImporter $templateImporter,
        private readonly ?PrincipalService $principalService = null,
    ) {}

    public function run(): void
    {
        // Sync mail templates against the YAML defaults on disk. New YAMLs
        // (e.g. added in a later PR) are inserted automatically; rows that
        // already exist are left untouched unless `$force` is set, so an
        // operator who customised a template is not silently clobbered.
        // Use `bin/spora mail:templates:sync --force` to update drifted rows.
        $statuses = $this->mailTemplateSync->reconcileDefaults(force: false);
        $created  = array_filter($statuses, static fn(string $s): bool => $s === MailTemplateSyncService::STATUS_CREATED);
        echo "Synced " . count($statuses) . " Mail Templates"
            . " (" . count($created) . " new"
            . ", " . count($statuses) - count($created) . " already present).\n";

        // Bootstrap admin. Insert-only: a deleted or renamed admin is left alone
        // so the seeder cannot be used as a backdoor. Repairs go through
        // `bin/spora db:repair-admin`.
        $user = User::where('email', 'admin@spora.local')->first();
        if ($user === null) {
            // The credential is generated, not fixed: a password that is in the
            // source would hand every fresh installation the same admin
            // account. It is printed once, here, for the operator to use.
            $password = self::generatePassword();
            $userId = $this->authService->register('admin@spora.local', $password, 'Admin', true);
            User::where('id', $userId)->update([
                'roles_mask' => Role::ADMIN | UserRole::DEFAULT_BUNDLE,
                'status'     => 1,
            ]);
            echo "Created Admin User: admin@spora.local / {$password}\n";
        } else {
            $userId = $user->id;
            echo "Admin user already exists.\n";
        }

        // Materialise the admin's user-principal so the Spora Core Agent
        // can be created against an existing principal id. Migration 0067
        // dropped the agents.user_id column; the importer (and the
        // createAgent path) now require principal_id. The principal row
        // is idempotent so the seeder can be re-run safely.
        $principalService = $this->principalService ?? new PrincipalService(new PrincipalResolver());
        $adminPrincipalId = (int) $principalService->ensureUserPrincipal($userId)->id;

        // Install the Spora Core Agent from the built-in template if missing.
        // Keyed on agent name so a template id rename leaves the agent in place.
        $existing = \Spora\Models\Agent::where('principal_id', $adminPrincipalId)
            ->where('name', 'Spora Core Agent')
            ->first();

        if ($existing === null) {
            try {
                $result = $this->templateImporter->applyTemplate($userId, self::CORE_AGENT_TEMPLATE_ID, $adminPrincipalId);
                echo "Created Spora Core Agent from '" . self::CORE_AGENT_TEMPLATE_ID . "' template with "
                    . count($result->toolsEnabled) . " tools.\n";
                foreach ($result->warnings as $w) {
                    echo "  - [{$w['code']}] {$w['message']}\n";
                }
            } catch (AgentAdmissionDeniedException $e) {
                throw new AgentAdmissionDeniedException(
                    'Could not install the Spora Core Agent: ' . $e->getMessage()
                    . ' Fix the admission policy, then run `php bin/spora db:seed` to retry.',
                    0,
                    $e,
                );
            } catch (RuntimeException $e) {
                echo "Could not apply template '" . self::CORE_AGENT_TEMPLATE_ID . "': {$e->getMessage()}\n";
            }
        } else {
            echo "Spora Core Agent already exists.\n";
        }

        echo "Database Seeding Complete!\n";
    }

    /**
     * A one-time credential for the bootstrap admin.
     *
     * Hex so it can be copied from a console log into a password field
     * without a quoting or escaping question.
     */
    private static function generatePassword(): string
    {
        return bin2hex(random_bytes(12));
    }
}
