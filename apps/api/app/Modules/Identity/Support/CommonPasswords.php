<?php

namespace App\Modules\Identity\Support;

/**
 * Local list of common passwords (ADR-0016): always on, offline, deterministic. Besides the file it
 * refuses obvious patterns: one short unit repeated, and straight runs such as "123456789012".
 */
final class CommonPasswords
{
    /** @var array<string, true>|null */
    private static ?array $set = null;

    public function contains(string $password): bool
    {
        $normalized = mb_strtolower($password);

        return isset($this->set()[$normalized]) || $this->isRepetition($normalized) || $this->isRun($normalized);
    }

    /** For tests that point the policy at another file. */
    public static function flush(): void
    {
        self::$set = null;
    }

    /** @return array<string, true> */
    private function set(): array
    {
        if (self::$set !== null) {
            return self::$set;
        }

        $path = (string) config('serviceflow.passwords.common_list');
        $lines = is_readable($path) ? (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];

        $set = [];
        foreach ($lines as $line) {
            if ($line !== '' && $line[0] !== '#') {
                $set[$line] = true;
            }
        }

        return self::$set = $set;
    }

    private function isRepetition(string $value): bool
    {
        return preg_match('/^(.{1,4})\1+$/u', $value) === 1;
    }

    private function isRun(string $value): bool
    {
        $codes = array_map('mb_ord', mb_str_split($value));
        if (count($codes) < 6) {
            return false;
        }

        $step = $codes[1] - $codes[0];
        if (abs($step) !== 1) {
            return false;
        }

        foreach ($codes as $i => $code) {
            if ($i > 0 && $code - $codes[$i - 1] !== $step) {
                return false;
            }
        }

        return true;
    }
}
