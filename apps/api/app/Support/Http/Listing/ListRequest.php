<?php

namespace App\Support\Http\Listing;

use App\Support\Http\RejectsUnsafeText;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Base of the Form Request of an offset paginated list (conventions.md 4 and 5): `page`, `per_page` (1 to 100, more is a
 * 422 and never a silent cut), `sort` over the fields the list declares, and the filters the list declares. A query
 * parameter that is not a rule is ignored, so old links and prefetch keep working; a known one with a bad value is a 422.
 *
 * A list extends this, names its sortable fields, its default sort and its filter rules, and passes `pageQuery()` and
 * `filters()` to its query object. The authorization of the list is the route (permission middleware), not this class.
 */
abstract class ListRequest extends FormRequest
{
    use RejectsUnsafeText;

    public const DEFAULT_PER_PAGE = 25;

    public const MAX_PER_PAGE = 100;

    /** Rule of a `search` filter (conventions.md 5): at least 2 characters. */
    public const SEARCH = ['sometimes', 'string', 'min:2', 'max:100'];

    /** Rule of an `include_archived` or `include_inactive` filter; read it with `flag()`. */
    public const FLAG = ['sometimes', 'in:true,false,1,0'];

    /** @return list<string> the names (API side) that `sort` may use */
    abstract protected function sortableFields(): array;

    /** Default `sort`, for example "-created_at" (the `id` tie-break is always added). */
    abstract protected function defaultSort(): string;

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
            'page' => ['sometimes', 'integer', 'between:1,1000000'],
            'per_page' => ['sometimes', 'integer', 'between:1,'.self::MAX_PER_PAGE],
            // `bail`: `sort[]=name` is an array, and the check below only knows a string
            'sort' => ['bail', 'sometimes', 'string', 'max:200', function (string $attribute, mixed $value, callable $fail): void {
                if (! is_string($value) || ! Sorting::isValid($value, $this->sortableFields())) {
                    $fail('invalid_choice');
                }
            }],
            ...$this->filterRules(),
        ];
    }

    public function pageQuery(): PageQuery
    {
        return new PageQuery(
            page: (int) $this->validated('page', 1),
            perPage: (int) $this->validated('per_page', self::DEFAULT_PER_PAGE),
            sorts: Sorting::parse((string) $this->validated('sort', $this->defaultSort())),
        );
    }

    /**
     * The validated filters only (no page, per_page or sort).
     *
     * @return array<string, mixed>
     */
    public function filters(): array
    {
        return array_diff_key($this->validated(), array_flip(['page', 'per_page', 'sort']));
    }

    /** A true or false filter, absent meaning false. */
    public function flag(string $name): bool
    {
        return filter_var($this->validated($name, false), FILTER_VALIDATE_BOOLEAN);
    }

    /**
     * A filter with several values separated by comma (`status=open,assigned`), empty when absent.
     *
     * @return list<string>
     */
    public function csv(string $name): array
    {
        $value = $this->validated($name);

        return is_string($value) && $value !== '' ? array_values(array_filter(explode(',', $value), fn (string $part): bool => $part !== '')) : [];
    }
}
