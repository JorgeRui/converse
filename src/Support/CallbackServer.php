<?php

declare(strict_types=1);

namespace Laravel\Converse\Support;

use RuntimeException;

class CallbackServer
{
    /** @var resource|null */
    protected mixed $socket = null;

    public function url(): string
    {
        return 'http://'.stream_socket_get_name($this->socket(), false);
    }

    /**
     * @return array<int|string, mixed>|null
     */
    public function await(string $page, string $done, int $seconds = 900): ?array
    {
        $deadline = time() + $seconds;

        while (($remaining = $deadline - time()) > 0) {
            $client = @stream_socket_accept($this->socket(), $remaining);

            if ($client === false) {
                continue;
            }

            stream_set_timeout($client, 2);

            $line = @fgets($client);

            if ($line === false) {
                fclose($client);

                continue;
            }

            $target = explode(' ', $line)[1] ?? '/';
            $callback = parse_url($target, PHP_URL_PATH) === '/callback';
            $body = $callback ? $done : $page;

            while (! in_array(@fgets($client), ["\r\n", "\n", false], true));

            @fwrite($client, "HTTP/1.1 200 OK\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n".$body);
            fclose($client);

            if ($callback) {
                parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

                return $query;
            }
        }

        return null;
    }

    /**
     * @return resource
     */
    protected function socket(): mixed
    {
        return $this->socket ??= stream_socket_server('tcp://127.0.0.1:0', $code, $message) ?: throw new RuntimeException("Converse could not listen for your browser: {$message}");
    }
}
