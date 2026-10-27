<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Prompts\Elements\Element;
use RuntimeException;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\info;
use function Laravel\Prompts\text;
use function Laravel\Prompts\warning;

class Setup
{
    protected ?string $url = null;

    protected ?string $webhookSecret = null;

    public function __construct(protected Bot $bot, protected string $connection, protected string $environmentFile) {}

    public function bot(): Bot
    {
        return $this->bot;
    }

    public function connection(): string
    {
        return $this->connection;
    }

    public function url(): string
    {
        return $this->url ??= rtrim($this->askForUrl(), '/');
    }

    public function webhookUrl(): string
    {
        return $this->url().route('converse.webhook', ['bot' => $this->bot->name(), 'connection' => $this->connection], false);
    }

    public function webhookSecret(): string
    {
        return $this->webhookSecret ??= $this->config('webhook_secret') ?: Str::random(64);
    }

    /**
     * @param  array<string, string>  $values
     */
    public function writeEnvironment(array $values): void
    {
        $values = collect($values)->reject(fn (string $value, string $key): bool => $value === $this->config($key));

        if ($values->isEmpty()) {
            return;
        }

        $this->ensureEnvironmentIsWritable($values->keys()->all());

        $variables = $values->mapWithKeys(fn (string $value, string $key): array => [$this->variable($key) => $value]);
        $names = $this->names($values->keys()->all());

        File::put($this->environmentFile, (string) preg_replace(
            '/^('.$variables->keys()->map(fn (string $variable): string => preg_quote($variable, '/'))->implode('|').')="(?:[^"\\\\]|\\\\.)*"$/m',
            '$1=',
            File::get($this->environmentFile),
        ));

        Env::writeVariables($variables->all(), $this->environmentFile, overwrite: true);

        config($values->mapWithKeys(fn (string $value, string $key): array => ["converse.connections.{$this->connection}.{$key}" => $value])->all());

        Container::getInstance()->make(ConverseManager::class)->forgetInstance($this->connection);

        info("Saved {$names} to your environment file.");

        if ($this->url !== null && parse_url($this->url, PHP_URL_HOST) !== parse_url((string) config('app.url'), PHP_URL_HOST)) {
            warning("If [{$this->url}] serves another copy of your application, such as a Laravel Cloud deployment, set {$names} in its environment too.");
        }
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function ensureEnvironmentIsWritable(array $keys): void
    {
        if (! File::isFile($this->environmentFile) || ! File::isWritable($this->environmentFile)) {
            throw new RuntimeException("Converse cannot write to an environment file at [{$this->environmentFile}]. Set {$this->names($keys)} in your environment instead.");
        }
    }

    protected function config(string $key): string
    {
        return (string) config("converse.connections.{$this->connection}.{$key}");
    }

    protected function variable(string $key): string
    {
        return Str::upper(str_replace('-', '_', Str::snake($this->connection)).'_'.$key);
    }

    /**
     * @param  array<int, string>  $keys
     */
    protected function names(array $keys): string
    {
        return '['.collect($keys)->map($this->variable(...))->join('], [', '] and [').']';
    }

    protected function askForUrl(): string
    {
        if ($this->urlError((string) config('app.url')) !== null) {
            callout('Give your application a public URL', [
                Element::bulletedList([
                    'Deploy to '.Element::link('https://cloud.laravel.com', 'Laravel Cloud').' for a free laravel.cloud URL, the best way to run your bot',
                    'Run herd share with '.Element::link('https://herd.laravel.com', 'Laravel Herd'),
                    'Run expose share with '.Element::link('https://expose.dev', 'Expose'),
                    'Run ngrok http 8000 with '.Element::link('https://ngrok.com', 'ngrok'),
                    'Run cloudflared tunnel --url http://localhost:8000 with '.Element::link('https://developers.cloudflare.com/cloudflare-one/connections/connect-networks/do-more-with-tunnels/trycloudflare/', 'Cloudflare Tunnel'),
                ]),
            ]);
        }

        return text(
            label: 'What is the public URL of your application?',
            default: (string) config('app.url'),
            required: true,
            validate: fn (string $url): ?string => $this->urlError($url),
            hint: 'Chat platforms deliver messages to this URL.',
            transform: fn (string $url): string => trim($url),
        );
    }

    protected function urlError(string $url): ?string
    {
        $host = trim((string) parse_url($url, PHP_URL_HOST), '[]');

        return match (true) {
            parse_url($url, PHP_URL_SCHEME) !== 'https' || $host === '' => 'The URL must start with [https://].',
            $this->isLocal($host) => "Chat platforms cannot reach [{$host}]. Deploy to Laravel Cloud or share your application with a tunnel, and use that URL instead.",
            default => null,
        };
    }

    protected function isLocal(string $host): bool
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false;
        }

        return $host === 'localhost' || Str::endsWith($host, ['.test', '.localhost', '.local']);
    }
}
