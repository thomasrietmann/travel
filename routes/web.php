<?php

use App\Http\Controllers\Admin\DashboardController as AdminDashboardController;
use App\Http\Controllers\Admin\MailImportController;
use App\Http\Controllers\Admin\UserController as AdminUserController;
use App\Http\Controllers\BookingController;
use App\Http\Controllers\BookingFlightImportController;
use App\Http\Controllers\BookingImportController;
use App\Http\Controllers\CountdownController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\DocumentOverviewController;
use App\Http\Controllers\DriveSuggestionController;
use App\Http\Controllers\EmailVerificationController;
use App\Http\Controllers\ItineraryStopController;
use App\Http\Controllers\MeasureDriveController;
use App\Http\Controllers\OpenTasksController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\TaskController;
use App\Http\Controllers\TripController;
use App\Http\Controllers\TripPlannerController;
use App\Http\Controllers\TripShareController;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => auth()->check()
    ? redirect()->route(auth()->user()->is_admin ? 'admin.dashboard' : 'dashboard')
    : redirect()->route('login'));
Route::get('/shared/countdown/{token}', [CountdownController::class, 'public'])->name('countdown.public');

Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('/', AdminDashboardController::class)->name('dashboard');
    Route::get('/users/{user}', [AdminUserController::class, 'show'])->name('users.show');
    Route::get('/mail-import', [MailImportController::class, 'index'])->name('mail-import.index');
    Route::post('/mail-import', [MailImportController::class, 'store'])->middleware('throttle:ai-import')->name('mail-import.store');
    Route::post('/mail-import/{mail}/retry', [MailImportController::class, 'retry'])->whereNumber('mail')->middleware('throttle:writes')->name('mail-import.retry');
});

Route::middleware(['auth', 'not_admin', 'throttle:writes'])->group(function () {
    Route::get('/imports', [BookingImportController::class, 'index'])->name('imports.index');
    Route::get('/imports/{import}', [BookingImportController::class, 'show'])->whereNumber('import')->name('imports.show');
    Route::get('/imports/{import}/files/{file}', [BookingImportController::class, 'file'])->whereNumber(['import', 'file'])->name('imports.file');
    Route::post('/imports/{import}/confirm', [BookingImportController::class, 'confirm'])->name('imports.confirm');
    Route::post('/imports/{import}/retry', [BookingImportController::class, 'retry'])->middleware('throttle:ai-import')->name('imports.retry');
    Route::delete('/imports/{import}', [BookingImportController::class, 'discard'])->name('imports.discard');
    Route::post('/import-mail/{mail}/retry', [BookingImportController::class, 'retryMail'])->middleware('throttle:ai-import')->name('imports.mail.retry');
    Route::get('/dashboard', DashboardController::class)->name('dashboard');
    Route::get('/tasks', OpenTasksController::class)->name('tasks.index');
    Route::get('/documents', DocumentOverviewController::class)->name('documents.index');
    Route::get('/countdown', CountdownController::class)->name('countdown.index');
    Route::post('/settings/countdown/preview', [CountdownController::class, 'preview'])->name('settings.countdown.preview');
    Route::put('/settings/countdown', [SettingsController::class, 'saveCountdown'])->name('settings.countdown.save');
    Route::post('/settings/countdown', [SettingsController::class, 'rotateCountdown'])->name('settings.countdown.rotate');
    Route::delete('/settings/countdown', [SettingsController::class, 'revokeCountdown'])->name('settings.countdown.revoke');
    Route::post('/email/verification-notification', [EmailVerificationController::class, 'send'])->middleware('throttle:verification')->name('verification.send');
    Route::get('/verify-email/{id}/{hash}', [EmailVerificationController::class, 'verify'])->middleware(['signed', 'throttle:verification'])->name('verification.verify');
    Route::post('/settings/email-aliases/{alias}/send', [EmailVerificationController::class, 'sendAlias'])->middleware('throttle:verification')->name('settings.email-aliases.send');
    Route::get('/settings/email-aliases/{alias}/verify/{hash}', [EmailVerificationController::class, 'verifyAlias'])->middleware(['signed', 'throttle:verification'])->name('settings.email-aliases.verify');
    Route::get('/settings', [SettingsController::class, 'index'])->name('settings.index');
    Route::post('/settings/email-aliases', [SettingsController::class, 'storeEmailAlias'])->name('settings.email-aliases.store');
    Route::delete('/settings/email-aliases/{alias}', [SettingsController::class, 'destroyEmailAlias'])->name('settings.email-aliases.destroy');
    Route::post('/settings/birthdays', [SettingsController::class, 'storeBirthday'])->name('settings.birthdays.store');
    Route::delete('/settings/birthdays/{birthday}', [SettingsController::class, 'destroyBirthday'])->name('settings.birthdays.destroy');

    Route::resource('trips', TripController::class);
    Route::get('/trips/{trip}/planner', [TripController::class, 'show'])->name('trips.planner.show');
    Route::post('/trips/{trip}/planner/topic', [TripPlannerController::class, 'topic'])->name('trips.planner.topic');
    Route::post('/trips/{trip}/planner', [TripPlannerController::class, 'generate'])->middleware('throttle:ai-import')->name('trips.planner.generate');
    Route::post('/trips/{trip}/planner/suggestions/{index}', [TripPlannerController::class, 'apply'])->whereNumber('index')->name('trips.planner.apply');
    Route::resource('trips.stops', ItineraryStopController::class)->scoped()->except(['index', 'show']);
    Route::post('/trips/{trip}/drive-suggestions/{day}/{key}', DriveSuggestionController::class)
        ->where(['day' => '[0-9]{4}-[0-9]{2}-[0-9]{2}', 'key' => '[a-f0-9]{16}'])->name('trips.drive-suggestions.store');
    Route::post('/trips/{trip}/stops/{stop}/measure', MeasureDriveController::class)->scopeBindings()->name('trips.stops.measure');
    Route::post('/trips/{trip}/shares', [TripShareController::class, 'store'])->name('trips.shares.store');
    Route::patch('/trips/{trip}/shares/{user}', [TripShareController::class, 'update'])->name('trips.shares.update');
    Route::delete('/trips/{trip}/shares/{user}', [TripShareController::class, 'destroy'])->name('trips.shares.destroy');
    Route::post('/trips/{trip}/bookings/import', [BookingImportController::class, 'store'])->middleware('throttle:ai-import')->name('trips.bookings.import');
    Route::post('/bookings/{booking}/flight-import', BookingFlightImportController::class)->middleware('throttle:ai-import')->name('bookings.flights.import');
    Route::resource('trips.bookings', BookingController::class)->shallow()->only(['create', 'store', 'edit', 'update', 'destroy']);
    Route::patch('/tasks/{task}/status', [TaskController::class, 'updateStatus'])->name('tasks.status');
    Route::resource('trips.tasks', TaskController::class)->shallow()->only(['create', 'store', 'edit', 'update', 'destroy']);
    Route::get('/documents/{document}/download', [DocumentController::class, 'download'])->name('documents.download');
    Route::resource('trips.documents', DocumentController::class)->shallow()->only(['create', 'store', 'edit', 'update', 'destroy']);
});
