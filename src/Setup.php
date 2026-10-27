<?php

declare(strict_types=1);

namespace Laravel\Converse;

use Illuminate\Container\Container;
use Illuminate\Support\Env;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Laravel\Prompts\Concerns\Colors;
use Laravel\Prompts\Elements\ElementContract;
use RuntimeException;

use function Laravel\Prompts\callout;
use function Laravel\Prompts\note;
use function Laravel\Prompts\text;

class Setup
{
    use Colors;

    protected ?string $url = null;

    protected ?string $webhookSecret = null;

    /** @var array<string, string> */
    protected array $changed = [];

    /** @var array<int, string> */
    protected array $written = [];

    public function __construct(protected Bot $bot, protected string $connection, protected string $environmentFile, protected string $platform) {}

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

        $variables = $values->mapWithKeys(fn (string $value, string $key): array => [$this->variable($key) => $value]);

        $this->changed = [...$this->changed, ...$variables->all()];

        if ($this->environmentIsWritable()) {
            File::put($this->environmentFile, (string) preg_replace(
                '/^('.$variables->keys()->map(fn (string $variable): string => preg_quote($variable, '/'))->implode('|').')="(?:[^"\\\\]|\\\\.)*"$/m',
                '$1=',
                File::get($this->environmentFile),
            ));

            Env::writeVariables($variables->all(), $this->environmentFile, overwrite: true);

            $this->written = array_values(array_unique([...$this->written, ...$variables->keys()->all()]));
        }

        config($values->mapWithKeys(fn (string $value, string $key): array => ["converse.connections.{$this->connection}.{$key}" => $value])->all());

        Container::getInstance()->make(ConverseManager::class)->forgetInstance($this->connection);
    }

    /**
     * @param  string|list<string|ElementContract>|null  $next
     */
    public function finish(string $message, string|array|null $next = null): void
    {
        $content = [];

        if ($this->written !== []) {
            $content[] = 'Saved '.collect($this->written)->map($this->cyan(...))->join(', ', ' and ')." to {$this->environmentPath()}";
        }

        if ($next !== null) {
            if (is_array($next)) {
                $content = array_merge($content, $next);
            } else {
                $content[] = $next;
            }
        }

        callout($message, $content);

        $copy = match (true) {
            $this->changed === [] => null,
            ! $this->hostIsAppUrlHost() => $this->yellow($this->platform.' will send messages to ').$this->cyan($this->host()).$this->yellow('. Add these to its environment:'),
            $this->written === [] => "Cannot write to {$this->environmentPath()}. Add these to your environment:",
            default => null,
        };

        if ($copy !== null) {
            note($copy);

            note(collect($this->changed)->map(fn (string $value, string $variable): string => "{$variable}=\"{$value}\"")->implode(PHP_EOL));
        }
    }

    protected function host(): string
    {
        return $this->hostOfUrl((string) $this->url);
    }

    protected function hostIsAppUrlHost(): bool
    {
        $host = $this->host();

        return $host === '' || $host === $this->hostOfUrl((string) config('app.url'));
    }

    /**
     * @param  array<int, string>  $keys
     */
    public function ensureEnvironmentIsWritable(array $keys): void
    {
        if (! $this->environmentIsWritable()) {
            throw new RuntimeException("Cannot write to [{$this->environmentPath()}]. Set {$this->names($keys)} in your environment instead.");
        }
    }

    protected function environmentIsWritable(): bool
    {
        return File::isFile($this->environmentFile) && File::isWritable($this->environmentFile);
    }

    protected function environmentPath(): string
    {
        return Str::chopStart($this->environmentFile, base_path().DIRECTORY_SEPARATOR);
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

    protected function hostOfUrl(string $url): string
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
