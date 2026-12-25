<?php

declare(strict_types=1);

namespace Spora\Core;

use Spora\Http\AgentController;
use Spora\Http\AgentEffortController;
use Spora\Http\AgentOverrideController;
use Spora\Http\AgentPictureController;
use Spora\Http\AgentTemplateController;
use Spora\Http\AgentToolController;
use Spora\Http\AgentTransferController;
use Spora\Http\AppsController;
use Spora\Http\AssetController;
use Spora\Http\AuthController;
use Spora\Http\ConfigController;
use Spora\Http\GlobalSettingsController;
use Spora\Http\GroupController;
use Spora\Http\GroupLlmConfigsController;
use Spora\Http\GroupLocationController;
use Spora\Http\GroupMemberController;
use Spora\Http\GroupPictureController;
use Spora\Http\GroupPreferencesController;
use Spora\Http\GroupToolsController;
use Spora\Http\HealthController;
use Spora\Http\KeepMediaController;
use Spora\Http\LLMConfigController;
use Spora\Http\MailConfigController;
use Spora\Http\MailTemplateController;
use Spora\Http\MediaAllowedTypesController;
use Spora\Http\MediaArchiveController;
use Spora\Http\MediaDerivativeController;
use Spora\Http\MediaDerivativeOptionsController;
use Spora\Http\MediaEmbedController;
use Spora\Http\MediaFolderController;
use Spora\Http\MediaResolveController;
use Spora\Http\MediaUploadController;
use Spora\Http\Middleware\AdminMiddleware;
use Spora\Http\Middleware\AuthMiddleware;
use Spora\Http\Middleware\CsrfMiddleware;
use Spora\Http\Middleware\GroupAdminMiddleware;
use Spora\Http\NotificationController;
use Spora\Http\NotificationSubscriptionController;
use Spora\Http\PluginsController;
use Spora\Http\PrincipalController;
use Spora\Http\PromptTemplateController;
use Spora\Http\PublicMediaController;
use Spora\Http\RetryChainController;
use Spora\Http\ScheduledRunController;
use Spora\Http\SkillController;
use Spora\Http\SseController;
use Spora\Http\TaskCompactController;
use Spora\Http\TaskController;
use Spora\Http\TaskTickController;
use Spora\Http\ToolController;
use Spora\Http\TwoFactorController;
use Spora\Http\UserController;
use Spora\Http\UserInvitationController;
use Spora\Http\UserLocaleController;
use Spora\Http\UserPictureAssetController;
use Spora\Http\UserPictureController;
use Spora\Http\UserPreferenceController;
use Spora\Http\UserProfileController;
use Spora\Http\WorkerController;

final class RouteDefinitions
{
    public const ROUTE_MEDIA_ITEM = '/api/v1/media/{id}';
    public const ROUTE_MEDIA_FOLDERS = '/api/v1/media/folders';
    public const ROUTE_MEDIA_FOLDER_ITEM = '/api/v1/media/folders/{id}';

    public const ROUTE_AGENTS_ID = '/api/v1/agents/{id}';
    public const ROUTE_AGENTS_EFFORT = '/api/v1/agents/{id}/effort';
    public const ROUTE_AGENTS_TRANSFER = '/api/v1/agents/{id}/transfer';
    public const ROUTE_AGENTS_TOOL_OVERRIDE = '/api/v1/agents/{id}/tools/{toolId}/override';
    public const ROUTE_TOOLS_SETTINGS = '/api/v1/tools/{toolId}/settings';
    public const ROUTE_TOOLS_USER_SETTINGS = '/api/v1/tools/{toolId}/user-settings';
    public const ROUTE_LLM_CONFIGS_ID = '/api/v1/llm-configs/{id}';
    public const ROUTE_USERS_ID = '/api/v1/users/{id}';
    public const ROUTE_MAIL_TEMPLATES_ID = '/api/v1/mail-templates/{id}';

