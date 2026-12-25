<?php

use App\Http\Controllers\Api\Crm\CrmTicketController;
use App\Http\Controllers\Api\Crm\CustomerProductController;
use App\Http\Controllers\Api\Crm\CustomerUpdateController;
use App\Http\Controllers\Api\Crm\ImplementationItemController;
use App\Http\Controllers\Api\Crm\ProductProjectController;
use App\Http\Controllers\Api\Crm\TaskCustomerController;
use Illuminate\Support\Facades\Route;

/*
 * Customer products and implementation, staff side. docs/customer-portal/CONTRACT.md section 4.1, and the two new ticket addresses of section 4.2.
 *
 * Declares its own prefix and middleware, so bootstrap/app.php registers it bare, like routes/org_accounts.php.
 *
 * Rights. A customer's product, its implementation and the updates written to the customer are part of the organisation: the two Organizations links
 * (or, to read, the support tickets link, so an agent can see what the customer has). The plan a product follows and the projects behind a product are
 * the product's. The ticket addresses are the ticket's. There is no administrator bypass, and another tenant's id answers 404.
 */
$organisations = '/module/crm/marketing/organizations|/module/crm/support/organizations';
$orgView = "platformright:{$organisations}|/module/crm/support/tickets,view";
$orgEdit = "platformright:{$organisations},edit";
$productView = 'platformright:/module/crm/sales/products,view';
$productEdit = 'platformright:/module/crm/sales/products,edit';
$ticketView = 'platformright:/module/crm/support/tickets,view';
$ticketEdit = 'platformright:/module/crm/support/tickets,edit';

Route::prefix('api/crm')
    ->middleware(['api', 'api.token'])
    ->group(function () use ($orgView, $orgEdit, $productView, $productEdit, $ticketView, $ticketEdit) {
        Route::middleware($orgView)->group(function () {
            Route::get('customer-products', [CustomerProductController::class, 'index']);
            Route::get('customer-products/{id}', [CustomerProductController::class, 'show'])->whereNumber('id');
            Route::get('customer-products/{id}/customer-view', [CustomerProductController::class, 'customerView'])->whereNumber('id');
            Route::get('customer-products/{id}/unlisted-tasks', [CustomerProductController::class, 'unlistedTasks'])->whereNumber('id');
            Route::get('organizations/{orgId}/customer-updates', [CustomerUpdateController::class, 'index'])->whereNumber('orgId');
            Route::get('task-customer', [TaskCustomerController::class, 'show']);
            // A note on a task, not a change to the organisation: the controller lets a viewer set it on their own tasks only.
            Route::put('task-customer', [TaskCustomerController::class, 'update']);
        });

        Route::middleware($orgEdit)->group(function () {
            Route::post('customer-products', [CustomerProductController::class, 'store']);
            Route::patch('customer-products/{id}', [CustomerProductController::class, 'update'])->whereNumber('id');
            Route::delete('customer-products/{id}', [CustomerProductController::class, 'destroy'])->whereNumber('id');
            Route::post('customer-products/{id}/start', [CustomerProductController::class, 'start'])->whereNumber('id');
            Route::post('customer-products/{id}/items', [ImplementationItemController::class, 'store'])->whereNumber('id');
            Route::patch('implementation-items/{itemId}', [ImplementationItemController::class, 'update'])->whereNumber('itemId');
            Route::delete('implementation-items/{itemId}', [ImplementationItemController::class, 'destroy'])->whereNumber('itemId');
            Route::post('organizations/{orgId}/customer-updates', [CustomerUpdateController::class, 'store'])->whereNumber('orgId');
            Route::patch('customer-updates/{id}', [CustomerUpdateController::class, 'update'])->whereNumber('id');
            Route::delete('customer-updates/{id}', [CustomerUpdateController::class, 'destroy'])->whereNumber('id');
        });

        Route::middleware($productView)->group(function () {
            Route::get('products/{productId}/implementation-steps', [ImplementationItemController::class, 'steps'])->whereNumber('productId');
            Route::get('product-projects', [ProductProjectController::class, 'index']);
        });

        Route::middleware($productEdit)->group(function () {
            Route::put('products/{productId}/implementation-steps', [ImplementationItemController::class, 'saveSteps'])->whereNumber('productId');
            Route::post('product-projects', [ProductProjectController::class, 'store']);
            Route::delete('product-projects/{id}', [ProductProjectController::class, 'destroy'])->whereNumber('id');
        });

        Route::get('tickets/{id}/files/{fileId}', [CrmTicketController::class, 'downloadFile'])
            ->whereNumber(['id', 'fileId'])->middleware($ticketView);
        Route::patch('tickets/{id}/portal', [CrmTicketController::class, 'portal'])->whereNumber('id')->middleware($ticketEdit);
    });
