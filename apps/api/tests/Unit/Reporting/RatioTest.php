<?php

use App\Modules\Reporting\Support\Ratio;

// AC-DSH-05-02 and BR-DASH-00 f: the generic division of the dashboard. The concrete ratios (SLA, averages) are a future version; the MVP guarantees the rule they will use.

test('AC-DSH-05-02: a zero denominator is null, never 0 and never 100', function (): void {
    expect(Ratio::percentage(0, 0))->toBeNull()
        ->and(Ratio::percentage(5, 0))->toBeNull()
        ->and(Ratio::average(120, 0))->toBeNull();
});

test('a real denominator gives the value with one decimal, and zero over something is a true zero', function (): void {
    expect(Ratio::percentage(0, 4))->toBe(0.0)
        ->and(Ratio::percentage(1, 3))->toBe(33.3)
        ->and(Ratio::percentage(2, 3))->toBe(66.7)
        ->and(Ratio::percentage(4, 4))->toBe(100.0)
        ->and(Ratio::average(10, 4))->toBe(2.5);
});
