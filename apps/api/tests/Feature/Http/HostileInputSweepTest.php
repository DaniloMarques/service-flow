<?php

use App\Modules\Catalog\Http\Requests\CreateServiceCategoryRequest;
use App\Modules\Catalog\Http\Requests\CreateServiceRequest;
use App\Modules\Catalog\Http\Requests\UpdateServiceCategoryRequest;
use App\Modules\Catalog\Http\Requests\UpdateServiceRequest;
use App\Modules\Customers\Http\Requests\CreateAddressRequest;
use App\Modules\Customers\Http\Requests\CreateAssetRequest;
use App\Modules\Customers\Http\Requests\CreateContactRequest;
use App\Modules\Customers\Http\Requests\CreateCustomerRequest;
use App\Modules\Customers\Http\Requests\SearchByDocumentRequest;
use App\Modules\Customers\Http\Requests\UpdateAddressRequest;
use App\Modules\Customers\Http\Requests\UpdateAssetRequest;
use App\Modules\Customers\Http\Requests\UpdateContactRequest;
use App\Modules\Customers\Http\Requests\UpdateCustomerRequest;
use App\Modules\Identity\Http\Requests\ChangePasswordRequest;
use App\Modules\Identity\Http\Requests\ChangeRoleRequest;
use App\Modules\Identity\Http\Requests\CreateInvitationRequest;
use App\Modules\Identity\Http\Requests\LogoConfirmRequest;
use App\Modules\Identity\Http\Requests\LogoUploadRequest;
use App\Modules\Identity\Http\Requests\UpdateCompanyRequest;
use App\Modules\Identity\Http\Requests\UpdateProfileRequest;
use App\Modules\Workforce\Http\Requests\CreateTechnicianRequest;
use App\Modules\Workforce\Http\Requests\UpdateTechnicianRequest;
use App\Modules\WorkOrders\Http\Requests\CreateAttachmentRequest;
use App\Modules\WorkOrders\Http\Requests\CreateCommentRequest;
use App\Modules\WorkOrders\Http\Requests\CreateMaterialRequest;
use App\Modules\WorkOrders\Http\Requests\CreateWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\ReassignWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\RescheduleWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\TransitionWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\UpdateMaterialRequest;
use App\Modules\WorkOrders\Http\Requests\UpdateWorkOrderRequest;
use App\Modules\WorkOrders\Http\Requests\UpdateWorkOrderResultRequest;
use App\Modules\WorkOrders\Support\Workflow;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\Support\Browser;
use Tests\Support\Flow;
use Tests\Support\ResetValkey;
use Tests\Support\SignedIn;
use Tests\Support\Tenants;

// every field of every write request of the API, given a hostile value one at a time (a NUL in the middle, a number far
// beyond any column, a negative one, a list, an object, bytes that are not UTF-8), with the rest of the body valid. The answer is
// always a 422 on that field: never a 500, and never a value that the database cut or refused. One test per route, over the
// fields that its Form Request declares.

uses(DatabaseTransactions::class);

