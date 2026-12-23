<?php

use App\Modules\Files\Attachments\AttachmentVerifier;
use App\Modules\Identity\Actions\CreateInvitation;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Rbac\PermissionMatrix;
use App\Modules\WorkOrders\Models\WorkOrderAttachment;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\Support\Browser;
use Tests\Support\Files\StorageProbe;
use Tests\Support\Flow;
use Tests\Support\Orders;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// US-SEC-13: every registered route is classified, and the classification is proven over HTTP (401 without a session, 403 for a role
// without the permission, 404 for another company and for a Technician who does not own the record). The match between routes and the
// contract (name, method, path, middleware) stays in RouteConformanceTest and is not repeated here.

uses(DatabaseTransactions::class);

/** Routes that are not operations of the contract, all public on purpose (the dev docs exist only with APP_ENV=local). */
const UNNAMED_PUBLIC_ROUTES = ['GET api/health/live', 'GET api/health/ready', 'GET api/dev/docs', 'GET api/dev/docs/openapi.yaml', 'GET api/dev/docs/redoc.js'];

const PUBLIC_OPERATIONS = ['getCsrfCookie', 'login', 'registerCompany', 'forgotPassword', 'resetPassword', 'getInvitationByToken', 'acceptInvitation'];

/** Any signed in member of the company, no permission. */
const SIGNED_IN_OPERATIONS = ['logout', 'getMe', 'updateMe', 'changePassword', 'keepSessionAlive', 'getCurrentCompany', 'getCompanyLogo'];

/** permission => operations. A "|" means any one of them opens the route, and the Policy decides afterwards. */
const PERMISSION_OPERATIONS = [
    'company.settings' => ['updateCurrentCompany', 'getOnboarding', 'deleteCompanyLogo', 'createCompanyLogoUploadUrl', 'confirmCompanyLogoUpload'],
    'users.view' => ['listPermissions', 'listRoles', 'listUsers', 'getUser', 'listInvitations'],
    'users.manage' => ['changeUserRole', 'deactivateUser', 'reactivateUser', 'createInvitation', 'resendInvitation', 'revokeInvitation'],
    'customers.view' => ['listCustomers', 'searchCustomersByDocument', 'getCustomer', 'listCustomerContacts', 'listCustomerAddresses', 'listCustomerAssets', 'listCustomerWorkOrders'],
    'customers.create' => ['createCustomer'],
    'customers.update' => ['updateCustomer', 'createCustomerContact', 'updateCustomerContact', 'deleteCustomerContact', 'createCustomerAddress', 'updateCustomerAddress', 'archiveCustomerAddress'],
    'customers.assets' => ['createCustomerAsset', 'updateCustomerAsset', 'archiveCustomerAsset'],
    'customers.delete' => ['archiveCustomer'],
    'customers.view_sensitive' => ['revealCustomerDocument'],
    'services.view' => ['listServiceCategories', 'listServices', 'getService'],
    'services.manage' => ['createServiceCategory', 'updateServiceCategory', 'archiveServiceCategory', 'createService', 'updateService', 'archiveService'],
    'technicians.view' => ['listTechnicians', 'getTechnician', 'listTechnicianWorkOrders'],
    'technicians.manage' => ['createTechnician', 'updateTechnician', 'archiveTechnician', 'deactivateTechnician', 'reactivateTechnician'],
    'work_orders.view' => ['listWorkOrders', 'getWorkOrderBoard', 'getWorkOrderBoardColumn', 'getWorkOrder', 'listWorkOrderHistory', 'listWorkOrderComments', 'listWorkOrderAttachments',
        'getWorkOrderAttachment', 'getWorkOrderAttachmentContent', 'listWorkOrderMaterials'],
    'work_orders.create' => ['createWorkOrder'],
    'work_orders.update' => ['updateWorkOrder'],
    'work_orders.assign' => ['reassignWorkOrder'],
    'schedule.manage' => ['rescheduleWorkOrder'],
    'work_orders.assign|schedule.manage|work_orders.update_status|work_orders.close|work_orders.reopen|work_orders.cancel' => ['transitionWorkOrder'],
    'work_orders.update_status|work_orders.update' => ['updateWorkOrderResult'],
    'work_orders.comment' => ['createWorkOrderComment'],
    'work_orders.attach' => ['createWorkOrderAttachment', 'confirmWorkOrderAttachment'],
    'work_orders.attach|work_orders.update' => ['deleteWorkOrderAttachment'],
    'work_orders.materials' => ['createWorkOrderMaterial', 'updateWorkOrderMaterial', 'deleteWorkOrderMaterial'],
    'dashboard.view' => ['getDashboard'],
];

