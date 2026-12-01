<?php

namespace LaraGram\Laraquest\Websocket;

/**
 * A WebSocket subscription used by one process at a time: it hands out
 * the updates one by one and sends the calls the bot makes meanwhile over
 * the same connection.
 *
 * Updates are confirmed as getUpdates confirms them: the confirmation the
 * server asks for (a ping) is answered once every update received before
 * it has been handed out, so an update the bot never got is sent again.
 * The connection is opened again by itself when it is lost.
 */
class Client
{
    /** Seconds without any frame after which the connection is taken for dead (the server pings every 30). */
    private const DEAD_AFTER = 90.0;

    private const MAX_RECONNECT_DELAY = 30;

    private ?Connection $connection = null;

    /** @var list<array<string, mixed>> updates received but not handed out */
    private array $updates = [];

    /** @var list<string> confirmation pings waiting for the updates before them to be handed out */
    private array $heldPings = [];

    /** @var array<int, true> recent update identifiers, to skip one sent again after a reconnect */
    private array $seen = [];

    private int $nextId = 0;

    private float $lastFrameAt = 0.0;

    private int $failures = 0;

    /**
     * @param  array<string, string>  $query  subscription parameters, such as allowed_updates
     */
    public function __construct(
        public readonly string $apiServer,
        public readonly string $token,
        private array $query = [],
    ) {
    }

    /**
     * Open the subscription now, so its errors show at once.
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    public function connect(): void
    {
        $this->connection?->close();
        $this->connection = new Connection($this->apiServer, $this->token, $this->query);
        // what to drop was dropped with this subscription
        unset($this->query['drop_pending_updates']);
        $this->lastFrameAt = microtime(true);
        $this->heldPings = [];
        $this->failures = 0;
    }

    /**
     * The next update, waiting at most $timeout seconds; null when none came.
     *
     * @return array<string, mixed>|null
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException when the subscription can't go on
     */
    public function nextUpdate(float $timeout = 30.0): ?array
    {
        $deadline = microtime(true) + $timeout;

        while ($this->updates === []) {
            // everything received was handed out: confirm it
            $this->releasePings();

            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }
            $this->pump(min($left, 1.0));
        }

        return array_shift($this->updates);
    }

    /**
     * Call a Bot API method over the subscription.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the response, as over HTTP
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException when the call could not be sent
     */
    public function call(string $method, array $params, bool $noResponse = false, float $timeout = 120.0): array
    {
        $id = $noResponse ? null : (string) ++$this->nextId;
        $message = RequestMessage::make($id, $method, $params);

        $this->ensureConnected();
        $this->connection->send($message);

        if ($id === null) {
            return ['ok' => true, 'result' => true];
        }

        $deadline = microtime(true) + $timeout;
        while (true) {
            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return ['ok' => false, 'error_code' => 0, 'description' => 'The Bot API server did not answer in time.', 'network' => true];
            }

            try {
                $response = $this->pump(min($left, 1.0), $id);
            } catch (WebsocketException $e) {
                // sent, so not sent again: the bot learns it is unknown whether it was done
                return ['ok' => false, 'error_code' => 0, 'description' => $e->getMessage(), 'network' => true];
            }

            if ($response !== null) {
                return $response;
            }
        }
    }

    /**
     * Close the subscription; the updates not confirmed yet are sent to the next one.
     */
    public function close(): void
    {
        $this->connection?->close();
        $this->connection = null;
    }

    /**
     * Read what the server sent for up to $timeout seconds.
     *
     * @return array<string, mixed>|null the response with the given id, when it came
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    private function pump(float $timeout, ?string $id = null): ?array
    {
        $this->ensureConnected();

        try {
            $frame = $this->connection->read($timeout);
        } catch (WebsocketException $e) {
            $this->connection = null;
            if ($e->isFinal()) {
                throw $e;
            }
            $this->backOff();

            return null;
        }

        if ($frame === null) {
            if (microtime(true) - $this->lastFrameAt > self::DEAD_AFTER) {
                // no keep-alive for too long: the connection is gone without a word
                $this->connection->close(1001);
                $this->connection = null;
            }

            return null;
        }
        $this->lastFrameAt = microtime(true);

        [$opcode, $payload] = $frame;
        if ($opcode === Frames::PING) {
            if ($payload === '') {
                $this->connection->write(Frames::encode(Frames::PONG, ''));
            } else {
                // confirms the updates before it: answered once they are handed out
                $this->heldPings[] = $payload;
                if ($this->updates === []) {
                    $this->releasePings();
                }
            }

            return null;
        }
        if ($opcode !== Frames::TEXT) {
            return null;
        }

        $message = json_decode($payload, true);
        $type = $message['type'] ?? null;
        $data = $message['data'] ?? null;
        if (! is_array($data)) {
            return null;
        }

        if ($type === 'update') {
            $updateId = (int) ($data['update_id'] ?? 0);
            if (! isset($this->seen[$updateId])) {
                $this->seen[$updateId] = true;
                if (count($this->seen) > 10000) {
                    $this->seen = array_slice($this->seen, -5000, null, true);
                }
                $this->updates[] = $data;
            }

            return null;
        }

        if ($type === 'response' && $id !== null && (string) ($data['id'] ?? '') === $id) {
            unset($data['id']);
            $ok = ! isset($data['error_code']);

            return ['ok' => $ok] + $data;
        }

        if ($type === 'error') {
            // the server ends the subscription; the close that follows says why
            return null;
        }

        return null;
    }

    private function releasePings(): void
    {
        if ($this->heldPings === [] || $this->connection === null) {
            return;
        }
        foreach ($this->heldPings as $payload) {
            $this->connection->write(Frames::encode(Frames::PONG, $payload));
        }
        $this->heldPings = [];
    }

    /**
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    private function ensureConnected(): void
    {
        while ($this->connection === null || $this->connection->isClosed()) {
            try {
                $this->connect();
            } catch (WebsocketException $e) {
                if ($e->isFinal()) {
                    throw $e;
                }
                $this->backOff();
            }
        }
    }

    private function backOff(): void
    {
        $this->failures++;
        sleep(min(self::MAX_RECONNECT_DELAY, 2 ** min($this->failures - 1, 5)));
    }
}
