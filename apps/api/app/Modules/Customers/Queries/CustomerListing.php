<?php

namespace App\Modules\Customers\Queries;

use App\Modules\Customers\Models\Customer;
use App\Modules\Customers\Models\CustomerAddress;
use App\Support\Http\Listing\PageQuery;
use App\Support\Http\Listing\Sorting;
use Illuminate\Database\Eloquent\Builder;

/**
 * The list of SCR-14 (US-CUS-08): the customers of the company with the city of the primary address. The search is a trigram
 * pattern over `search_text` (name, trade name, e-mail, phone), written to use the GIN index; the document is never searched here.
 */
final class CustomerListing
{
    /**
     * @param  array<string, mixed>  $filters  validated: search, type, include_archived
     * @return Builder<Customer>
     */
    public function filtered(array $filters, PageQuery $page): Builder
    {
        $query = $this->base();

        if (filter_var($filters['include_archived'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $query->withTrashed();
        }
        if (isset($filters['type'])) {
            $query->where('customers.type', $filters['type']);
        }
        if (isset($filters['search']) && trim((string) $filters['search']) !== '') {
            $this->search($query, trim((string) $filters['search']));
        }

        Sorting::apply($query, $page->sorts, ['name' => 'customers.name', 'created_at' => 'customers.created_at'], 'customers.id');

        return $query;
    }

    /**
     * The customers with the city and state of the primary address, as one query (no N+1, NFR-PERF-05).
     *
     * @return Builder<Customer>
     */
    public function base(): Builder
    {
        return Customer::query()
            ->select('customers.*')
            ->selectSub($this->primaryAddress('city'), 'primary_city')
            ->selectSub($this->primaryAddress('state'), 'primary_state');
    }

    /**
     * A term is a fragment of the text, any case. A term that looks like a phone number (digits and separators) also matches the
     * digits alone, because the phone is stored as digits with the country code.
     *
     * @param  Builder<Customer>  $query
     */
    private function search(Builder $query, string $term): void
    {
        $like = fn (string $text): string => '%'.addcslashes($text, '\\%_').'%';

        $query->where(function (Builder $q) use ($term, $like): void {
            $q->where('customers.search_text', 'like', $like(mb_strtolower($term)));

            $digits = (string) preg_replace('/\D/', '', $term);
            if (strlen($digits) >= 4 && preg_match('/^[\d\s().+\-]+$/', $term) === 1) {
                $q->orWhere('customers.search_text', 'like', $like($digits));
            }
        });
    }

    /** @return Builder<CustomerAddress> */
    private function primaryAddress(string $column): Builder
    {
        return CustomerAddress::query()
            ->select($column)
            ->whereColumn('customer_addresses.customer_id', 'customers.id')
            ->where('customer_addresses.is_primary', true)
            ->limit(1);
    }
}