    public const ROUTE_ADMIN_SETTINGS = '/api/v1/admin/settings';
    public const ROUTE_ADMIN_SETTINGS_ITEM = '/api/v1/admin/settings/{group}/{key}';
    public const ROUTE_AGENTS_TEMPLATES_TEMPLATE_ID = '/api/v1/agents/{id}/templates/{templateId}';
    public const ROUTE_AGENTS_SCHEDULED_RUNS_RUN_ID = '/api/v1/agents/{id}/scheduled-runs/{runId}';
    public const ROUTE_SKILLS_SLUG = '/api/v1/skills/{slug}';
    public const ROUTE_GROUPS = '/api/v1/groups';
    public const ROUTE_GROUPS_ID = '/api/v1/groups/{id}';
    public const ROUTE_GROUPS_ID_AGENTS = self::ROUTE_GROUPS_ID . '/agents';
    public const ROUTE_GROUPS_ID_MEMBERS = self::ROUTE_GROUPS_ID . '/members';
    public const ROUTE_GROUPS_ID_MEMBERS_UID = self::ROUTE_GROUPS_ID_MEMBERS . '/{uid}';
    public const ROUTE_GROUPS_ID_PREFERENCES = self::ROUTE_GROUPS_ID . '/preferences';
    public const ROUTE_GROUPS_ID_TOOLS = self::ROUTE_GROUPS_ID . '/tools';
    public const ROUTE_GROUPS_ID_TOOLS_CLASS = self::ROUTE_GROUPS_ID_TOOLS . '/{toolClass}';
    public const ROUTE_GROUPS_ID_LLM_CONFIGS = self::ROUTE_GROUPS_ID . '/llm-configs';
    public const ROUTE_GROUPS_ID_LLM_CONFIGS_CID = self::ROUTE_GROUPS_ID_LLM_CONFIGS . '/{cid}';
    public const ROUTE_GROUPS_ID_LLM_CONFIGS_CID_SET_DEFAULT = self::ROUTE_GROUPS_ID_LLM_CONFIGS_CID . '/set-default';
    public const ROUTE_GROUPS_ID_PICTURE_IMAGE = self::ROUTE_GROUPS_ID . '/picture/image';
    public const ROUTE_GROUPS_ID_LOCATIONS = self::ROUTE_GROUPS_ID . '/locations';
    public const ROUTE_GROUPS_ID_LOCATIONS_LID = self::ROUTE_GROUPS_ID_LOCATIONS . '/{locationId}';

    public const ROUTE_NOTIFICATIONS_SUBSCRIPTIONS = '/api/v1/notifications/subscriptions';

    public static function register(RouteCollectorInterface $r, ?Config $config = null): void
    {
        self::registerCoreRoutes($r);
        self::registerAssetRoutes($r);
        self::registerPluginRoutes($r);
        self::registerAuthRoutes($r);
        self::registerAgentRoutes($r, $config);
        self::registerGroupRoutes($r, $config);
        self::registerAgentPictureRoutes($r);
        self::registerToolRoutes($r);
        self::registerTaskRoutes($r);
        self::registerMediaRoutes($r);
        SpeechRouteDefinitions::register($r);
        AgentApiRouteDefinitions::register($r, $config);
        ScopedApiRouteDefinitions::register($r, $config);
        self::registerTemplateRoutes($r, $config);
        self::registerSkillRoutes($r);
        SearchRouteDefinitions::register($r);
        self::registerLlmConfigRoutes($r);
        self::registerPreferenceRoutes($r);
        self::registerUserProfileRoutes($r);
        self::registerUserRoutes($r);
        self::registerMailRoutes($r);
        self::registerPromptTemplateRoutes($r);
        self::registerScheduledRunRoutes($r);
    }

