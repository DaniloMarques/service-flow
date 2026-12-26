<?php

namespace Database\Seeders;

use App\Modules\Catalog\Actions\CreateService;
use App\Modules\Catalog\Actions\CreateServiceCategory;
use App\Modules\Customers\Actions\CreateCustomer;
use App\Modules\Customers\Actions\CreateCustomerAddress;
use App\Modules\Customers\Actions\CreateCustomerAsset;
use App\Modules\Customers\Actions\CreateCustomerContact;
use App\Modules\Identity\Models\CompanyUser;
use App\Modules\Identity\Models\User;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Workforce\Actions\CreateTechnician;
use App\Modules\WorkOrders\Actions\CreateWorkOrder;
use App\Modules\WorkOrders\Actions\TransitionWorkOrder;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Demonstration data for the two fictitious companies of the development seed (`make seed-demo`, BR-WO-16, AC-DSH-03-02): customers, addresses,
 * equipment, services, technicians and about thirty orders each, in every status, with deadlines that have already passed and orders completed in
 * the month and in the month before. SEPARATE from `DevelopmentSeeder` (which stays at two companies and eight people) and local only.
 *
 * Everything goes through the real actions (`CreateCustomer`, `CreateWorkOrder`, `TransitionWorkOrder`...), so the numbers, the history, the audit
 * events and the invariants are the ones the application writes. The one thing the actions cannot do is make a deadline pass: an order cannot be
 * created with a deadline in the past. So each order is made AT THE MOMENT IN THE PAST it was supposed to be created (the clock of the process is
 * moved with `Carbon::setTestNow`, and always put back), with a deadline after that moment that is already behind us now.
 *
 * Idempotent per company (a company that already has demonstration customers is left alone). What it creates is recognised by the markers
 * below and removed by `make seed-demo-reset` (`infra/tools/seed-demo-reset.sql`); the markers are written there too:
 *
 *  - customers: e-mail `*@demo.example.test`; their orders go with them;
 *  - service categories: `sort_order` 777 (and the services in them);
 *
 *  - technicians: phone `551190000nnnn` (the API keeps the country code 55 in front of what is typed) (and the people `demo.tecnico*@example.test`).
 */
class DemoSeeder extends Seeder
{
    public const COMPANIES = ['a' => 'Empresa Demo A', 'b' => 'Empresa Demo B'];

    public const CATEGORY_SORT = 777;

    public const EMAIL_DOMAIN = 'demo.example.test';

    private const CUSTOMERS = [
        ['company', 'Padaria Sol', 'Padaria Sol Ltda', 'Rua Augusta', '1200', 'Consolação', '01304001', 'Dona Marlene Prado', 'Gerente'],
        ['company', 'Condomínio Aurora das Águas Claras', 'Condomínio Aurora', 'Avenida Paulista', '900', 'Bela Vista', '01310100', 'Helena Prado', 'Síndica'],
        ['company', 'Clínica Vida Plena', 'Vida Plena Odontologia', 'Rua Oscar Freire', '350', 'Jardins', '01426001', 'Dr. Renato Siqueira', 'Diretor'],
        ['company', 'Restaurante Sabor da Serra', 'Sabor da Serra', 'Rua Teodoro Sampaio', '77', 'Pinheiros', '05406000', 'Cláudia Mendes', 'Proprietária'],
        ['company', 'Escola Pequeno Aprendiz', 'Colégio Pequeno Aprendiz', 'Rua Vergueiro', '2500', 'Vila Mariana', '04101300', 'Sônia Freitas', 'Coordenadora'],
        ['company', 'Hotel Mirante', 'Mirante Hotelaria', 'Alameda Santos', '1100', 'Cerqueira César', '01419002', 'Paulo Henrique Lacerda', 'Gerente de manutenção'],
        ['company', 'Farmácia Central', 'Drogaria Central', 'Rua da Consolação', '2300', 'Consolação', '01301100', 'Ivone Batista', 'Gerente'],
        ['company', 'Academia Ritmo', 'Ritmo Fitness', 'Avenida Brigadeiro Luís Antônio', '4500', 'Jardim Paulista', '01402002', 'Fábio Nogueira', 'Sócio'],
        ['individual', 'Roberto Camargo', null, 'Rua dos Pinheiros', '540', 'Pinheiros', '05422001', 'Roberto Camargo', 'Titular'],
        ['individual', 'Luciana Tavares de Albuquerque Menezes', null, 'Rua Haddock Lobo', '1010', 'Cerqueira César', '01414002', 'Luciana Tavares', 'Titular'],
        ['individual', 'Antônio Carlos Veloso', null, 'Rua Bela Cintra', '86', 'Consolação', '01415000', 'Antônio Veloso', 'Titular'],
        ['company', 'Mercado do Bairro Estrela', 'Estrela Supermercados', 'Rua Cardeal Arcoverde', '1700', 'Pinheiros', '05407002', 'Wagner Oliveira', 'Gerente'],
    ];

