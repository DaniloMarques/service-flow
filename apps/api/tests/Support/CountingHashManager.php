<?php

namespace Tests\Support;

use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\Hash;

/** Counts password verifications, to prove that the work of a login does not depend on the e-mail. */
final class CountingHashManager extends HashManager
{
    public static int $checks = 0;

    public static function install(): void
    {
        self::$checks = 0;
        app()->instance('hash', new self(app()));
        Hash::clearResolvedInstance('hash');
    }

    public function check($value, $hashedValue, array $options = [])
    {
        self::$checks++;

        return parent::check($value, $hashedValue, $options);
    }
}
