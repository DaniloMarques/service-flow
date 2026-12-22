<?php

namespace Tests\Support;

use RuntimeException;

/** Starts tests/Support/fake-smtp.php on a free local port and stops it with the test. */
final class FakeSmtp
{
    /** @var resource */
    private $process;

    /** @var array<int, resource> */
    private array $pipes = [];

    public readonly int $port;

    public function __construct(int $replyCode)
    {
        $this->port = random_int(20000, 29999);
        $process = proc_open([PHP_BINARY, __DIR__.'/fake-smtp.php', (string) $replyCode, (string) $this->port], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $this->pipes);
        if (! is_resource($process)) {
            throw new RuntimeException('Could not start the fake SMTP server.');
        }
        $this->process = $process;

        if (trim((string) fgets($this->pipes[1])) !== 'ready') {
            throw new RuntimeException('The fake SMTP server did not start: '.stream_get_contents($this->pipes[2]));
        }
    }

    /** Environment of a worker that sends through this server. @return array<string, string> */
    public function env(): array
    {
        return ['MAIL_MAILER' => 'smtp', 'MAIL_HOST' => '127.0.0.1', 'MAIL_PORT' => (string) $this->port, 'MAIL_SCHEME' => 'smtp'];
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process);
            proc_close($this->process);
        }
    }

    public function __destruct()
    {
        $this->stop();
    }
}
