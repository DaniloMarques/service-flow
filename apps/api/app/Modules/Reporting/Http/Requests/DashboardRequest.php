<?php

namespace App\Modules\Reporting\Http\Requests;

use App\Modules\Reporting\Support\DashboardFilters;
use App\Modules\Tenancy\Models\Company;
use App\Modules\Tenancy\TenantContext;
use App\Modules\WorkOrders\Http\Requests\OrderFilterRules;
use App\Support\Http\RejectsUnsafeText;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

/**
 * Query of `GET /dashboard` (getDashboard): the period in dates of the company (default: the first day of the month until today, at most 366
 * days, `from` not after `to`; anything else is a 422 `out_of_range`), and the technician, service and priority filters. The technician filter is
 * refused to the Technician by the action (403), not here: the answer depends on the role, not on the shape of the value.
 */
class DashboardRequest extends FormRequest
{
    use RejectsUnsafeText;

    public const MAX_DAYS = 366;

    public function authorize(): bool
    {
        return true;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $date = ['bail', 'sometimes', 'string', 'date_format:Y-m-d', 'after_or_equal:2000-01-01', 'before_or_equal:2100-12-31'];

        return [
            'from' => $date,
            'to' => $date,
            'technician_id' => ['sometimes', 'uuid'],
            'service_id' => ['sometimes', 'uuid'],
            'priority' => OrderFilterRules::priority(),
        ];
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            if ($validator->errors()->hasAny(['from', 'to'])) {
                return;
            }

            $period = $this->period();
            $from = CarbonImmutable::parse($period['from']);
            $to = CarbonImmutable::parse($period['to']);
            // "At most 366 days" counts both ends: the 366 calendar days of a leap year are allowed, a 367th is not
            if ($to < $from || (int) $from->diffInDays($to) + 1 > self::MAX_DAYS) {
                $validator->errors()->add($this->has('to') ? 'to' : 'from', 'out_of_range');
            }
        }];
    }

    public function filters(): DashboardFilters
    {
        $period = $this->period();
        $priorities = OrderFilterRules::parsed($this->validated())['priority'] ?? [];

        return new DashboardFilters(
            $period['from'],
            $period['to'],
            $this->timezone(),
            $this->validated('technician_id'),
            $this->validated('service_id'),
            $priorities,
        );
    }

    /** @return array{from: string, to: string} */
    private function period(): array
    {
        $today = CarbonImmutable::now($this->timezone());

        return [
            'from' => (string) ($this->input('from') ?? $today->startOfMonth()->format('Y-m-d')),
            'to' => (string) ($this->input('to') ?? $today->format('Y-m-d')),
        ];
    }

    private function timezone(): string
    {
        return (string) (Company::query()->whereKey(app(TenantContext::class)->id())->value('timezone') ?? 'UTC');
    }
}