    private const CATEGORIES = [
        'Climatização' => [
            ['Limpeza de ar-condicionado split', 90, 'Higienização completa da evaporadora e da condensadora.', 'Levar bomba de lavagem e aspirador.'],
            ['Instalação de ar-condicionado', 240, 'Instalação de equipamento split com tubulação e dreno.', 'Conferir ponto elétrico dedicado antes da visita.'],
            ['Manutenção preventiva de câmara fria', 120, 'Revisão de compressor, gás, vedação e termostato.', null],
        ],
        'Elétrica' => [
            ['Revisão do quadro de distribuição', 120, 'Reaperto, termografia e identificação dos circuitos.', 'Avisar o cliente do desligamento geral.'],
            ['Troca de luminárias', 60, 'Substituição de luminárias por modelos de LED.', null],
        ],
        'Hidráulica' => [
            ['Desentupimento de esgoto', 90, 'Desobstrução de ramais e caixas de gordura.', null],
            ['Reparo de vazamento', 75, 'Localização e conserto de vazamento aparente.', 'Levar detector acústico.'],
        ],
    ];

    /**
     * The orders of each company: [customer, service, priority, days ago it was created, days from now to the deadline (negative: already past, null:
     * none), the status it ends in, technician (0 to 2), days from now to the visit (for the scheduled ones)].
     *
     * @var list<array{0: int, 1: int, 2: string, 3: float, 4: float|null, 5: string, 6: int, 7?: float}>
     */
    private const ORDERS = [
        // late ones: the deadline has passed and the order is not finished
        [0, 0, 'urgent', 9, -3.5, 'in_progress', 0],
        [1, 3, 'high', 12, -6, 'scheduled', 1, 1],
        [2, 1, 'normal', 8, -1, 'assigned', 2],
        [3, 2, 'urgent', 5, -0.2, 'waiting', 0],
        [4, 4, 'normal', 15, -9, 'open', 0],
        [5, 6, 'high', 7, -2, 'in_progress', 1],
        [6, 2, 'low', 20, -14, 'open', 0],
        // active, on time
        [7, 0, 'normal', 2, 5, 'scheduled', 0, 2],
        [8, 4, 'high', 1, 3, 'scheduled', 1, 0.5],
        [9, 1, 'normal', 3, 7, 'assigned', 2],
        [10, 6, 'low', 1, 10, 'open', 0],
        [11, 5, 'urgent', 4, 2, 'in_progress', 2],
        [0, 3, 'normal', 2, 6, 'waiting', 1],
        [3, 0, 'high', 0.5, 4, 'open', 0],
        [5, 2, 'normal', 6, 12, 'scheduled', 0, 3],
        // active, without a deadline
        [1, 4, 'normal', 3, null, 'open', 0],
        [6, 6, 'low', 5, null, 'assigned', 1],
        [9, 3, 'normal', 4, null, 'in_progress', 1],
        // done this month
        [2, 0, 'normal', 22, 2, 'completed', 0],
        [4, 3, 'high', 18, 4, 'completed', 1],
        [7, 5, 'normal', 14, 3, 'completed', 2],
        [8, 1, 'urgent', 11, 1, 'closed', 0],
        [10, 4, 'normal', 16, 6, 'closed', 1],
        [11, 0, 'low', 9, 5, 'closed', 2],
        [0, 2, 'high', 6, 2, 'completed', 0],
        // done in the month before (out of the default period, in the "Mês anterior" one)
        [3, 3, 'normal', 40, 5, 'closed', 1],
        [5, 0, 'normal', 48, 3, 'closed', 2],
        // cancelled
        [6, 5, 'low', 10, 3, 'cancelled', 0],
        [9, 6, 'normal', 13, 8, 'cancelled', 0],
        // finished a few minutes ago: "completed in the month" has a number on the first days of a month too
        [1, 0, 'normal', 1.1, 5, 'completed', 2],
    ];

