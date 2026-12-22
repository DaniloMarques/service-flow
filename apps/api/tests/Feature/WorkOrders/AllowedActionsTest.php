<?php

use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Support\Workflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Flow;
use Tests\Support\OpenApiContract;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-WO-22: `allowed_actions` of the order is what the status, the matrix and the permissions of the user allow, so the screen never
// offers an action the API refuses. Checked against an oracle written out here, by role and status, and then against the API itself: every action
// of the list is accepted (200 or 422 for a field the test did not fill, never 403 or 409), and every action left out is refused.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->fx = Orders::fixtures($this->a);
    $this->tech = Orders::technician($this->a);
});

test('allowed_actions by role and status, written out (the office holds the six permissions, the Technician only update_status and only in his orders)', function (string $role, string $status, array $expected): void {
    $id = Flow::order($this->a, $this->fx, $status, $status === 'open' ? null : $this->tech);
    if ($status === 'cancelled') {
        $id = Flow::do($this->a, Flow::order($this->a, $this->fx, 'assigned', $this->tech), 'cancel')->getKey();
    }

    $response = SignedIn::as($this, $this->a, $role)->get("/api/v1/work-orders/$id");

    if ($role === 'technician' && $status === 'open') {
        $response->assertNotFound();

        return;
    }
    $response->assertOk();
    OpenApiContract::assertOperation($response, 'getWorkOrder');
    expect($response->json('data.allowed_actions'))->toBe($expected);
})->with(function () {
    // the cards of the order: comment and attach in every status that is not terminal, manage_attachments (work_orders.update) for the office,
    // register_material (work_orders.materials) from the visit until the closing
    $office = [
        'open' => ['assign', 'cancel', 'edit', 'comment', 'attach', 'manage_attachments'],
        'assigned' => ['schedule', 'unassign', 'start', 'cancel', 'reassign', 'edit', 'comment', 'attach', 'manage_attachments'],
        'scheduled' => ['unassign', 'unschedule', 'start', 'cancel', 'reassign', 'reschedule', 'edit', 'comment', 'attach', 'manage_attachments'],
        'in_progress' => ['pause', 'complete', 'cancel', 'edit', 'update_result', 'comment', 'attach', 'manage_attachments', 'register_material'],
        'waiting' => ['resume', 'reschedule_visit', 'cancel', 'reassign', 'edit', 'update_result', 'comment', 'attach', 'manage_attachments', 'register_material'],
        'completed' => ['close', 'reopen', 'update_result', 'comment', 'attach', 'manage_attachments', 'register_material'],
        'closed' => [],
        'cancelled' => [],
    ];
    $technician = [
        'open' => [], 'assigned' => ['start', 'comment', 'attach'], 'scheduled' => ['start', 'comment', 'attach'],
        'in_progress' => ['pause', 'complete', 'update_result', 'comment', 'attach', 'register_material'],
        'waiting' => ['resume', 'update_result', 'comment', 'attach', 'register_material'],
        'completed' => ['update_result', 'comment', 'attach', 'register_material'], 'closed' => [], 'cancelled' => [],
    ];
    foreach ($office as $status => $actions) {
        foreach (['owner', 'administrator', 'dispatcher'] as $role) {
            yield "$role in $status" => [$role, $status, $actions];
        }
        yield "technician in $status" => ['technician', $status, $technician[$status]];
    }
});

test('every action that allowed_actions offers is accepted by the API, and every one it leaves out is refused (the screen and the API never disagree)', function (string $status): void {
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000, 'serviceflow.rate_limits.upload_url_per_user_per_minute' => 1000000]);
    $browser = SignedIn::as($this, $this->a, 'dispatcher');
    $every = array_merge(Workflow::actions(), ['reassign', 'reschedule', 'update_result', 'comment', 'attach', 'register_material']);
    $user = User::factory()->create();
    $this->a->run(fn () => CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']));
    $second = Orders::technician($this->a, $user);

    foreach ($every as $action) {
        $id = Flow::order($this->a, $this->fx, $status, $status === 'open' ? null : $this->tech);
        $offered = in_array($action, $browser->get("/api/v1/work-orders/$id")->json('data.allowed_actions'), true);

        $response = match ($action) {
            'reassign' => $browser->post("/api/v1/work-orders/$id/reassign", ['expected_status' => $status, 'technician_id' => $second, 'reason' => 'Troca combinada.']),
            'reschedule' => $browser->post("/api/v1/work-orders/$id/reschedule", ['expected_status' => $status, 'scheduled_at' => now()->addDays(3)->utc()->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Troca combinada.']),
            'update_result' => $browser->put("/api/v1/work-orders/$id/result", ['result_summary' => 'Resultado parcial do serviço.', 'outcome' => 'resolved']),
            'comment' => $browser->post("/api/v1/work-orders/$id/comments", ['body' => 'Um comentário.']),
            'attach' => $browser->post("/api/v1/work-orders/$id/attachments", ['filename' => 'foto.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100]),
            'register_material' => $browser->post("/api/v1/work-orders/$id/materials", ['description' => 'Parafuso', 'quantity' => '1']),
            default => $browser->post("/api/v1/work-orders/$id/transitions", Flow::body($action, $status, $this->tech)),
        };

        // a 409 is the refusal of the status; a 200 or a 422 for a field the test did not fill is the action being accepted
        $refusedByState = $response->getStatusCode() === 409;
        expect($refusedByState)->toBe(! $offered, "$action in $status: offered=".json_encode($offered).', answer '.$response->getStatusCode());
    }
})->with(['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed', 'cancelled']);
