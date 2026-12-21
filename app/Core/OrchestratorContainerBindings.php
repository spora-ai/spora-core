<?php

declare(strict_types=1);

namespace Spora\Core;

use League\CommonMark\Environment\Environment as CommonMarkEnvironment;
use League\CommonMark\MarkdownConverter;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use Spora\Agents\ConversationCompactor;
use Spora\Agents\LlmConfigResolver;
use Spora\Agents\Orchestrator;
use Spora\Agents\OrchestratorConfig;
use Spora\Agents\OrchestratorInterface;
use Spora\Agents\RetryScheduler;
use Spora\Agents\ValueObjects\WorkerRuntimeMode;
use Spora\AgentTemplates\AgentTemplateAgentCreator;
use Spora\AgentTemplates\AgentTemplateAgentUpdater;
use Spora\AgentTemplates\AgentTemplateExporter;
use Spora\AgentTemplates\AgentTemplateImporter;
use Spora\AgentTemplates\AgentTemplateScanner;
use Spora\AgentTemplates\AgentTemplateSettingsApplier;
use Spora\AgentTemplates\AgentTemplateToolsApplier;
use Spora\AgentTemplates\AgentTemplateValidator;
use Spora\Auth\AuthService;
use Spora\Console\Worker\ScheduledRunProcessor;
use Spora\Console\Worker\WorkerReaper;
use Spora\Drivers\DriverFactory;
use Spora\Extensions\AppLoader;
use Spora\Http\WorkerController;
use Spora\Metering\LlmCallRunner;
use Spora\Metering\MeteringContextFactory;
use Spora\Metering\NullUsageMeter;
use Spora\Metering\UsageMeterInterface;
use Spora\Models\MailTemplate;
use Spora\Plugins\PluginLoader;
use Spora\Scheduling\DueWorkDispatcher;
use Spora\Scheduling\DueWorkProviderRegistry;
use Spora\Search\SearchProviderRegistry;
use Spora\Services\AgentAdmissionPolicy;
use Spora\Services\AgentPictures\AgentPictureService;
use Spora\Services\AgentServiceInterface;
use Spora\Services\AgentStepCap;
use Spora\Services\DbRateLimiter;
use Spora\Services\EffortService;
use Spora\Services\EmailTemplateLoader;
use Spora\Services\HousekeepingLock;
use Spora\Services\LLMConfigPreferences;
use Spora\Services\LLMConfigService;
use Spora\Services\Mail\MailTemplateRenderer;
use Spora\Services\Mail\MailTemplateSyncService;
use Spora\Services\MailTemplateService;
use Spora\Services\MailTemplateServiceInterface;
use Spora\Services\MercurePublisher;
use Spora\Services\MercurePublisherInterface;
use Spora\Services\NotificationService;
use Spora\Services\NotificationServiceInterface;
use Spora\Services\NotificationSubscriptionService;
use Spora\Services\PrincipalResolver;
use Spora\Services\PromptTemplateService;
use Spora\Services\PromptTemplateServiceInterface;
use Spora\Services\ScheduledRunEffortResolver;
use Spora\Services\ScheduledRunService;
use Spora\Services\ScheduledRunServiceInterface;
use Spora\Services\SkillListProjector;
use Spora\Services\SubAgentServiceInterface;
use Spora\Services\SystemMailer;
use Spora\Services\TaskCompactionService;
use Spora\Services\TaskCompactionServiceInterface;
use Spora\Services\ToolCallSerializer;
use Spora\Services\ToolConfigNameResolver;
use Spora\Services\ToolConfigSchemaInspector;
use Spora\Services\ToolConfigService;
use Spora\Skills\Providers\FilesystemSkillProvider;
use Spora\Skills\SkillProviderRegistry;
use Spora\Skills\SkillScanner;
use Spora\Tools\AgentTool\SkillCatalogPresenter;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * DI definitions for the orchestrator slice: the Orchestrator itself, the
 * client-worker runtime services, the Mercure/notification/mail stack, the
 * agent-template + skill scanners, and the usage-metering seam.
 *
 * Lives outside {@see ContainerDefinitions} so that class stays within the
 * S1448 method-count ceiling — the slice needs several helpers to keep each
 * one under the S138 function-length limit, and hosting them here means those
 * helpers cost ContainerDefinitions nothing.
 */
