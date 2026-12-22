<?php

/*
 * A small SMTP server for the queue tests: it answers like a provider that refuses the message and quotes the link of the
 * invitation in its reply (the way a real server may quote what it was sent), so that a test can prove the token does not
 * survive in `failed_jobs` or in the worker output. Usage: php fake-smtp.php <reply code> <port>. Prints "ready" when listening.
 * Reply 250 accepts the message; any other code refuses it after DATA.
 */

$code = (int) ($argv[1] ?? 550);
$port = (int) ($argv[2] ?? 0);

$server = stream_socket_server("tcp://127.0.0.1:$port", $errno, $error);
if ($server === false) {
    fwrite(STDERR, "cannot listen: $error\n");
    exit(1);
}
echo "ready\n";

while (($client = @stream_socket_accept($server, 120)) !== false) {
    fwrite($client, "220 fake.smtp ESMTP\r\n");
    $data = '';
    $inData = false;

    while (($line = fgets($client)) !== false) {
        if ($inData) {
            if (rtrim($line, "\r\n") === '.') {
                $inData = false;
                $link = preg_match('#https?://\S+/invite/[A-Za-z0-9_=-]+#', str_replace("=\r\n", '', $data), $m) === 1 ? $m[0] : 'no link';
                fwrite($client, $code === 250 ? "250 2.0.0 queued\r\n" : "$code 5.7.1 rejected, the message with $link was not accepted\r\n");
            } else {
                $data .= $line;
            }

            continue;
        }

        $command = strtoupper(substr($line, 0, 4));
        match (true) {
            $command === 'EHLO' => fwrite($client, "250-fake.smtp\r\n250 8BITMIME\r\n"),
            $command === 'DATA' => (function () use ($client, &$inData): void {
                $inData = true;
                fwrite($client, "354 go ahead\r\n");
            })(),
            $command === 'QUIT' => fwrite($client, "221 bye\r\n"),
            default => fwrite($client, "250 ok\r\n"),
        };

        if ($command === 'QUIT') {
            break;
        }
    }

    fclose($client);
}
