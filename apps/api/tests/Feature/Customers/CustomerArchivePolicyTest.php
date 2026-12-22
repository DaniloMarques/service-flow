<?php

use App\Modules\Customers\Http\Controllers\CustomerController;
use App\Modules\Customers\Models\Customer;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// The archive of a customer is guarded twice, by the permission of the route and by the Policy in the
// controller. The route alone hid the loss of the Policy: this probe mounts the same controller method WITHOUT the permission
// middleware, so only the Policy stands between a Dispatcher and the archive.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    Route::middleware(['stateful', 'auth', 'tenant'])->post('/api/v1/__probe/customers/{customer_id}/archive', [CustomerController::class, 'archive']);
    $this->customer = (string) SignedIn::as($this, $this->a, 'owner')->post('/api/v1/customers', ['type' => 'company', 'name' => 'Condomínio Aurora', 'email' => 'a@example.test'])->json('data.id');
});

test('the Policy alone refuses the archive to the Dispatcher and the Technician (403), and lets the Owner and the Administrator through', function (string $role, int $status): void {
    $response = SignedIn::as($this, $this->a, $role)->post("/api/v1/__probe/customers/$this->customer/archive");

    $response->assertStatus($status);
    expect($this->a->run(fn () => Customer::withTrashed()->findOrFail($this->customer)->trashed()))->toBe($status === 204);
})->with([['dispatcher', 403], ['technician', 403], ['administrator', 204]]);
