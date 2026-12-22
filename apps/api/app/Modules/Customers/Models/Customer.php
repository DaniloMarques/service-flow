<?php

namespace App\Modules\Customers\Models;

use App\Modules\Customers\Documents\DocumentNumber;
use App\Modules\Tenancy\Concerns\BelongsToTenant;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A customer of the company, person or business (data-model.md 7.10, BR-CUS-01). The document is never a plain column: it is
 * `document_encrypted` (cipher text) and `document_hash` (blind hash for the exact search and the uniqueness, BR-CUS-04), and
 * both stay out of every serialization. Archiving is a soft delete; an archived customer is still readable.
 *
 * @property string|null $document_encrypted
 * @property Carbon|null $deleted_at
 * @property Carbon $created_at
 * @property Carbon $updated_at
 */
class Customer extends Model
{
    use BelongsToTenant, HasUuids, SoftDeletes;

    public const INDIVIDUAL = 'individual';

    public const COMPANY = 'company';

    protected $fillable = ['type', 'name', 'trade_name', 'document_encrypted', 'document_hash', 'document_hash_version', 'email', 'phone', 'internal_notes', 'created_by'];

    protected $hidden = ['document_encrypted', 'document_hash', 'search_text'];

    protected function casts(): array
    {
        return ['document_encrypted' => 'encrypted'];
    }

    /** The document in the clear (decrypted by the cast); null when the customer has none. Only for masking or for the reveal. */
    public function document(): ?DocumentNumber
    {
        $value = $this->document_encrypted;

        return is_string($value) ? DocumentNumber::tryParse($value) : null;
    }

    /** @return HasMany<CustomerContact, $this> */
    public function contacts(): HasMany
    {
        return $this->hasMany(CustomerContact::class)->orderByDesc('is_primary')->orderBy('name')->orderBy('id');
    }

    /** @return HasMany<CustomerAddress, $this> */
    public function addresses(): HasMany
    {
        return $this->hasMany(CustomerAddress::class)->orderByDesc('is_primary')->orderBy('label')->orderBy('id');
    }

    /** @return HasMany<CustomerAsset, $this> */
    public function assets(): HasMany
    {
        return $this->hasMany(CustomerAsset::class)->orderBy('asset_type')->orderBy('id');
    }
}
