<?php

use App\Http\Controllers\AccountDevicesController;
use App\Http\Controllers\Admin\AgentTeamConfigurationController;
use App\Http\Controllers\Admin\ApiKeyController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DesktopReleaseController;
use App\Http\Controllers\Admin\LocalModelTierController;
use App\Http\Controllers\Admin\ModelConfigurationController;
use App\Http\Controllers\Admin\PersonaSkillController;
use App\Http\Controllers\Admin\SystemOperationsController;
use App\Http\Controllers\Admin\UserManagementController;
use App\Http\Controllers\Admin\WorkflowController;
use App\Http\Controllers\DevicePairingController;
use App\Http\Controllers\GithubOAuthController;
use App\Http\Middleware\EnsureActiveUser;
use App\Livewire\Account\Workspace;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/dashboard');

Route::middleware(['auth:sanctum', config('jetstream.auth_session'), 'verified', EnsureActiveUser::class])->group(function () {
    Route::get('/account/devices', [AccountDevicesController::class, 'index'])->name('account.devices');
    Route::get('/account/workspace', Workspace::class)->name('account.workspace');
    Route::patch('/account/devices/{device}', [AccountDevicesController::class, 'update'])->name('account.devices.update');
    Route::get('/devices/pair/{id}', [DevicePairingController::class, 'show'])->whereUuid('id')->name('devices.pair.show');
    Route::post('/devices/pair/{id}', [DevicePairingController::class, 'approve'])->whereUuid('id')->name('devices.pair.approve');
    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');
    Route::post('/dashboard/api-keys', [ApiKeyController::class, 'storeApiKey'])->name('dashboard.api-keys.store');
    Route::post('/dashboard/api-keys/{apiKey}/toggle', [ApiKeyController::class, 'toggleApiKey'])->name('dashboard.api-keys.toggle');
    Route::get('/github/redirect', [GithubOAuthController::class, 'redirect'])->name('github.redirect');
    Route::get('/github/callback', [GithubOAuthController::class, 'callback'])->name('github.callback');

    Route::middleware('role:admin')->group(function () {
        Route::get('/admin/users', [UserManagementController::class, 'index'])->name('admin.users.index');
        Route::get('/admin/users/{user}', [UserManagementController::class, 'show'])->whereNumber('user')->name('admin.users.show');
        Route::get('/admin/local-model-tiers', [LocalModelTierController::class, 'index'])->name('admin.local-models');
        Route::post('/admin/local-model-tiers/laptop', [LocalModelTierController::class, 'laptop'])->name('admin.local-models.laptop');
        Route::put('/admin/local-model-tiers', [LocalModelTierController::class, 'update'])->name('admin.local-models.update');
        Route::get('/admin/desktop-releases', [DesktopReleaseController::class, 'index'])->name('admin.desktop-releases');
        Route::post('/admin/desktop-releases/{desktopRelease}/publish', [DesktopReleaseController::class, 'publish'])->whereNumber('desktopRelease')->name('admin.desktop-releases.publish');
        Route::patch('/admin/desktop-releases/{desktopRelease}', [DesktopReleaseController::class, 'update'])->whereNumber('desktopRelease')->name('admin.desktop-releases.update');
        Route::post('/admin/desktop-releases/{desktopRelease}/withdraw', [DesktopReleaseController::class, 'withdraw'])->whereNumber('desktopRelease')->name('admin.desktop-releases.withdraw');
        Route::post('/dashboard/users', [UserManagementController::class, 'store'])->name('dashboard.users.store');
        Route::patch('/dashboard/users/{user}', [UserManagementController::class, 'update'])->name('dashboard.users.update');
        Route::get('/admin/{page}', [DashboardController::class, 'page'])->name('admin.page');
        Route::post('/dashboard/provider-credentials', [ModelConfigurationController::class, 'storeProviderCredential'])->name('dashboard.provider-credentials.store');
        Route::post('/dashboard/provider-credentials/{providerCredential}/toggle', [ModelConfigurationController::class, 'toggleProviderCredential'])->name('dashboard.provider-credentials.toggle');
        Route::post('/dashboard/claude-settings', [ModelConfigurationController::class, 'updateClaudeSettings'])->name('dashboard.claude-settings.update');
        Route::post('/dashboard/model-profiles/{modelProfile}/composer-visibility', [ModelConfigurationController::class, 'toggleComposerVisibility'])->name('dashboard.model-profiles.composer-visibility');
        Route::post('/dashboard/model-profiles', [ModelConfigurationController::class, 'storeModelProfile'])->name('dashboard.model-profiles.store');
        Route::post('/dashboard/model-profiles/{modelProfile}/toggle', [ModelConfigurationController::class, 'toggleModelProfile'])->name('dashboard.model-profiles.toggle');
        Route::put('/dashboard/model-profiles/{modelProfile}', [ModelConfigurationController::class, 'updateModelProfile'])->name('dashboard.model-profiles.update');
        Route::delete('/dashboard/model-profiles/{modelProfile}', [ModelConfigurationController::class, 'destroyModelProfile'])->name('dashboard.model-profiles.destroy');
        Route::post('/dashboard/model-use-cases', [ModelConfigurationController::class, 'storeModelUseCase'])->name('dashboard.model-use-cases.store');
        Route::post('/dashboard/model-use-case-entries', [ModelConfigurationController::class, 'storeModelUseCaseEntry'])->name('dashboard.model-use-case-entries.store');
        Route::post('/dashboard/model-use-case-entries/reorder', [ModelConfigurationController::class, 'reorderModelUseCaseEntries'])->name('dashboard.model-use-case-entries.reorder');
        Route::post('/dashboard/model-use-case-entries/{modelUseCaseEntry}/toggle', [ModelConfigurationController::class, 'toggleModelUseCaseEntry'])->name('dashboard.model-use-case-entries.toggle');
        Route::delete('/dashboard/model-use-case-entries/{modelUseCaseEntry}', [ModelConfigurationController::class, 'destroyModelUseCaseEntry'])->name('dashboard.model-use-case-entries.destroy');
        Route::post('/dashboard/model-profiles/reorder', [ModelConfigurationController::class, 'reorderModelProfiles'])->name('dashboard.model-profiles.reorder');
        Route::post('/dashboard/provider-prices', [ModelConfigurationController::class, 'storeProviderPrice'])->name('dashboard.provider-prices.store');
        Route::post('/dashboard/prompt-templates', [ModelConfigurationController::class, 'storePromptTemplate'])->name('dashboard.prompt-templates.store');
        Route::post('/dashboard/context-strategies', [ModelConfigurationController::class, 'storeContextStrategy'])->name('dashboard.context-strategies.store');
        Route::post('/dashboard/network-policies', [ModelConfigurationController::class, 'storeNetworkPolicy'])->name('dashboard.network-policies.store');
        Route::post('/dashboard/llm-experiments', [ModelConfigurationController::class, 'storeLlmExperiment'])->name('dashboard.llm-experiments.store');
        Route::post('/dashboard/agent-profiles', [ModelConfigurationController::class, 'storeAgentProfile'])->name('dashboard.agent-profiles.store');
        Route::post('/dashboard/agent-teams/research', [AgentTeamConfigurationController::class, 'research'])->name('dashboard.agent-teams.research');
        Route::post('/dashboard/agent-teams/prepare', [AgentTeamConfigurationController::class, 'prepare'])->name('dashboard.agent-teams.prepare');
        Route::put('/dashboard/agent-teams', [AgentTeamConfigurationController::class, 'update'])->name('dashboard.agent-teams.update');

        Route::post('/dashboard/personas', [PersonaSkillController::class, 'storePersona'])->name('dashboard.personas.store');
        Route::patch('/dashboard/personas/{persona}', [PersonaSkillController::class, 'updatePersona'])->name('dashboard.personas.update');
        Route::post('/dashboard/assistant-defaults', [PersonaSkillController::class, 'prepareDefaults'])->name('dashboard.assistant-defaults.store');
        Route::post('/dashboard/personas/{persona}/activate', [PersonaSkillController::class, 'activatePersona'])->name('dashboard.personas.activate');
        Route::post('/dashboard/personas/deactivate', [PersonaSkillController::class, 'deactivatePersonas'])->name('dashboard.personas.deactivate');
        Route::post('/dashboard/skills', [PersonaSkillController::class, 'storeSkill'])->name('dashboard.skills.store');
        Route::patch('/dashboard/skills/{skill}', [PersonaSkillController::class, 'updateSkill'])->name('dashboard.skills.update');
        Route::post('/dashboard/skills/{skill}/toggle', [PersonaSkillController::class, 'toggleSkill'])->name('dashboard.skills.toggle');
        Route::post('/dashboard/skills/{skill}/run', [PersonaSkillController::class, 'runSkill'])->name('dashboard.skills.run');
        Route::delete('/dashboard/skills/{skill}', [PersonaSkillController::class, 'deleteSkill'])->name('dashboard.skills.destroy');
        Route::post('/dashboard/model-use-cases/{modelUseCase}/review', [PersonaSkillController::class, 'updateUseCaseReview'])->name('dashboard.model-use-cases.review');

        Route::get('/dashboard/telemetry/export', [SystemOperationsController::class, 'exportTelemetry'])->name('dashboard.telemetry.export');
        Route::post('/dashboard/devices/{device}/debug', [SystemOperationsController::class, 'requestDeviceDebug'])->name('dashboard.devices.debug.request');
        Route::get('/dashboard/device-debug/export', [SystemOperationsController::class, 'exportDeviceDebug'])->name('dashboard.devices.debug.export');
        Route::get('/dashboard/device-debug/{debugRequest}/download', [SystemOperationsController::class, 'downloadDeviceDebug'])->name('dashboard.devices.debug.download');
        Route::post('/dashboard/settings', [SystemOperationsController::class, 'storeSettings'])->name('dashboard.settings.store');
        Route::put('/dashboard/internal-model-profiles', [SystemOperationsController::class, 'storeInternalModelProfiles'])->name('dashboard.internal-model-profiles.update');

        Route::post('/dashboard/workflows', [WorkflowController::class, 'storeWorkflow'])->name('dashboard.workflows.store');
        Route::post('/dashboard/workflows/import', [WorkflowController::class, 'importWorkflow'])->name('dashboard.workflows.import');
        Route::post('/dashboard/workflows/template', [WorkflowController::class, 'createWorkflowFromTemplate'])->name('dashboard.workflows.template');
        Route::post('/dashboard/workflows/plan', [WorkflowController::class, 'planWorkflow'])->name('dashboard.workflows.plan');
        Route::post('/dashboard/workflows/{workflowDefinition}/start', [WorkflowController::class, 'startWorkflow'])->name('dashboard.workflows.start');
        Route::get('/dashboard/workflows/{workflowDefinition}/export', [WorkflowController::class, 'exportWorkflow'])->name('dashboard.workflows.export');
        Route::delete('/dashboard/workflows/{workflowDefinition}', [WorkflowController::class, 'deleteWorkflow'])->name('dashboard.workflows.destroy');
        require __DIR__.'/workflow-editor-web.php';
        Route::post('/dashboard/workflows/{workflowDefinition}/duplicate', [WorkflowController::class, 'duplicateWorkflow'])->name('dashboard.workflows.duplicate');
        Route::post('/dashboard/workflows/{workflowDefinition}/toggle', [WorkflowController::class, 'toggleWorkflow'])->name('dashboard.workflows.toggle');
        Route::post('/dashboard/workflows/{workflowDefinition}/lock', [WorkflowController::class, 'toggleWorkflowLock'])->name('dashboard.workflows.lock');
        Route::get('/dashboard/workflow-runs/{workflowRun}/status', [WorkflowController::class, 'workflowRunStatus'])->name('dashboard.workflow-runs.status');
        Route::post('/dashboard/workflow-runs/{workflowRun}/cancel', [WorkflowController::class, 'cancelWorkflowRun'])->name('dashboard.workflow-runs.cancel');
        Route::post('/dashboard/workflow-steps/{workflowStep}/approve', [WorkflowController::class, 'approveWorkflowStep'])->name('dashboard.workflow-steps.approve');
    });
});