final class OrchestratorContainerBindings
{
    public static function all(): array
    {
        return [
            ...self::orchestrator(),
            ...self::workerRuntime(),
            ...self::notifications(),
            ...self::templates(),
        ];
    }

    private static function orchestrator(): array
    {
        return [
            // The metering seam. The core binds the null object so an install
            // without a metering plugin behaves exactly as it did before the
            // seam existed — no queries, no writes, no behaviour change. A
            // plugin replaces this binding from a `ContainerBuildingEvent`
            // subscriber: the plugin loader dispatches that event after the
            // core's definitions are added, and the container keeps the last
            // definition for a key.
            UsageMeterInterface::class => static function (): UsageMeterInterface {
                return new NullUsageMeter();
            },

            LlmCallRunner::class => static function (ContainerInterface $c): LlmCallRunner {
                return new LlmCallRunner(
                    $c->get(DriverFactory::class),
                    $c->get(UsageMeterInterface::class),
                    new MeteringContextFactory(),
                    $c->get(LoggerInterface::class),
                );
            },

            OrchestratorInterface::class => static function (ContainerInterface $c): OrchestratorInterface {
                return new Orchestrator(
                    $c->get(DriverFactory::class),
                    new OrchestratorConfig(
                        llmConfigService: $c->get(LLMConfigService::class),
                        toolInstances: $c->get('tool_instances'),
                        logger: $c->get(LoggerInterface::class),
                        notificationService: $c->get(NotificationService::class),
                        pluginLoader: $c->get(PluginLoader::class),
                        mercure: $c->get(MercurePublisherInterface::class),
                        toolConfigService: $c->get(ToolConfigService::class),
                        toolCallSerializer: $c->get(ToolCallSerializer::class),
                        agentService: $c->get(AgentServiceInterface::class),
                        principalPreferences: $c->get(LLMConfigPreferences::class),
                        effortService: $c->get(EffortService::class),
                        usageMeter: $c->get(UsageMeterInterface::class),
                        llmCallRunner: $c->get(LlmCallRunner::class),
                        workerRuntimeMode: $c->get(WorkerRuntimeMode::class),
                    ),
                    $c->get(PrincipalResolver::class),
                    $c->get(AuthService::class),
                    $c->get(TaskCompactionServiceInterface::class),
                );
            },

            ConversationCompactor::class => static function (ContainerInterface $c): ConversationCompactor {
                return new ConversationCompactor(
                    $c->get(DriverFactory::class),
                    $c->get(LoggerInterface::class),
                    // The compaction call spends tokens like any other, so it
                    // goes through the same runner the agent turn uses.
                    $c->get(LlmCallRunner::class),
                );
            },

            LlmConfigResolver::class => static function (ContainerInterface $c): LlmConfigResolver {
                return new LlmConfigResolver(
                    $c->get(LLMConfigPreferences::class),
                    $c->get(LLMConfigService::class),
                    $c->get(EffortService::class),
                );
            },

            TaskCompactionServiceInterface::class => static function (ContainerInterface $c): TaskCompactionServiceInterface {
                return new TaskCompactionService(
                    $c->get(ConversationCompactor::class),
                    $c->get(LlmConfigResolver::class),
                );
            },
        ];
    }

