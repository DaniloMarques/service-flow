<?php

namespace App\Modules\Reporting\Support;

/**
 * The one way a dashboard divides (BR-DASH-00 f, AC-DSH-05-02): a zero denominator is `null`, never 0 and never 100. The MVP has only
 * counts, so no indicator uses it yet; the ratios of a future version (SLA, averages) must, and the screen shows `null` as "-".
 */
final class Ratio
{
    public static function percentage(int $numerator, int $denominator): ?float
    {
        return $denominator === 0 ? null : round(100 * $numerator / $denominator, 1);
    }

    public static function average(int $total, int $count): ?float
    {
        return $count === 0 ? null : round($total / $count, 1);
    }
}
