<?php

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\EmployeeProfileController;
use App\Http\Controllers\LeaveController;
use App\Http\Controllers\LeaveLedgerController;
use App\Http\Controllers\SignatureController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\EmployeeController;
use App\Http\Controllers\Admin\AuditController;
use App\Http\Controllers\Admin\BalanceController;
use App\Http\Controllers\Admin\HolidayController;
use App\Http\Controllers\LdController;
use App\Http\Controllers\LdReportController;
use App\Http\Controllers\IpcrController;
use App\Http\Controllers\IwotController;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

/*
 | One-time database setup for shell-less hosting. Set SETUP_TOKEN in .env,
 | visit /setup/<token> once to build tables + seed, then blank SETUP_TOKEN.
 | Idempotent (safe to re-run); returns plain-text output.
 */
Route::get('/setup/{token}', function (string $token) {
    $expected = (string) config('app.setup_token');
    abort_unless($expected !== '' && hash_equals($expected, $token), 404);

    // Each step reports its own failure in plain text, so a problem on the
    // shell-less host shows here instead of as a bare "500 Server Error".
    // (Only someone holding the token ever sees this page.)
    $run = function (string $command): array {
        try {
            Artisan::call($command, ['--force' => true]);

            return [true, Artisan::output()];
        } catch (\Throwable $e) {
            return [false, Artisan::output()."\nFAILED: ".get_class($e).': '.$e->getMessage().
                "\n  at ".$e->getFile().':'.$e->getLine()];
        }
    };

    [$ok, $out] = $run('migrate');
    $body = "== migrate ==\n{$out}\n";
    if ($ok) {
        [$ok, $out] = $run('db:seed');
        $body .= "== db:seed ==\n{$out}\n";
    }
    $body .= $ok
        ? 'DONE. Now remove SETUP_TOKEN from .env (set it blank) to disable this page.'
        : 'NOT DONE: fix the error above, then open this page again (it is safe to re-run).';

    return response($body, $ok ? 200 : 500)->header('Content-Type', 'text/plain');
});

Route::get('/', function () {
    // Signed-in users go straight to the app; guests go to the login page.
    return auth()->check()
        ? redirect()->route('dashboard')
        : redirect()->route('login');
});

Route::get('/dashboard', [DashboardController::class, 'index'])
    ->middleware('auth')->name('dashboard');

