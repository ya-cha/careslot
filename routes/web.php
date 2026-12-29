<?php

use App\Http\Controllers\AuthController;
use App\Http\Controllers\CareGroupController;
use App\Http\Controllers\ChildController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\EmailDeliveryController;
use App\Http\Controllers\EmergencyAllocationController;
use App\Http\Controllers\ImpersonationController;
use App\Http\Controllers\KitaYearController;
use App\Http\Controllers\MailLogController;
use App\Http\Controllers\ParentResponseController;
use App\Http\Controllers\UserController;
use App\Http\Middleware\PrivateCareResponse;
use App\Models\EmergencyAllocation;
use Illuminate\Support\Facades\Route;

Route::get('/', fn () => redirect()->route(auth()->check() ? 'dashboard' : 'login'))->name('home');
Route::get('/login', [AuthController::class, 'create'])->name('login');
Route::post('/login', [AuthController::class, 'store'])->middleware('throttle:5,1')->name('login.store');
Route::post('/logout', [AuthController::class, 'destroy'])->middleware('auth')->name('logout');
Route::middleware('auth')->group(function (): void {
    Route::get('/impersonation', [ImpersonationController::class, 'show'])->name('impersonation.show');
    Route::post('/impersonation/beenden', [ImpersonationController::class, 'destroy'])->name('impersonation.destroy');
    Route::post('/impersonation/{user}', [ImpersonationController::class, 'store'])->middleware('can:impersonate')->name('impersonation.store');
});
Route::get('/r/{token}', [ParentResponseController::class, 'show'])->middleware(['throttle:60,1', PrivateCareResponse::class])->name('parent.show');
Route::post('/r/{token}', [ParentResponseController::class, 'update'])->middleware(['throttle:20,1', PrivateCareResponse::class])->name('parent.update');

Route::middleware(['auth', 'can:viewAny,'.EmergencyAllocation::class])->group(function (): void {
    Route::middleware(['can:view-mail-logs', PrivateCareResponse::class])->group(function (): void {
        Route::get('/mailprotokoll', [MailLogController::class, 'index'])->name('mail-logs.index');
        Route::get('/mailprotokoll/{mailLog}', [MailLogController::class, 'show'])->name('mail-logs.show');
        Route::get('/mailprotokoll/{mailLog}/inhalt', [MailLogController::class, 'content'])->name('mail-logs.content');
    });
    Route::middleware('can:manage-groups')->group(function (): void {
        Route::get('/gruppen', [CareGroupController::class, 'index'])->name('groups.index');
        Route::post('/gruppen', [CareGroupController::class, 'store'])->name('groups.store');
        Route::put('/gruppen/{group}', [CareGroupController::class, 'update'])->name('groups.update');
        Route::post('/gruppenadmins/neu', [CareGroupController::class, 'storeAdministrator'])->name('groups.admins.store');
        Route::post('/gruppenadmins', [CareGroupController::class, 'assignAdministrator'])->name('groups.admins');
        Route::get('/benutzer/{user}/bearbeiten', [UserController::class, 'edit'])->name('users.edit');
        Route::put('/benutzer/{user}', [UserController::class, 'update'])->name('users.update');
        Route::put('/benutzer/{user}/passwort', [UserController::class, 'updatePassword'])->name('users.password.update');
    });
    Route::get('/dashboard', [DashboardController::class, 'dashboard'])->name('dashboard');
    Route::get('/kita-jahre', [KitaYearController::class, 'years'])->name('years.index');
    Route::post('/kita-jahre', [KitaYearController::class, 'storeYear'])->name('years.store');
    Route::post('/kita-jahre/{year}/archivieren', [KitaYearController::class, 'archiveYear'])->name('years.archive');
    Route::post('/kita-jahre/{year}/freigeben', [KitaYearController::class, 'restoreYear'])->name('years.restore');
    Route::post('/kita-jahre/{year}/grundliste', [KitaYearController::class, 'initialize'])->name('years.initialize');
    Route::get('/kinder', [ChildController::class, 'children'])->name('children.index');
    Route::get('/kinder/neu', [ChildController::class, 'childForm'])->name('children.create');
    Route::post('/kinder', [ChildController::class, 'storeChild'])->name('children.store');
    Route::get('/kinder/{child}/bearbeiten', [ChildController::class, 'childForm'])->name('children.edit');
    Route::put('/kinder/{child}', [ChildController::class, 'updateChild'])->name('children.update');
    Route::put('/kontakte/{contact}', [ChildController::class, 'updateContact'])->name('contacts.update');
    Route::view('/warteliste', 'admin.waiting-list')->name('waiting-list');
    Route::get('/notbetreuung/neu', [EmergencyAllocationController::class, 'newDay'])->name('days.create');
    Route::post('/notbetreuung', [EmergencyAllocationController::class, 'storeDay'])->name('days.store');
    Route::get('/vergaben/{allocation}', [EmergencyAllocationController::class, 'show'])->name('allocations.show');
    Route::put('/vergaben/{allocation}/korrektur', [EmergencyAllocationController::class, 'correct'])->name('allocations.correct');
    Route::put('/vergaben/{allocation}/rueckmeldefrist', [EmergencyAllocationController::class, 'updateDeadline'])->name('allocations.deadline.update');
    Route::post('/vergaben/{allocation}/wiedereroeffnen', [EmergencyAllocationController::class, 'reopenResponses'])->name('allocations.responses.reopen');
    Route::post('/vergaben/{allocation}/aktion', [EmergencyAllocationController::class, 'action'])->name('allocations.action');
    Route::post('/vergaben/{allocation}/neu', [EmergencyAllocationController::class, 'restart'])->name('allocations.restart');
    Route::put('/rueckmeldungen/{response}', [EmergencyAllocationController::class, 'updateResponse'])->name('responses.admin.update');
    Route::post('/elternlinks/{token}/widerrufen', [EmailDeliveryController::class, 'revoke'])->name('tokens.revoke');
    Route::get('/elternlinks/{token}/kopieren', [EmailDeliveryController::class, 'copyLink'])->name('tokens.copy');
    Route::post('/versand/{delivery}/erneut', [EmailDeliveryController::class, 'resend'])->name('mail.resend');
    Route::get('/historie', [DashboardController::class, 'history'])->name('history');
});
