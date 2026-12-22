<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Str;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-CUS-08 (AC-CUS-08-01, BR-CUS-15: `GET /customers/{id}/work-orders`) and US-TEC-04, US-TEC-05 (AC-TEC-05-01, BR-TEC-04:
// `GET /technicians/{id}/work-orders`, the current and the previous responsible), with the isolation of A and B and the scope of the Technician.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $this->fx = Orders::fixtures($this->a);
    $this->fx2 = Orders::fixtures($this->a, ' Dois');
    $this->disp = SignedIn::as($this, $this->a, 'dispatcher');
    $this->techUser1 = $this->a->addMember('technician');
    $this->tech1 = Orders::technician($this->a, $this->techUser1);
    $other = User::factory()->create();
    $this->a->run(fn () => CompanyUser::query()->create(['user_id' => $other->getKey(), 'role_key' => 'technician']));
    $this->tech2 = Orders::technician($this->a, $other);
});

test('AC-CUS-08-01 and BR-CUS-15: the history of a customer is the orders of that customer, the newest first, in every status, with the filters of the list', function (): void {
    $open = Orders::inStatus($this->a, $this->fx, 'open', null, ['priority' => 'urgent']);
    $closed = Orders::inStatus($this->a, $this->fx, 'closed', $this->tech1);
    $cancelled = Orders::inStatus($this->a, $this->fx, 'cancelled');
    Orders::inStatus($this->a, $this->fx2, 'open');

    $response = $this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders");

    $response->assertOk();
    OpenApiContract::assertOperation($response, 'listCustomerWorkOrders');
    expect(array_column($response->json('data'), 'id'))->toBe([$cancelled, $closed, $open])->and($response->json('meta.total'))->toBe(3);
    foreach ($response->json('data') as $row) {
        expect($row['customer']['id'])->toBe($this->fx['customer']);
    }
    expect(array_column($this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders?status=open,closed&sort=-priority")->json('data'), 'id'))->toBe([$open, $closed])
        ->and($this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders?priority=urgent")->json('meta.total'))->toBe(1)
        ->and($this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders?technician_id={$this->tech1}")->json('meta.total'))->toBe(1)
        ->and($this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders?per_page=2&page=2")->json('data'))->toHaveCount(1)
        ->and($this->disp->get("/api/v1/customers/{$this->fx2['customer']}/work-orders")->json('meta.total'))->toBe(1);
});

test('BR-CUS-12: an archived customer keeps its history readable, and a customer with no order has an empty history', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'closed', $this->tech1);
    SignedIn::as($this, $this->a, 'owner')->post("/api/v1/customers/{$this->fx['customer']}/archive")->assertNoContent();

    expect($this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders")->assertOk()->json('data.0.id'))->toBe($id);
    $empty = $this->disp->get("/api/v1/customers/{$this->fx2['customer']}/work-orders");
    expect($empty->assertOk()->json('data'))->toBe([])->and($empty->json('meta.total'))->toBe(0);
    OpenApiContract::assertOperation($empty, 'listCustomerWorkOrders');
});

test('BR-TEN-04: the history of a customer of another company is a 404, and the orders of another company never come into the history of a customer of ours', function (): void {
    $fxB = Orders::fixtures($this->b);
    Orders::create($this->b, $fxB);
    Orders::create($this->a, $this->fx);

    $foreign = $this->disp->get("/api/v1/customers/{$fxB['customer']}/work-orders");

    $foreign->assertNotFound();
    OpenApiContract::assertOperation($foreign, 'listCustomerWorkOrders', 404);
    $this->disp->get('/api/v1/customers/'.Str::uuid().'/work-orders')->assertNotFound();
    $this->disp->get('/api/v1/customers/nope/work-orders')->assertNotFound();
    expect($this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders")->json('meta.total'))->toBe(1);
});

test('BR-PER-06: the Technician is a 403 on the history of a customer, the Owner and the Administrator read it; a value outside the scale is a 422', function (): void {
    $technician = SignedIn::as($this, $this->a, 'technician');

    $response = $technician->get("/api/v1/customers/{$this->fx['customer']}/work-orders");
    $response->assertForbidden();
    OpenApiContract::assertOperation($response, 'listCustomerWorkOrders', 403);
    foreach (['owner', 'administrator'] as $role) {
        SignedIn::as($this, $this->a, $role)->get("/api/v1/customers/{$this->fx['customer']}/work-orders")->assertOk();
    }
    $bad = $this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders?status=lost");
    $bad->assertStatus(422);
    OpenApiContract::assertOperation($bad, 'listCustomerWorkOrders', 422);
    $this->disp->get("/api/v1/customers/{$this->fx['customer']}/work-orders?sort=status_changed_at")->assertStatus(422);
});

test('AC-TEC-05-01 and BR-TEC-04: the history of a technician has the orders he has now (current) and those he had and lost (previous), with the `relation` of each', function (): void {
    $now = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);
    $cancelled = Orders::inStatus($this->a, $this->fx, 'cancelled', $this->tech1);
    $lost = Orders::inStatus($this->a, $this->fx2, 'assigned', $this->tech1);
    $notHis = Orders::inStatus($this->a, $this->fx2, 'assigned', $this->tech2);
    // $lost was reassigned by the real action: its assignment to tech1 is closed, and the order is tech2's now
    Flow::reassign($this->a, $lost, $this->tech2, 'Troca de técnico');

    $all = $this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders");

    $all->assertOk();
    OpenApiContract::assertOperation($all, 'listTechnicianWorkOrders');
    $relations = collect($all->json('data'))->pluck('relation', 'id')->all();
    // a cancelled order keeps the assignment, so it is `current`
    expect($relations)->toBe([$lost => 'previous', $cancelled => 'current', $now => 'current'])->and($all->json('meta.total'))->toBe(3)
        ->and(array_keys($relations))->not->toContain($notHis);

    $current = $this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders?relation=current");
    $previous = $this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders?relation=previous");
    expect(array_column($current->json('data'), 'id'))->toBe([$cancelled, $now])->and(array_column($previous->json('data'), 'id'))->toBe([$lost])
        ->and($previous->json('data.0.technician.id'))->toBe($this->tech2)
        ->and(array_column($this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders?status=cancelled")->json('data'), 'id'))->toBe([$cancelled])
        ->and($this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders?relation=any&sort=-priority&per_page=1&page=3")->json('data'))->toHaveCount(1);
});

test('an order that came back to the technician is `current`, once, not also `previous`', function (): void {
    $id = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);
    Flow::reassign($this->a, $id, $this->tech2);
    Flow::reassign($this->a, $id, $this->tech1);

    $all = $this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders");

    expect($all->json('data'))->toHaveCount(1)->and($all->json('data.0.relation'))->toBe('current')
        ->and($this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders?relation=previous")->json('data'))->toBe([]);
});

test('AC-TEC-04-01, BR-PER-04: the Technician reads the history of his own profile only, and in it only the orders that are his now; previous is empty; the profile of another is a 404', function (): void {
    $mine = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);
    $lost = Orders::inStatus($this->a, $this->fx, 'assigned', $this->tech1);
    Flow::reassign($this->a, $lost, $this->tech2);
    $technician = SignedIn::as($this, $this->a, 'technician');

    $own = $technician->get("/api/v1/technicians/{$this->tech1}/work-orders");

    $own->assertOk();
    OpenApiContract::assertOperation($own, 'listTechnicianWorkOrders');
    expect(array_column($own->json('data'), 'id'))->toBe([$mine])->and($own->json('data.0.relation'))->toBe('current')
        ->and($technician->get("/api/v1/technicians/{$this->tech1}/work-orders?relation=previous")->assertOk()->json('data'))->toBe([])
        ->and($technician->get("/api/v1/technicians/{$this->tech1}/work-orders?relation=any")->json('meta.total'))->toBe(1);

    $foreign = $technician->get("/api/v1/technicians/{$this->tech2}/work-orders");
    $foreign->assertNotFound();
    OpenApiContract::assertOperation($foreign, 'listTechnicianWorkOrders', 404);
});

test('BR-TEN-04: the history of a technician of another company, or one that does not exist, is a 404; it never lists orders of another company', function (): void {
    $fxB = Orders::fixtures($this->b);
    $techB = Orders::technician($this->b);
    Orders::inStatus($this->b, $fxB, 'assigned', $techB);

    $this->disp->get("/api/v1/technicians/$techB/work-orders")->assertNotFound();
    $this->disp->get('/api/v1/technicians/'.Str::uuid().'/work-orders')->assertNotFound();
    expect($this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders")->json('meta.total'))->toBe(0);
    SignedIn::as($this, $this->b, 'owner')->get("/api/v1/technicians/{$this->tech1}/work-orders")->assertNotFound();
});

test('the history of a technician is a 422 for a relation or a status outside the scale', function (string $query, string $field): void {
    $response = $this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders?$query");

    $response->assertStatus(422);
    OpenApiContract::assertOperation($response, 'listTechnicianWorkOrders', 422);
    expect($response->json("errors.$field"))->not->toBeNull();
})->with([['relation=former', 'relation'], ['status=lost', 'status'], ['sort=customer', 'sort'], ['per_page=500', 'per_page']]);

test('US-TEC-05: the history of a technician is the one place that tells which orders he had, with no order of anyone else and the same fields of the list', function (): void {
    Orders::inStatus($this->a, $this->fx, 'completed', $this->tech1, ['completed_at' => CarbonImmutable::now()->subDay()]);

    $row = $this->disp->get("/api/v1/technicians/{$this->tech1}/work-orders")->json('data.0');

    expect(array_keys($row))->toEqualCanonicalizing([...array_keys($this->disp->get('/api/v1/work-orders')->json('data.0')), 'relation']);
});