Route::middleware('auth')->group(function () {
    // Admins may preview the app as a plain employee and switch back.
    Route::post('/view-mode', function () {
        \App\Support\ViewMode::toggle();

        return redirect()->route('dashboard');
    })->name('view-mode.toggle');

    // Dashboard status trackers (admin-only).
    Route::get('/dashboard/employee/{employee}', [DashboardController::class, 'showEmployee'])
        ->name('dashboard.employee');
    // The printable CSC-style VL/SL leave card.
    Route::get('/dashboard/employee/{employee}/ledger', [LeaveLedgerController::class, 'print'])
        ->middleware('admin')->name('dashboard.ledger');
    Route::patch('/dashboard/ipcr/{employee}', [DashboardController::class, 'toggleIpcr'])
        ->middleware('admin')->name('dashboard.ipcr');
    Route::post('/dashboard/ld/{employee}', [DashboardController::class, 'storeLd'])
        ->middleware('admin')->name('dashboard.ld');
    Route::post('/dashboard/credit/{employee}', [DashboardController::class, 'adjustCredit'])
        ->middleware('admin')->name('dashboard.credit');
    // Leaves taken on paper / before go-live, keyed in by an admin.
    Route::post('/dashboard/leave/{employee}', [DashboardController::class, 'recordLeave'])
        ->middleware('admin')->name('dashboard.record-leave');

    // Breeze account settings (email / password)
    Route::get('/profile', [ProfileController::class, 'edit'])->name('profile.edit');
    Route::patch('/profile', [ProfileController::class, 'update'])->name('profile.update');
    Route::delete('/profile', [ProfileController::class, 'destroy'])->name('profile.destroy');

    // Your profile picture (the dashboard's welcome circle).
    Route::post('/photo', [\App\Http\Controllers\ProfilePhotoController::class, 'store'])->name('photo.store');
    Route::delete('/photo', [\App\Http\Controllers\ProfilePhotoController::class, 'destroy'])->name('photo.destroy');
    Route::get('/photo/{user}', [\App\Http\Controllers\ProfilePhotoController::class, 'show'])->name('photo.show');

    // E-signatures — your own, or anyone's if you are an admin.
    Route::post('/signature/{user}', [SignatureController::class, 'store'])->name('signature.store');
    Route::delete('/signature/{user}', [SignatureController::class, 'destroy'])->name('signature.destroy');
    Route::get('/signature/{user}', [SignatureController::class, 'show'])->name('signature.show');

    // Employee self-service profile (HR record) — employee-only; an admin
    // edits records under Admin → Employees, and switches to employee mode to
    // reach their own.
    Route::middleware('employee')->group(function () {
        Route::get('/my-profile', [EmployeeProfileController::class, 'edit'])->name('my-profile.edit');
        Route::patch('/my-profile', [EmployeeProfileController::class, 'update'])->name('my-profile.update');
    });

    // Leave — CS Form No. 6
    Route::get('/leave', [LeaveController::class, 'index'])->name('leave.index');
    Route::get('/leave/requests', [LeaveController::class, 'requests'])->name('leave.requests');
    // Filing is employee-only: an admin switches to employee mode to file.
    Route::get('/leave/create', [LeaveController::class, 'create'])
        ->middleware('employee')->name('leave.create');
    Route::post('/leave', [LeaveController::class, 'store'])
        ->middleware('employee')->name('leave.store');
    Route::get('/leave/{application}', [LeaveController::class, 'show'])->name('leave.show');
    // The applicant revises their own pending application.
    Route::patch('/leave/{application}', [LeaveController::class, 'update'])->name('leave.update');
    Route::get('/leave/{application}/print', [LeaveController::class, 'print'])->name('leave.print');
    Route::patch('/leave/{application}/save', [LeaveController::class, 'saveDraft'])->name('leave.save');
    Route::post('/leave/{application}/decide', [LeaveController::class, 'decide'])->name('leave.decide');
    // Any of the three signature blocks (7.A, 7.B, 7.C/7.D), typed in.
    Route::patch('/leave/{application}/signatory', [LeaveController::class, 'setSignatory'])->name('leave.signatory');
    Route::post('/leave/{application}/cancel', [LeaveController::class, 'cancel'])->name('leave.cancel');

    // The wet-signed CS Form 6, uploaded by the applicant after approval.
    Route::post('/leave/{application}/signed-form', [LeaveController::class, 'storeSignedForm'])->name('leave.signed-form.store');
    Route::get('/leave/{application}/signed-form', [LeaveController::class, 'signedForm'])->name('leave.signed-form');

    // A signature image uploaded straight from the printed form, per block
    // (applicant / certifier / recommender / approver) — printed over the name.
    Route::post('/leave/{application}/signature/{slot}', [LeaveController::class, 'storeBlockSignature'])->name('leave.block-signature.store');
    Route::delete('/leave/{application}/signature/{slot}', [LeaveController::class, 'destroyBlockSignature'])->name('leave.block-signature.destroy');
    // Drag the corner of a signature on the printed form to resize it.
    Route::patch('/leave/{application}/signature/{slot}/size', [LeaveController::class, 'resizeBlockSignature'])->name('leave.block-signature.size');
    Route::get('/leave/{application}/signature/{slot}', [LeaveController::class, 'blockSignature'])->name('leave.block-signature');

    // L&D — employee submits with photo proof; admin approves; files are
    // private and served only to the owner and admins.
    Route::get('/ld', [LdController::class, 'index'])
        ->middleware('admin')->name('ld.index');
    // The employee's own L&D page — their trainings and the form to file one.
    Route::get('/my-ld', [LdController::class, 'mine'])
        ->middleware('employee')->name('ld.mine');
    // The L&D accomplishment report — Tables 1–5 and the monitoring sheet,
    // hand-editable and downloadable as Excel.
    Route::middleware('admin')->group(function () {
        Route::get('/ld/reports', [LdReportController::class, 'index'])->name('ld.reports');
        // An admin records a training/course for several people, approved.
        Route::post('/ld/record', [LdController::class, 'storeFor'])->name('ld.record');
        Route::get('/ld/reports/export', [LdReportController::class, 'export'])->name('ld.reports.export');
        Route::post('/ld/reports/cell', [LdReportController::class, 'cell'])->name('ld.reports.cell');
        Route::delete('/ld/reports/cell', [LdReportController::class, 'reset'])->name('ld.reports.reset');
    });
    Route::post('/ld', [LdController::class, 'store'])->name('ld.store');
    // The employee corrects or drops one of their own; either way it goes
    // back to the approver.
    Route::post('/ld/{entry}', [LdController::class, 'update'])->name('ld.update');
    Route::delete('/ld/{entry}', [LdController::class, 'destroy'])->name('ld.destroy');
    Route::patch('/ld/{entry}/decide', [LdController::class, 'decide'])->name('ld.decide');
    Route::get('/ld/{entry}/file/{kind}', [LdController::class, 'file'])
        ->whereIn('kind', ['certificate', 'photo'])->name('ld.file');

    // IPCR — Individual Performance Commitment & Review (native port).
    Route::get('/ipcr', [IpcrController::class, 'index'])->name('ipcr.index');
    Route::get('/ipcr/create', [IpcrController::class, 'create'])->name('ipcr.create');
    Route::post('/ipcr', [IpcrController::class, 'store'])->name('ipcr.store');
    Route::get('/ipcr/iwot-matrix', [IpcrController::class, 'iwotMatrix'])->name('ipcr.iwot-matrix');
    Route::get('/ipcr/{ipcr}', [IpcrController::class, 'show'])->name('ipcr.show');
    Route::get('/ipcr/{ipcr}/edit', [IpcrController::class, 'edit'])->name('ipcr.edit');
    Route::patch('/ipcr/{ipcr}', [IpcrController::class, 'update'])->name('ipcr.update');
    Route::get('/ipcr/{ipcr}/print', [IpcrController::class, 'print'])->name('ipcr.print');
    Route::delete('/ipcr/{ipcr}', [IpcrController::class, 'destroy'])->name('ipcr.destroy');
    // Workflow: ratee submits, manager/approver decides, scanned copy after approval.
    Route::post('/ipcr/{ipcr}/submit', [IpcrController::class, 'submit'])->name('ipcr.submit');
    Route::post('/ipcr/{ipcr}/decide', [IpcrController::class, 'decide'])->name('ipcr.decide');
    Route::post('/ipcr/{ipcr}/scan', [IpcrController::class, 'storeScan'])->name('ipcr.scan.store');
    Route::get('/ipcr/{ipcr}/scan', [IpcrController::class, 'scan'])->name('ipcr.scan');
    // E-signatures on the printed Form E, one image per block.
    Route::post('/ipcr/{ipcr}/signature/{slot}', [IpcrController::class, 'storeSignature'])->name('ipcr.signature.store');
    Route::delete('/ipcr/{ipcr}/signature/{slot}', [IpcrController::class, 'destroySignature'])->name('ipcr.signature.destroy');
    Route::get('/ipcr/{ipcr}/signature/{slot}', [IpcrController::class, 'signature'])->name('ipcr.signature');

    // IWOT — Individual Work Output Target (the targets the IPCR rates against).
    Route::get('/iwot', [IwotController::class, 'index'])->name('iwot.index');
    Route::get('/iwot/create', [IwotController::class, 'create'])->name('iwot.create');
    Route::post('/iwot', [IwotController::class, 'store'])->name('iwot.store');
    Route::get('/iwot/{iwot}', [IwotController::class, 'show'])->name('iwot.show');
    Route::get('/iwot/{iwot}/edit', [IwotController::class, 'edit'])->name('iwot.edit');
    Route::patch('/iwot/{iwot}', [IwotController::class, 'update'])->name('iwot.update');
    Route::get('/iwot/{iwot}/print', [IwotController::class, 'print'])->name('iwot.print');
    Route::delete('/iwot/{iwot}', [IwotController::class, 'destroy'])->name('iwot.destroy');
    Route::post('/iwot/{iwot}/submit', [IwotController::class, 'submit'])->name('iwot.submit');
    Route::post('/iwot/{iwot}/decide', [IwotController::class, 'decide'])->name('iwot.decide');
    Route::post('/iwot/{iwot}/signature/{slot}', [IwotController::class, 'storeSignature'])->name('iwot.signature.store');
    Route::delete('/iwot/{iwot}/signature/{slot}', [IwotController::class, 'destroySignature'])->name('iwot.signature.destroy');
    Route::get('/iwot/{iwot}/signature/{slot}', [IwotController::class, 'signature'])->name('iwot.signature');
});

