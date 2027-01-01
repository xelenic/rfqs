<?php

use App\Http\Controllers\Admin\AttendanceController;
use App\Http\Controllers\Admin\BackupController;
use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Admin\DocumentController;
use App\Http\Controllers\Admin\ImpersonationController;
use App\Http\Controllers\Admin\JobCategoryController;
use App\Http\Controllers\Admin\LivePulseController;
use App\Http\Controllers\Admin\LogController;
use App\Http\Controllers\Admin\MessageController;
use App\Http\Controllers\Admin\MessageGroupController;
use App\Http\Controllers\Admin\NotificationController;
use App\Http\Controllers\Admin\PerformanceReportController;
use App\Http\Controllers\Admin\PermissionController;
use App\Http\Controllers\Admin\RfqCommentController;
use App\Http\Controllers\Admin\RfqController;
use App\Http\Controllers\Admin\RfqDiscussionController;
use App\Http\Controllers\Admin\RfqRequestController;
use App\Http\Controllers\Admin\RoleController;
use App\Http\Controllers\Admin\SettingsController;
use App\Http\Controllers\Admin\SourcingDayFigureController;
use App\Http\Controllers\Admin\SourcingReportController;
use App\Http\Controllers\Admin\TimeSpentReportController;
use App\Http\Controllers\Admin\UserController;
use App\Http\Controllers\Admin\UserPhotoController;
use App\Http\Controllers\Auth\LoginController;
use App\Http\Controllers\Auth\SetPasswordController;
use App\Http\Middleware\CaptureLiveVersion;
use App\Http\Middleware\EnsureAccountIsActive;
use App\Http\Middleware\EnsureRfqIsVisible;
use Illuminate\Support\Facades\Route;

Route::redirect('/', '/admin');

Route::middleware('guest')->group(function () {
    Route::get('login', [LoginController::class, 'create'])->name('login');
    Route::post('login', [LoginController::class, 'store'])->name('login.store');

    // A new account's welcome email links here — see App\Notifications\AccountCreated.
    Route::get('set-password/{token}', [SetPasswordController::class, 'create'])->name('password.set');
    Route::post('set-password', [SetPasswordController::class, 'store'])->middleware('throttle:10,1')->name('password.set.store');
});

Route::post('logout', [LoginController::class, 'destroy'])
    ->middleware('auth')
    ->name('logout');