beforeEach(function (): void {
    ResetValkey::sessionsAndLimits();
    config(['serviceflow.rate_limits.api_authenticated_per_user_per_minute' => 1000000, 'serviceflow.rate_limits.customer_search_per_user_per_minute' => 1000000,
        'serviceflow.rate_limits.customer_search_per_user_per_hour' => 1000000, 'serviceflow.rate_limits.invitation_send_per_company_per_hour' => 1000000,
        'serviceflow.rate_limits.upload_url_per_user_per_minute' => 1000000]);
    $this->a = Tenants::create('Empresa A');
    $this->owner = SignedIn::as($this, $this->a, 'owner');
    $this->member = $this->a->addMember('dispatcher');
    $this->tech = $this->a->addMember('technician');
    $this->customer = (string) $this->owner->post('/api/v1/customers', ['type' => 'company', 'name' => 'Base', 'email' => 'base@example.test'])->json('data.id');
    $this->contact = (string) $this->owner->post("/api/v1/customers/$this->customer/contacts", ['name' => 'Ana', 'phone' => '11977776666'])->json('data.id');
    $this->address = (string) $this->owner->post("/api/v1/customers/$this->customer/addresses", ['label' => 'Matriz', 'street' => 'Rua A', 'city' => 'São Paulo', 'state' => 'SP', 'postal_code' => '01310-100'])->json('data.id');
    $this->asset = (string) $this->owner->post("/api/v1/customers/$this->customer/assets", ['asset_type' => 'Split'])->json('data.id');
    $this->category = (string) $this->owner->post('/api/v1/service-categories', ['name' => 'Categoria base'])->json('data.id');
    $this->service = (string) $this->owner->post('/api/v1/services', ['category_id' => $this->category, 'name' => 'Serviço base'])->json('data.id');
    $this->profile = (string) $this->owner->post('/api/v1/technicians', ['user_id' => (string) $this->tech->getKey()])->json('data.id');
    $this->running = (string) $this->owner->post('/api/v1/work-orders', ['customer_id' => $this->customer, 'address_id' => $this->address, 'service_id' => $this->service, 'description' => 'Ordem em execução para a varredura.'], ['Idempotency-Key' => 'hostile-running'])->json('data.id');
    $this->owner->post("/api/v1/work-orders/$this->running/transitions", ['action' => 'assign', 'expected_status' => 'open', 'technician_id' => $this->profile])->assertOk();
    $this->owner->post("/api/v1/work-orders/$this->running/transitions", ['action' => 'start', 'expected_status' => 'assigned'])->assertOk();
    $this->material = (string) $this->owner->post("/api/v1/work-orders/$this->running/materials", ['description' => 'Material base', 'quantity' => '1', 'unit_cost' => '2.00'])->json('data.id');
    $this->order = (string) $this->owner->post('/api/v1/work-orders', ['customer_id' => $this->customer, 'address_id' => $this->address, 'service_id' => $this->service, 'description' => 'Ordem base para a varredura.'], ['Idempotency-Key' => 'hostile-base'])->json('data.id');
});

