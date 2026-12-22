<?php

namespace Tests\Support;

use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Actions\CreateServiceCategory;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Actions\CreateCustomerAddress;
use App\Modules\Customers\Actions\CreateCustomerAsset;
use App\Modules\Customers\Actions\CreateCustomerContact;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\Actions\NextCounterValue;
use App\Modules\Workforce\Actions\CreateTechnician;
use App\Modules\WorkOrders\Actions\CreateWorkOrder;
use App\Modules\WorkOrders\Models\WorkOrder;
use App\Modules\WorkOrders\Models\WorkOrderAssignment;
use App\Modules\WorkOrders\Models\WorkOrderStatusHistory;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * Data for the tests of the orders: the references an order points at (a customer with a primary contact, an address and a piece of
 * equipment, and an active service), made by the production actions of each module, and orders in any status. The creation uses the real
 * `CreateWorkOrder`. An order in a status that needs a column forced (an old `created_at`, a given `completed_at`) is inserted in that status
 * directly (the database CHECKs of data-model.md 7.17 still hold), together with the assignment and the history row the workflow would have
 * written; anything that is about the workflow itself is taken there by the real transitions (`Flow`).
 */
final class Orders
{
    /**
     * @return array{customer: string, contact: string, address: string, asset: string, service: string, category: string}
     */
    public static function fixtures(Tenant $tenant, string $suffix = ''): array
    {
        return $tenant->run(function () use ($suffix): array {
            $customer = app(CreateCustomer::class)->handle(['type' => 'company', 'name' => 'Condomínio Aurora'.$suffix, 'email' => 'aurora'.Str::lower(Str::random(6)).'@example.test', 'phone' => '11988887777', 'internal_notes' => 'Nota interna do cliente'], null)->body['data']['id'];
            $contact = app(CreateCustomerContact::class)->handle($customer, ['name' => 'Helena Prado', 'role_title' => 'Síndica', 'email' => 'helena@aurora.example.test', 'phone' => '11977776666', 'is_primary' => true])->getKey();
            $address = app(CreateCustomerAddress::class)->handle($customer, ['label' => 'Sede', 'street' => 'Rua das Flores', 'number' => '10', 'district' => 'Centro', 'city' => 'São Paulo', 'state' => 'SP', 'postal_code' => '01001000', 'access_notes' => 'Acesso pela portaria B.', 'is_primary' => true])->getKey();
            $asset = app(CreateCustomerAsset::class)->handle($customer, ['asset_type' => 'Split', 'brand' => 'Marca X', 'model' => 'Modelo Y', 'serial_number' => 'SN-'.Str::random(8)])->getKey();
            $category = app(CreateServiceCategory::class)->handle(['name' => 'Climatização'.$suffix])->getKey();
            $service = app(CreateService::class)->handle(['category_id' => $category, 'name' => 'Limpeza de ar-condicionado'.$suffix, 'description' => 'Higienização completa do split.', 'instructions' => 'Levar bomba de lavagem.', 'estimated_duration_minutes' => 90])->getKey();

            return ['customer' => (string) $customer, 'contact' => (string) $contact, 'address' => (string) $address, 'asset' => (string) $asset, 'service' => (string) $service, 'category' => (string) $category];
        });
    }

    /** A technician (a member with the role, and the profile): the id of the profile. */
    public static function technician(Tenant $tenant, ?User $user = null): string
    {
        $user ??= $tenant->addMember('technician');

        return $tenant->run(fn (): string => (string) app(CreateTechnician::class)->handle(['user_id' => (string) $user->getKey()])->getKey());
    }

