<?php

use Heptapod\Enums\Capability;
use Heptapod\Http\Controllers\RunsController;
use Heptapod\Http\Controllers\Settings\BackupController;
use Heptapod\Http\Controllers\Settings\SystemDatabaseController;
use Heptapod\Http\Controllers\Settings\SystemHealthController;
use Heptapod\Http\Controllers\Settings\UpdateStatusController;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

Route::middleware(['auth', 'verified'])->group(function (): void {
    // System opens on System health; a Member, who cannot see it, lands on Runs (SystemHealthController::edit).
    Route::get('system', [SystemHealthController::class, 'edit'])->name('system.health');
    Route::get('system/runs', RunsController::class)->name('system.runs.index');

    Route::middleware('can:'.Capability::Manage->value)->group(function (): void {
        Route::get('system/data', SystemHealthController::class)->name('system.health.data');
        Route::get('system/database', SystemDatabaseController::class)->name('system.database');
        Route::get('system/updates', [UpdateStatusController::class, 'edit'])->name('system.updates.edit');
        Route::get('system/updates/data', [UpdateStatusController::class, 'show'])->name('system.updates.status');
    });

    Route::middleware('can:'.Capability::ManageInstance->value)->group(function (): void {
        Route::patch('system/updates', [UpdateStatusController::class, 'update'])->name('system.updates.update');
        Route::get('system/backups/data', [BackupController::class, 'index'])->name('system.backups.data');
        Route::post('system/backups', [BackupController::class, 'store'])->middleware('throttle:backup-now')->name('system.backups.store');
    });
});

/*
 * The old addresses of the System pages, from sent mails, bookmarks and open tabs: a permanent redirect to the same place
 * under /system with the query kept. Reads get 301; writes get 308, so the browser repeats the same method and body
 * (with its session cookie, CSRF token and Inertia headers, all same-origin) at the new address. Before auth, so a
 * signed-out visit lands on the new address after login.
 */
foreach ([
    'settings/system' => 'system',
    'settings/updates' => 'system/updates',
    'settings/backups' => 'system/backups',
    'runs' => 'system/runs',
] as $old => $new) {
    Route::any($old.'/{rest?}', static function (Request $request) use ($old, $new): RedirectResponse {
        $query = $request->getQueryString();

        return redirect($new.Str::after($request->path(), $old).($query === null ? '' : '?'.$query), $request->isMethodSafe() ? 301 : 308);
    })->where('rest', '.*');
}