Route::prefix('admin')->name('admin.')->middleware(['auth', EnsureAccountIsActive::class, CaptureLiveVersion::class, EnsureRfqIsVisible::class])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('live', LivePulseController::class)->name('live');
    Route::get('critical-monitor', [DashboardController::class, 'critical'])->name('critical-monitor');

    Route::get('settings', [SettingsController::class, 'edit'])->name('settings.edit');
    Route::patch('settings/profile', [SettingsController::class, 'updateProfile'])->name('settings.profile');
    Route::put('settings/password', [SettingsController::class, 'updatePassword'])->name('settings.password');
    Route::patch('settings/preferences', [SettingsController::class, 'updatePreferences'])->name('settings.preferences');
    Route::patch('settings/application', [SettingsController::class, 'updateApplication'])->name('settings.application');
    Route::patch('settings/working-hours', [SettingsController::class, 'updateWorkingHours'])->name('settings.working-hours');
    Route::patch('settings/sourcing-targets', [SettingsController::class, 'updateSourcingTargets'])->name('settings.sourcing-targets');
    Route::patch('settings/data-entry-targets', [SettingsController::class, 'updateDataEntryTargets'])->name('settings.data-entry-targets');
    Route::patch('settings/finalize-targets', [SettingsController::class, 'updateFinalizeTargets'])->name('settings.finalize-targets');
    Route::patch('settings/gm-assistant-targets', [SettingsController::class, 'updateGmAssistantTargets'])->name('settings.gm-assistant-targets');
    Route::patch('settings/gm-assistant-per-item', [SettingsController::class, 'updateGmAssistantPerItem'])->name('settings.gm-assistant-per-item');
    Route::patch('settings/data-entry-per-item', [SettingsController::class, 'updateDataEntryPerItem'])->name('settings.data-entry-per-item');
    Route::patch('settings/data-entry-per-item-people', [SettingsController::class, 'updateDataEntryPerItemPeople'])->name('settings.data-entry-per-item-people');
    Route::patch('settings/gm-assistant-per-item-people', [SettingsController::class, 'updateGmAssistantPerItemPeople'])->name('settings.gm-assistant-per-item-people');
    Route::patch('settings/rfq-numbers', [SettingsController::class, 'updateRfqNumbers'])->name('settings.rfq-numbers');
    Route::patch('settings/kpi', [SettingsController::class, 'updateKpi'])->name('settings.kpi');
    Route::patch('settings/evaluation-sign-off', [SettingsController::class, 'updateEvaluationSignOff'])->name('settings.evaluation-sign-off');
    Route::post('settings/holidays', [SettingsController::class, 'storeHoliday'])->name('settings.holidays.store');
    Route::delete('settings/holidays/{day}', [SettingsController::class, 'destroyHoliday'])->where('day', '\d{4}-\d{2}-\d{2}')->name('settings.holidays.destroy');
    Route::delete('settings/rfq-data', [SettingsController::class, 'clearRfqData'])->middleware('throttle:5,1')->name('settings.rfq-data.clear');
    Route::patch('settings/idle-alert', [SettingsController::class, 'updateIdleAlert'])->name('settings.idle-alert');
    Route::patch('settings/gm-assistant-idle-alert', [SettingsController::class, 'updateGmAssistantIdleAlert'])->name('settings.gm-assistant-idle-alert');
    Route::patch('settings/wc-validation', [SettingsController::class, 'updateWcValidation'])->name('settings.wc-validation');
    Route::put('settings/message-roles', [SettingsController::class, 'updateMessageRoles'])->name('settings.message-roles');
    Route::put('settings/alert-roles', [SettingsController::class, 'updateAlertRoles'])->name('settings.alert-roles');
    Route::post('settings/extra-hours', [SettingsController::class, 'storeExtraHours'])->name('settings.extra-hours.store');
    Route::delete('settings/extra-hours/{extraHours}', [SettingsController::class, 'destroyExtraHours'])->name('settings.extra-hours.destroy');
    Route::patch('settings/half-day', [SettingsController::class, 'updateHalfDay'])->name('settings.half-day');
    Route::put('settings/role-hours/{role}', [SettingsController::class, 'updateRoleHours'])->name('settings.role-hours.update');
    Route::delete('settings/role-hours/{role}', [SettingsController::class, 'destroyRoleHours'])->name('settings.role-hours.destroy');
    Route::put('settings/user-hours/{user}', [SettingsController::class, 'updateUserHours'])->name('settings.user-hours.update');
    Route::delete('settings/user-hours/{user}', [SettingsController::class, 'destroyUserHours'])->name('settings.user-hours.destroy');

    Route::get('reports/time-spent', TimeSpentReportController::class)->name('reports.time-spent');
    Route::get('reports/sourcing-daily', [PerformanceReportController::class, 'sourcingDaily'])->name('reports.sourcing-daily');
    Route::get('reports/sourcing-summary', [PerformanceReportController::class, 'sourcingSummaryDays'])->name('reports.sourcing-summary');
    Route::get('reports/sourcing-summary/sheet', [PerformanceReportController::class, 'sourcingSummary'])->name('reports.sourcing-summary.sheet');
    Route::get('reports/sourcing-summary/sheet/rfqs', [PerformanceReportController::class, 'sourcingSummaryRfqs'])->name('reports.sourcing-summary.rfqs');
    Route::put('reports/sourcing-summary/sheet', [SourcingDayFigureController::class, 'updateForDay'])->name('reports.sourcing-summary.update');
    Route::delete('reports/sourcing-summary/{day}', [SourcingDayFigureController::class, 'destroyDay'])->where('day', '\d{4}-\d{2}-\d{2}')->name('reports.sourcing-summary.destroy');
    Route::get('sourcing-calls', [SourcingDayFigureController::class, 'index'])->name('sourcing-calls.index');
    Route::patch('sourcing-calls', [SourcingDayFigureController::class, 'updateOwnCalls'])->name('sourcing-calls.update');
    Route::delete('sourcing-calls/{day}', [SourcingDayFigureController::class, 'destroyOwnCalls'])->where('day', '\d{4}-\d{2}-\d{2}')->name('sourcing-calls.destroy');
    Route::get('sourcing-report', [SourcingReportController::class, 'index'])->name('sourcing-report.index');
    Route::get('sourcing-report/export', [SourcingReportController::class, 'export'])->name('sourcing-report.export');
    Route::get('rfq-requests', [RfqRequestController::class, 'index'])->name('rfq-requests.index');
    Route::post('rfq-requests', [RfqRequestController::class, 'store'])->middleware('throttle:20,1')->name('rfq-requests.store');
    Route::patch('rfq-requests/{rfqRequest}/withdraw', [RfqRequestController::class, 'withdraw'])->name('rfq-requests.withdraw');
    Route::patch('rfq-requests/{rfqRequest}/respond', [RfqRequestController::class, 'respond'])->name('rfq-requests.respond');
    Route::get('reports/data-entry-daily', [PerformanceReportController::class, 'dataEntryDaily'])->name('reports.data-entry-daily');
    Route::get('reports/data-entry-rejections', [PerformanceReportController::class, 'dataEntryRejections'])->name('reports.data-entry-rejections');
    Route::get('reports/sourcing-monthly', [PerformanceReportController::class, 'sourcingMonthly'])->name('reports.sourcing-monthly');
    Route::get('reports/sourcing-kpi', [PerformanceReportController::class, 'sourcingKpi'])->name('reports.sourcing-kpi');
    Route::get('reports/sourcing-kpi/export', [PerformanceReportController::class, 'sourcingKpiExport'])->name('reports.sourcing-kpi.export');
    Route::get('reports/procurement-evaluation', [PerformanceReportController::class, 'procurementEvaluation'])->name('reports.procurement-evaluation');
    Route::get('reports/procurement-evaluation/details', [PerformanceReportController::class, 'procurementEvaluationDetails'])->name('reports.procurement-evaluation.details');
    Route::put('reports/procurement-evaluation', [PerformanceReportController::class, 'updateProcurementEvaluation'])->name('reports.procurement-evaluation.update');
    Route::put('reports/procurement-evaluation/number', [PerformanceReportController::class, 'updateProcurementEvaluationNumber'])->name('reports.procurement-evaluation.number');
    Route::get('reports/marketing', [PerformanceReportController::class, 'marketing'])->name('reports.marketing');
    Route::get('reports/marketing-productivity', [PerformanceReportController::class, 'marketingProductivity'])->name('reports.marketing-productivity');
    Route::put('reports/marketing-productivity', [PerformanceReportController::class, 'updateMarketingProductivity'])->name('reports.marketing-productivity.update');
    Route::get('reports/gm-rejections', [PerformanceReportController::class, 'gmRejections'])->name('reports.gm-rejections');
    Route::get('reports/gm-operations-idle', [PerformanceReportController::class, 'gmOperationsIdle'])->name('reports.gm-operations-idle');
    Route::get('reports/gm-operations-idle/breakdown', [PerformanceReportController::class, 'gmOperationsIdleBreakdown'])->name('reports.gm-operations-idle.breakdown');
    Route::get('reports/rfq-tracking', [PerformanceReportController::class, 'rfqTracking'])->name('reports.rfq-tracking');

    Route::get('attendance', [AttendanceController::class, 'index'])->name('attendance.index');
    Route::post('attendance', [AttendanceController::class, 'store'])->name('attendance.store');
    Route::get('attendance/{sheet}', [AttendanceController::class, 'show'])->name('attendance.show');
    Route::put('attendance/{sheet}', [AttendanceController::class, 'update'])->name('attendance.update');
    Route::patch('attendance/{sheet}/approve', [AttendanceController::class, 'approve'])->name('attendance.approve');
    Route::patch('attendance/{sheet}/return', [AttendanceController::class, 'sendBack'])->name('attendance.return');

    // Documentation (Document): uploaded, and put in each role's step-by-step guide (App\DocumentGuides), with documents.manage; read by those roles in order — see DocumentController.
    Route::get('documentation', [DocumentController::class, 'index'])->name('documents.index');
    Route::post('documentation', [DocumentController::class, 'store'])->name('documents.store');
    Route::post('documentation/guides/{role}', [DocumentController::class, 'addStep'])->name('documents.guides.add');
    Route::patch('documentation/guides/{role}/{document}', [DocumentController::class, 'moveStep'])->name('documents.guides.move');
    Route::delete('documentation/guides/{role}/{document}', [DocumentController::class, 'removeStep'])->name('documents.guides.remove');
    Route::get('documentation/{document}', [DocumentController::class, 'show'])->name('documents.show');
    Route::get('documentation/{document}/file', [DocumentController::class, 'file'])->name('documents.file');
    Route::patch('documentation/{document}/read', [DocumentController::class, 'markRead'])->name('documents.read');
    Route::put('documentation/{document}', [DocumentController::class, 'update'])->name('documents.update');
    Route::delete('documentation/{document}', [DocumentController::class, 'destroy'])->name('documents.destroy');

    // The job categories (JobCategory) the Assign Sourcing wizard offers — job-categories.manage, see JobCategoryController.
    Route::get('categories', [JobCategoryController::class, 'index'])->name('categories.index');
    Route::post('categories', [JobCategoryController::class, 'store'])->name('categories.store');
    Route::post('categories/import', [JobCategoryController::class, 'import'])->name('categories.import');
    Route::post('categories/reassign', [JobCategoryController::class, 'reassign'])->name('categories.reassign');
    Route::get('categories/template', [JobCategoryController::class, 'template'])->name('categories.template');
    Route::put('categories/{category}', [JobCategoryController::class, 'update'])->name('categories.update');
    Route::delete('categories/{category}', [JobCategoryController::class, 'destroy'])->name('categories.destroy');

    // Backups (App\BackupManager) — Admin only, see BackupController.
    Route::get('backups', [BackupController::class, 'index'])->name('backups.index');
    Route::post('backups', [BackupController::class, 'store'])->middleware('throttle:6,1')->name('backups.store');
    Route::post('backups/upload', [BackupController::class, 'upload'])->name('backups.upload');
    Route::patch('backups/schedule', [BackupController::class, 'updateSchedule'])->name('backups.schedule');
    Route::get('backups/{backup}/download', [BackupController::class, 'download'])->where('backup', '[A-Za-z0-9_-]+\.zip')->name('backups.download');
    Route::post('backups/{backup}/restore', [BackupController::class, 'restore'])->where('backup', '[A-Za-z0-9_-]+\.zip')->middleware('throttle:5,1')->name('backups.restore');
    Route::delete('backups/{backup}', [BackupController::class, 'destroy'])->where('backup', '[A-Za-z0-9_-]+\.zip')->name('backups.destroy');

    Route::get('logs', [LogController::class, 'index'])->name('logs.index');
    Route::get('logs/download', [LogController::class, 'download'])->name('logs.download');
    Route::resource('users', UserController::class)->except(['create', 'edit']);
    Route::post('users/{user}/password-link', [UserController::class, 'sendPasswordLink'])->middleware('throttle:10,1')->name('users.password-link');
    Route::patch('users/{user}/default-data-entry', [UserController::class, 'updateDefaultDataEntry'])->name('users.default-data-entry');
    Route::patch('users/{user}/expected-rfqs', [UserController::class, 'updateExpectedRfqs'])->name('users.expected-rfqs');
    Route::patch('users/{user}/bd-expected-rfqs', [UserController::class, 'updateBdExpectedRfqs'])->name('users.bd-expected-rfqs');
    Route::patch('users/{user}/deactivate', [UserController::class, 'deactivate'])->name('users.deactivate');
    Route::patch('users/{user}/activate', [UserController::class, 'activate'])->name('users.activate');
    // An Admin signing in as someone else, and back — see App\Impersonation.
    Route::post('users/{user}/impersonate', [ImpersonationController::class, 'store'])->name('users.impersonate');
    Route::post('impersonation/leave', [ImpersonationController::class, 'destroy'])->name('impersonation.leave');

    // Profile photos: seen by anyone signed in; changed by the person, or whoever keeps people's details.
    Route::get('users/{user}/photo', [UserPhotoController::class, 'show'])->name('users.photo');
    Route::post('users/{user}/photo', [UserPhotoController::class, 'update'])->name('users.photo.update');
    Route::delete('users/{user}/photo', [UserPhotoController::class, 'destroy'])->name('users.photo.destroy');
    Route::patch('roles/{role}/toggle', [RoleController::class, 'toggleStatus'])->name('roles.toggle');
    Route::resource('roles', RoleController::class)->except('show');
    Route::resource('permissions', PermissionController::class)->except('show');
    Route::patch('rfqs/{rfq}/assign', [RfqController::class, 'assign'])->name('rfqs.assign');
    Route::patch('rfqs/{rfq}/assign-operations', [RfqController::class, 'assignOperations'])->name('rfqs.assign-operations');
    Route::patch('rfqs/{rfq}/request-details', [RfqController::class, 'requestDetails'])->name('rfqs.request-details');
    Route::patch('rfqs/{rfq}/status', [RfqController::class, 'changeStatus'])->name('rfqs.change-status');
    Route::patch('rfqs/{rfq}/complete-sourcing', [RfqController::class, 'completeSourcing'])->name('rfqs.complete-sourcing');
    Route::patch('rfqs/{rfq}/return-sourcing', [RfqController::class, 'returnSourcing'])->name('rfqs.return-sourcing');
    Route::patch('rfqs/{rfq}/pending-reason', [RfqController::class, 'pendingReason'])->name('rfqs.pending-reason');
    Route::patch('rfqs/{rfq}/complete-data-entry', [RfqController::class, 'completeDataEntry'])->name('rfqs.complete-data-entry');
    Route::patch('rfqs/{rfq}/finalize', [RfqController::class, 'finalize'])->name('rfqs.finalize');
    Route::patch('rfqs/{rfq}/return-data-entry', [RfqController::class, 'returnDataEntry'])->name('rfqs.return-data-entry');
    Route::patch('rfqs/{rfq}/reject-data-entry', [RfqController::class, 'rejectDataEntry'])->name('rfqs.reject-data-entry');
    Route::patch('rfqs/{rfq}/complete-senior-ops-review', [RfqController::class, 'completeSeniorOpsReview'])->name('rfqs.complete-senior-ops-review');
    Route::patch('rfqs/{rfq}/approve-senior-ops-part', [RfqController::class, 'approveSeniorOpsPart'])->name('rfqs.approve-senior-ops-part');
    Route::patch('rfqs/{rfq}/reject-senior-ops', [RfqController::class, 'rejectSeniorOps'])->name('rfqs.reject-senior-ops');
    Route::patch('rfqs/{rfq}/approve-head-of-bd', [RfqController::class, 'approveHeadOfBd'])->name('rfqs.approve-head-of-bd');
    Route::patch('rfqs/{rfq}/approve-head-of-bd-part', [RfqController::class, 'approveHeadOfBdPart'])->name('rfqs.approve-head-of-bd-part');
    Route::patch('rfqs/{rfq}/reject-head-of-bd', [RfqController::class, 'rejectHeadOfBd'])->name('rfqs.reject-head-of-bd');
    Route::patch('rfqs/{rfq}/gm-assistant-details', [RfqController::class, 'submitGmAssistantDetails'])->name('rfqs.gm-assistant-details');
    Route::patch('rfqs/{rfq}/approve-gm', [RfqController::class, 'approveGm'])->name('rfqs.approve-gm');
    Route::patch('rfqs/{rfq}/approve-gm-part', [RfqController::class, 'approveGmPart'])->name('rfqs.approve-gm-part');
    Route::patch('rfqs/{rfq}/reject-gm', [RfqController::class, 'rejectGm'])->name('rfqs.reject-gm');
    Route::patch('rfqs/{rfq}/reject-gm-assistant', [RfqController::class, 'rejectGmAssistant'])->name('rfqs.reject-gm-assistant');
    Route::patch('rfqs/{rfq}/reject-bd', [RfqController::class, 'rejectBd'])->name('rfqs.reject-bd');
    Route::patch('rfqs/{rfq}/return-senior-ops', [RfqController::class, 'returnSeniorOps'])->name('rfqs.return-senior-ops');
    Route::patch('rfqs/{rfq}/pass-back-sourcing', [RfqController::class, 'passBackToSourcing'])->name('rfqs.pass-back-sourcing');
    Route::patch('rfqs/{rfq}/forward-back', [RfqController::class, 'forwardBack'])->name('rfqs.forward-back');
    Route::patch('rfqs/{rfq}/reassign', [RfqController::class, 'reassign'])->name('rfqs.reassign');
    Route::patch('rfqs/{rfq}/pause-data-entry', [RfqController::class, 'pauseDataEntry'])->name('rfqs.pause-data-entry');
    Route::patch('rfqs/{rfq}/resume-data-entry', [RfqController::class, 'resumeDataEntry'])->name('rfqs.resume-data-entry');
    Route::patch('rfqs/{rfq}/start-data-entry', [RfqController::class, 'startDataEntry'])->name('rfqs.start-data-entry');
    Route::patch('rfqs/{rfq}/start-gm-assistant', [RfqController::class, 'startGmAssistant'])->name('rfqs.start-gm-assistant');
    Route::patch('rfqs/{rfq}/pause-gm-assistant', [RfqController::class, 'pauseGmAssistant'])->name('rfqs.pause-gm-assistant');
    Route::patch('rfqs/{rfq}/resume-gm-assistant', [RfqController::class, 'resumeGmAssistant'])->name('rfqs.resume-gm-assistant');
    Route::patch('rfqs/{rfq}/close', [RfqController::class, 'close'])->name('rfqs.close');
    Route::patch('rfqs/{rfq}/close-part', [RfqController::class, 'closePart'])->name('rfqs.close-part');
    // Before the resource, so "suggest" isn't taken for an RFQ.
    Route::get('rfqs/suggest', [RfqController::class, 'suggest'])->name('rfqs.suggest');
    Route::resource('rfqs', RfqController::class)->except(['create', 'edit', 'destroy']);
    Route::post('rfqs/{rfq}/comments', [RfqCommentController::class, 'store'])->name('rfqs.comments.store');
    Route::get('notifications', [NotificationController::class, 'index'])->name('notifications.index');
    Route::get('notifications/{notification}', [NotificationController::class, 'open'])->name('notifications.open');
    Route::post('notifications/read-all', [NotificationController::class, 'readAll'])->name('notifications.read-all');
    Route::get('messages', [MessageController::class, 'index'])->name('messages.index');
    // Messages → Groups: group chats an Admin sets up — see MessageGroupController. Before messages/{user}.
    Route::get('messages/groups', [MessageGroupController::class, 'index'])->name('messages.groups');
    Route::post('messages/groups', [MessageGroupController::class, 'store'])->name('messages.groups.store');
    Route::get('messages/groups/{group}', [MessageGroupController::class, 'show'])->name('messages.group');
    Route::put('messages/groups/{group}', [MessageGroupController::class, 'update'])->name('messages.groups.update');
    Route::delete('messages/groups/{group}', [MessageGroupController::class, 'destroy'])->name('messages.groups.destroy');
    Route::post('messages/groups/{group}/messages', [MessageGroupController::class, 'send'])->middleware('throttle:30,1')->name('messages.groups.send');
    // Messages → RFQ comments: one thread per RFQ — see RfqDiscussionController. Before messages/{user}.
    Route::get('messages/rfqs', [RfqDiscussionController::class, 'index'])->name('messages.rfqs');
    Route::get('messages/rfqs/{rfq}', [RfqDiscussionController::class, 'show'])->name('messages.rfq');
    Route::get('messages/{user}', [MessageController::class, 'show'])->name('messages.show');
    Route::post('messages', [MessageController::class, 'store'])->middleware('throttle:30,1')->name('messages.store');
    Route::delete('rfqs/{rfq}/comments/{comment}', [RfqCommentController::class, 'destroy'])->name('rfqs.comments.destroy');
    Route::get('rfq-attachments/{attachment}', [RfqCommentController::class, 'attachment'])->name('rfqs.attachments.show');
});
