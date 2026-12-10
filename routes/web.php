<?php

use App\Http\Controllers\DemoController;
use App\Http\Controllers\EmployeeSearchController;
use App\Http\Controllers\IssuedQdnController;
use App\Http\Controllers\PeQueueController;
use App\Http\Controllers\PeValidationController;
use App\Http\Controllers\QdnController;
use App\Http\Controllers\QdnCrossApprovalController;
use App\Http\Controllers\QdnPhotoController;
use App\Http\Controllers\QdnReassignController;
use App\Http\Controllers\QdnWorkflowController;
use App\Http\Controllers\LegacyQdnRecordController;
use App\Http\Controllers\LookupMaintenanceController;
use App\Http\Controllers\TelfordCalendarController;
use App\Http\Middleware\QdnMaintenanceMiddleware;
use App\Http\Middleware\AuthMiddleware;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

$app_name = env('APP_NAME', '');

// Authentication routes
require __DIR__ . '/auth.php';

// General routes
require __DIR__ . '/general.php';

Route::get("/demo", [DemoController::class, 'index'])->name('demo');

// --- Step 1: Create QDN -----------------------------------------------
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/qdn/create', [QdnController::class, 'create'])->name('qdn.create');
    Route::post('/qdn', [QdnController::class, 'store'])->name('qdn.store');
    Route::get('/qdn/package-lookup', [QdnController::class, 'packageLookup'])->name('qdn.package-lookup');
    // Landing page after submit -- Pending / Approved (Valid) / Invalid.
    // See QdnController@dashboard for the visibility rules.
    Route::get('/qdn/dashboard', [QdnController::class, 'dashboard'])->name('qdn.dashboard');
    // Dashboard Breakdown "View list" modal (JSON).
    Route::get('/qdn/dashboard/breakdown-list', [QdnController::class, 'breakdownList'])->name('qdn.dashboard.breakdown-list');
    // Dashboard "QDNs Matching Filters" Export Excel.
    Route::get('/qdn/dashboard/export', [QdnController::class, 'dashboardExport'])->name('qdn.dashboard.export');
    // Photos (Final Visual Inspection / OQA), shown on every QDN view.
    Route::get('/qdn/{qdn}/photos', [QdnPhotoController::class, 'index'])->whereNumber('qdn')->name('qdn.photos.index');
    Route::get('/qdn/photos/{photo}', [QdnPhotoController::class, 'show'])->whereNumber('photo')->name('qdn.photos.show');
    // Issued To employees' production line from the masterlist, shown in Details of Issuance.
    Route::get('/qdn/{qdn}/issued-to-production-lines', [\App\Http\Controllers\QdnIssuedToProductionLineController::class, 'index'])->whereNumber('qdn')->name('qdn.issued-to-prodlines');
    // Edit "Details of Non-Conformity / Failure Mode" while the QDN is open (issuer or PE). See QdnDetailsController.
    Route::get('/qdn/{qdn}/details-edit', [\App\Http\Controllers\QdnDetailsController::class, 'show'])->whereNumber('qdn')->name('qdn.details.show');
    Route::post('/qdn/{qdn}/details', [\App\Http\Controllers\QdnDetailsController::class, 'update'])->whereNumber('qdn')->name('qdn.details.update');
});

// --- Step 2: Validate by Department: PE --------------------------------
// Visible/actionable only by employees whose session('emp_data.emp_dept') is "PE".
// The index/list view lives at pe.queue.index (PeQueueController). There is
// no PE RCA Validation step any more (no /pe/rca routes).
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/pe/queue', [PeQueueController::class, 'index'])->name('pe.queue.index');
    Route::get('/pe/qdn/{qdn}', [PeValidationController::class, 'show'])->name('pe.qdn.show');
    Route::get('/pe/employee-lookup', [PeValidationController::class, 'employeeLookup'])->name('pe.employee-lookup');
    Route::post('/pe/qdn/{qdn}/validate', [PeValidationController::class, 'store'])->name('pe.qdn.store');
});

// --- Step 3: Department view of QDNs issued to it ----------------------
// Once PE marks a QDN valid, everyone in the "Issued To" employee's
// DEPARTMENT can see it here -- same visibility model as the PE queue.
// Covers every stage of the workflow below, not just one status -- see
// IssuedQdnController@index / Qdn::DEPARTMENT_VISIBLE_STATUSES.
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/department/qdn', [IssuedQdnController::class, 'index'])->name('issued.qdn.index');
    Route::get('/department/qdn/{qdn}', [IssuedQdnController::class, 'show'])->name('issued.qdn.show');
});

