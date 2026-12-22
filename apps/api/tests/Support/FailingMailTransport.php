<?php

namespace Tests\Support;

use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * A mail transport that refuses on purpose, with the text of an SMTP server that quotes what it was sent (the link of the
 * invitation), so that the tests can prove the token does not survive in the failure. `$failures` refusals, then it accepts.
 */
final class FailingMailTransport implements TransportInterface
{
    public int $calls = 0;

    public int $sent = 0;

    public function __construct(private readonly int $failures, private readonly int $code = 451) {}

    public function send(RawMessage $message, $envelope = null): ?SentMessage
    {
        $this->calls++;

        if ($this->calls <= $this->failures) {
            throw new TransportException(sprintf('Expected response code "250" but got code "%d", with message "%d rejected: %s".', $this->code, $this->code, self::linkOf($message->toString())));
        }

        $this->sent++;

        return null;
    }

    public function __toString(): string
    {
        return 'failing://test';
    }

    private static function linkOf(string $raw): string
    {
        return preg_match('#https?://\S+/invite/[A-Za-z0-9_=-]+#', str_replace("=\r\n", '', $raw), $m) === 1 ? $m[0] : 'no link';
    }
}
