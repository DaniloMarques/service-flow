<?php

namespace App\Modules\Identity\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

/**
 * One remembered device of an account. Global table like users: reached only through
 * RememberTokens, by primary key, and only the SHA-256 of the secret is stored.
 */
class RememberToken extends Model
{
    use HasUuids;

    public $timestamps = false;

    protected $table = 'user_remember_tokens';

    protected $fillable = ['user_id', 'token_hash', 'issued_at', 'expires_at'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'expires_at' => 'datetime', 'last_used_at' => 'datetime', 'created_at' => 'datetime'];
    }
}
