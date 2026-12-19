<?php

namespace App\Support\Logging;

use DateTimeZone;
use Monolog\Formatter\JsonFormatter;
use Monolog\LogRecord;

/**
 * One JSON object per line with the fixed keys of ADR-0017.
 */
class StructuredFormatter extends JsonFormatter
{
    public function format(LogRecord $record): string
    {
        $context = $record->context;
        $requestId = $context['request_id'] ?? null;
        unset($context['request_id']);

        $line = [
            'timestamp' => $record->datetime->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'level' => strtolower($record->level->getName()),
            'message' => $record->message,
            'request_id' => $requestId,
            'env' => config('app.env'),
            'channel' => $record->channel,
            'context' => $context,
            'extra' => $record->extra,
        ];

        return $this->toJson($this->normalize($line), true)."\n";
    }
}
