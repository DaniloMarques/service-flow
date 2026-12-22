<?php

namespace App\Modules\WorkOrders\Http\Requests;

use App\Modules\WorkOrders\Support\WorkOrderStatuses;

/** The rules of the filters that the lists and the board of orders share (the same words in the same places, conventions.md 5). */
final class OrderFilterRules
{
    public const PRIORITIES = ['low', 'normal', 'high', 'urgent'];

    /** @return array<string, list<mixed>> */
    public static function common(): array
    {
        return [
            'search' => ['sometimes', 'string', 'min:1', 'max:100'],
            'priority' => self::priority(),
            'technician_id' => ['sometimes', 'uuid'],
            'service_id' => ['sometimes', 'uuid'],
        ];
    }

    /** @return list<mixed> */
    public static function status(): array
    {
        return ['bail', 'sometimes', 'string', 'max:200', self::listOf(WorkOrderStatuses::ALL)];
    }

    /** @return list<mixed> */
    public static function priority(): array
    {
        return ['bail', 'sometimes', 'string', 'max:100', self::listOf(self::PRIORITIES)];
    }

    /**
     * The lists that come as text (`status=open,assigned`) as arrays, so that the queries read lists.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public static function parsed(array $filters): array
    {
        foreach (['status', 'priority'] as $field) {
            if (isset($filters[$field])) {
                $filters[$field] = array_values(array_filter(explode(',', (string) $filters[$field]), fn (string $part): bool => $part !== ''));
            }
        }
        if (isset($filters['search'])) {
            $filters['search'] = trim((string) $filters['search']);
        }

        return $filters;
    }

    /**
     * A comma separated list whose every element is one of the values (and none repeated).
     *
     * @param  list<string>  $allowed
     */
    private static function listOf(array $allowed): callable
    {
        return function (string $attribute, mixed $value, callable $fail) use ($allowed): void {
            $parts = is_string($value) ? explode(',', $value) : [];
            if ($parts === [] || array_diff($parts, $allowed) !== [] || count($parts) !== count(array_unique($parts))) {
                $fail('invalid_choice');
            }
        };
    }
}