/** @return array<string, array{method: string, uri: string, body: array<string, mixed>, request: class-string}> the routes, built when the fixtures exist */
function hostileRoutes(object $t): array
{
    $c = $t->customer;

    return [
        'POST /customers' => ['post', '/customers', ['type' => 'company', 'name' => 'Novo', 'email' => 'novo@example.test'], CreateCustomerRequest::class],
        'PATCH /customers/{id}' => ['patch', "/customers/$c", ['name' => 'Outro'], UpdateCustomerRequest::class],
        'POST /customers/search' => ['post', '/customers/search', ['document' => '529.982.247-25'], SearchByDocumentRequest::class],
        'POST contacts' => ['post', "/customers/$c/contacts", ['name' => 'Bia', 'phone' => '11977776666'], CreateContactRequest::class],
        'PATCH contacts' => ['patch', "/customers/$c/contacts/$t->contact", ['name' => 'Bia'], UpdateContactRequest::class],
        'POST addresses' => ['post', "/customers/$c/addresses", ['label' => 'Filial', 'street' => 'Rua B', 'city' => 'Campinas', 'state' => 'SP', 'postal_code' => '13010-000'], CreateAddressRequest::class],
        'PATCH addresses' => ['patch', "/customers/$c/addresses/$t->address", ['label' => 'Filial'], UpdateAddressRequest::class],
        'POST assets' => ['post', "/customers/$c/assets", ['asset_type' => 'Chiller'], CreateAssetRequest::class],
        'PATCH assets' => ['patch', "/customers/$c/assets/$t->asset", ['asset_type' => 'Chiller'], UpdateAssetRequest::class],
        'POST service-categories' => ['post', '/service-categories', ['name' => 'Nova categoria'], CreateServiceCategoryRequest::class],
        'PATCH service-categories' => ['patch', "/service-categories/$t->category", ['name' => 'Categoria renomeada'], UpdateServiceCategoryRequest::class],
        'POST services' => ['post', '/services', ['category_id' => $t->category, 'name' => 'Novo serviço'], CreateServiceRequest::class],
        'PATCH services' => ['patch', "/services/$t->service", ['name' => 'Serviço renomeado'], UpdateServiceRequest::class],
        'POST technicians' => ['post', '/technicians', ['user_id' => (string) $t->a->addMember('administrator')->getKey()], CreateTechnicianRequest::class],
        'PATCH technicians' => ['patch', "/technicians/$t->profile", ['phone' => '11977776666'], UpdateTechnicianRequest::class],
        'POST invitations' => ['post', '/invitations', ['email' => 'convidado@example.test', 'role_key' => 'technician'], CreateInvitationRequest::class],
        'PUT users/{id}/role' => ['put', '/users/'.$t->member->getKey().'/role', ['role_key' => 'technician'], ChangeRoleRequest::class],
        'PATCH companies/current' => ['patch', '/companies/current', ['name' => 'Empresa renomeada'], UpdateCompanyRequest::class],
        'POST logo upload-url' => ['post', '/companies/current/logo/upload-url', ['content_type' => 'image/png', 'size_bytes' => 100], LogoUploadRequest::class],
        'POST logo confirm' => ['post', '/companies/current/logo/confirm', ['upload_id' => str_repeat('a', 30)], LogoConfirmRequest::class],
        'POST work-orders' => ['post', '/work-orders', ['customer_id' => $c, 'address_id' => $t->address, 'service_id' => $t->service, 'description' => 'Uma ordem de serviço nova.', 'contact_id' => $t->contact, 'asset_id' => $t->asset, 'priority' => 'high', 'due_at' => '2031-01-01T10:00:00Z', 'estimated_duration_minutes' => 45], CreateWorkOrderRequest::class],
        'PATCH work-orders/{id}' => ['patch', "/work-orders/$t->order", ['description' => 'Descrição nova da ordem.'], UpdateWorkOrderRequest::class],
        'POST reassign' => ['post', "/work-orders/$t->order/reassign", ['expected_status' => 'assigned', 'technician_id' => $t->profile, 'reason' => 'Troca combinada.'], ReassignWorkOrderRequest::class],
        'POST reschedule' => ['post', "/work-orders/$t->order/reschedule", ['expected_status' => 'scheduled', 'scheduled_at' => '2031-01-01T10:00:00Z', 'reason' => 'Nova data.', 'estimated_duration_minutes' => 45], RescheduleWorkOrderRequest::class],
        'PUT result' => ['put', "/work-orders/$t->running/result", ['expected_status' => 'in_progress', 'result_summary' => 'Resultado parcial do serviço.', 'outcome' => 'resolved'], UpdateWorkOrderResultRequest::class],
        'POST comments' => ['post', "/work-orders/$t->running/comments", ['body' => 'Um comentário de teste.', 'visibility' => 'internal'], CreateCommentRequest::class],
        'POST attachments' => ['post', "/work-orders/$t->running/attachments", ['filename' => 'foto.jpg', 'content_type' => 'image/jpeg', 'size_bytes' => 300, 'visibility' => 'internal'], CreateAttachmentRequest::class],
        'POST materials' => ['post', "/work-orders/$t->running/materials", ['description' => 'Parafuso', 'quantity' => '2.500', 'unit' => 'un', 'unit_cost' => '1.50'], CreateMaterialRequest::class],
        'PATCH materials' => ['patch', "/work-orders/$t->running/materials/$t->material", ['description' => 'Parafuso', 'quantity' => '2.500', 'unit' => 'un', 'unit_cost' => '1.50'], UpdateMaterialRequest::class],
        'PATCH auth/me' => ['patch', '/auth/me', ['name' => 'Novo Nome'], UpdateProfileRequest::class],
        'PUT auth/me/password' => ['put', '/auth/me/password', ['current_password' => 'fictitious-password-123', 'password' => 'uma frase longa e unica para a Ana 2026'], ChangePasswordRequest::class],
    ];
}

/** The JSON of the body with one field hostile. The bytes that are not UTF-8 cannot be made by json_encode: they are put in after. */
function hostileBody(array $body, string $field, string $kind): string
{
    $value = match ($kind) {
        'nul' => "a\u{0000}b",
        'huge' => 1.0e30,
        'negative' => -1,
        'negative huge' => -1.0e30,
        'list' => [1],
        'object' => ['a' => 1],
        'invalid utf8' => '__BAD__',
    };

    $json = json_encode([...$body, $field => $value], JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);

    return str_replace('"__BAD__"', "\"a\xffb\"", $json);
}

dataset('hostile routes', [
    'POST /customers', 'PATCH /customers/{id}', 'POST /customers/search', 'POST contacts', 'PATCH contacts', 'POST addresses', 'PATCH addresses', 'POST assets', 'PATCH assets',
    'POST service-categories', 'PATCH service-categories', 'POST services', 'PATCH services', 'POST technicians', 'PATCH technicians', 'POST invitations', 'PUT users/{id}/role',
    'PATCH companies/current', 'POST logo upload-url', 'POST logo confirm', 'PATCH auth/me', 'PUT auth/me/password', 'POST work-orders', 'PATCH work-orders/{id}',
    'POST reassign', 'POST reschedule', 'PUT result', 'POST comments', 'POST attachments', 'POST materials', 'PATCH materials',
]);

