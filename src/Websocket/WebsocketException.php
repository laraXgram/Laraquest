<?php

namespace LaraGram\Laraquest\Websocket;

/**
 * A WebSocket subscription failed: the server refused it, or the
 * connection broke or was closed.
 */
class WebsocketException extends \RuntimeException
{
    /**
     * @param  int  $status  the HTTP status of a refused handshake, 0 otherwise
     * @param  int  $closeCode  the close code when the connection was closed, 0 otherwise
     * @param  array<string, mixed>|null  $response  the Bot API error of a refused handshake
     */
    public function __construct(
        string $message,
        public readonly int $status = 0,
        public readonly int $closeCode = 0,
        public readonly ?array $response = null,
    ) {
        parent::__construct($message);
    }

    /**
     * Whether trying again cannot help: the token is wrong, the server has
     * no WebSocket subscriptions, a webhook is set, or another subscriber
     * took over.
     */
    public function isFinal(): bool
    {
        return in_array($this->status, [401, 403, 404, 409], true)
            || in_array($this->closeCode, [1000, 4401, 4409], true);
    }

    /**
     * Whether the server has no WebSocket subscriptions (the official server).
     */
    public function isUnsupported(): bool
    {
        return $this->status === 404;
    }
}
