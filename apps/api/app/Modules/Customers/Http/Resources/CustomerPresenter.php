<?php

namespace App\Modules\Customers\Http\Resources;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Modules\Customers\Models\CustomerAsset;
use App\Modules\Customers\Models\CustomerContact;
use App\Support\Http\Instant;

/**
 * The customer and its parts as the contract writes them (CustomerSummary, CustomerDetail, CustomerContact, CustomerAddress,
 * CustomerAsset). The document is only ever the mask (BR-CUS-09); the clear value has its own endpoint. `internal_notes` goes
 * out only in the detail, which only `customers.view` reaches (BR-CUS-14).
 */
final class CustomerPresenter
{
    /** @return array<string, mixed> */
    public static function summary(Customer $customer, int $activeOrders): array
    {
        return [
            'id' => (string) $customer->getKey(),
            'type' => $customer->type,
            'name' => $customer->name,
            'trade_name' => $customer->trade_name,
            'email' => $customer->email,
            'phone' => $customer->phone,
            'primary_city' => self::primary($customer, 'city'),
            'primary_state' => self::primary($customer, 'state'),
            'active_orders_count' => $activeOrders,
            'archived_at' => Instant::formatOrNull($customer->deleted_at),
        ];
    }

    /**
     * Needs the `contacts`, `addresses` and `assets` relations loaded.
     *
     * @return array<string, mixed>
     */
    public static function detail(Customer $customer, int $activeOrders): array
    {
        return [
            ...self::summary($customer, $activeOrders),
            'document_masked' => $customer->document()?->masked(),
            'has_document' => $customer->document_encrypted !== null,
            'internal_notes' => $customer->internal_notes,
            'contacts' => $customer->contacts->map(fn (CustomerContact $contact): array => self::contact($contact))->all(),
            'addresses' => $customer->addresses->map(fn (CustomerAddress $address): array => self::address($address))->all(),
            'assets' => $customer->assets->map(fn (CustomerAsset $asset): array => self::asset($asset))->all(),
            'created_at' => Instant::format($customer->created_at),
            'updated_at' => Instant::format($customer->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function contact(CustomerContact $contact): array
    {
        return [
            'id' => (string) $contact->getKey(),
            'customer_id' => (string) $contact->customer_id,
            'name' => $contact->name,
            'role_title' => $contact->role_title,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'is_primary' => $contact->is_primary,
            'created_at' => Instant::format($contact->created_at),
            'updated_at' => Instant::format($contact->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function address(CustomerAddress $address): array
    {
        return [
            'id' => (string) $address->getKey(),
            'customer_id' => (string) $address->customer_id,
            'label' => $address->label,
            'street' => $address->street,
            'number' => $address->number,
            'complement' => $address->complement,
            'district' => $address->district,
            'city' => $address->city,
            'state' => $address->state,
            'postal_code' => $address->postal_code,
            'country' => $address->country,
            'access_notes' => $address->access_notes,
            'is_primary' => $address->is_primary,
            'created_at' => Instant::format($address->created_at),
            'updated_at' => Instant::format($address->updated_at),
        ];
    }

    /** @return array<string, mixed> */
    public static function asset(CustomerAsset $asset): array
    {
        return [
            'id' => (string) $asset->getKey(),
            'customer_id' => (string) $asset->customer_id,
            'asset_type' => $asset->asset_type,
            'brand' => $asset->brand,
            'model' => $asset->model,
            'serial_number' => $asset->serial_number,
            'notes' => $asset->notes,
            'installed_on' => $asset->installed_on?->format('Y-m-d'),
            'installation_address_id' => $asset->installation_address_id,
            'created_at' => Instant::format($asset->created_at),
            'updated_at' => Instant::format($asset->updated_at),
        ];
    }

    /** The city or state of the primary address: a column of the list query, or read from the loaded addresses (detail). */
    private static function primary(Customer $customer, string $column): ?string
    {
        if (array_key_exists($column === 'city' ? 'primary_city' : 'primary_state', $customer->getAttributes())) {
            $value = $customer->getAttribute('primary_'.$column);

            return is_string($value) ? $value : null;
        }

        if (! $customer->relationLoaded('addresses')) {
            return null;
        }

        /** @var CustomerAddress|null $primary */
        $primary = $customer->addresses->firstWhere('is_primary', true);

        return $primary?->getAttribute($column);
    }
}