// --- Step 4: Workflow after PE Validation ------------------------------
// for_containment -> for_dept_rca (every Issued To department answers its own
// RCA) -> for_dept_capa (every department its own CAPA) -> for_cross_approval
// -> for_qa_verification -> closed. There is no Dept Approval step.
// See QdnWorkflowController / App\Support\IssuedDepartmentAccess.
Route::middleware(AuthMiddleware::class)->group(function () {
    // Containment (Yes = first 3 lots, No = remarks)
    Route::get('/qdn/containment', [QdnWorkflowController::class, 'containmentIndex'])->name('qdn.containment.index');
    Route::get('/qdn/containment/{qdn}', [QdnWorkflowController::class, 'containmentShow'])->name('qdn.containment.show');
    Route::post('/qdn/containment/{qdn}', [QdnWorkflowController::class, 'containmentStore'])->name('qdn.containment.store');

    // Dept RCA (?dept=<qdn_issued_departments.id>)
    Route::get('/qdn/rca', [QdnWorkflowController::class, 'rcaIndex'])->name('qdn.rca.index');
    Route::get('/qdn/rca/{qdn}', [QdnWorkflowController::class, 'rcaShow'])->name('qdn.rca.show');
    Route::post('/qdn/rca/{qdn}', [QdnWorkflowController::class, 'rcaStore'])->name('qdn.rca.store');

    // Department CAPA (?dept=<qdn_issued_departments.id>)
    Route::get('/qdn/capa', [QdnWorkflowController::class, 'capaIndex'])->name('qdn.capa.index');
    Route::get('/qdn/capa/{qdn}', [QdnWorkflowController::class, 'capaShow'])->name('qdn.capa.show');
    Route::post('/qdn/capa/{qdn}', [QdnWorkflowController::class, 'capaStore'])->name('qdn.capa.store');

    // QA Verification
    Route::get('/qa/verification', [QdnWorkflowController::class, 'qaIndex'])->name('qa.verification.index');
    Route::get('/qa/verification/{qdn}', [QdnWorkflowController::class, 'qaShow'])->name('qa.verification.show');
    Route::post('/qa/verification/{qdn}', [QdnWorkflowController::class, 'qaStore'])->name('qa.verification.store');
});

// --- Step 4b: PE / EE / QA / Production approval (after every department's RCA + CAPA) ---
// One Supervisor / Section Head / Manager from each of Process
// Engineering, Equipment Engineering and QA; first per department wins.
// When all four approve, the QDN moves to QA Verification.
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/qdn/cross-approval', [QdnCrossApprovalController::class, 'index'])->name('qdn.cross-approval.index');
    Route::get('/qdn/cross-approval/{qdn}', [QdnCrossApprovalController::class, 'show'])->name('qdn.cross-approval.show');
    Route::post('/qdn/cross-approval/{qdn}', [QdnCrossApprovalController::class, 'store'])->name('qdn.cross-approval.store');
    Route::post('/qdn/cross-approval/{qdn}/disapprove', [QdnCrossApprovalController::class, 'disapprove'])->name('qdn.cross-approval.disapprove');
});

// --- Step 5: Full QDN record list ---------------------------------------
// Every QDN ever created, every field, current stage -- not department
// scoped. See QdnController@records / @recordShow.
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/qdn/records', [QdnController::class, 'records'])->name('qdn.records.index');
    Route::get('/qdn/records/{qdn}', [QdnController::class, 'recordShow'])->name('qdn.records.show');
    // FVI / OQA list (QDNs detected at Final Visual Inspection or OQA).
    Route::get('/qdn/fvi-oqa', [\App\Http\Controllers\FviOqaController::class, 'index'])->name('qdn.fvi-oqa.index');
    Route::get('/qdn/fvi-oqa/export', [\App\Http\Controllers\FviOqaController::class, 'export'])->name('qdn.fvi-oqa.export');
});

