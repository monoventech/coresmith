<?php

declare(strict_types=1);

namespace Tests\Support;

use Symfony\Component\Process\Process;

final class FakeMailServer
{
    private const SCRIPT = <<<'PHP'
        $refuses = $argv[1];
        $server = stream_socket_server("tcp://127.0.0.1:{$argv[2]}") ?: exit(1);
        echo 'port ', parse_url('tcp://' . stream_socket_get_name($server, false), PHP_URL_PORT), "\n";
        while ($client = @stream_socket_accept($server, 60)) {
            fwrite($client, "220 mail.test ESMTP\r\n");
            while (($line = fgets($client)) !== false) {
                $command = strtoupper((string) strtok(trim($line), ' '));
                echo 'said ', trim($line), "\n";
                if ($command === 'DATA') {
                    fwrite($client, "354 Go ahead\r\n");
                    $mail = '';
                    while (($line = fgets($client)) !== false && rtrim($line, "\r\n") !== '.') {
                        $mail .= $line;
                    }
                    echo 'mail ', base64_encode($mail), "\n";
                }
                fwrite($client, match (true) {
                    $command === $refuses && $command === 'AUTH' => "535 5.7.8 Authentication failed\r\n",
                    $command === $refuses => "550 5.7.1 That address isn't allowed\r\n",
                    $command === 'EHLO' => "250-mail.test\r\n250 AUTH PLAIN\r\n",
                    $command === 'AUTH' => "235 Welcome\r\n",
                    $command === 'QUIT' => "221 Bye\r\n",
                    default => "250 Ok\r\n",
                });
            }
            fclose($client);
        }
        PHP;

    private function __construct(private readonly Process $process, public readonly int $port) {}

    public static function start(string $refuses = '', int $port = 0): self
    {
        $process = new Process([PHP_BINARY, '-r', self::SCRIPT, '--', $refuses, (string) $port]);
        $process->setTimeout(60);
        $process->start();
        $process->waitUntil(fn(): bool => str_contains($process->getOutput(), "\n"));
        preg_match('/^port (\d+)$/m', $process->getOutput(), $found);

        return new self($process, (int) ($found[1] ?? 0));
    }

    /**
     * @return list<string>
     */
    public function commands(): array
    {
        return $this->lines('said');
    }

    /**
     * @return list<string>
     */
    public function mails(): array
    {
        return array_map(base64_decode(...), $this->lines('mail'));
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }

    /**
     * @return list<string>
     */
    private function lines(string $kind): array
    {
        preg_match_all("/^{$kind} (.*)$/m", $this->process->getOutput(), $found);

        return $found[1];
    }
}
