<?php

namespace App\Modules\Reporting\Support;

use Carbon\CarbonImmutable;

/**
 * What one dashboard request asks for, with the defaults filled in (BR-DASH-00): the period as two calendar dates of the company, the optional
 * technician, service and priorities. `fingerprint` is what the cache key keeps of it: the dates are the resolved ones, so "the month so far"
 * of two different days is two different keys.
 */
final class DashboardFilters
{
    /**
     * @param  list<string>  $priorities
     */
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly string $timezone,
        public readonly ?string $technicianId,
        public readonly ?string $serviceId,
        public readonly array $priorities,
    ) {}

    /** The first instant of the period, in UTC: midnight of `from` in the time zone of the company (BR-DASH-00 b). */
    public function start(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->from, $this->timezone)->startOfDay()->utc();
    }

    /** The end of the period, exclusive: midnight after `to`, in the time zone of the company, in UTC. */
    public function end(): CarbonImmutable
    {
        return CarbonImmutable::parse($this->to, $this->timezone)->addDay()->startOfDay()->utc();
    }

    /** @return array<string, mixed> the filters as the list of orders reads them */
    public function orderFilters(): array
    {
        return array_filter([
            'technician_id' => $this->technicianId,
            'service_id' => $this->serviceId,
            'priority' => $this->priorities === [] ? null : $this->priorities,
        ], fn (mixed $value): bool => $value !== null);
    }

    public function fingerprint(): string
    {
        $priorities = $this->priorities;
        sort($priorities);

        return substr(sha1(json_encode([$this->from, $this->to, $this->timezone, $this->technicianId, $this->serviceId, $priorities], JSON_THROW_ON_ERROR)), 0, 32);
    }
}