    private static function registerCoreRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/health', [HealthController::class, 'check'], []);
        $r->addRoute('GET', '/api/v1/config', [ConfigController::class, 'index'], []);
        $r->addRoute('GET', '/api/v1/apps', [AppsController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerAssetRoutes(RouteCollectorInterface $r): void
    {
        // Asset serving — authenticated; the controller enforces ownership
        // (asset.task.user_id == currentUserId, with admin bypass). The
        // URL is no longer the authorization token because the new
        // opaque-URL form (`/api/v1/assets/<uuid>`) uses the row's
        // primary key as the URL component, so anyone with the URL
        // could otherwise fetch the bytes.
        $r->addRoute('GET', '/api/v1/assets/{filename}', [AssetController::class, 'show'], [AuthMiddleware::class]);
    }

    private static function registerPluginRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/plugins', [PluginsController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // Plugin catalog (Packagist browse) — Auth only. Read-only, so no Csrf.
        // Admin not required: any logged-in user can browse. The controller
        // returns 404 when SPORA_PLUGIN_CATALOG_ENABLED=false so the navbar
        // item can hide cleanly.
        $r->addRoute('GET', '/api/v1/plugins/catalog', [PluginsController::class, 'catalog'], [AuthMiddleware::class]);
        $r->addRoute('POST', '/api/v1/plugins', [PluginsController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/plugins/{package}', [PluginsController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('PATCH', '/api/v1/plugins/{package}', [PluginsController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
    }

    private static function registerAuthRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('POST', '/api/v1/auth/login', [AuthController::class, 'login'], []);
        $r->addRoute('POST', '/api/v1/auth/login/two-factor', [TwoFactorController::class, 'completeLogin'], []);
        $r->addRoute('GET', '/api/v1/auth/two-factor', [TwoFactorController::class, 'status'], [AuthMiddleware::class]);
        $r->addRoute('POST', '/api/v1/auth/two-factor/setup', [TwoFactorController::class, 'setup'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/auth/two-factor/enable', [TwoFactorController::class, 'enable'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/auth/two-factor/disable', [TwoFactorController::class, 'disable'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/auth/register', [AuthController::class, 'register'], []);
        $r->addRoute('POST', '/api/v1/auth/invitations/accept', [UserInvitationController::class, 'accept'], []);
        // Authenticated + CSRF: the controllers dereference the current user, so
        // AuthMiddleware must run before CsrfMiddleware (CsrfMiddleware itself only
        // validates the token header and assumes a session-bearing request).
        $r->addRoute('POST', '/api/v1/auth/logout', [AuthController::class, 'logout'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/auth/me', [AuthController::class, 'me'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', '/api/v1/auth/password', [AuthController::class, 'password'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', '/api/v1/auth/account', [AuthController::class, 'account'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/auth/verify/{selector}', [AuthController::class, 'verify'], []);
        $r->addRoute('POST', '/api/v1/auth/verification/resend', [AuthController::class, 'resendVerification'], []);
        $r->addRoute('POST', '/api/v1/auth/forgot-password', [AuthController::class, 'forgotPassword'], []);
        $r->addRoute('POST', '/api/v1/auth/reset-password', [AuthController::class, 'resetPassword'], []);
        $r->addRoute('POST', '/api/v1/auth/email/change-request', [AuthController::class, 'requestEmailChange'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/auth/email/confirm', [AuthController::class, 'confirmEmailChange'], []);
    }

    private static function registerAgentRoutes(RouteCollectorInterface $r, ?Config $config = null): void
    {
        // POST opens up to every authenticated caller when
        // `SPORA_ALLOW_AGENT_CREATION` is true (the registry default),
        // mirroring the group switch. With it off the route requires
        // AdminMiddleware and the per-user CREATE_AGENT bit alone never
        // opens it.
        $agentCreationOpen = $config === null || $config->getBool('SPORA_ALLOW_AGENT_CREATION', true);
        $createMiddleware = $agentCreationOpen
            ? [AuthMiddleware::class, CsrfMiddleware::class]
            : [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class];
        $agentEditOpen = $config === null || $config->getBool('SPORA_ALLOW_AGENT_EDIT', true);
        $editMiddleware = $agentEditOpen
            ? [AuthMiddleware::class, CsrfMiddleware::class]
            : [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class];
        $agentDeletionOpen = $config === null || $config->getBool('SPORA_ALLOW_AGENT_DELETION', true);
        $deletionMiddleware = $agentDeletionOpen
            ? [AuthMiddleware::class, CsrfMiddleware::class]
            : [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class];

        $r->addRoute('GET', '/api/v1/agents', [AgentController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/agents', [AgentController::class, 'store'], $createMiddleware);
        $r->addRoute('GET', self::ROUTE_AGENTS_ID, [AgentController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_AGENTS_EFFORT, [AgentEffortController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', self::ROUTE_AGENTS_ID, [AgentController::class, 'update'], $editMiddleware);
        $r->addRoute('DELETE', self::ROUTE_AGENTS_ID, [AgentController::class, 'destroy'], $deletionMiddleware);
        $r->addRoute('POST', '/api/v1/agents/{id}/favorite', [AgentController::class, 'favorite'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/agents/{id}/favorite', [AgentController::class, 'unfavorite'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_AGENTS_TRANSFER, [AgentTransferController::class, 'transferPrincipal'], $editMiddleware);

        $r->addRoute('POST', '/api/v1/agents/{id}/tools/{toolId}/enable', [AgentToolController::class, 'enableTool'], $editMiddleware);
        $r->addRoute('DELETE', '/api/v1/agents/{id}/tools/{toolId}/enable', [AgentToolController::class, 'disableTool'], $editMiddleware);
        $r->addRoute('GET', '/api/v1/agents/{id}/tools/status', [AgentToolController::class, 'getToolsStatus'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/agents/{id}/tools/{toolId}/status', [AgentToolController::class, 'getToolStatus'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('GET', self::ROUTE_AGENTS_TOOL_OVERRIDE, [AgentOverrideController::class, 'getOverride'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_AGENTS_TOOL_OVERRIDE, [AgentOverrideController::class, 'putOverride'], $editMiddleware);
        $r->addRoute('DELETE', self::ROUTE_AGENTS_TOOL_OVERRIDE, [AgentOverrideController::class, 'deleteOverride'], $editMiddleware);
        $r->addRoute('GET', '/api/v1/agents/{id}/tools/operations', [AgentToolController::class, 'getToolsOperations'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/agents/{id}/tools/{toolId}/operations/{operation}', [AgentOverrideController::class, 'getOperationOverride'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', '/api/v1/agents/{id}/tools/{toolId}/operations/{operation}', [AgentOverrideController::class, 'patchOperationOverride'], $editMiddleware);
    }

    private static function registerGroupRoutes(RouteCollectorInterface $r, ?Config $config = null): void
    {
        // Groups + members + principal-discovery. Group writes are admin-only;
        // member writes accept admin OR group-owner (the controller enforces
        // the owner branch via GroupService::fetchCallerRole).
        //
        // POST opens up to every authenticated caller when
        // `SPORA_ALLOW_GROUP_CREATION` is true (the registry default). PATCH/DELETE
        // stay admin-only — "create" is platform-wide governance, "modify"
        // stays per-group RBAC. The SPA mirrors this via the `/api/v1/config`
        // endpoint (`allow_group_creation`) so it knows whether to surface the
        // Create-group button on MyGroupsPage.
        // `getBool()` returns bool and defaults to false for a missing key, so
        // `?? true` could only ever fire for a null Config. Written out, because
        // it reads as a guard: the pre-migration `($config['allow_group_creation']
        // ?? true)` did default to open, and this silently inverted that.
        $groupCreationOpen = $config === null || $config->getBool('SPORA_ALLOW_GROUP_CREATION', true);

        $createMiddleware = $groupCreationOpen
            ? [AuthMiddleware::class, CsrfMiddleware::class]
            : [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class];
        $r->addRoute('POST', self::ROUTE_GROUPS, [GroupController::class, 'store'], $createMiddleware);
        $r->addRoute('GET', self::ROUTE_GROUPS, [GroupController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_GROUPS_ID, [GroupController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // PATCH is gated by the controller, not by AdminMiddleware: a
        // group's owner and admins may edit it, and a global admin may
        // edit any group.
        $r->addRoute('PATCH', self::ROUTE_GROUPS_ID, [GroupController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // DELETE is gated by `GroupService::deleteGroup` (admin OR group owner),
        // not by AdminMiddleware, so the group owner can clear their own group.
        $r->addRoute('DELETE', self::ROUTE_GROUPS_ID, [GroupController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('GET', self::ROUTE_GROUPS_ID_MEMBERS, [GroupMemberController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_GROUPS_ID_MEMBERS, [GroupMemberController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', self::ROUTE_GROUPS_ID_MEMBERS_UID, [GroupMemberController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_GROUPS_ID_MEMBERS_UID, [GroupMemberController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // Group settings pages (Overview / Agents / Tools / LLM Drivers / Preferences).
        // All routes use AuthMiddleware + CsrfMiddleware; the read gate is
        // `callerCanSeeGroup()` — membership only, so a non-member receives
        // 404 (existence-hiding, not 403) — and the write gate is
        // `callerCanManageGroup()` (owner / admin).
        $r->addRoute('GET', self::ROUTE_GROUPS_ID_AGENTS, [GroupController::class, 'agents'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('GET', self::ROUTE_GROUPS_ID_PREFERENCES, [GroupPreferencesController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_GROUPS_ID_PREFERENCES, [GroupPreferencesController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('GET', self::ROUTE_GROUPS_ID_TOOLS, [GroupToolsController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_GROUPS_ID_TOOLS_CLASS, [GroupToolsController::class, 'upsert'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_GROUPS_ID_TOOLS_CLASS, [GroupToolsController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // Group locations — the group's own saved addresses. Read is
        // member-level, write is owner / admin (the gate is
        // `callerCanManageGroup()` in the controller).
        $r->addRoute('GET', self::ROUTE_GROUPS_ID_LOCATIONS, [GroupLocationController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_GROUPS_ID_LOCATIONS, [GroupLocationController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', self::ROUTE_GROUPS_ID_LOCATIONS_LID, [GroupLocationController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_GROUPS_ID_LOCATIONS_LID, [GroupLocationController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('GET', self::ROUTE_GROUPS_ID_LLM_CONFIGS, [GroupLlmConfigsController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_GROUPS_ID_LLM_CONFIGS, [GroupLlmConfigsController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', self::ROUTE_GROUPS_ID_LLM_CONFIGS_CID, [GroupLlmConfigsController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_GROUPS_ID_LLM_CONFIGS_CID, [GroupLlmConfigsController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_GROUPS_ID_LLM_CONFIGS_CID_SET_DEFAULT, [GroupLlmConfigsController::class, 'setDefault'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // Group picture — image upload + delete. Avatar-only fields
        // (archetype/variant_key/palette_key) ride on PATCH /api/v1/groups/{id}
        // via the `profile_picture` nested object — only the image-file
        // path needs a multipart endpoint. Auth gate is owner-or-admin,
        // enforced in {@see GroupPictureController}.
        $r->addRoute('POST', self::ROUTE_GROUPS_ID_PICTURE_IMAGE, [GroupPictureController::class, 'uploadImage'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_GROUPS_ID_PICTURE_IMAGE, [GroupPictureController::class, 'deleteImage'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('GET', '/api/v1/principals/me', [PrincipalController::class, 'currentForUser'], [AuthMiddleware::class]);
    }

    private static function registerAgentPictureRoutes(RouteCollectorInterface $r): void
    {
        // Agent picture — image upload + delete. Avatar-only fields
        // (archetype/variant_key/palette_key) ride on PATCH /api/v1/agents/{id}
        // via the `profile_picture` nested object — only the image-file
        // path needs a multipart endpoint.
        $r->addRoute('POST', '/api/v1/agents/{id}/picture/image', [AgentPictureController::class, 'uploadImage'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/agents/{id}/picture/image', [AgentPictureController::class, 'deleteImage'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerToolRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/tools', [ToolController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // Tool settings carry credentials. They were readable and writable by
        // any signed-in user until this gate; see GroupAdminMiddleware for why
        // the bar is group administration rather than the global admin role.
        $toolSettings = [AuthMiddleware::class, CsrfMiddleware::class, GroupAdminMiddleware::class];

        $r->addRoute('GET', self::ROUTE_TOOLS_SETTINGS, [ToolController::class, 'getSettings'], $toolSettings);
        $r->addRoute('PUT', self::ROUTE_TOOLS_SETTINGS, [ToolController::class, 'putSettings'], $toolSettings);
        $r->addRoute('DELETE', self::ROUTE_TOOLS_SETTINGS, [ToolController::class, 'deleteSettings'], $toolSettings);

        $r->addRoute('GET', self::ROUTE_TOOLS_USER_SETTINGS, [ToolController::class, 'getUserSettings'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_TOOLS_USER_SETTINGS, [ToolController::class, 'putUserSettings'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_TOOLS_USER_SETTINGS, [ToolController::class, 'deleteUserSettings'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerTaskRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/tasks', [TaskController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks', [TaskController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/tasks/{taskId}', [TaskController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/approve', [TaskController::class, 'approve'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/reject', [TaskController::class, 'reject'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/retry', [TaskController::class, 'retry'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/continue', [TaskController::class, 'continue'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/compact', [TaskCompactController::class, 'compact'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/answer', [TaskController::class, 'answer'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/abort', [TaskController::class, 'abort'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/abort-sub-agent', [TaskController::class, 'abortSubAgent'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/tasks/{taskId}/tick', [TaskTickController::class, 'tick'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/tasks/{taskId}/retry-chain', [RetryChainController::class, 'cancelRetryChain'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/tasks/{taskId}', [TaskController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // Client-worker mode housekeeping lives with the task routes since
        // it drives task ticks on the worker's behalf. Gated inline on
        // worker_runtime_mode (matches PluginsController::catalog's pattern)
        // so server-mode installs get a clean 404.
        $r->addRoute('POST', '/api/v1/worker/housekeeping', [WorkerController::class, 'housekeeping'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerMediaRoutes(RouteCollectorInterface $r): void
    {
        // Media Archive — read surface for the composer picker and the
        // operator dashboard. Plugin tools write rows via
        // MediaArchiveService::ingest(); the upload endpoint also lives
        // here so the composer can drop a file without depending on the
        // Media Archive plugin. The four admin routes
        // (`show`/`update`/`destroy`/`public-token/refresh`) moved to
        // `spora-plugin-media-archive/src/Http/MediaArchiveAdminController`
        // so the plugin owns its CRUD end-to-end, mirroring the
        // `spora-plugin-memories` pattern.
        $r->addRoute('GET', '/api/v1/media', [MediaArchiveController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/media/allowed-types', [MediaAllowedTypesController::class, 'index'], [AuthMiddleware::class]);
        $r->addRoute('POST', '/api/v1/media', [MediaUploadController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // Batch resolution of Media Archive UUIDs — the chat list uses
        // this to resolve `task_history.attachments[*].media_id` references
        // to wire-shape `MediaAsset` payloads without N+1 round trips.
        $r->addRoute('POST', '/api/v1/media/resolve', [MediaResolveController::class, 'resolve'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // Pin a temp row as permanent so the (user, agent) retention sweep
        // leaves it alone. Auth gate (admin OR owner) lives in
        // {@see KeepMediaController::canEdit()}.
        $r->addRoute('POST', self::ROUTE_MEDIA_ITEM . '/keep', [KeepMediaController::class, 'keep'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // Media derivatives — generic surface for any plugin (Typst, OCR,
        // …) to publish a derivative of a media asset. Generic on purpose:
        // multiple consumers (the Media Archive plugin's VersionsStrip,
        // the composer, future admin surfaces), no plugin-specific logic.
        // Mirrors the architectural rationale for keeping
        // `/api/v1/media/allowed-types` in core.
        $r->addRoute('POST', self::ROUTE_MEDIA_ITEM . '/derivatives', [MediaDerivativeController::class, 'create'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_MEDIA_ITEM . '/derivatives/options', [MediaDerivativeOptionsController::class, 'index'], [AuthMiddleware::class]);

        // The embed route — live HTML/SVG for the chat widget. The one
        // route that may serve script-capable bytes with scripting
        // permitted, and it is authenticated for that reason: a
        // script-enabled page reachable by anyone with a link would make
        // the operator's domain a phishing host. The plain asset URL
        // stays inert, so this cannot be reached through a share link.
        $r->addRoute('GET', self::ROUTE_MEDIA_ITEM . '/embed', [MediaEmbedController::class, 'show'], [AuthMiddleware::class]);

        // Media folders — core owns the folder table, so core owns its
        // CRUD. Which status a domain error becomes is the controller's
        // decision, not the router's.
        $r->addRoute('GET', self::ROUTE_MEDIA_FOLDERS, [MediaFolderController::class, 'index'], [AuthMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_MEDIA_FOLDERS, [MediaFolderController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PATCH', self::ROUTE_MEDIA_FOLDER_ITEM, [MediaFolderController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_MEDIA_FOLDER_ITEM, [MediaFolderController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // Public, token-gated media access. No auth middleware — the token
        // itself is the credential. The id is always a UUID shape; the
        // controller returns 404 on any mismatch.
        $r->addRoute('GET', '/api/v1/public/media/{id}', [PublicMediaController::class, 'show'], []);
    }

    private static function registerTemplateRoutes(RouteCollectorInterface $r, ?Config $config = null): void
    {
        // Agent Templates — list/show/validate/import + per-agent export.
        // The {id:.+} regex lets the captured id contain slashes (the
        // namespaced form `<source>/<slug>`), so the API can be called
        // with the slash percent-encoded (e.g. core%2Fcore-assistant).
        // Import honours the same agent-creation switch as POST /agents.
        $agentCreationOpen = $config === null || $config->getBool('SPORA_ALLOW_AGENT_CREATION', true);
        $importMiddleware = $agentCreationOpen
            ? [AuthMiddleware::class, CsrfMiddleware::class]
            : [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class];

        $r->addRoute('GET', '/api/v1/agent-templates', [AgentTemplateController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/agent-templates/{id:.+}', [AgentTemplateController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/agent-templates/validate', [AgentTemplateController::class, 'validatePayload'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/agent-templates/import', [AgentTemplateController::class, 'import'], $importMiddleware);
        $r->addRoute('GET', '/api/v1/agents/{id}/export', [AgentTemplateController::class, 'exportAgent'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerSkillRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/skills', [SkillController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_SKILLS_SLUG, [SkillController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // `{path:.+}` so a nested sidecar (`references/REFERENCE.md`) matches;
        // the default `[^/]+` 404s at the router instead of answering.
        $r->addRoute('GET', self::ROUTE_SKILLS_SLUG . '/files/{path:.+}', [SkillController::class, 'file'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerLlmConfigRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/llm-drivers', [LLMConfigController::class, 'drivers'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/llm-configs', [LLMConfigController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/llm-configs', [LLMConfigController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // GET /llm-configs/global is intentionally NOT admin-gated: the same
        // payload is used by `LLMConfigController::index()` (which every
        // authenticated caller already accesses) for default-config resolution
        // on the agent composer. The write/management side stays admin-only via
        // `POST /llm-configs/.../set-default` + `POST /llm-configs` semantics.
        $r->addRoute('GET', '/api/v1/llm-configs/global', [LLMConfigController::class, 'globalConfigs'], [AuthMiddleware::class, CsrfMiddleware::class]);
        // Static route registered before the variable `/{id}` one so
        // fast-route's regex-based dispatcher does not shadow it with a
        // catch-all — the same reason `/llm-configs/global` sits above.
        $r->addRoute('GET', '/api/v1/llm-configs/effective', [LLMConfigController::class, 'effective'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_LLM_CONFIGS_ID, [LLMConfigController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_LLM_CONFIGS_ID, [LLMConfigController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_LLM_CONFIGS_ID, [LLMConfigController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/llm-configs/{id}/set-default', [LLMConfigController::class, 'setDefault'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerPreferenceRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/user-preferences/llm', [UserPreferenceController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', '/api/v1/user-preferences/llm', [UserPreferenceController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // User-scoped, not principal-scoped: the language belongs to the
        // person, so there is no `?principal_id=` here.
        $r->addRoute('GET', '/api/v1/user-preferences/locale', [UserLocaleController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', '/api/v1/user-preferences/locale', [UserLocaleController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('GET', '/api/v1/notifications', [NotificationController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/notifications/read-all', [NotificationController::class, 'markAllRead'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/notifications', [NotificationController::class, 'destroyAll'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // Static subscription routes (collection-level) must be
        // registered before the variable `/{id}` routes below so
        // fast-route's regex-based dispatcher does not shadow them
        // with a catch-all.
        $r->addRoute('GET', self::ROUTE_NOTIFICATIONS_SUBSCRIPTIONS, [NotificationSubscriptionController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', self::ROUTE_NOTIFICATIONS_SUBSCRIPTIONS, [NotificationSubscriptionController::class, 'subscribe'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_NOTIFICATIONS_SUBSCRIPTIONS, [NotificationSubscriptionController::class, 'unsubscribe'], [AuthMiddleware::class, CsrfMiddleware::class]);

        $r->addRoute('POST', '/api/v1/notifications/{id}/read', [NotificationController::class, 'markRead'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/notifications/{id}', [NotificationController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerUserProfileRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/me/profile', [UserProfileController::class, 'getProfile'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', '/api/v1/me/profile', [UserProfileController::class, 'putProfile'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/me/locations', [UserProfileController::class, 'getLocations'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/me/locations', [UserProfileController::class, 'postLocation'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', '/api/v1/me/locations/{id}', [UserProfileController::class, 'putLocation'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/me/locations/{id}', [UserProfileController::class, 'deleteLocation'], [AuthMiddleware::class, CsrfMiddleware::class]);

        // User profile picture — caller-scoped write surface (`/me/picture`)
        // plus a global-within-auth read surface (`/users/{id}/picture`).
        // The read endpoint is intentionally not CSRF-gated because the
        // browser hits it from `<img src>` (no headers), matching the
        // other asset endpoints in `registerAssetRoutes()`.
        $r->addRoute('GET', '/api/v1/me/picture', [UserPictureController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/me/picture/image', [UserPictureController::class, 'uploadImage'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/me/picture/image', [UserPictureController::class, 'deleteImage'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/users/{id}/picture', [UserPictureAssetController::class, 'show'], [AuthMiddleware::class]);

        $r->addRoute('GET', '/api/v1/sse/status', [SseController::class, 'status'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/sse/auth', [SseController::class, 'auth'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', '/api/v1/sse/authorize', [SseController::class, 'authorize'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerUserRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/users', [UserController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('POST', '/api/v1/users', [UserController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('POST', '/api/v1/users/invitations', [UserInvitationController::class, 'issue'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_USERS_ID, [UserController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_USERS_ID, [UserController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('PATCH', self::ROUTE_USERS_ID, [UserController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_USERS_ID, [UserController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('GET', '/api/v1/users/{id}/roles', [UserController::class, 'listRoles'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('POST', '/api/v1/users/{id}/roles', [UserController::class, 'grantRole'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('DELETE', '/api/v1/users/{id}/roles/{role}', [UserController::class, 'revokeRole'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
    }

    private static function registerMailRoutes(RouteCollectorInterface $r): void
    {
        $adminOnly = [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class];

        // The global settings store. Every route here is admin-gated:
        // `SPORA_ALLOW_REGISTRATION`, mail credentials and the plugin-install
        // flag are all things a non-admin must not be able to change for
        // everyone.
        $r->addRoute('GET', self::ROUTE_ADMIN_SETTINGS, [GlobalSettingsController::class, 'index'], $adminOnly);
        $r->addRoute('PATCH', self::ROUTE_ADMIN_SETTINGS, [GlobalSettingsController::class, 'update'], $adminOnly);
        $r->addRoute('DELETE', self::ROUTE_ADMIN_SETTINGS_ITEM, [GlobalSettingsController::class, 'reset'], $adminOnly);

        $r->addRoute('GET', '/api/v1/mail-config', [MailConfigController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('PUT', '/api/v1/mail-config', [MailConfigController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('POST', '/api/v1/mail-config/test', [MailConfigController::class, 'test'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('GET', '/api/v1/mail-templates', [MailTemplateController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('POST', '/api/v1/mail-templates', [MailTemplateController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('GET', '/api/v1/mail-templates/{name}/preview', [MailTemplateController::class, 'preview'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_MAIL_TEMPLATES_ID, [MailTemplateController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_MAIL_TEMPLATES_ID, [MailTemplateController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_MAIL_TEMPLATES_ID, [MailTemplateController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class, AdminMiddleware::class]);
    }

    private static function registerPromptTemplateRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/agents/{id}/templates', [PromptTemplateController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/agents/{id}/templates', [PromptTemplateController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_AGENTS_TEMPLATES_TEMPLATE_ID, [PromptTemplateController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_AGENTS_TEMPLATES_TEMPLATE_ID, [PromptTemplateController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_AGENTS_TEMPLATES_TEMPLATE_ID, [PromptTemplateController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }

    private static function registerScheduledRunRoutes(RouteCollectorInterface $r): void
    {
        $r->addRoute('GET', '/api/v1/agents/{id}/scheduled-runs', [ScheduledRunController::class, 'index'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/agents/{id}/scheduled-runs', [ScheduledRunController::class, 'store'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('GET', self::ROUTE_AGENTS_SCHEDULED_RUNS_RUN_ID, [ScheduledRunController::class, 'show'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('PUT', self::ROUTE_AGENTS_SCHEDULED_RUNS_RUN_ID, [ScheduledRunController::class, 'update'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('DELETE', self::ROUTE_AGENTS_SCHEDULED_RUNS_RUN_ID, [ScheduledRunController::class, 'destroy'], [AuthMiddleware::class, CsrfMiddleware::class]);
        $r->addRoute('POST', '/api/v1/agents/{id}/scheduled-runs/{runId}/trigger', [ScheduledRunController::class, 'trigger'], [AuthMiddleware::class, CsrfMiddleware::class]);
    }
}