    /**
     * Single-instance services for the client-worker housekeeping path.
     * DbRateLimiter wraps the `ratelimit_hits` table (migration 0072) and
     * HousekeepingLock the `worker_housekeeping_locks` table (migration 0071).
     *
     * WorkerReaper is resolved from the container by the CLI as well, so both
     * entry points build it the same way. ScheduledRunProcessor is registered
     * here for the HTTP path; `worker:run --once` and `worker:run --daemon`
     * build their own.
     */
    private static function workerRuntime(): array
    {
        return [
            DbRateLimiter::class => static fn(): DbRateLimiter => new DbRateLimiter(),

            HousekeepingLock::class => static fn(): HousekeepingLock => new HousekeepingLock(),

            // The scheduler is the one place that arms a retry, so it is
            // the one place that knows which runtime can claim it.
            RetryScheduler::class => static function (ContainerInterface $c): RetryScheduler {
                return new RetryScheduler(
                    $c->get(LoggerInterface::class),
                    $c->get(NotificationService::class),
                    $c->get(WorkerRuntimeMode::class),
                );
            },

            WorkerReaper::class => static function (ContainerInterface $c): WorkerReaper {
                return new WorkerReaper(
                    $c->get(LoggerInterface::class),
                    $c->get(NotificationService::class),
                    $c->has(SubAgentServiceInterface::class)
                        ? $c->get(SubAgentServiceInterface::class)
                        : null,
                    $c->get(RetryScheduler::class),
                    $c->get(WorkerRuntimeMode::class),
                );
            },

            ScheduledRunProcessor::class => static function (ContainerInterface $c): ScheduledRunProcessor {
                return new ScheduledRunProcessor(
                    $c->get(OrchestratorInterface::class),
                    $c->get(LoggerInterface::class),
                    $c->get(MercurePublisherInterface::class),
                    $c->get(NotificationService::class),
                    $c->get(ScheduledRunEffortResolver::class),
                );
            },

            WorkerController::class => static function (ContainerInterface $c): WorkerController {
                $config = $c->get(Config::class);

                return new WorkerController(
                    $c->get(AuthService::class),
                    $c->get(WorkerRuntimeMode::class),
                    $c->get(DbRateLimiter::class),
                    $c->get(HousekeepingLock::class),
                    $c->get(WorkerReaper::class),
                    $c->get(ScheduledRunProcessor::class),
                    // The registry declares both defaults; the coalesce only
                    // fires for a hand-built `Config` that omits them.
                    $config->getInt('SPORA_WORKER_STALE_MINUTES') ?? 60,
                    $config->getInt('SPORA_TICK_LEASE_SECONDS') ?? 600,
                    $c->get(DueWorkDispatcher::class),
                    $c->get(LoggerInterface::class),
                );
            },
        ];
    }

    private static function notifications(): array
    {
        return [
            MercurePublisherInterface::class => static function (ContainerInterface $c): MercurePublisherInterface {
                $config = $c->get(Config::class);
                $hubUrl = $config->getString('SPORA_MERCURE_PUBLISH_URL') ?? $config->getString('SPORA_MERCURE_URL');
                $jwtKey = $config->getString('SPORA_MERCURE_JWT_KEY');

                return new MercurePublisher(
                    $c->get(HttpClientInterface::class),
                    $hubUrl,
                    $jwtKey,
                    $c->get(LoggerInterface::class),
                );
            },

            NotificationService::class => static function (ContainerInterface $c): NotificationService {
                return new NotificationService(
                    $c->get(MercurePublisherInterface::class),
                    $c->get(PrincipalResolver::class),
                    $c->get(Config::class),
                    $c->get(SystemMailer::class),
                    $c->get(NotificationSubscriptionService::class),
                    $c->get('event_dispatcher'),
                    $c->get(LoggerInterface::class),
                );
            },

            NotificationServiceInterface::class => static function (ContainerInterface $c): NotificationServiceInterface {
                return $c->get(NotificationService::class);
            },

            NotificationSubscriptionService::class => static function (): NotificationSubscriptionService {
                return new NotificationSubscriptionService();
            },

            SystemMailer::class => static function (ContainerInterface $c): SystemMailer {
                return new SystemMailer(
                    $c->get(Config::class),
                    $c->get(LoggerInterface::class),
                    $c->get(MailTemplateRenderer::class),
                );
            },

            // Markdown → HTML pipeline. CommonMarkCore + GFM gives tables,
            // strikethrough, autolinks, task lists. Used by SystemMailer and
            // by anything that renders a MailTemplate body. The environment
            // comes from the renderer's own factory so the escaping policy
            // (raw HTML escaped, unsafe link schemes stripped) is the one the
            // renderer documents — a container-built converter must not be
            // laxer than the fallback.
            CommonMarkEnvironment::class => static fn(): CommonMarkEnvironment => MailTemplateRenderer::createEnvironment(),

            MarkdownConverter::class => static function (ContainerInterface $c): MarkdownConverter {
                return new MarkdownConverter($c->get(CommonMarkEnvironment::class));
            },

            MailTemplateRenderer::class => static function (ContainerInterface $c): MailTemplateRenderer {
                return new MailTemplateRenderer($c->get(MarkdownConverter::class));
            },
        ];
    }

