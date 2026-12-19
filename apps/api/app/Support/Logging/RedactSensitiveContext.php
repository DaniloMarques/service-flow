<?php

namespace App\Support\Logging;

use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Last line of defense for BR-SEC-04: values under sensitive keys are replaced before a record is written,
 * at any depth of the context. Code should not pass them in the first place.
 */
class RedactSensitiveContext implements ProcessorInterface
{
    private const KEYS = ['password', 'password_confirmation', 'current_password', 'token', 'authorization', 'cookie', 'set-cookie', 'document', 'secret', 'api_key', 'x-xsrf-token', 'xsrf-token', 'email',
        // storage: the credentials, the presigned URLs and the key of an object (it carries company and order ids)
        'aws_secret_access_key', 'aws_access_key_id', 'x-amz-signature', 'x-amz-credential', 'x-amz-security-token', 'x-accel-redirect', 'upload_url', 'url', 'storage_key'];

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(context: $this->redact($record->context), extra: $this->redact($record->extra));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function redact(array $data): array
    {
        foreach ($data as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), self::KEYS, true)) {
                $data[$key] = '[redacted]';
            } elseif (is_array($value)) {
                $data[$key] = $this->redact($value);
            }
        }

        return $data;
    }
}
