<?php

namespace LaraGram\Laraquest;

use LaraGram\Laraquest\Connection\Curl;
use LaraGram\Laraquest\Connection\NoResponseCurl;
use LaraGram\Laraquest\Exceptions\TelegramApiException;
use LaraGram\Laraquest\Websocket\Transport;

trait Methode
{
    use APIMethods;

    private ?string $perCallConnection = null;
    private ?string $boundConnection = null;
    private ?int $perCallMode = null;
    private ?bool $perCallThrow = null;

    private ?array $resolvedConfig = null;

    /**
     * Whether failed calls throw by default, when nothing else decides.
     *
     * @var bool|null
     */
    private static ?bool $throwByDefault = null;

    public static function setDefaultConnection(string $name): void
    {
        ConnectionRegistry::setDefaultConnection($name);
    }

    public static function getDefaultConnection(): ?string
    {
        return ConnectionRegistry::getDefaultConnection();
    }

    public static function setDefaultMode(Mode|int $mode): void
    {
        ConnectionRegistry::setDefaultMode($mode);
    }

    public static function getDefaultMode(): int
    {
        return ConnectionRegistry::getDefaultMode();
    }

    public function connection(string $name): static
    {
        $this->perCallConnection = $name;
        return $this;
    }

    /**
     * Bind this instance to a connection for every following call.
     *
     * Unlike connection(), which only affects the next call, the binding lasts
     * until it is changed and wins over the process-wide default connection,
     * so each instance can serve its own bot without touching shared state.
     * Passing null (or 'auto') removes the binding.
     */
    public function useConnection(?string $name): static
    {
        $this->boundConnection = $this->concreteConnection($name);
        return $this;
    }

    /**
     * Get the connection this instance is bound to, if any.
     */
    public function getBoundConnection(): ?string
    {
        return $this->boundConnection;
    }

    public function mode(Mode|int $mode): static
    {
        $this->perCallMode = $mode instanceof Mode ? $mode->value : $mode;
        return $this;
    }

    /**
     * Turn a failed response of the next call into an exception.
     *
     * The exception is the one that matches the failure, so a caller may catch
     * exactly what it knows how to handle.
     */
    public function throw(bool $throw = true): static
    {
        $this->perCallThrow = $throw;
        return $this;
    }

    /**
     * Let the next call return its failed response instead of throwing.
     */
    public function silent(): static
    {
        $this->perCallThrow = false;
        return $this;
    }

    /**
     * Make every failed call throw, unless it asks not to with silent().
     */
    public static function throwOnErrors(bool $throw = true): void
    {
        self::$throwByDefault = $throw;
    }

    /**
     * Stop failed calls from throwing by default.
     */
    public static function returnErrors(): void
    {
        self::$throwByDefault = false;
    }

    public function getConnection(): string
    {
        return $this->resolveConnection();
    }

    private function resolveConfig(): array
    {
        if ($this->resolvedConfig !== null) {
            return $this->resolvedConfig;
        }

        if (class_exists(\LaraGram\Config\Repository::class)) {
            $this->resolvedConfig = [
                'default_mode' => config('laraquest.default_mode'),
                'api_server' => config('bot.api_server.endpoint'),
                'tokens' => config('bot.connections'),
                'default_con' => config('bot.default'),
                'default_parameters' => config('laraquest.default_parameters') ?? [],
                'throw_exceptions' => config('laraquest.throw_exceptions') ?? false,
                'base_path' => function_exists('base_path') ? base_path() : getcwd(),
            ];
        } else {
            $this->resolvedConfig = [
                'default_mode' => $_ENV['DEFAULT_MODE'],
                'api_server' => $_ENV['BOT_API_SERVER'],
                'tokens' => $_ENV['CONNECTIONS'] ?? [],
                'default_con' => null,
                'default_parameters' => $_ENV['DEFAULT_PARAMETERS'] ?? [],
                'throw_exceptions' => filter_var($_ENV['THROW_EXCEPTIONS'] ?? false, FILTER_VALIDATE_BOOL),
                'base_path' => getcwd(),
            ];
        }

        return $this->resolvedConfig;
    }

