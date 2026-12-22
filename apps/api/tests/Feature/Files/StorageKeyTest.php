<?php

use App\Modules\Files\Storage\StorageKey;
use App\Modules\Tenancy\Exceptions\NoTenantContext;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Str;
use Tests\Support\Cleanup;
use Tests\Support\Tenants;

// ARQ-10, ISO-57 and ISO-58 base (multi-tenancy.md 7): keys are built on the server, from ids, under the tenant prefix.

beforeEach(function (): void {
    Cleanup::all();
    $this->a = Tenants::create('Empresa A');
    $this->b = Tenants::create('Empresa B');
});

afterEach(fn () => Cleanup::all());

function keysOf(object $tenant, Closure $callback): mixed
{
    return app(TenantContext::class)->run($tenant->id(), fn () => $callback(app(StorageKey::class)));
}

test('attachment and branding keys are companies/{company_id}/... from ids only', function (): void {
    $order = (string) Str::uuid7();
    $attachment = (string) Str::uuid7();

    expect(keysOf($this->a, fn (StorageKey $keys) => $keys->attachment($order, $attachment)))
        ->toBe("companies/{$this->a->id()}/work-orders/$order/attachments/$attachment")
        ->and(keysOf($this->b, fn (StorageKey $keys) => $keys->branding($attachment)))
        ->toBe("companies/{$this->b->id()}/branding/$attachment");
});

test('a file name, a path or a prefix of another company cannot enter a key', function (): void {
    keysOf($this->a, function (StorageKey $keys): void {
        foreach (['../x', 'companies/other/x', 'a/b', 'report.pdf', '', "{$this->b->id()}/../x"] as $hostile) {
            expect(fn () => $keys->attachment($hostile, (string) Str::uuid7()))->toThrow(InvalidArgumentException::class)
                ->and(fn () => $keys->attachment((string) Str::uuid7(), $hostile))->toThrow(InvalidArgumentException::class)
                ->and(fn () => $keys->branding($hostile))->toThrow(InvalidArgumentException::class);
        }
    });
});

test('assertOwned accepts the own prefix only: another company, a missing slash and traversal are refused (ISO-58)', function (): void {
    $own = keysOf($this->a, fn (StorageKey $keys) => $keys->attachment((string) Str::uuid7(), (string) Str::uuid7()));
    $foreign = keysOf($this->b, fn (StorageKey $keys) => $keys->attachment((string) Str::uuid7(), (string) Str::uuid7()));

    keysOf($this->a, function (StorageKey $keys) use ($own, $foreign): void {
        expect($keys->owns($own))->toBeTrue()
            ->and($keys->owns($foreign))->toBeFalse()
            ->and($keys->owns('companies/'.$this->a->id()))->toBeFalse()
            ->and($keys->owns('companies/'.$this->a->id().'/../'.$this->b->id().'/x'))->toBeFalse()
            ->and($keys->owns('companies/'.$this->a->id().'//x'))->toBeFalse()
            ->and($keys->owns('x/companies/'.$this->a->id().'/y'))->toBeFalse();

        $keys->assertOwned($own);
        expect(fn () => $keys->assertOwned($foreign))->toThrow(LogicException::class);
    });
});

test('without a tenant context no key is built', function (): void {
    expect(fn () => app(StorageKey::class)->branding((string) Str::uuid7()))->toThrow(NoTenantContext::class);
});
