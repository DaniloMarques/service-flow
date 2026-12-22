<?php

namespace Tests\Support;

use App\Modules\WorkOrders\Actions\ReassignWorkOrder;
use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Support\Workflow;
use Carbon\CarbonImmutable;

/**
 * Takes an order to a status by the REAL workflow (`TransitionWorkOrder`, as the owner of the tenant), one transition after the other, so the
 * order, its assignments, its history and its events are exactly what the application writes. The direct insert of `Orders::inStatus` is for the
 * rows that need a column forced (an old `created_at`, a given `completed_at`); anything that is about the workflow starts here.
 */
final class Flow
{
    /** The transitions that lead from `open` to each status, as [action, extra body]. */
    private const ROUTES = [
        'open' => [],
        'assigned' => ['assign'],
        'scheduled' => ['assign', 'schedule'],
        'in_progress' => ['assign', 'start'],
        'waiting' => ['assign', 'start', 'pause'],
        'completed' => ['assign', 'start', 'complete'],
        'closed' => ['assign', 'start', 'complete', 'close'],
        'cancelled' => ['cancel'],
    ];

    /**
     * A new order (created by `CreateWorkOrder`) taken to `$status`; its id. `$technician` is the id of a profile and is needed from `assigned` on.
     *
     * @param  array{customer: string, address: string, service: string, contact?: string, asset?: string}  $fixtures
     */
    public static function order(Tenant $tenant, array $fixtures, string $status, ?string $technician = null): string
    {
        $id = Orders::create($tenant, $fixtures);

        return self::advance($tenant, $id, $status, $technician);
    }

    /** An order that is `open` taken forward to `$status`. */
    public static function advance(Tenant $tenant, string $id, string $status, ?string $technician = null): string
    {
        foreach (self::ROUTES[$status] as $action) {
            if ($action === 'assign' && $technician === null) {
                throw new \InvalidArgumentException("An order in [$status] needs a technician.");
            }
            self::do($tenant, $id, $action, ['technician_id' => $technician]);
        }

        return $id;
    }

    /**
     * One action of the workflow as the owner of the tenant, with the fields it needs filled with valid ones unless the caller gives them.
     *
     * @param  array<string, mixed>  $body
     */
    public static function do(Tenant $tenant, string $id, string $action, array $body = []): WorkOrder
    {
        return $tenant->run(function () use ($tenant, $id, $action, $body): WorkOrder {
            $status = (string) WorkOrder::query()->whereKey($id)->value('status');
            $now = CarbonImmutable::now();
            $defaults = match ($action) {
                'schedule' => ['scheduled_at' => $now->addDay()->format('Y-m-d\TH:i:s\Z')],
                'reschedule_visit' => ['scheduled_at' => $now->addDay()->format('Y-m-d\TH:i:s\Z'), 'reason' => 'Nova visita combinada.'],
                'pause' => ['waiting_reason' => 'awaiting_parts', 'note' => 'Peça encomendada.'],
                'complete' => ['result_summary' => 'Serviço executado e testado.', 'outcome' => 'resolved'],
                'cancel' => ['reason' => 'Cliente desistiu do serviço.'],
                'unassign', 'unschedule', 'reopen' => ['reason' => 'Motivo informado no teste.'],
                default => [],
            };

            return app(TransitionWorkOrder::class)->handle($tenant->owner, $id, $action, ['expected_status' => $status, ...$defaults, ...array_filter($body, fn (mixed $v): bool => $v !== null)]);
        });
    }

    /**
     * The body that makes the action valid for an order in `$status`, with the status the client saw.
     *
     * @return array<string, mixed>
     */
    public static function body(string $action, string $status, string $technician): array
    {
        $at = CarbonImmutable::now()->addDays(2)->format('Y-m-d\TH:i:s\Z');

        return ['action' => $action, 'expected_status' => $status, ...match ($action) {
            'assign' => ['technician_id' => $technician],
            'schedule' => ['scheduled_at' => $at],
            'reschedule_visit' => ['scheduled_at' => $at, 'reason' => 'Nova visita combinada.'],
            'unassign', 'unschedule', 'reopen' => ['reason' => 'Motivo informado no teste.'],
            'pause' => ['waiting_reason' => 'awaiting_parts', 'note' => 'Peça encomendada.'],
            'complete' => ['result_summary' => 'Serviço executado e testado.', 'outcome' => 'resolved'],
            'cancel' => ['reason' => 'Cliente desistiu do serviço.'],
            default => [],
        }];
    }

    /** E01 by the real action, as the owner of the tenant: the order goes to another technician (the id of a profile). */
    public static function reassign(Tenant $tenant, string $id, string $technician, string $reason = 'Troca de técnico combinada.'): WorkOrder
    {
        return $tenant->run(function () use ($tenant, $id, $technician, $reason): WorkOrder {
            $status = (string) WorkOrder::query()->whereKey($id)->value('status');

            return app(ReassignWorkOrder::class)->handle($tenant->owner, $id, ['expected_status' => $status, 'technician_id' => $technician, 'reason' => $reason]);
        });
    }

    /**
     * What the workflow does when the work is over: every order that is still pending is cancelled (a cancelled order keeps its technician and
     * stops nobody), and a completed one is closed, so that no customer and no technician is held by an order any more.
     */
    public static function end(Tenant $tenant): void
    {
        $orders = $tenant->run(fn () => WorkOrder::query()->whereIn('status', ['open', 'assigned', 'scheduled', 'in_progress', 'waiting', 'completed'])->get(['id', 'status']));

        foreach ($orders as $order) {
            self::do($tenant, (string) $order->getKey(), $order->status === 'completed' ? 'close' : 'cancel');
        }
    }

    /** The statuses and the actions of the matrix, for the tests that go through all of them. @return list<string> */
    public static function actions(): array
    {
        return Workflow::actions();
    }
}
