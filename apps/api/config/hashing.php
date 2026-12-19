<?php

// Passwords use Argon2id (auth-authz.md 4): no 72 byte truncation (the contract allows 128 characters) and
// memory hard. Hashes of another algorithm still verify and are rehashed at the next sign in. BCRYPT/ARGON values are lowered only in the test environment (phpunit.xml).
return [

    'driver' => env('HASH_DRIVER', 'argon2id'),

    'bcrypt' => [
        'rounds' => env('BCRYPT_ROUNDS', 12),
        'verify' => env('HASH_VERIFY', false),
        'limit' => env('BCRYPT_LIMIT'),
    ],

    'argon' => [
        'memory' => env('ARGON_MEMORY', 65536),
        'threads' => env('ARGON_THREADS', 1),
        'time' => env('ARGON_TIME', 4),
        'verify' => env('HASH_VERIFY', false),
    ],

    'rehash_on_login' => true,

];