// Admin area (superadmin + admin only)
Route::middleware(['auth', 'admin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('users', [UserController::class, 'index'])->name('users.index');
    Route::post('users', [UserController::class, 'store'])->name('users.store');
    Route::patch('users/{user}', [UserController::class, 'update'])->name('users.update');
    Route::patch('users/{user}/password', [UserController::class, 'resetPassword'])->name('users.password');
    Route::patch('users/{user}/toggle', [UserController::class, 'toggleActive'])->name('users.toggle');

    Route::get('employees', [EmployeeController::class, 'index'])->name('employees.index');
    Route::patch('employees/{employee}', [EmployeeController::class, 'update'])->name('employees.update');

    // Non-working days that 6.C skips; updated yearly from the proclamation.
    Route::get('holidays', [HolidayController::class, 'index'])->name('holidays.index');
    Route::post('holidays', [HolidayController::class, 'store'])->name('holidays.store');
    Route::delete('holidays/{holiday}', [HolidayController::class, 'destroy'])->name('holidays.destroy');

    // The all-employee leave balance grid, editable in place.
    Route::get('balances', [BalanceController::class, 'index'])->name('balances.index');
    Route::patch('balances/{employee}', [BalanceController::class, 'update'])->name('balances.update');
});

// The audit trail is for the system owner alone — plain admins appear in it,
// so 'superadmin' rather than 'admin' guards these.
Route::middleware(['auth', 'superadmin'])->prefix('admin')->name('admin.')->group(function () {
    Route::get('audit', [AuditController::class, 'index'])->name('audit.index');
    Route::get('audit/export', [AuditController::class, 'export'])->name('audit.export');
});

require __DIR__.'/auth.php';