test('every field of the route, given a NUL, a huge or negative number, a list, an object or bytes that are not UTF-8, is a 422 on that field', function (string $route): void {
    [$method, $uri, $body, $request] = hostileRoutes($this)[$route];
    $fields = array_values(array_filter(array_keys((new $request)->rules()), fn (string $field): bool => ! str_contains($field, '.')));
    expect($fields)->not->toBe([]);

    $failures = [];
    foreach ($fields as $field) {
        foreach (['nul', 'huge', 'negative', 'negative huge', 'list', 'object', 'invalid utf8'] as $kind) {
            $response = $this->owner->raw(strtoupper($method), '/api/v1'.$uri, hostileBody($body, $field, $kind), 'application/json', $uri === '/work-orders' ? ['Idempotency-Key' => 'hostile-sweep'] : []);
            // a list is the right type for a field that is a list: then its items are the hostile ones (a number is not a text)
            $status = $response->getStatusCode();
            $onField = $response->json("errors.$field") !== null || collect(array_keys((array) $response->json('errors', [])))->contains(fn ($key) => str_starts_with((string) $key, "$field."));
            // a body that is not valid UTF-8 is not JSON at all: it is read as empty, and the answer is the 422 of what it lacks
            if ($status !== 422 || (! $onField && $kind !== 'invalid utf8')) {
                $failures[] = "$field = $kind: $status".($status === 422 ? ' (not on the field)' : '');
            }
        }
    }

    expect($failures)->toBe([], "$route:\n".implode("\n", $failures));
})->with('hostile routes');

test('every field of every action of `POST /work-orders/{id}/transitions`, hostile one at a time, is a 422 on that field, whatever the status of the order', function (): void {
    $failures = [];
    foreach (Workflow::actions() as $action) {
        $body = Flow::body($action, 'open', $this->profile);
        $request = TransitionWorkOrderRequest::create('/x', 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], json_encode(['action' => $action]));
        $fields = array_values(array_filter(array_keys($request->rules()), fn (string $field): bool => $field !== 'action'));
        // the valid body names fields the request takes (the optional ones may be missing from it)
        expect(array_diff(array_keys($body), ['action', 'expected_status', ...$fields]))->toBe([], "the fields of $action");

        foreach ($fields as $field) {
            foreach (['nul', 'huge', 'negative', 'negative huge', 'list', 'object', 'invalid utf8'] as $kind) {
                $response = $this->owner->raw('POST', "/api/v1/work-orders/$this->order/transitions", hostileBody($body, $field, $kind), 'application/json');
                $onField = $response->json("errors.$field") !== null;
                if ($response->getStatusCode() !== 422 || (! $onField && $kind !== 'invalid utf8')) {
                    $failures[] = "$action.$field = $kind: ".$response->getStatusCode();
                }
            }
        }
    }

    expect($failures)->toBe([], implode("\n", $failures));
});

test('the public routes refuse a NUL, a huge number and a list in their fields with a 422 as well', function (): void {
    $anonymous = new Browser($this);
    $anonymous->csrf();

    foreach ([
        ['/api/v1/auth/login', ['email' => "a\u{0000}b@example.test", 'password' => 'x']],
        ['/api/v1/auth/login', ['email' => 'a@example.test', 'password' => 1.0e30]],
        ['/api/v1/auth/forgot-password', ['email' => "a\u{0000}b@example.test"]],
        ['/api/v1/auth/forgot-password', ['email' => ['a@example.test']]],
        ['/api/v1/auth/reset-password', ['token' => "a\u{0000}b", 'email' => 'a@example.test', 'password' => 'x']],
        ['/api/v1/auth/register-company', ['company_name' => "Empresa\u{0000}X", 'name' => 'Ana Souza', 'email' => 'ana@example.test', 'password' => 'uma frase longa e unica para a Ana 2026']],
        ['/api/v1/auth/register-company', ['company_name' => 'Empresa X', 'name' => 'Ana Souza', 'email' => 'ana@example.test', 'password' => 1.0e30]],
    ] as [$uri, $body]) {
        expect($anonymous->post($uri, $body)->getStatusCode())->toBe(422, $uri.' '.json_encode($body));
    }
});
