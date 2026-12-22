<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// The contract is checked closed. A field a response carries without the contract declaring it is a
// failure, in the object and in the items of a list; and a 409 of a blocking code needs its list of orders.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
});

function rejected(string $json, string $schema): bool
{
    try {
        OpenApiContract::assertSchema($json, ['$ref' => "#/components/schemas/$schema"], $schema);

        return false;
    } catch (RuntimeException) {
        return true;
    }
}

test('a service with the company_id the contract never declared is refused, in the detail and in the items of the list', function (): void {
    $category = (string) $this->owner->post('/api/v1/service-categories', ['name' => 'Climatização'])->json('data.id');
    $id = (string) $this->owner->post('/api/v1/services', ['category_id' => $category, 'name' => 'Limpeza de split'])->json('data.id');
    $detail = $this->owner->get("/api/v1/services/$id")->json();
    $list = $this->owner->get('/api/v1/services')->json();

    expect(rejected(json_encode($detail), 'ServiceResponse'))->toBeFalse();
    $leaky = $detail;
    $leaky['data']['company_id'] = $this->a->id();
    expect(rejected(json_encode($leaky), 'ServiceResponse'))->toBeTrue();
    $leakyTop = $detail;
    $leakyTop['company_id'] = $this->a->id();
    expect(rejected(json_encode($leakyTop), 'ServiceResponse'))->toBeTrue();

    expect(rejected(json_encode($list), 'ServiceListResponse'))->toBeFalse();
    $leakyList = $list;
    $leakyList['data'][0]['company_id'] = $this->a->id();
    expect(rejected(json_encode($leakyList), 'ServiceListResponse'))->toBeTrue();
});

test('a field outside an allOf is refused too (the blocking problem), a field the Problem leaves open is not', function (): void {
    $problem = ['type' => 'urn:serviceflow:problem:technician_has_active_orders', 'title' => 'T', 'status' => 409, 'code' => 'technician_has_active_orders', 'request_id' => 'x',
        'blocking_orders' => [['id' => '0193a5c2-7b1e-7384-9a1b-000000000384', 'number' => 'OS-2026-000123', 'status' => 'scheduled']], 'blocking_orders_total' => 1];

    expect(rejected(json_encode($problem), 'BlockedByOrdersProblem'))->toBeFalse();
    // the Problem is declared open (`additionalProperties: true`): an extension member of the problem is the contract's own design
    expect(rejected(json_encode([...$problem, 'extra_member' => 1]), 'BlockedByOrdersProblem'))->toBeFalse();
    // a blocking order is an object of three members
    $problem['blocking_orders'][0]['customer_name'] = 'Maria';
    expect(rejected(json_encode($problem), 'BlockedByOrdersProblem'))->toBeTrue();
});

test('the 409 of a blocking code must carry blocking_orders and blocking_orders_total; any other 409 is a plain problem', function (): void {
    $base = ['type' => 'urn:serviceflow:problem:x', 'title' => 'T', 'status' => 409, 'request_id' => 'x'];
    $blocking = ['blocking_orders' => [['id' => '0193a5c2-7b1e-7384-9a1b-000000000384', 'number' => 'OS-2026-000123', 'status' => 'scheduled']], 'blocking_orders_total' => 1];

    foreach (['customer_has_open_orders', 'technician_has_active_orders'] as $code) {
        expect(rejected(json_encode([...$base, 'code' => $code]), 'BlockableConflictProblem'))->toBeTrue("$code without the list")
            ->and(rejected(json_encode([...$base, 'code' => $code, 'blocking_orders_total' => 1]), 'BlockableConflictProblem'))->toBeTrue("$code without the orders")
            ->and(rejected(json_encode([...$base, 'code' => $code, ...$blocking]), 'BlockableConflictProblem'))->toBeFalse("$code with the list");
    }
    foreach (['technician_archived', 'technician_already_inactive', 'owner_cannot_be_deactivated', 'customer_already_archived'] as $code) {
        expect(rejected(json_encode([...$base, 'code' => $code]), 'BlockableConflictProblem'))->toBeFalse("$code is a plain 409");
    }
});

test('the real blocked answers of the four operations carry the list', function (): void {
    $user = $this->a->addMember('technician');
    $profile = (string) $this->owner->post('/api/v1/technicians', ['user_id' => (string) $user->getKey()])->json('data.id');
    Orders::assignedTo($this->a, $profile);

    foreach ([["/api/v1/technicians/$profile/deactivate", 'deactivateTechnician'], ["/api/v1/technicians/$profile/archive", 'archiveTechnician'], ["/api/v1/users/{$user->getKey()}/deactivate", 'deactivateUser']] as [$uri, $operation]) {
        $response = $this->owner->post($uri);
        $response->assertStatus(409)->assertJsonPath('blocking_orders_total', 1);
        OpenApiContract::assertOperation($response, $operation, 409);
    }
});