    private function resolveConnection(): string
    {
        return $this->concreteConnection($this->perCallConnection)
            ?? $this->boundConnection
            ?? $this->concreteConnection(ConnectionRegistry::getDefaultConnection())
            ?? $this->concreteConnection($this->resolveConfig()['default_con'])
            // a standalone bot configured with BOT_TOKEN alone
            ?? (! class_exists(\LaraGram\Config\Repository::class) && isset($_ENV['BOT_TOKEN']) ? 'default' : null)
            ?? throw new \RuntimeException(
                "No bot connection could be resolved. When the default connection is 'auto' it is detected "
                ."from the incoming update; otherwise pick one with connection() or useConnection()."
            );
    }

    /**
     * Normalize a connection name, treating blank and 'auto' as "not decided".
     */
    private function concreteConnection(?string $name): ?string
    {
        return $name === null || $name === '' || $name === 'auto' ? null : $name;
    }

    private function resolveToken(string $connection): string
    {
        $tokens = $this->resolveConfig()['tokens'];

        if (class_exists(\LaraGram\Config\Repository::class)) {
            return $tokens[$connection]['token']
                ?? throw new \RuntimeException("No token for connection: {$connection}");
        }

        return $tokens[$connection]['BOT_TOKEN']
            ?? $_ENV['BOT_TOKEN']
            ?? throw new \RuntimeException("No token for connection: {$connection}");
    }

    private function resolveMode(): int
    {
        $mode = $this->perCallMode ?? ConnectionRegistry::getDefaultMode();

        if ($mode !== 0) {
            return $mode;
        }

        return match ($this->resolveConfig()['default_mode']) {
            'no_response_curl' => Mode::NO_RESPONSE_CURL->value,
            default => Mode::CURL->value,
        };
    }

    private function applyDefaultParameters(string $method, array $params): array
    {
        $config = $this->resolveConfig()['default_parameters'] ?? [];
        if (!$config) {
            return $params;
        }

        $defaults = [];

        foreach ($config['groups'] ?? [] as $group) {
            if (in_array($method, $group['methods'] ?? [], true)) {
                $defaults = array_merge($defaults, $group['defaults'] ?? []);
            }
        }

        if (isset($config[$method]) && is_array($config[$method])) {
            $defaults = array_merge($defaults, $config[$method]);
        }

        foreach ($defaults as $key => $value) {
            if (array_key_exists($key, $params) && $params[$key] === null) {
                $params[$key] = $value;
            }
        }

        return $params;
    }

    /**
     * Call a Bot API method and get its response.
     *
     * @param  string  $method
     * @param  array<string, mixed>  $params
     * @return \LaraGram\Laraquest\Response
     *
     * @throws \LaraGram\Laraquest\Exceptions\TelegramApiException
     */
    private function endpoint(string $method, array $params): Response
    {
        $connection = $this->resolveConnection();
        $mode = $this->resolveMode();
        $throw = $this->resolveThrow();

        // reset per-call overrides
        $this->perCallConnection = null;
        $this->perCallMode = null;
        $this->perCallThrow = null;

        $params = $this->applyDefaultParameters($method, $params);
        $params = array_filter($params, fn($v) => $v !== null);

        foreach ($params as $key => $value) {
            if ($value instanceof \CURLFile || $value instanceof \CURLStringFile) {
                continue;
            }

            if (is_object($value) || is_array($value)) {
                $params[$key] = json_encode($value);
            }
        }

        $token = $this->resolveToken($connection);
        $apiServer = $this->resolveConfig()['api_server'];

        $config = $this->resolveConfig();
        $response = Transport::send($connection, $token, (string) ($config['base_path'] ?? getcwd()), $method, $params, $mode === Mode::NO_RESPONSE_CURL->value) ?? match ($mode) {
            Mode::NO_RESPONSE_CURL->value => (new NoResponseCurl($token, $apiServer))->endpoint($method, $params),
            default => (new Curl($token, $apiServer))->endpoint($method, $params),
        };

        if ($throw && ($response['ok'] ?? true) === false) {
            throw TelegramApiException::create($method, $params, $response);
        }

        return Response::make($response, $method, $params);
    }

    /**
     * Determine whether a failed response should be thrown.
     */
    private function resolveThrow(): bool
    {
        if ($this->perCallThrow !== null) {
            return $this->perCallThrow;
        }

        if (self::$throwByDefault !== null) {
            return self::$throwByDefault;
        }

        return (bool) ($this->resolveConfig()['throw_exceptions'] ?? false);
    }
}