/** The Technician holds `work_orders.view` with the scope `own`, and the board is of the whole company. */
const TECHNICIAN_REFUSED_BY_POLICY = ['getWorkOrderBoard', 'getWorkOrderBoardColumn'];

/** @return array<string, string|null> operationId => null (public), '' (signed in) or the permission(s) */
function classification(): array
{
    $map = array_fill_keys(PUBLIC_OPERATIONS, null) + array_fill_keys(SIGNED_IN_OPERATIONS, '');
    foreach (PERMISSION_OPERATIONS as $permission => $operations) {
        $map += array_fill_keys($operations, $permission);
    }

    return $map;
}

/** @return array<string, array{method: string, uri: string}> every registered route, by operationId (or "METHOD uri" when it has no name) */
function registeredRoutes(): array
{
    $routes = [];
    foreach (Route::getRoutes()->getRoutes() as $route) {
        foreach (array_diff($route->methods(), ['HEAD', 'OPTIONS']) as $method) {
            $routes[$route->getName() ?? "$method {$route->uri()}"] = ['method' => $method, 'uri' => $route->uri()];
        }
    }

    return $routes;
}

/** @return list<string> routes of the application that nobody classified */
function unclassified(): array
{
    return array_values(array_diff(array_keys(registeredRoutes()), array_keys(classification()), UNNAMED_PUBLIC_ROUTES));
}

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config([
        'serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000,
        'serviceflow.rate_limits.upload_url_per_user_per_minute' => 1000000,
    ]);
});

afterEach(function (): void {
    StorageProbe::cleanup();
});

test('US-SEC-13: every registered route is classified, and every classified operation has a route', function (): void {
    expect(unclassified())->toBe([], 'a route appeared without classification (public, signed in or permission): add it to this file')
        ->and(array_values(array_diff(array_keys(classification()), array_keys(registeredRoutes()))))->toBe([]);

    foreach (array_keys(PERMISSION_OPERATIONS) as $permissions) {
        foreach (explode('|', $permissions) as $permission) {
            expect(PermissionMatrix::has($permission))->toBeTrue($permission);
        }
    }

    // Not vacuous
    Route::get('api/v1/phantom', fn () => 'x')->name('phantom');
    expect(unclassified())->toBe(['phantom']);
});