    private static function templates(): array
    {
        return [
            AgentTemplateValidator::class => static function (ContainerInterface $c): AgentTemplateValidator {
                // The cap the template may carry is the instance's ceiling,
                // so the validator needs it: without it the template path
                // would answer with the built-in default whatever the
                // operator set.
                return new AgentTemplateValidator(stepCap: $c->get(AgentStepCap::class));
            },

            // Resolves `resolveAs: 'skill'` settings against the same registry
            // the `skill` tool authorises against — see the note on
            // `SkillListProjector` below, which is the same identity argument.
            ToolConfigSchemaInspector::class => static function (ContainerInterface $c): ToolConfigSchemaInspector {
                return new ToolConfigSchemaInspector(
                    $c->get(SkillListProjector::class),
                    $c->get(PrincipalResolver::class),
                );
            },

            // The inspector's `resolveAs: 'skill'` axis, over the same registry
            // the `skill` tool authorises against. That identity is the point:
            // if these two ever read different sources, a skill can be reachable
            // but never suggested, or suggested but unreachable, and neither
            // failure produces an error.
            SkillListProjector::class => static function (ContainerInterface $c): SkillListProjector {
                return new SkillListProjector($c->get(SkillProviderRegistry::class));
            },

            // Order is priority — the by-id endpoints return the first match.
            // Roots are labelled here because the scanner cannot derive them.
            AgentTemplateScanner::class => static function (ContainerInterface $c): AgentTemplateScanner {
                $paths = $c->get(Paths::class);

                $appRoots = array_map(
                    static fn(string $path): array => ['path' => $path, 'source' => 'app'],
                    $c->has(AppLoader::class)
                        ? ($c->get(AppLoader::class)->getApp()?->agentTemplatePaths() ?? [])
                        : [],
                );

                $roots = array_merge(
                    $paths->agentTemplateRoots(),
                    $c->get(PluginLoader::class)->agentTemplatePaths(),
                    $appRoots,
                );

                return new AgentTemplateScanner($roots);
            },

            // Skills are scanned in priority order: project, then framework,
            // then each plugin. The `source` label on each root is what
            // SkillScanner uses to bucket same-named skills (see
            // {@see SkillScanner::scan()}) and to tag the resulting Skill objects.
            SkillScanner::class => static function (ContainerInterface $c): SkillScanner {
                $paths = $c->get(Paths::class);

                $roots = [];

                $project = $paths->base('skills');
                if (is_dir($project)) {
                    $roots[] = ['path' => $project, 'source' => 'project'];
                }

                $framework = $paths->framework('skills');
                if (is_dir($framework)) {
                    $roots[] = ['path' => $framework, 'source' => 'core'];
                }

                foreach ($c->get(PluginLoader::class)->skillPaths() as $root) {
                    if (is_dir($root['path'])) {
                        $roots[] = $root;
                    }
                }

                return new SkillScanner($roots, self::skillToolNameResolver($c));
            },

            // Core's skill provider is listed first and the plugin classes are
            // appended, so a plugin can never shadow a shipped skill by
            // reusing its name. A single SkillProviderRegistry owns the merged
            // list; the `skill_provider_classes` data array is the only place
            // the order is expressed, and the merge below is the only place it
            // is applied.
            'skill_provider_classes' => [
                FilesystemSkillProvider::class,
            ],

            'skill_provider_classes_merged' => static function (ContainerInterface $c): array {
                return array_values(array_unique(array_merge(
                    $c->get('skill_provider_classes'),
                    $c->get(PluginLoader::class)->providerClasses()->skills(),
                )));
            },

            SkillProviderRegistry::class => static function (ContainerInterface $c): SkillProviderRegistry {
                $providers = [];
                foreach ($c->get('skill_provider_classes_merged') as $class) {
                    $providers[] = $c->get($class);
                }

                return new SkillProviderRegistry($providers);
            },

            // The `skills` block of `get_available_tools`. Same registry as the
            // `skill` tool authorises against, so a name the block reports as
            // visible is a name a read would accept and a `configure_tools`
            // `allowed_skills` write would let the agent name.
            SkillCatalogPresenter::class => static function (ContainerInterface $c): SkillCatalogPresenter {
                return new SkillCatalogPresenter(
                    $c->get(SkillProviderRegistry::class),
                    $c->get(ToolConfigService::class),
                    $c->get(PrincipalResolver::class),
                );
            },

            ...self::searchProviders(),

            // Core ships no due-work provider: a plugin's own schedule is
            // something only the plugin knows about. The empty left-hand list
            // is why the merge below is *pure plugin load order*.
            ...self::dueWork(),

            // No cycle: the scanner needs PluginLoader, Paths and AppLoader,
            // none of which depend on the importer.
            AgentTemplateImporter::class => static function (ContainerInterface $c): AgentTemplateImporter {
                return new AgentTemplateImporter(
                    $c->get(ToolConfigService::class),
                    $c->get(PluginLoader::class),
                    $c->get(AgentTemplateScanner::class),
                    $c->get(AgentTemplateToolsApplier::class),
                    $c->get(AgentTemplateAgentCreator::class),
                    $c->get(AgentTemplateAgentUpdater::class),
                    $c->get(AgentPictureService::class),
                    // The template's `agent.default_effort` is checked
                    // against the target configuration before it is written,
                    // exactly as the agent service checks the same column.
                    $c->get(EffortService::class),
                );
            },

            AgentTemplateToolsApplier::class => static function (ContainerInterface $c): AgentTemplateToolsApplier {
                return new AgentTemplateToolsApplier(
                    $c->get(ToolConfigService::class),
                    $c->get(AgentTemplateSettingsApplier::class),
                    $c->get(ToolConfigSchemaInspector::class),
                );
            },

            AgentTemplateAgentCreator::class => static function (ContainerInterface $c): AgentTemplateAgentCreator {
                return new AgentTemplateAgentCreator($c->get(AgentStepCap::class), $c->get(AgentAdmissionPolicy::class));
            },

            AgentTemplateAgentUpdater::class => static function (ContainerInterface $c): AgentTemplateAgentUpdater {
                return new AgentTemplateAgentUpdater($c->get(AgentStepCap::class));
            },

            AgentTemplateSettingsApplier::class => static function (ContainerInterface $c): AgentTemplateSettingsApplier {
                return new AgentTemplateSettingsApplier(
                    $c->get(ToolConfigService::class),
                    // The registry, not the scanner: `allowed_skills` entries in
                    // a template must survive the import when a *provider* serves
                    // them (spora-plugin-custom-skills), not only when they ship
                    // as directories.
                    $c->get(SkillProviderRegistry::class),
                );
            },

            AgentTemplateExporter::class => static fn(ContainerInterface $c): AgentTemplateExporter => new AgentTemplateExporter(
                $c->get(PluginLoader::class),
                $c->get(ToolConfigService::class),
                $c->get(ToolConfigSchemaInspector::class),
            ),

            MailTemplateServiceInterface::class => static function (ContainerInterface $c): MailTemplateServiceInterface {
                return new MailTemplateService($c->get(MailTemplateRenderer::class));
            },

            MailTemplateSyncService::class => static function (ContainerInterface $c): MailTemplateSyncService {
                return new MailTemplateSyncService(
                    $c->get(EmailTemplateLoader::class),
                    $c->get(MailTemplateServiceInterface::class),
                );
            },

            PromptTemplateServiceInterface::class => static function (ContainerInterface $c): PromptTemplateServiceInterface {
                return new PromptTemplateService(
                    $c->get(EffortService::class),
                    stepCap: $c->get(AgentStepCap::class),
                );
            },

            EmailTemplateLoader::class => static function (ContainerInterface $c): EmailTemplateLoader {
                return new EmailTemplateLoader($c->get(Paths::class));
            },

            ScheduledRunServiceInterface::class => static function (ContainerInterface $c): ScheduledRunServiceInterface {
                // Orchestrator is wrapped in a closure so the eager DI
                // graph doesn't loop: Orchestrator → tool_instances →
                // ScheduleTool → ScheduledRunService → Orchestrator.
                // The Orchestrator is only materialised the first time
                // triggerRun() spawns a task.
                return new ScheduledRunService(
                    orchestrator: static fn(): OrchestratorInterface => $c->get(OrchestratorInterface::class),
                    mercure: $c->get(MercurePublisherInterface::class),
                    effortService: $c->get(EffortService::class),
                    effortResolver: $c->get(ScheduledRunEffortResolver::class),
                    logger: $c->get(LoggerInterface::class),
                    stepCap: $c->get(AgentStepCap::class),
                );
            },

            // The effort a scheduled run dispatches with. The resolver owns
            // the rule that a level the configuration no longer offers is
            // replaced by the agent's effective default — the worker tick
            // and the manual trigger both dispatch through it.
            ScheduledRunEffortResolver::class => static function (ContainerInterface $c): ScheduledRunEffortResolver {
                return new ScheduledRunEffortResolver(
                    $c->get(EffortService::class),
                    $c->get(LLMConfigPreferences::class),
                );
            },

            MailTemplate::class => static fn(): MailTemplate => new MailTemplate(),
        ];
    }

