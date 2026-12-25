<?php

use Heptapod\Enums\Capability;
use Heptapod\Http\Controllers\Notifications\DismissNotificationMigrationReportController;
use Heptapod\Http\Controllers\Notifications\OwnNotificationSettingsController;
use Heptapod\Http\Controllers\Notifications\TeamNotificationSettingsController;
use Heptapod\Http\Controllers\Settings\AiAppsController;
use Heptapod\Http\Controllers\Settings\AlertsController;
use Heptapod\Http\Controllers\Settings\ApiTokensController;
use Heptapod\Http\Controllers\Settings\CanaryMailSecretController;
use Heptapod\Http\Controllers\Settings\EmailController;
use Heptapod\Http\Controllers\Settings\EmailLogoController;
use Heptapod\Http\Controllers\Settings\EmailPreviewController;
use Heptapod\Http\Controllers\Settings\ImportOhDearController;
use Heptapod\Http\Controllers\Settings\InstanceController;
use Heptapod\Http\Controllers\Settings\InvitationResendController;
use Heptapod\Http\Controllers\Settings\InvitationRevokeController;
use Heptapod\Http\Controllers\Settings\MembersController;
use Heptapod\Http\Controllers\Settings\PlanOhDearImportController;
use Heptapod\Http\Controllers\Settings\ProfileController;
use Heptapod\Http\Controllers\Settings\RetryOhDearImportController;
use Heptapod\Http\Controllers\Settings\SecurityController;
use Heptapod\Http\Controllers\Settings\StartOhDearImportController;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth'])->group(function (): void {
    Route::redirect('settings', '/settings/profile');

    Route::get('settings/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('settings/profile', [ProfileController::class, 'update'])->name('profile.update');
});

Route::middleware(['auth', 'verified'])->group(function (): void {
    Route::delete('settings/profile', [ProfileController::class, 'destroy'])
        ->middleware('throttle:profile-delete')
        ->name('profile.destroy');

    Route::get('settings/security', [SecurityController::class, 'edit'])
        ->middleware(RequirePassword::class)
        ->name('security.edit');

    Route::put('settings/password', [SecurityController::class, 'update'])
        ->middleware('throttle:6,1')
        ->name('user-password.update');

    Route::get('settings/appearance', fn (): RedirectResponse => to_route('profile.edit', status: 301));
    Route::get('settings/api-tokens', [ApiTokensController::class, 'edit'])->name('settings.api-tokens.edit');
    Route::get('settings/api-tokens/data', [ApiTokensController::class, 'index'])->name('settings.api-tokens.data');
    Route::post('settings/api-tokens', [ApiTokensController::class, 'store'])->name('settings.api-tokens.store');
    Route::delete('settings/api-tokens/{token}', [ApiTokensController::class, 'destroy'])->whereNumber('token')->name('settings.api-tokens.destroy');
    Route::get('settings/ai-apps', [AiAppsController::class, 'edit'])->name('settings.ai-apps.edit');
    Route::delete('settings/ai-apps/{connection}', [AiAppsController::class, 'destroy'])->whereNumber('connection')->name('settings.ai-apps.end');
    Route::get('settings/alerts', [AlertsController::class, 'edit'])->name('settings.alerts.edit');
    Route::get('settings/notifications/data', [OwnNotificationSettingsController::class, 'show'])->name('settings.notifications.data');

    Route::middleware('can:'.Capability::Manage->value)->group(function (): void {
        Route::get('settings/members', [MembersController::class, 'edit'])->name('settings.members.index');
        Route::get('settings/members/data', [MembersController::class, 'index'])->name('settings.members.data');
        Route::post('settings/members/invitations', [MembersController::class, 'store'])->name('settings.members.invite');
        Route::post('settings/members/invitations/{invitation}/resend', InvitationResendController::class)
            ->whereNumber('invitation')
            ->middleware('throttle:invitation-resend')
            ->name('settings.members.resend');
        Route::delete('settings/members/invitations/{invitation}', InvitationRevokeController::class)->whereNumber('invitation')->name('settings.members.revoke');
        Route::patch('settings/members/{member}', [MembersController::class, 'update'])->whereNumber('member')->name('settings.members.update');
        Route::delete('settings/members/{member}', [MembersController::class, 'destroy'])->whereNumber('member')->name('settings.members.remove');
        Route::get('settings/import/ohdear', [ImportOhDearController::class, 'edit'])->name('settings.import.ohdear.edit');
        Route::post('settings/import/ohdear/plan', PlanOhDearImportController::class)->middleware('throttle:6,1')->name('settings.import.ohdear.plan');
        Route::post('settings/import/ohdear/runs/{run}/start', StartOhDearImportController::class)->whereUuid('run')->middleware('throttle:6,1')->name('settings.import.ohdear.runs.start');
        Route::get('settings/import/ohdear/runs/{run}', [ImportOhDearController::class, 'show'])->whereUuid('run')->name('settings.import.ohdear.runs.show');
        Route::post('settings/import/ohdear/runs/{run}/retry', RetryOhDearImportController::class)->whereUuid('run')->middleware('throttle:6,1')->name('settings.import.ohdear.runs.retry');
        Route::put('settings/alerts', [AlertsController::class, 'update'])->name('settings.alerts.update');
        Route::get('settings/notifications/team/data', [TeamNotificationSettingsController::class, 'show'])->name('settings.notifications.team.data');
    });

    Route::middleware('can:'.Capability::ManageInstance->value)->group(function (): void {
        Route::get('settings/instance', [InstanceController::class, 'edit'])->name('settings.instance.edit');
        Route::get('settings/instance/data', [InstanceController::class, 'show'])->name('settings.instance.data');
        Route::patch('settings/instance', [InstanceController::class, 'update'])->name('settings.instance.update');
        Route::patch('settings/ai-apps', [AiAppsController::class, 'update'])->name('settings.ai-apps.update');
        Route::post('settings/canary-mail/secret', CanaryMailSecretController::class)->name('settings.canary-mail.secret');
        Route::get('settings/email', [EmailController::class, 'edit'])->name('settings.email.edit');
        Route::patch('settings/email', [EmailController::class, 'update'])->name('settings.email.update');
        Route::get('settings/email/preview', EmailPreviewController::class)->name('settings.email.preview');
        Route::get('settings/email/logo/{variant}/{file}', EmailLogoController::class)->whereIn('variant', ['light', 'dark'])
            ->where('file', '[a-f0-9]{64}\\.(png|jpg)')->name('settings.email.logo');
        Route::delete('settings/notifications/team/migration-report', DismissNotificationMigrationReportController::class)->name('settings.notifications.team.migration-report.dismiss');
    });
});

/*
 * The old addresses of My notifications and the team's Notifications, from sent mails and bookmarks: a permanent redirect
 * to their section of Settings › Alerts with the query kept, so `?channel=7` still opens that channel's sheet. Exact paths
 * only (their …/data and …/migration-report stay); before auth, so a signed-out visit lands on the page after login.
 */
foreach (['settings/notifications' => 'you', 'settings/notifications/team' => 'team'] as $old => $section) {
    Route::get($old, static function (Request $request) use ($section): RedirectResponse {
        $query = $request->getQueryString();

        return redirect(route('settings.alerts.edit').($query === null ? '' : '?'.$query).'#'.$section, 301);
    });
}

Route::get('.well-known/passkey-endpoints', fn () => response()->json([
    'enroll' => route('security.edit'),
    'manage' => route('security.edit'),
]))->name('well-known.passkeys');