    /** The profile of ANOTHER technician of the company (a new member with the role, and the profile): to have an order that is not the Technician's. */
    public static function otherTechnician(Tenant $tenant): string
    {
        $user = User::factory()->create();
        $tenant->run(fn () => CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']));

        return self::technician($tenant, $user);
    }

    /**
     * `$count` orders that the technician (the id of a profile) has to work on, in the given status, for a customer made for them.
     *
     * @return list<string> the ids
     */
    public static function assignedTo(Tenant $tenant, string $technician, int $count = 1, string $status = 'scheduled'): array
    {
        $fixtures = self::fixtures($tenant, ' '.Str::random(5));

        return array_map(fn (int $n): string => self::inStatus($tenant, $fixtures, $status, $technician), range(1, $count));
    }

    /**
     * The body of a valid creation, with the overrides applied.
     *
     * @param  array{customer: string, address: string, service: string, contact?: string, asset?: string}  $fixtures
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    public static function body(array $fixtures, array $overrides = []): array
    {
        return [
            'customer_id' => $fixtures['customer'],
            'address_id' => $fixtures['address'],
            'service_id' => $fixtures['service'],
            'description' => 'Split da portaria não gela.',
            ...$overrides,
        ];
    }

    /**
     * Creates an order through the production action, as the owner of the tenant; the id.
     *
     * @param  array{customer: string, address: string, service: string}  $fixtures
     * @param  array<string, mixed>  $overrides
     */
    public static function create(Tenant $tenant, array $fixtures, array $overrides = [], ?string $key = null): string
    {
        return $tenant->run(fn (): string => app(CreateWorkOrder::class)
            ->handle($tenant->owner, self::body($fixtures, $overrides), $key ?? (string) Str::uuid())->body['data']['id']);
    }

    /**
     * An order inserted directly in the given status (see the class comment). `technician` is the id of a profile, needed from `assigned` on;
     * the assignment row (BR-WO-21) and, for a cancellation, the history row with its reason, are written as the workflow writes them.
     *
     * @param  array{customer: string, address: string, service: string, contact?: string, asset?: string}  $fixtures
     * @param  array<string, mixed>  $attributes  what to force on the row (priority, due_at, scheduled_at...)
     */
    public static function inStatus(Tenant $tenant, array $fixtures, string $status, ?string $technician = null, array $attributes = []): string
    {
        return $tenant->run(function () use ($tenant, $fixtures, $status, $technician, $attributes): string {
            $now = CarbonImmutable::now();
            $needsTechnician = in_array($status, ['assigned', 'scheduled', 'in_progress', 'waiting', 'completed', 'closed'], true);
            if ($needsTechnician && $technician === null) {
                throw new \InvalidArgumentException("An order in [$status] needs a technician.");
            }

            $order = new WorkOrder([
                'number_seq' => app(NextCounterValue::class)(),
                'number_year' => (int) $now->format('Y'),
                'customer_id' => $fixtures['customer'],
                'address_id' => $fixtures['address'],
                'contact_id' => $fixtures['contact'] ?? null,
                'asset_id' => $fixtures['asset'] ?? null,
                'service_id' => $fixtures['service'],
                'priority' => 'normal',
                'description' => 'Ordem criada para o teste.',
                'estimated_duration_minutes' => 60,
                'created_by' => (string) $tenant->owner->getKey(),
            ]);
            $state = ['status' => $status, 'status_changed_at' => $now, 'created_at' => $now->subHour(), 'updated_at' => $now];
            if ($technician !== null && $status !== 'open') {
                $state['technician_id'] = $technician;
            }
            if (in_array($status, ['scheduled'], true)) {
                $state['scheduled_at'] = $now->addDay();
            }
            if (in_array($status, ['in_progress', 'waiting', 'completed', 'closed'], true)) {
                $state['first_started_at'] = $now->subMinutes(30);
            }
            if ($status === 'waiting') {
                $state['waiting_reason'] = 'awaiting_parts';
            }
            if (in_array($status, ['completed', 'closed'], true)) {
                $state += ['outcome' => 'resolved', 'result_summary' => 'Serviço executado e testado.', 'completed_at' => $now->subMinutes(5)];
            }
            if ($status === 'closed') {
                $state += ['closed_at' => $now, 'closed_by' => (string) $tenant->owner->getKey()];
            }
            if ($status === 'cancelled') {
                $state += ['cancelled_at' => $now, 'cancelled_by' => (string) $tenant->owner->getKey()];
            }

            $order->forceFill([...$state, ...$attributes])->save();

            if ($state['technician_id'] ?? null) {
                WorkOrderAssignment::query()->create([
                    'work_order_id' => $order->getKey(), 'technician_id' => $state['technician_id'], 'assigned_at' => $now->subMinutes(50), 'assigned_by' => (string) $tenant->owner->getKey(),
                ]);
            }
            if ($status === 'cancelled') {
                WorkOrderStatusHistory::query()->create([
                    'work_order_id' => $order->getKey(), 'transition_code' => 'T02', 'from_status' => 'open', 'to_status' => 'cancelled', 'actor_user_id' => (string) $tenant->owner->getKey(),
                    'occurred_at' => $now, 'reason' => 'Cliente desistiu do serviço.',
                ]);
            }

            return (string) $order->getKey();
        });
    }
}
