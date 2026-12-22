<?php

namespace App\Modules\Customers\Documents;

use Illuminate\Validation\ValidationException;

/**
 * A valid CPF or CNPJ (BR-CUS-02, BR-CUS-03): the normalized characters and which of the two it is. It is built only from a
 * value that passed the check digits, and it never appears in an error, a log or an audit event (BR-CUS-04): every failure here
 * is a field error CODE, not the value.
 *
 * CNPJ (confirmed against the Receita Federal FAQ and the Serpro note): 14 characters, the
 * first 12 digits or capital letters, the last 2 numeric check digits. The check digits keep the modulus 11 of the numeric CNPJ,
 * weights 2 to 9 from the right, but each character counts as its ASCII code minus 48 ("A" is 17). A numeric CNPJ is therefore
 * validated exactly as before. The check digit is 0 when the remainder is 0 or 1, otherwise 11 minus the remainder.
 */
final readonly class DocumentNumber
{
    public const CPF = 'cpf';

    public const CNPJ = 'cnpj';

    private function __construct(public string $value, public string $kind) {}

    /** Drops the mask and the blanks and upper-cases the letters of the alphanumeric CNPJ. */
    public static function normalize(string $raw): string
    {
        return strtoupper((string) preg_replace('/[\s.\-\/]/', '', $raw));
    }

    /** The document if it is a valid CPF or a valid CNPJ, whichever it is; null otherwise. */
    public static function tryParse(string $raw): ?self
    {
        $value = self::normalize($raw);

        return match (true) {
            self::isValidCpf($value) => new self($value, self::CPF),
            self::isValidCnpj($value) => new self($value, self::CNPJ),
            default => null,
        };
    }

    /**
     * The document of a customer of the given type: CPF for `individual`, CNPJ for `company`.
     *
     * @throws ValidationException `document_type_mismatch` for a valid document of the other kind, `document_invalid` otherwise
     */
    public static function forCustomerType(string $type, string $raw): self
    {
        $document = self::tryParse($raw);
        $expected = $type === 'company' ? self::CNPJ : self::CPF;

        if ($document === null) {
            throw ValidationException::withMessages(['document' => ['document_invalid']]);
        }
        if ($document->kind !== $expected) {
            throw ValidationException::withMessages(['document' => ['document_type_mismatch']]);
        }

        return $document;
    }

    /**
     * `***.***.789-**` for a CPF and `**.***.678/0001-**` for a CNPJ: the check digits and the start stay hidden. The CPF shows only the last
     * three digits of its base (the six digits of BR-CUS-09 left 1000 candidates; three leave a million).
     */
    public function masked(): string
    {
        $v = $this->value;

        return $this->kind === self::CPF
            ? '***.***.'.substr($v, 6, 3).'-**'
            : '**.***.'.substr($v, 5, 3).'/'.substr($v, 8, 4).'-**';
    }

    /** `123.456.789-09` or `12.345.678/0001-95`. */
    public function formatted(): string
    {
        $v = $this->value;

        return $this->kind === self::CPF
            ? substr($v, 0, 3).'.'.substr($v, 3, 3).'.'.substr($v, 6, 3).'-'.substr($v, 9, 2)
            : substr($v, 0, 2).'.'.substr($v, 2, 3).'.'.substr($v, 5, 3).'/'.substr($v, 8, 4).'-'.substr($v, 12, 2);
    }

    public static function isValidCpf(string $value): bool
    {
        if (preg_match('/^\d{11}$/', $value) !== 1 || preg_match('/^(\d)\1{10}$/', $value) === 1) {
            return false;
        }

        foreach ([9, 10] as $length) {
            $sum = 0;
            for ($i = 0; $i < $length; $i++) {
                $sum += (int) $value[$i] * ($length + 1 - $i);
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ((int) $value[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }

    public static function isValidCnpj(string $value): bool
    {
        if (preg_match('/^[0-9A-Z]{12}\d{2}$/', $value) !== 1 || preg_match('/^(.)\1{13}$/', $value) === 1) {
            return false;
        }

        foreach ([12, 13] as $length) {
            $sum = 0;
            $weight = 2;
            for ($i = $length - 1; $i >= 0; $i--) {
                $sum += (ord($value[$i]) - 48) * $weight;
                $weight = $weight === 9 ? 2 : $weight + 1;
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ((int) $value[$length] !== $digit) {
                return false;
            }
        }

        return true;
    }
}