/** One company A with one record of each resource a path can name. @return array<string, string> the path parameters */
function matrixResources(object $test): array
{
    $a = $test->a;
    $fx = Orders::fixtures($a);
    $technician = Orders::technician($a, $a->addMember('technician'));
    $order = Flow::order($a, $fx, 'in_progress', $technician);
    $member = $a->addMember('dispatcher');
    Queue::fake();
    $invitation = $a->run(function () use ($a): string {
        app(CreateInvitation::class)->handle($a->owner, 'matrix.invitee@example.test', 'dispatcher');

        return (string) DB::table('invitations')->where('email', 'matrix.invitee@example.test')->value('id');
    });

    $owner = SignedIn::as($test, $a, 'owner');
    // A document to reveal
    $owner->patch("/api/v1/customers/{$fx['customer']}", ['document' => '11222333000181'])->assertOk();
    $material = (string) $owner->post("/api/v1/work-orders/$order/materials", ['description' => 'Filtro', 'quantity' => '1'])->assertCreated()->json('data.id');

    // A real object in the storage, verified, so that the content of the attachment can be delivered to the owner
    $bytes = "\xFF\xD8\xFF\xE0".str_repeat('a', 296);
    $made = $owner->post("/api/v1/work-orders/$order/attachments", ['filename' => 'foto.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => strlen($bytes)])->assertCreated();
    $attachment = (string) $made->json('data.attachment.id');
    StorageProbe::track((string) $a->run(fn () => WorkOrderAttachment::query()->whereKey($attachment)->value('storage_key')));
    expect(StorageProbe::put($made->json('data.upload.url'), $bytes, 'image/jpeg')['status'])->toBe(200);
    $owner->post("/api/v1/work-orders/$order/attachments/$attachment/confirm")->assertStatus(202);
    $a->run(fn () => app(AttachmentVerifier::class)->verify($attachment));

    return [
        'customer_id' => $fx['customer'], 'contact_id' => $fx['contact'], 'address_id' => $fx['address'], 'asset_id' => $fx['asset'],
        'service_id' => $fx['service'], 'category_id' => $fx['category'], 'technician_id' => $technician, 'user_id' => (string) $member->getKey(),
        'invitation_id' => $invitation, 'work_order_id' => $order, 'attachment_id' => $attachment, 'material_id' => $material, 'status' => 'open',
        'token' => str_repeat('x', 43),
    ];
}

/** A body that passes the validation, so that the answer is about who asks and for what, never about the payload. @return array<string, mixed> */
function matrixBody(string $operation, array $ids): array
{
    $status = ['expected_status' => 'in_progress'];

    return match ($operation) {
        'updateMe' => ['name' => 'Novo Nome'],
        'updateCurrentCompany' => ['name' => 'Outra Razão'],
        'createCompanyLogoUploadUrl' => ['content_type' => 'image/png', 'size_bytes' => 100],
        'confirmCompanyLogoUpload' => ['upload_id' => str_repeat('u', 40)],
        'changeUserRole' => ['role_key' => 'administrator'],
        'createInvitation' => ['email' => 'matrix.other@example.test', 'role_key' => 'dispatcher'],
        'searchCustomersByDocument' => ['document' => '52998224725'],
        'createCustomer' => ['type' => 'company', 'name' => 'Cliente Novo', 'email' => 'novo@example.test'],
        'updateCustomer' => ['name' => 'Cliente Alterado'],
        'createCustomerContact', 'updateCustomerContact' => ['name' => 'Contato Novo', 'phone' => '11977776666'],
        'createCustomerAddress', 'updateCustomerAddress' => ['label' => 'Filial', 'street' => 'Rua Um', 'city' => 'Santos', 'state' => 'SP', 'postal_code' => '11010000'],
        'createCustomerAsset', 'updateCustomerAsset' => ['asset_type' => 'Split'],
        'createServiceCategory', 'updateServiceCategory' => ['name' => 'Elétrica'],
        'createService' => ['category_id' => $ids['category_id'], 'name' => 'Serviço novo'],
        'updateService' => ['name' => 'Serviço alterado'],
        'createTechnician' => ['user_id' => $ids['user_id']],
        'updateTechnician' => ['specialties' => ['Elétrica']],
        'createWorkOrder' => ['customer_id' => $ids['customer_id'], 'address_id' => $ids['address_id'], 'service_id' => $ids['service_id'], 'description' => 'Equipamento sem refrigerar.'],
        'updateWorkOrder' => ['priority' => 'low'],
        'transitionWorkOrder' => ['action' => 'pause', ...$status, 'waiting_reason' => 'awaiting_parts'],
        'reassignWorkOrder' => [...$status, 'technician_id' => $ids['technician_id'], 'reason' => 'Troca de escala.'],
        'rescheduleWorkOrder' => [...$status, 'scheduled_at' => now()->addDays(2)->toIso8601ZuluString(), 'reason' => 'Cliente pediu.'],
        'updateWorkOrderResult' => ['result_summary' => 'Feito.'],
        'createWorkOrderComment' => ['body' => 'Comentário'],
        'createWorkOrderAttachment' => ['filename' => 'b.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 100],
        'createWorkOrderMaterial', 'updateWorkOrderMaterial' => ['description' => 'Cabo', 'quantity' => '2'],
        default => [],
    };
}

/** @param  array<string, string>  $ids */
function matrixCall(Browser $browser, string $operation, array $ids): TestResponse
{
    ['method' => $method, 'uri' => $uri] = registeredRoutes()[$operation];
    $path = '/'.preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => $ids[$m[1]], $uri);

    return $browser->call($method, $path, $method === 'GET' ? [] : matrixBody($operation, $ids), ['Idempotency-Key' => (string) Str::uuid()]);
}

/** Every row of every tenant table of the company, as one fingerprint per table. @return array<string, string> */
function matrixSnapshot(object $test): array
{
    return $test->a->run(function (): array {
        $tables = DB::select("select table_name as name from information_schema.columns where table_schema = 'public' and column_name = 'company_id' order by 1");
        $snapshot = [];
        foreach ($tables as $table) {
            $snapshot[$table->name] = (string) DB::selectOne("select count(*) || ':' || coalesce(md5(string_agg(t::text, '' order by t::text)), '') as print from \"{$table->name}\" t")->print;
        }

        return $snapshot;
    });
}

test('US-SEC-13: 401 without a session, 403 without the permission, 404 for another company and for the Technician outside his scope, and nothing of A changes', function (): void {
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
    $ids = matrixResources($this);
    $operations = classification();
    $protected = array_filter($operations, fn (?string $permission): bool => $permission !== null);
    $before = matrixSnapshot($this);
    $problems = [];

    // 1. No session
    $visitor = new Browser($this);
    $visitor->csrf();
    foreach (array_keys($protected) as $operation) {
        $status = matrixCall($visitor, $operation, $ids)->getStatusCode();
        if ($status !== 401) {
            $problems[] = "$operation without a session: $status";
        }
    }

    // 2. A role of company A without the permission of the route (the Owner holds them all)
    $refused = 0;
    foreach (['administrator', 'dispatcher', 'technician', 'customer'] as $role) {
        $browser = SignedIn::as($this, $this->a, $role);
        $grants = PermissionMatrix::grantsFor($role);
        foreach ($protected as $operation => $permission) {
            $holds = $permission === '' || array_intersect(explode('|', $permission), array_keys($grants)) !== [];
            if ($holds && ! ($role === 'technician' && in_array($operation, TECHNICIAN_REFUSED_BY_POLICY, true))) {
                continue;
            }
            $refused++;
            $status = matrixCall($browser, $operation, $ids)->getStatusCode();
            if ($status !== 403) {
                $problems[] = "$operation as $role: $status, expected 403";
            }
        }
    }
    expect($refused)->toBeGreaterThan(80);

    // 3. A Technician of A who has nothing to do with the order and whose profile is not the one asked for
    $stranger = $this->a->run(function () {
        $user = User::factory()->create();
        CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']);

        return $user;
    });
    Orders::technician($this->a, $stranger);
    $before = matrixSnapshot($this);
    $browser = new Browser($this);
    $browser->login($stranger->email, SignedIn::MEMBER_PASSWORD)->assertOk();
    $grants = PermissionMatrix::grantsFor('technician');
    foreach ($protected as $operation => $permission) {
        if (preg_match('/\{(work_order|technician)_id\}/', registeredRoutes()[$operation]['uri']) !== 1) {
            continue;
        }
        $expected = array_intersect(explode('|', (string) $permission), array_keys($grants)) === [] ? 403 : 404;
        $status = matrixCall($browser, $operation, $ids)->getStatusCode();
        if ($status !== $expected) {
            $problems[] = "$operation as another technician: $status, expected $expected";
        }
    }

    // 4. The Owner of company B: 404 for every record of A named in a path, and no id of A in any other answer
    $intruder = SignedIn::as($this, $this->b, 'owner');
    $secrets = array_values(array_diff_key($ids, ['status' => 1, 'token' => 1]));
    foreach ($protected as $operation => $permission) {
        if (in_array($operation, ['logout', 'changePassword'], true)) {
            continue;
        }
        $byId = str_contains(registeredRoutes()[$operation]['uri'], '_id}');
        $response = matrixCall($intruder, $operation, $ids);
        $status = $response->getStatusCode();
        if ($byId && $status !== 404) {
            $problems[] = "$operation with an id of another company: $status, expected 404";
        }
        if (! $byId && ($status >= 500 || in_array($status, [401, 419], true))) {
            $problems[] = "$operation as company B: $status";
        }
        // `instance` of a problem repeats the path the caller asked for: it is an echo, not a disclosure
        $answer = (string) preg_replace('/"instance":"[^"]*",?/', '', (string) $response->getContent());
        foreach ($secrets as $secret) {
            if (str_contains($answer, $secret)) {
                $problems[] = "$operation as company B shows a record of A";
            }
        }
        if (in_array($operation, ['createWorkOrder', 'createService', 'createTechnician'], true) && ! in_array($status, [404, 422], true)) {
            $problems[] = "$operation with references of another company: $status";
        }
    }

    expect($problems)->toBe([])
        ->and(matrixSnapshot($this))->toBe($before);

    // 5. The same requests are not refused to the Owner of A, so the 404 above is about the company and not about a wrong path
    $owner = SignedIn::as($this, $this->a, 'owner');
    foreach ($protected as $operation => $permission) {
        // Ends the session, or has nothing to point at (no logo, no upload of a logo)
        if (in_array($operation, ['logout', 'changePassword', 'getCompanyLogo', 'deleteCompanyLogo', 'confirmCompanyLogoUpload'], true)) {
            continue;
        }
        DB::beginTransaction();
        $status = matrixCall($owner, $operation, $ids)->getStatusCode();
        DB::rollBack();
        if ($status >= 500 || in_array($status, [401, 403, 404, 405, 419, 429], true)) {
            $problems[] = "$operation as the owner of A: $status";
        }
    }

    expect($problems)->toBe([]);
});
