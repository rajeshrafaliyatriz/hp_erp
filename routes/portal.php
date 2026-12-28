<?php

use App\Http\Controllers\Api\Crm\PortalAccessController;
use App\Http\Controllers\Api\Portal\AuthController;
use App\Http\Controllers\Api\Portal\BillingController;
use App\Http\Controllers\Api\Portal\FaqController;
use App\Http\Controllers\Api\Portal\HomeController;
use App\Http\Controllers\Api\Portal\ProductController;
use App\Http\Controllers\Api\Portal\TicketController;
use Illuminate\Support\Facades\Route;

/*
 * The Customer Portal API and the staff side of portal access. docs/customer-portal/CONTRACT.md sections 4.3 and 5.
 *
 * Declares its own prefixes and middleware, so bootstrap/app.php registers it bare. The portal half deliberately does not use the `api` group: that group's
 * middlewares resolve employee (Sanctum) identities, and a customer's session is not one. Signing in is the only part without `portal.auth`.
 */
Route::prefix('api/portal')->group(function () {
    Route::post('auth/login', [AuthController::class, 'login']);
    Route::post('auth/choose', [AuthController::class, 'choose']);
    Route::get('auth/activation', [AuthController::class, 'activation']);
    Route::post('auth/activate', [AuthController::class, 'activate']);
    Route::post('auth/forgot', [AuthController::class, 'forgot']);

    Route::middleware('portal.auth')->group(function () {
        Route::post('auth/logout', [AuthController::class, 'logout']);
        Route::post('auth/password', [AuthController::class, 'password']);

        Route::get('me', [HomeController::class, 'me']);
        Route::get('dashboard', [HomeController::class, 'dashboard']);

        Route::get('products', [ProductController::class, 'index']);
        Route::get('products/{id}', [ProductController::class, 'show'])->whereNumber('id');
        Route::get('updates', [ProductController::class, 'updates']);

        Route::get('tickets', [TicketController::class, 'index']);
        Route::post('tickets', [TicketController::class, 'store']);
        Route::get('tickets/{id}', [TicketController::class, 'show'])->whereNumber('id');
        Route::post('tickets/{id}/replies', [TicketController::class, 'reply'])->whereNumber('id');
        Route::get('tickets/{id}/files/{fileId}', [TicketController::class, 'file'])->whereNumber(['id', 'fileId']);

        Route::get('quotes', [BillingController::class, 'quotes']);
        Route::get('quotes/{id}', [BillingController::class, 'quote'])->whereNumber('id');
        Route::get('quotes/{id}/pdf', [BillingController::class, 'quotePdf'])->whereNumber('id');
        Route::get('invoices', [BillingController::class, 'invoices']);
        Route::get('invoices/{id}', [BillingController::class, 'invoice'])->whereNumber('id');
        Route::get('invoices/{id}/pdf', [BillingController::class, 'invoicePdf'])->whereNumber('id');

        Route::get('faqs', [FaqController::class, 'index']);
    });
});

// Staff: who of an organisation's contacts may sign in to the portal. The rights of the Contacts screens; there is no administrator bypass.
$contacts = '/module/crm/marketing/contacts|/module/crm/support/contacts';

Route::prefix('api/crm')
    ->middleware(['api', 'api.token'])
    ->group(function () use ($contacts) {
        Route::get('organizations/{orgId}/portal-access', [PortalAccessController::class, 'index'])->whereNumber('orgId')->middleware("platformright:{$contacts},view");

        Route::middleware("platformright:{$contacts},edit")->group(function () {
            Route::post('contacts/{contactId}/portal-invite', [PortalAccessController::class, 'invite'])->whereNumber('contactId');
            Route::post('organizations/{orgId}/portal-invite-all', [PortalAccessController::class, 'inviteAll'])->whereNumber('orgId');
            Route::patch('contacts/{contactId}/portal-access', [PortalAccessController::class, 'update'])->whereNumber('contactId');
            Route::delete('contacts/{contactId}/portal-access', [PortalAccessController::class, 'destroy'])->whereNumber('contactId');
        });
    });
