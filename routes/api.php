<?php

use App\Http\Controllers\Api\V1\AgendaController;
use App\Http\Controllers\Api\V1\AppointmentController;
use App\Http\Controllers\Api\V1\AuthController;
use App\Http\Controllers\Api\V1\ClientController;
use App\Http\Controllers\Api\V1\CommissionController;
use App\Http\Controllers\Api\V1\ConsultationController;
use App\Http\Controllers\Api\V1\DewormingController;
use App\Http\Controllers\Api\V1\ExpenseController;
use App\Http\Controllers\Api\V1\FinanceController;
use App\Http\Controllers\Api\V1\HomeController;
use App\Http\Controllers\Api\V1\HospitalizationController;
use App\Http\Controllers\Api\V1\LabController;
use App\Http\Controllers\Api\V1\NotificationController;
use App\Http\Controllers\Api\V1\PetController;
use App\Http\Controllers\Api\V1\PetFormController;
use App\Http\Controllers\Api\V1\ProductController;
use App\Http\Controllers\Api\V1\ReceivableController;
use App\Http\Controllers\Api\V1\ReportController;
use App\Http\Controllers\Api\V1\StockController;
use App\Http\Controllers\Api\V1\VaccinationController;
use App\Http\Controllers\Api\V1\WaitingRoomController;
use App\Http\Controllers\Admin\HealthScheduleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 — app móvil (ARQUITECTURA §11)
|--------------------------------------------------------------------------
| Headers: Authorization: Bearer <token> · X-Company-Id: <id> · Accept: application/json
| Capas, en orden: auth:sanctum → api.tenant → api.subscription → api.plan → api.permission
| Errores con `code`: company_required (409), company_forbidden, permission_denied,
| plan_module_missing, subscription_inactive, subscription_grace_readonly (403).
*/

