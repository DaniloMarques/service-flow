<?php

namespace App\Support\Http\Listing;

use App\Support\Http\RejectsUnsafeText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base of the Form Request of a cursor paginated list: timelines, comments and board columns (conventions.md 4). `limit`
 * is 1 to 100 (more is a 422) and `cursor` is the opaque token of the previous page. The order of these lists is fixed by
 * the operation, so there is no `sort`.
 */
abstract class CursorRequest extends FormRequest
{
    use RejectsUnsafeText;

    public const DEFAULT_LIMIT = 25;

    public const MAX_LIMIT = 100;

    /** @return array<string, mixed> validation rules of the filters of this list */
    protected function filterRules(): array
    {
        return [];
    }

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'limit' => ['sometimes', 'integer', 'between:1,'.self::MAX_LIMIT],
            'cursor' => ['sometimes', 'string', 'max:512'],
            ...$this->filterRules(),
        ];
    }

    public function cursorQuery(): CursorQuery
    {
        $cursor = $this->validated('cursor');

        return new CursorQuery(
            limit: (int) $this->validated('limit', self::DEFAULT_LIMIT),
            cursor: is_string($cursor) && $cursor !== '' ? $cursor : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return array_diff_key($this->validated(), array_flip(['limit', 'cursor']));
    }
}
