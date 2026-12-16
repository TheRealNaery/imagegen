<?php

use App\Http\Controllers\Admin\ReportController;
use App\Http\Controllers\CreditController;
use App\Http\Controllers\GenerationController;
use App\Http\Controllers\ReferenceUploadController;
use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

// Signed-in with a confirmed email. Until the link in the sign-up email is opened, pages
// send the person to "check your email" (and JSON requests get 403); Profile stays open
// in routes/settings.php, so a mistyped address can be fixed.
// Each rate limit is named: without a name, every throttled route shares one count per
// user, and estimating while typing would use up Generate.
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [GenerationController::class, 'index'])->name('dashboard');
    Route::post('generations', [GenerationController::class, 'store'])
        ->middleware('throttle:20,1,generations')
        ->name('generations.store');
    Route::post('generations/estimate', [GenerationController::class, 'estimate'])
        ->middleware('throttle:120,1,estimates')
        ->name('generations.estimate');
    Route::post('references', [ReferenceUploadController::class, 'store'])
        ->middleware('throttle:20,1,reference-uploads')
        ->name('references.store');

    Route::get('credits', [CreditController::class, 'index'])->name('credits.index');
    Route::post('credits', [CreditController::class, 'store'])
        ->middleware('throttle:10,1,credits')
        ->name('credits.store');

    Route::get('admin/report', ReportController::class)
        ->middleware('can:view-admin-report')
        ->name('admin.report');
});

// An uploaded reference image. No sign-in: anyone holding the signed link may open it,
// as a provider fetching references would. The signature is the access check, and it
// runs before the image is read: the id is a plain parameter, not a bound model.
Route::get('references/{ulid}', [ReferenceUploadController::class, 'show'])
    ->whereUlid('ulid')
    ->middleware(['signed', 'throttle:60,1,reference-images'])
    ->name('references.show');

require __DIR__.'/settings.php';

// Unknown addresses go through the web middleware too, so the 404 page knows who is
// signed in and shows the app around it. Laravel matches fallback routes last.
Route::fallback(fn () => abort(404));