Route::prefix('v1')->group(function () {
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:30,1'); // contra ráfagas; los bloqueos por fallos los maneja LoginGuard

    Route::middleware('auth:sanctum')->group(function () {
        // Sin veterinaria obligatoria: la app primero sabe quién es y dónde puede entrar.
        Route::middleware('api.tenant:optional')->group(function () {
            Route::get('/me', [AuthController::class, 'me']);
            Route::put('/me/password', [AuthController::class, 'password']);
            Route::post('/auth/logout', [AuthController::class, 'logout']);
            // Manual de usuario: solo lo que el cargo y el plan permiten.
            Route::get('/manual', \App\Http\Controllers\Api\V1\ManualController::class);
        });

        Route::middleware(['api.tenant', 'api.subscription'])->group(function () {
            Route::get('/home', HomeController::class);

            Route::get('/notifications', [NotificationController::class, 'index']);
            Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
            Route::post('/notifications/{notification}/read', [NotificationController::class, 'read']);

            Route::middleware('api.plan:agenda')->group(function () {
                // Recepción: agendar, reprogramar y sala de espera (antes de /appointments/{appointment}).
                Route::get('/appointments/options', [AgendaController::class, 'options'])->middleware('api.permission:appointments.create,appointments.edit');
                Route::post('/appointments', [AgendaController::class, 'schedule'])->middleware('api.permission:appointments.create');
                Route::put('/appointments/{appointment}', [AgendaController::class, 'reschedule'])->middleware('api.permission:appointments.edit');
                Route::post('/appointments/{appointment}/assign', [WaitingRoomController::class, 'assignTo'])->middleware('api.permission:appointments.edit');
                Route::get('/waiting-room', [WaitingRoomController::class, 'board'])->middleware('api.permission:appointments.view');
                Route::post('/waiting-room', [WaitingRoomController::class, 'arrive'])->middleware('api.permission:appointments.create');

                Route::get('/appointments', [AppointmentController::class, 'index'])->middleware('api.permission:appointments.view');
                Route::get('/appointments/{appointment}', [AppointmentController::class, 'show'])->middleware('api.permission:appointments.view');
                Route::post('/appointments/{appointment}/{action}', [AppointmentController::class, 'transition'])
                    ->whereIn('action', ['confirm', 'check_in', 'start', 'finish', 'no_show', 'cancel'])
                    ->middleware('api.permission:appointments.edit');
            });

            // Propietarios y mascotas: dato maestro, sin módulo de plan (como en la web).
            Route::get('/clients', [ClientController::class, 'browse'])->middleware('api.permission:clients.view,pets.create,appointments.create');
            Route::post('/clients', [ClientController::class, 'register'])->middleware('api.permission:clients.create');
            Route::get('/clients/{client}', [ClientController::class, 'detail'])->middleware('api.permission:clients.view,pets.create,appointments.create');
            Route::put('/clients/{client}', [ClientController::class, 'modify'])->middleware('api.permission:clients.edit');

            Route::get('/pets/options', [PetFormController::class, 'options'])->middleware('api.permission:pets.create,pets.edit');
            Route::post('/pets', [PetFormController::class, 'register'])->middleware('api.permission:pets.create');
            Route::put('/pets/{pet}', [PetFormController::class, 'modify'])->middleware('api.permission:pets.edit');
            Route::post('/pets/{pet}/photo', [PetFormController::class, 'photo'])->middleware('api.permission:pets.create,pets.edit');
            Route::delete('/pets/{pet}/photo', [PetFormController::class, 'removePhoto'])->middleware('api.permission:pets.edit');

            Route::get('/pets', [PetController::class, 'index'])->middleware('api.permission:pets.view');
            Route::get('/pets/{pet}', [PetController::class, 'show'])->middleware('api.permission:pets.view');

            Route::middleware('api.plan:consultas')->group(function () {
                Route::get('/consultations/options', [ConsultationController::class, 'options'])->middleware('api.permission:consultations.create,consultations.edit');
                Route::post('/consultations', [ConsultationController::class, 'open'])->middleware('api.permission:consultations.create');
                Route::post('/appointments/{appointment}/consultation', [ConsultationController::class, 'openForAppointment'])->middleware('api.permission:consultations.create');
                Route::put('/consultations/{consultation}', [ConsultationController::class, 'save'])->middleware('api.permission:consultations.edit');
                Route::post('/consultations/{consultation}/followups', [ConsultationController::class, 'followup'])->middleware('api.permission:consultations.edit');

                Route::delete('/consultations/{consultation}', [ConsultationController::class, 'discard'])->middleware('api.permission:consultations.delete');
                Route::post('/consultations/{consultation}/prescription/{item}/dispense', [ConsultationController::class, 'dispenseFromApp'])
                    ->middleware(['api.plan:inventario', 'api.permission:inventory.create,consultations.edit']);

                Route::middleware('api.permission:consultations.view')->group(function () {
                    Route::get('/consultations', [ConsultationController::class, 'browse']);
                    Route::get('/consultations/{consultation}/prescription.pdf', [ConsultationController::class, 'prescriptionFile']);
                    Route::get('/pets/{pet}/consultations', [PetController::class, 'consultations']);
                    Route::get('/consultations/{consultation}', [PetController::class, 'consultation']);
                });
            });

            Route::middleware('api.plan:vacunas')->group(function () {
                Route::get('/vaccinations/due', [VaccinationController::class, 'due'])->middleware('api.permission:vaccinations.view');
                Route::get('/pets/{pet}/vaccination-options', [VaccinationController::class, 'options'])->middleware('api.permission:vaccinations.create,vaccinations.edit');
                Route::post('/pets/{pet}/vaccinations', [VaccinationController::class, 'storeForPet'])->middleware('api.permission:vaccinations.create');
                Route::put('/vaccinations/{vaccination}', [VaccinationController::class, 'change'])->middleware('api.permission:vaccinations.edit');
                Route::delete('/vaccinations/{vaccination}', [VaccinationController::class, 'remove'])->middleware('api.permission:vaccinations.delete');

                Route::get('/pets/{pet}/deworming-options', [DewormingController::class, 'options'])->middleware('api.permission:vaccinations.create,vaccinations.edit');
                Route::post('/pets/{pet}/dewormings', [DewormingController::class, 'storeForPet'])->middleware('api.permission:vaccinations.create');
                Route::put('/dewormings/{deworming}', [DewormingController::class, 'change'])->middleware('api.permission:vaccinations.edit');
                Route::delete('/dewormings/{deworming}', [DewormingController::class, 'remove'])->middleware('api.permission:vaccinations.delete');

                // El mismo PDF que «Descargar PDF» del carnet en la web.
                Route::get('/pets/{pet}/health-card.pdf', [HealthScheduleController::class, 'cardPdf'])->middleware('api.permission:vaccinations.view');
            });

            Route::middleware('api.plan:hospitalizacion')->group(function () {
                Route::get('/hospitalizations', [HospitalizationController::class, 'active'])->middleware('api.permission:hospitalizations.view');
                Route::get('/hospitalizations/options', [HospitalizationController::class, 'options'])->middleware('api.permission:hospitalizations.create,hospitalizations.edit');
                Route::post('/hospitalizations', [HospitalizationController::class, 'admit'])->middleware('api.permission:hospitalizations.create');
                Route::get('/hospitalizations/{hospitalization}', [HospitalizationController::class, 'detail'])->middleware('api.permission:hospitalizations.view');
                Route::post('/hospitalizations/{hospitalization}/records', [HospitalizationController::class, 'record'])->middleware('api.permission:hospitalizations.edit');
                Route::post('/hospitalizations/{hospitalization}/kennel', [HospitalizationController::class, 'relocate'])->middleware('api.permission:hospitalizations.edit');
                Route::post('/hospitalizations/{hospitalization}/treatments', [HospitalizationController::class, 'treat'])->middleware('api.permission:hospitalizations.edit');
                Route::post('/hospitalizations/{hospitalization}/treatments/{treatment}/stop', [HospitalizationController::class, 'stop'])->middleware('api.permission:hospitalizations.edit');
                // Alta y anulación, como en la web: las da quien puede ingresar pacientes.
                Route::post('/hospitalizations/{hospitalization}/discharge', [HospitalizationController::class, 'release'])->middleware('api.permission:hospitalizations.create');
                Route::post('/hospitalizations/{hospitalization}/cancel', [HospitalizationController::class, 'annul'])->middleware('api.permission:hospitalizations.create');
                Route::post('/doses/{dose}/give', [HospitalizationController::class, 'give'])->middleware('api.permission:hospitalizations.edit');
                Route::post('/doses/{dose}/skip', [HospitalizationController::class, 'skip'])->middleware('api.permission:hospitalizations.edit');
            });

            Route::middleware('api.plan:laboratorio')->group(function () {
                Route::get('/lab/options', [LabController::class, 'options'])->middleware('api.permission:lab_requests.create,lab_results.edit');
                Route::get('/lab', [LabController::class, 'browse'])->middleware('api.permission:lab_requests.view');
                Route::post('/lab', [LabController::class, 'submit'])->middleware('api.permission:lab_requests.create');
                Route::get('/lab/{labRequest}', [LabController::class, 'detail'])->middleware('api.permission:lab_requests.view');
                Route::put('/lab/{labRequest}/results', [LabController::class, 'results'])->middleware('api.permission:lab_results.edit');
                Route::get('/lab/{labRequest}/report.pdf', [LabController::class, 'reportFile'])->middleware('api.permission:lab_requests.view');
                Route::post('/lab/{labRequest}/attachments', [LabController::class, 'attach'])->middleware('api.permission:lab_results.edit');
                Route::get('/lab/{labRequest}/attachments/{attachment}', [LabController::class, 'attachment'])->middleware('api.permission:lab_requests.view');
                Route::delete('/lab/{labRequest}/attachments/{attachment}', [LabController::class, 'detach'])->middleware('api.permission:lab_results.edit');
                Route::post('/lab/{labRequest}/{action}', [LabController::class, 'transitionTo'])
                    ->whereIn('action', ['start', 'deliver', 'cancel'])
                    ->middleware('api.permission:lab_requests.edit');
            });

            Route::middleware(['api.plan:inventario', 'api.permission:products.view'])->group(function () {
                Route::get('/products', [ProductController::class, 'index']);
                Route::get('/products/expiring', [ProductController::class, 'expiring']);
                Route::get('/products/lookup', [ProductController::class, 'lookup']); // código de barras leído con la cámara
                Route::get('/products/{product}', [ProductController::class, 'show']);
            });

            Route::middleware('api.plan:inventario')->group(function () {
                Route::get('/products/{product}/movements', [StockController::class, 'movements'])->middleware('api.permission:inventory.view');
                Route::get('/stock-movements/options', [StockController::class, 'options'])->middleware('api.permission:inventory.create');
                Route::post('/stock-movements', [StockController::class, 'register'])->middleware('api.permission:inventory.create');
            });

            // Cobro de deudas (módulo 'pos'): mismas reglas que Ventas › Cuentas por cobrar.
            Route::middleware('api.plan:pos')->group(function () {
                Route::get('/receivables', [ReceivableController::class, 'debtors'])->middleware('api.permission:sales.view');
                Route::get('/clients/{client}/receivables', [ReceivableController::class, 'forClient'])->middleware('api.permission:sales.view');
                Route::get('/payments/options', [ReceivableController::class, 'paymentOptions'])->middleware('api.permission:sales.create');
                Route::post('/sales/{sale}/payments', [ReceivableController::class, 'pay'])->middleware('api.permission:sales.create');
            });

            // Comisiones del personal (módulo 'comisiones'). /me/commissions: cada profesional, solo lo suyo.
            Route::middleware('api.plan:comisiones')->group(function () {
                Route::get('/me/commissions', [CommissionController::class, 'own']);
                Route::get('/commissions/pending', [CommissionController::class, 'pendingList'])->middleware('api.permission:commissions.view');
                Route::get('/commissions/summary', [CommissionController::class, 'overview'])->middleware('api.permission:commissions.view');
                Route::get('/commissions/professionals/{user}', [CommissionController::class, 'detailFor'])->middleware('api.permission:commissions.view');
                Route::post('/commissions/professionals/{user}/settle', [CommissionController::class, 'pay'])->middleware('api.permission:commissions.create');
                Route::get('/commissions/settlements', [CommissionController::class, 'history'])->middleware('api.permission:commissions.view');
                Route::get('/commissions/settlements/{settlement}', [CommissionController::class, 'receipt'])->middleware('api.permission:commissions.view');
                Route::patch('/commissions/settlements/{settlement}/cancel', [CommissionController::class, 'annul'])->middleware('api.permission:commissions.edit');
            });

            // Finanzas: gastos (con caja o finanzas) y cuentas de la tesorería (solo finanzas).
            Route::prefix('finance')->group(function () {
                Route::middleware('api.plan:caja,finanzas')->group(function () {
                    Route::get('/options', [ExpenseController::class, 'options'])->middleware('api.permission:expenses.create');
                    Route::get('/expenses', [ExpenseController::class, 'list'])->middleware('api.permission:expenses.view');
                    Route::post('/expenses', [ExpenseController::class, 'register'])->middleware('api.permission:expenses.create');
                    Route::get('/expenses/{expense}', [ExpenseController::class, 'detail'])->middleware('api.permission:expenses.view');
                    Route::patch('/expenses/{expense}/cancel', [ExpenseController::class, 'annul'])->middleware('api.permission:expenses.delete');
                    Route::get('/basics', [ExpenseController::class, 'basics'])->middleware('api.permission:expenses.view');
                    Route::get('/expense-categories', [ExpenseController::class, 'categories'])->middleware('api.permission:expenses.view');
                    Route::post('/expense-categories', [ExpenseController::class, 'addCategory'])->middleware('api.permission:expenses.edit');
                    Route::put('/expense-categories/{category}', [ExpenseController::class, 'changeCategory'])->middleware('api.permission:expenses.edit');
                });

                Route::middleware('api.plan:finanzas')->group(function () {
                    Route::get('/accounts', [FinanceController::class, 'accounts'])->middleware('api.permission:accounts.view');
                    Route::post('/accounts', [FinanceController::class, 'addAccount'])->middleware('api.permission:accounts.create');
                    Route::put('/accounts/{account}', [FinanceController::class, 'changeAccount'])->middleware('api.permission:accounts.edit');
                    Route::get('/accounts/{account}/movements', [FinanceController::class, 'statement'])->middleware('api.permission:accounts.view');
                    Route::post('/accounts/{account}/movements', [FinanceController::class, 'addMovement'])->middleware('api.permission:account_movements.create');
                    Route::post('/accounts/{account}/transfer', [FinanceController::class, 'addTransfer'])->middleware('api.permission:account_movements.create');
                    Route::patch('/movements/{movement}/cancel', [FinanceController::class, 'annul'])->middleware('api.permission:account_movements.delete');
                });
            });

            // Resumen para el dueño: Reportes › Resumen de la web (pide además el módulo de ventas).
            Route::get('/reports/summary', [ReportController::class, 'overview'])->middleware(['api.plan:estadisticas', 'api.permission:reports.finance']);
            // Reportes: cada pantalla revisa además su propio permiso y módulo (como en la web).
            Route::middleware(['api.plan:estadisticas', 'api.permission:reports.view,reports.finance'])->group(function () {
                Route::get('/reports', [ReportController::class, 'available']);
                Route::get('/reports/{section}', [ReportController::class, 'show'])->where('section', '[a-z]+');
            });
        });
    });
});