    public function run(TenantContext $tenant): void
    {
        if (! app()->environment('local')) {
            throw new RuntimeException('The demonstration seeder runs only in the local environment.');
        }
        $password = (string) config('serviceflow.seed_password');

        foreach (self::COMPANIES as $slug => $name) {
            $owner = User::query()->where('email', "owner.$slug@example.test")->first();
            // The company is found through the link of its owner (the table of companies is closed to a session without a company)
            $companyId = $owner === null ? null : $tenant->runAsAccount((string) $owner->getKey(), fn () => CompanyUser::ofAccount((string) $owner->getKey())->where('role_key', 'owner')->value('company_id'));
            if ($companyId === null) {
                throw new RuntimeException("Run `make seed` first: the company [$name] of the development seed does not exist.");
            }

            $seeded = $tenant->run((string) $companyId, fn (): bool => DB::table('customers')->where('email', 'like', '%@'.self::EMAIL_DOMAIN)->exists(), (string) $owner->getKey(), 'owner');
            if ($seeded) {
                $this->command?->info("Demonstration data of $name already exists: left alone.");

                continue;
            }

            $tenant->run((string) $companyId, function () use ($slug, $owner, $password, $name): void {
                $this->seedCompany($slug, $owner, $password);
                $this->command?->info("Demonstration data created for $name.");
            }, (string) $owner->getKey(), 'owner');
        }
    }

    private function seedCompany(string $slug, User $owner, string $password): void
    {
        $customers = $this->customers($slug);
        $services = $this->services();
        $technicians = $this->technicians($slug, $password);

        $this->orders($owner, $customers, $services, $technicians, $slug);
    }

    /** @return list<array{customer: string, address: string, contact: string, asset: string|null}> */
    private function customers(string $slug): array
    {
        $made = [];
        foreach (self::CUSTOMERS as $n => [$type, $name, $trade, $street, $number, $district, $postal, $contact, $role]) {
            $handle = Str::slug($trade ?? $name, '.');
            $customer = (string) app(CreateCustomer::class)->handle(array_filter([
                'type' => $type,
                'name' => $name,
                'trade_name' => $trade,
                'email' => "$handle.$slug@".self::EMAIL_DOMAIN,
                'phone' => '11'.(string) (3000 + $n * 37).str_pad((string) (1000 + $n * 311), 4, '0', STR_PAD_LEFT),
            ], fn (mixed $value): bool => $value !== null), null)->body['data']['id'];

            $contactId = (string) app(CreateCustomerContact::class)->handle($customer, [
                'name' => $contact, 'role_title' => $role, 'email' => Str::slug($contact, '.')."@$handle.".self::EMAIL_DOMAIN, 'phone' => '119'.str_pad((string) (80000000 + $n * 7919), 8, '0', STR_PAD_LEFT), 'is_primary' => true,
            ])->getKey();
            $address = (string) app(CreateCustomerAddress::class)->handle($customer, [
                'label' => $type === 'company' ? 'Sede' : 'Residência', 'street' => $street, 'number' => $number, 'district' => $district, 'city' => 'São Paulo', 'state' => 'SP',
                'postal_code' => $postal, 'access_notes' => $n % 3 === 0 ? 'Entrar pela portaria de serviço e avisar a recepção.' : null, 'is_primary' => true,
            ])->getKey();
            $asset = $type === 'company' && $n % 2 === 0
                ? (string) app(CreateCustomerAsset::class)->handle($customer, ['asset_type' => 'Split 18000 BTU', 'brand' => ['Springer', 'Samsung', 'LG'][$n % 3], 'model' => 'Inverter '.(9000 + $n * 1000), 'serial_number' => 'DEMO-'.strtoupper(Str::random(8))])->getKey()
                : null;

            $made[] = ['customer' => $customer, 'address' => $address, 'contact' => $contactId, 'asset' => $asset];
        }

        return $made;
    }

    /** @return list<string> the ids, in the order of `CATEGORIES` */
    private function services(): array
    {
        $ids = [];
        foreach (self::CATEGORIES as $name => $services) {
            $category = app(CreateServiceCategory::class)->handle(['name' => $name, 'sort_order' => self::CATEGORY_SORT])->getKey();
            foreach ($services as [$serviceName, $minutes, $description, $instructions]) {
                $ids[] = (string) app(CreateService::class)->handle([
                    'category_id' => (string) $category, 'name' => $serviceName, 'description' => $description, 'instructions' => $instructions, 'estimated_duration_minutes' => $minutes,
                ])->getKey();
            }
        }

        return $ids;
    }

    /** @return list<string> three profiles: the technician of the development seed and two new people */
    private function technicians(string $slug, string $password): array
    {
        $profiles = [];
        $seeded = User::query()->where('email', "technician.$slug@example.test")->firstOrFail();
        $people = [[$seeded, 'Jonas Albuquerque'], [null, 'Marcos Vinícius Teixeira'], [null, 'Patrícia Gomes']];

        foreach ($people as $n => [$user, $name]) {
            if ($user === null) {
                $user = User::query()->create(['name' => $name, 'email' => 'demo.tecnico'.($n + 1).".$slug@example.test", 'password' => $password]);
                CompanyUser::query()->create(['user_id' => $user->getKey(), 'role_key' => 'technician']);
            }
            $profiles[] = (string) app(CreateTechnician::class)->handle(['user_id' => (string) $user->getKey(), 'phone' => '1190000'.str_pad((string) ($n + ($slug === 'a' ? 1 : 4)), 4, '0', STR_PAD_LEFT)])->getKey();
        }

        return $profiles;
    }

