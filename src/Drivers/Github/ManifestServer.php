<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Github;

use Carbon\CarbonInterface;
use Illuminate\Support\Sleep;
use Laravel\Converse\Exceptions\DriverException;

class ManifestServer
{
    /**
     * @var resource
     */
    protected mixed $socket;

    public function __construct()
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errorCode, $errorMessage);

        if ($socket === false) {
            // @codeCoverageIgnoreStart
            throw new DriverException("Cannot start a local server for GitHub: {$errorMessage}");
            // @codeCoverageIgnoreEnd
        }

        $this->socket = $socket;
    }

    public function url(): string
    {
        return 'http://'.stream_socket_get_name($this->socket, false);
    }

    /**
     * @param  array{action: string, manifest: string}  $manifest
     */
    public function awaitCode(string $state, array $manifest, CarbonInterface $expires): ?string
    {
        $connections = [];

        try {
            while (now()->isBefore($expires)) {
                $ready = [$this->socket, ...$connections];
                $none = null;

                if (stream_select($ready, $none, $none, 0) < 1) {
                    Sleep::for(250)->milliseconds();

                    continue;
                }

                foreach ($ready as $stream) {
                    if ($stream === $this->socket) {
                        if (is_resource($connection = stream_socket_accept($this->socket, 0))) {
                            $connections[] = $connection;
                        }

                        continue;
                    }

                    $connections = array_filter($connections, fn (mixed $connection): bool => $connection !== $stream);

                    if (($code = $this->respond($stream, $state, $manifest)) !== null) {
                        return $code;
                    }
                }
            }

            return null;
        } finally {
            array_map(fclose(...), [...$connections, $this->socket]);
        }
    }

    /**
     * @param  resource  $connection
     * @param  array{action: string, manifest: string}  $manifest
     */
    protected function respond(mixed $connection, string $state, array $manifest): ?string
    {
        stream_set_timeout($connection, 1);

        $line = fgets($connection);

        if ($line === false) {
            fclose($connection);

            return null;
        }

        $target = explode(' ', $line)[1] ?? '';

        while (! in_array(fgets($connection), [false, "\r\n", "\n"], true));

        parse_str((string) parse_url($target, PHP_URL_QUERY), $query);

        $code = $query['code'] ?? null;
        $code = is_string($code) && preg_match('/^[A-Za-z0-9]+$/', $code) === 1 ? $code : null;

        [$status, $body] = match (true) {
            parse_url($target, PHP_URL_PATH) !== "/{$state}" => ['404 Not Found', ''],
            $code !== null => ['200 OK', view('converse::github.created')->render()],
            default => ['200 OK', view('converse::github.manifest', $manifest)->render()],
        };

        fwrite($connection, "HTTP/1.1 {$status}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Length: ".strlen($body)."\r\nConnection: close\r\n\r\n{$body}");
        fclose($connection);

        return $status === '200 OK' ? $code : null;
    }
}