    /**
     * The search-provider slice.
     *
     * Split out of {@see self::templates()} so that function stays under the
     * SonarQube S138 line cap and its cognitive complexity under S3776.
     */
    private static function searchProviders(): array
    {
        return [
            // Core ships none: a hit needs a page to display it and only the
            // plugin owning the content has one. The seam stays so a plugin has
            // somewhere to register.
            //
            // The empty left-hand list is why the merge below is *pure plugin
            // load order*: nothing core-side can take precedence, so a plugin
            // claiming a `type::id` another installed plugin already serves wins
            // or loses by load order. That is deliberately not the rule the
            // skills list above follows, where core's provider is first.
            'search_provider_classes' => [],

            'search_provider_classes_merged' => static function (ContainerInterface $c): array {
                return array_values(array_unique(array_merge(
                    $c->get('search_provider_classes'),
                    $c->get(PluginLoader::class)->providerClasses()->search(),
                )));
            },

            SearchProviderRegistry::class => static function (ContainerInterface $c): SearchProviderRegistry {
                $providers = [];
                foreach ($c->get('search_provider_classes_merged') as $class) {
                    $providers[] = $c->get($class);
                }

                return new SearchProviderRegistry($providers, $c->get(LoggerInterface::class));
            },
        ];
    }

    /**
     * The due-work provider slice.
     *
     * Split out of {@see self::templates()} so that function stays under the
     * SonarQube S138 line cap and its cognitive complexity under S3776.
     */
    private static function dueWork(): array
    {
        return [
            'due_work_provider_classes' => [],

            'due_work_provider_classes_merged' => static function (ContainerInterface $c): array {
                return array_values(array_unique(array_merge(
                    $c->get('due_work_provider_classes'),
                    $c->get(PluginLoader::class)->providerClasses()->dueWork(),
                )));
            },

            DueWorkProviderRegistry::class => static function (ContainerInterface $c): DueWorkProviderRegistry {
                $providers = [];
                foreach ($c->get('due_work_provider_classes_merged') as $class) {
                    $providers[] = $c->get($class);
                }

                return new DueWorkProviderRegistry($providers);
            },

            DueWorkDispatcher::class => static function (ContainerInterface $c): DueWorkDispatcher {
                return new DueWorkDispatcher(
                    $c->get(DueWorkProviderRegistry::class),
                    $c->get(LoggerInterface::class),
                );
            },
        ];
    }

    /**
     * The name→class map a skill's `allowed-tools` is checked against, so a
     * declared name that no installed tool answers to is reported as a warning
     * instead of rendering as a tool the operator cannot find.
     *
     * Null when either entry it needs is absent: a test container assembled
     * from the templates slice alone defines neither `tool_classes` nor a
     * logger. A skill scan must not depend on a tool registry to produce its
     * summaries, so the absence degrades to no name checking rather than
     * failing the scan.
     */
    private static function skillToolNameResolver(ContainerInterface $c): ?ToolConfigNameResolver
    {
        if (!$c->has('tool_classes') || !$c->has(LoggerInterface::class)) {
            return null;
        }

        return new ToolConfigNameResolver(
            $c->get(LoggerInterface::class),
            InstalledToolClasses::for($c),
        );
    }
}
