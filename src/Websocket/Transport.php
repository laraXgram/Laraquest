<?php

namespace LaraGram\Laraquest\Websocket;

/**
 * The way a call reaches the Bot API server while updates arrive over a
 * WebSocket subscription: over that subscription, directly when this
 * process holds it, or through the local hub of the process that does. A
 * hub listens only while the application's updates come over WebSocket, so
 * calls follow the updates: over WebSocket in websocket mode, over HTTP in
 * webhook and polling modes. A call that can't be sent goes over HTTP.
 */
class Transport
{
    /** @var array<string, \LaraGram\Laraquest\Websocket\Client> the subscriptions this process holds, by token */
    private static array $clients = [];

    /** This process holds the hub: its calls must not wait on itself. */
    private static bool $hubDisabled = false;

    /**
     * Send the calls of a token over a subscription this process holds.
     */
    public static function attach(Client $client): void
    {
        self::$clients[$client->token] = $client;
    }

    public static function detach(Client $client): void
    {
        if ((self::$clients[$client->token] ?? null) === $client) {
            unset(self::$clients[$client->token]);
        }
    }

    /**
     * Don't send calls through the hub: this process runs it.
     */
    public static function disableHub(bool $disabled = true): void
    {
        self::$hubDisabled = $disabled;
    }

    /**
     * Send a call over a subscription.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null the response, or null to send the call over HTTP
     */
    public static function send(string $connection, string $token, string $basePath, string $method, array $params, bool $noResponse): ?array
    {
        if (isset(self::$clients[$token])) {
            try {
                return self::$clients[$token]->call($method, $params, $noResponse);
            } catch (WebsocketException) {
                // not sent: the subscription is gone for good
                return null;
            }
        }

        if (self::$hubDisabled) {
            return null;
        }

        return Hub::call(Hub::socketPath($basePath, $connection), $method, $params, $noResponse);
    }
}