    /**
     * @param  list<array{customer: string, address: string, contact: string, asset: string|null}>  $customers
     * @param  list<string>  $services
     * @param  list<string>  $technicians
     */
    private function orders(User $owner, array $customers, array $services, array $technicians, string $slug): void
    {
        $now = CarbonImmutable::now();
        try {
            foreach (self::ORDERS as $n => $spec) {
                // company B is a smaller business: one order in four is not there, so the two panels show different numbers
                if ($slug === 'b' && $n % 4 === 3) {
                    continue;
                }
                [$customerIndex, $serviceIndex, $priority, $createdDaysAgo, $dueInDays, $status, $technicianIndex] = $spec;
                $customer = $customers[$customerIndex % count($customers)];
                $service = $services[$serviceIndex % count($services)];
                $created = $now->subSeconds((int) ($createdDaysAgo * 86400));

                $this->at($created);
                $id = (string) app(CreateWorkOrder::class)->handle($owner, array_filter([
                    'customer_id' => $customer['customer'], 'address_id' => $customer['address'], 'contact_id' => $customer['contact'], 'asset_id' => $customer['asset'],
                    'service_id' => $service, 'priority' => $priority, 'description' => self::DESCRIPTIONS[$serviceIndex % count(self::DESCRIPTIONS)],
                    'due_at' => $dueInDays === null ? null : $now->addSeconds((int) ($dueInDays * 86400))->format('Y-m-d\TH:i:s\Z'),
                ], fn (mixed $value): bool => $value !== null), (string) Str::uuid())->body['data']['id'];

                $this->advance($owner, $id, $status, $technicians[$technicianIndex], $created, $now, $spec[7] ?? 1.0);
            }
        } finally {
            Carbon::setTestNow();
            CarbonImmutable::setTestNow();
        }
    }

    /** One problem per service, in the order of `CATEGORIES`, so what was reported matches what was asked for. */
    private const DESCRIPTIONS = [
        'O equipamento não gela direito e solta cheiro de mofo ao ligar.',
        'Instalar um split novo na sala de atendimento, com ponto de dreno.',
        'A câmara fria não mantém a temperatura e o compressor desarma.',
        'Disjuntor desarma com frequência e há cheiro de queimado no quadro.',
        'Trocar as lâmpadas fluorescentes do salão por modelos de LED.',
        'Ralo da cozinha entupido, com retorno de esgoto.',
        'Vazamento aparente sob a pia, com infiltração na parede.',
    ];

    /** Takes the order from `open` to the status it ends in, one real transition after the other, each at a moment of its own in the past. */
    private function advance(User $owner, string $id, string $status, string $technician, CarbonImmutable $created, CarbonImmutable $now, float $visitInDays): void
    {
        $steps = match ($status) {
            'open' => [],
            'assigned' => ['assign'],
            'scheduled' => ['assign', 'schedule'],
            'in_progress' => ['assign', 'start'],
            'waiting' => ['assign', 'start', 'pause'],
            'completed' => ['assign', 'start', 'complete'],
            'closed' => ['assign', 'start', 'complete', 'close'],
            'cancelled' => ['cancel'],
        };
        $current = 'open';
        $at = $created;
        foreach ($steps as $step) {
            // two hours after the creation for the first step, then a day for the start, two hours of work, a day to close; never after now
            $at = min($now->subMinutes(5), match ($step) {
                'assign', 'cancel' => $created->addHours(2),
                'schedule' => $at->addHour(),
                'start' => $created->addDay(),
                'pause' => $at->addHours(1),
                'complete' => $at->addHours(2),
                'close' => $at->addDay(),
            });
            $this->at($at);
            $body = ['expected_status' => $current, ...match ($step) {
                'assign' => ['technician_id' => $technician],
                'schedule' => ['scheduled_at' => $now->addSeconds((int) ($visitInDays * 86400))->setTime(9 + (crc32($id) % 8), 0)->format('Y-m-d\TH:i:s\Z')],
                'pause' => ['waiting_reason' => 'awaiting_parts', 'note' => 'Peça encomendada, prevista para a semana que vem.'],
                'complete' => ['result_summary' => 'Serviço executado, equipamento testado e cliente informado.', 'outcome' => 'resolved'],
                'cancel' => ['reason' => 'O cliente desistiu do serviço.'],
                default => [],
            }];
            $current = app(TransitionWorkOrder::class)->handle($owner, $id, $step, $body)->status;
        }
    }

    private function at(CarbonImmutable $moment): void
    {
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);
    }
}
