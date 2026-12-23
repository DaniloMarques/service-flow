<?php

use App\Modules\Identity\Models\User;
use App\Modules\WorkOrders\Actions\CreateWorkOrderAttachment;
use App\Modules\WorkOrders\Actions\CreateWorkOrderComment;
use App\Modules\WorkOrders\Actions\SaveWorkOrderMaterial;
use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use App\Modules\WorkOrders\Actions\UpdateWorkOrderResult;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use App\Modules\WorkOrders\Models\WorkOrderComment;
use App\Modules\WorkOrders\Models\WorkOrderMaterial;
use App\Support\Http\ProblemException;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Flow;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\Tenants;

// BR-PER-04: the controller checks the visibility before the transaction, so a reassignment can commit in between. The actions are
// called here directly, as that window leaves them: a Technician and an order that is no longer his. Nothing may be written.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    $this->a = Tenants::create('Empresa A');
    $this->fx = Orders::fixtures($this->a);
    $this->former = User::query()->findOrFail($this->a->addMember('technician')->getKey());
    Orders::technician($this->a, $this->former);
    $this->current = Orders::otherTechnician($this->a);
});

test('an action of a Technician on an order that was given to another one is a 404 and writes nothing', function (string $status, Closure $action): void {
    $id = Flow::order($this->a, $this->fx, $status, $this->current);

    $this->a->run(function () use ($id, $status, $action): void {
        $before = WorkOrder::query()->findOrFail($id)->only(['status', 'result_summary']);

        expect(fn () => $action($this->former, $id))->toThrow(function (ProblemException $e): void {
            expect($e->getMessage())->toContain('not_found');
        });

        expect(WorkOrder::query()->findOrFail($id)->only(['status', 'result_summary']))->toBe($before)
            ->and(WorkOrder::query()->findOrFail($id)->status)->toBe($status)
            ->and(WorkOrderComment::query()->count())->toBe(0)
            ->and(WorkOrderMaterial::query()->count())->toBe(0)
            ->and(WorkOrderAttachment::query()->count())->toBe(0);
    });
})->with([
    'start' => ['assigned', fn (User $u, string $id) => app(TransitionWorkOrder::class)->handle($u, $id, 'start', ['expected_status' => 'assigned'])],
    'result' => ['in_progress', fn (User $u, string $id) => app(UpdateWorkOrderResult::class)->handle($u, $id, ['result_summary' => 'Texto de quem perdeu a ordem.'])],
    'comment' => ['in_progress', fn (User $u, string $id) => app(CreateWorkOrderComment::class)->handle($u, $id, ['body' => 'Comentário.'])],
    'material' => ['in_progress', fn (User $u, string $id) => app(SaveWorkOrderMaterial::class)->create($u, $id, ['description' => 'Cabo', 'quantity' => '1', 'unit' => 'un'])],
    'attachment' => ['in_progress', fn (User $u, string $id) => app(CreateWorkOrderAttachment::class)->handle($u, $id, ['filename' => 'foto.png', 'content_type' => 'image/png', 'size_bytes' => 100], null)],
]);
