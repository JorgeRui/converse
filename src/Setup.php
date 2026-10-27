<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Prompts\Elements\ElementContract;
use RuntimeException;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\text;

class Setup
{
    protected ?string $url = null;

    protected ?string $webhookSecret = null;

    /** @var array<int, string> */
    protected array $written = [];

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

        File::put($this->environmentFile, (string) preg_replace(
            '/^('.$variables->keys()->map(fn (string $variable): string => preg_quote($variable, '/'))->implode('|').')="(?:[^"\\\\]|\\\\.)*"$/m',
            '$1=',
            File::get($this->environmentFile),
        ));

        Env::writeVariables($variables->all(), $this->environmentFile, overwrite: true);

        config($values->mapWithKeys(fn (string $value, string $key): array => ["converse.connections.{$this->connection}.{$key}" => $value])->all());

        Container::getInstance()->make(ConverseManager::class)->forgetInstance($this->connection);

        $this->written = array_values(array_unique([...$this->written, ...$values->keys()->all()]));
    }

    /**
     * @param  string|list<string|ElementContract>|null  $next
     */
    public function finish(string $message, string|array|null $next = null): void
    {
        $content = [];

        if ($this->written !== [] && ! $this->hostIsAppUrlHost()) {
            $content[] = "If [{$this->host()}] is a separate deployment, set {$this->names($this->written)} there too.";
        }

        if ($next !== null) {
            if (is_array($next)) {
                $content = array_merge($content, $next);
            } else {
                $content[] = $next;
            }
        }

        callout($message, $content);
    }

    protected function host(): string
    {
        return $this->url === null ? null : parse_url($this->url, PHP_URL_HOST);
    }

    protected function hostIsAppUrlHost(): bool
    {
        $host = $this->host();

        return $host === null || $host === parse_url((string) config('app.url'), PHP_URL_HOST);
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function ensureEnvironmentIsWritable(array $keys): void
    {
        if (! File::isFile($this->environmentFile) || ! File::isWritable($this->environmentFile)) {
            throw new RuntimeException("Cannot write to [{$this->environmentFile}]. Set {$this->names($keys)} in your environment instead.");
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
        $url = (string) config('app.url');

        return text(
            label: 'Application Public URL',
            default: $this->isLocal($this->hostOfUrl($url)) ? '' : $url,
            placeholder: 'https://',
            required: true,
            validate: fn (string $url): ?string => $this->urlError($url),
            transform: fn (string $url): string => trim($url),
            hint: 'Your application needs a publicly accessible URL to respond to webhooks',
        );
    }

    protected function hostOfUrl(string $url)
    {
        return trim((string) parse_url($url, PHP_URL_HOST), '[]');
    }

    protected function urlError(string $url): ?string
    {
        $host = $this->hostOfUrl($url);

        return match (true) {
            parse_url($url, PHP_URL_SCHEME) !== 'https' || $host === '' => 'The URL must start with [https://].',
            $this->isLocal($host) => "[{$host}] is not reachable from the internet. Use a tunnel or deployed URL.",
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