// --- Step 5b: TELFORD standard analysis pages ----------------------------
// Compliance Detail (per-QDN drill-down for the Dashboard's rollup),
// Corrective Action Tracker, and Effectiveness Verification -- see
// QdnController@complianceIndex / @correctiveActionTracker /
// @effectivenessVerification. Not department-scoped, same as Records.
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/qdn/compliance', [QdnController::class, 'complianceIndex'])->name('qdn.compliance.index');
    Route::get('/qdn/corrective-action-tracker', [QdnController::class, 'correctiveActionTracker'])->name('qdn.corrective-action-tracker');
    Route::get('/qdn/effectiveness-verification', [QdnController::class, 'effectivenessVerification'])->name('qdn.effectiveness-verification');
});

// --- Step 5c: Reassign QDN issuance --------------------------------------
// Department: PE can correct which department/employee a QDN was issued
// to, after the fact -- any QDN currently owned by a department (see
// Qdn::REASSIGNABLE_STATUSES). Each correction inserts a NEW QdnValidation
// row (type=reassignment) instead of overwriting the original one, so the
// full issuance history is kept. See QdnReassignController.
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/pe/reassign', [QdnReassignController::class, 'index'])->name('pe.reassign.index');
    Route::get('/pe/reassign/{qdn}', [QdnReassignController::class, 'edit'])->name('pe.reassign.edit');
    Route::post('/pe/reassign/{qdn}', [QdnReassignController::class, 'update'])->name('pe.reassign.update');
});

// --- Step 6: Server-side employee search --------------------------------
// Backs every "select an employee" picker across the feature (RCA Select
// Responsible / Issued To, PE Validate Issued To, CAPA Inspected By /
// Operator / Supervisor / Corrective Responsible) -- type-ahead by
// EMPLOYID or EMPLOYNAME, queried on demand instead of preloading whole
// rosters into page props. See App\Http\Controllers\EmployeeSearchController
// and resources/js/Components/EmployeeSearchSelect.jsx.
Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/employees/search', [EmployeeSearchController::class, 'search'])->name('employees.search');
});

Route::middleware(AuthMiddleware::class)->group(function () {
    Route::get('/qdn/legacy-records', [LegacyQdnRecordController::class, 'index'])->name('qdn.legacy-records.index');
    Route::get('/qdn/legacy-records/{qdnRecord}', [LegacyQdnRecordController::class, 'show'])->name('qdn.legacy-records.show');
});


// --- Maintenance: lookup lists (QA / QMS only) ---------------------------
// Root Cause, Specs, Violation, Defect, Location, Customer and
// Non-conformity lists. {list} is one of the keys in
// LookupMaintenanceController::LISTS. QdnMaintenanceMiddleware lets in
// the Quality Assurance and Quality Management System departments (plus
// app admins).
Route::middleware([AuthMiddleware::class, QdnMaintenanceMiddleware::class])
    ->prefix('/qdn/maintenance')
    ->name('qdn.maintenance.')
    ->group(function () {
        // TELFORD Calendar (telford_calendar). Registered before /{list}
        // so "calendar" isn't read as a lookup-list key.
        Route::get('/calendar', [TelfordCalendarController::class, 'index'])->name('calendar.index');
        Route::get('/calendar/export', [TelfordCalendarController::class, 'export'])->name('calendar.export');
        Route::get('/calendar/template', [TelfordCalendarController::class, 'template'])->name('calendar.template');
        Route::post('/calendar/import', [TelfordCalendarController::class, 'import'])->name('calendar.import');
        Route::post('/calendar', [TelfordCalendarController::class, 'store'])->name('calendar.store');
        Route::put('/calendar/{id}', [TelfordCalendarController::class, 'update'])->whereNumber('id')->name('calendar.update');
        Route::delete('/calendar/{id}', [TelfordCalendarController::class, 'destroy'])->whereNumber('id')->name('calendar.destroy');

        Route::get('/{list?}', [LookupMaintenanceController::class, 'index'])->name('index');
        Route::post('/{list}', [LookupMaintenanceController::class, 'store'])->name('store');
        Route::put('/{list}/{id}', [LookupMaintenanceController::class, 'update'])->whereNumber('id')->name('update');
        Route::delete('/{list}/{id}', [LookupMaintenanceController::class, 'destroy'])->whereNumber('id')->name('destroy');
    });

Route::fallback(function () {
    return Inertia::render('404');
})->name('404');
