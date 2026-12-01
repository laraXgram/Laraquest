<?php

namespace LaraGram\Laraquest\Websocket;

/**
 * The WebSocket connection of a subscription: the handshake with
 * subscribeWebsocket, then frames in and out.
 *
 * It uses PHP streams, so under Swoole's coroutine hooks reading and
 * writing yield instead of blocking the process.
 */
class Connection
{
    /** @var resource */
    private $stream;

    private Frames $frames;

    private bool $closed = false;

    /**
     * Open a subscription.
     *
     * @param  string  $apiServer  the Bot API server, as configured for HTTP calls
     * @param  array<string, string>  $query  subscription parameters, such as allowed_updates
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    public function __construct(string $apiServer, string $token, array $query = [], float $timeout = 10.0)
    {
        $url = parse_url(rtrim($apiServer, '/'));
        $scheme = strtolower($url['scheme'] ?? 'http');
        $host = $url['host'] ?? '127.0.0.1';
        $secure = in_array($scheme, ['https', 'wss'], true);
        $port = $url['port'] ?? ($secure ? 443 : 80);
        $path = rtrim($url['path'] ?? '', '/').'/bot'.$token.'/subscribeWebsocket'.($query === [] ? '' : '?'.http_build_query($query));

        $context = stream_context_create(['ssl' => ['SNI_enabled' => true, 'peer_name' => $host]]);
        $stream = @stream_socket_client(($secure ? 'tls://' : 'tcp://').$host.':'.$port, $errno, $error, $timeout, STREAM_CLIENT_CONNECT, $context);
        if ($stream === false) {
            throw new WebsocketException("Can't connect to the Bot API server at {$host}:{$port}: {$error}");
        }
        stream_set_timeout($stream, (int) ceil($timeout));
        $this->stream = $stream;
        $this->frames = new Frames();

        $key = base64_encode(random_bytes(16));
        $hostHeader = $host.(isset($url['port']) ? ':'.$url['port'] : '');
        $this->write("GET {$path} HTTP/1.1\r\nHost: {$hostHeader}\r\nUpgrade: websocket\r\nConnection: Upgrade\r\n"
            ."Sec-WebSocket-Key: {$key}\r\nSec-WebSocket-Version: 13\r\nUser-Agent: Laraquest\r\n\r\n");

        $this->handshake($key, $timeout);
    }

    /**
     * Send bytes: frames, or a whole message as frames.
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    public function write(string $bytes): void
    {
        $length = strlen($bytes);
        $written = 0;
        while ($written < $length) {
            $count = @fwrite($this->stream, $written === 0 ? $bytes : substr($bytes, $written));
            if ($count === false || $count === 0) {
                $this->closed = true;
                throw new WebsocketException('The connection to the Bot API server was lost.', closeCode: 1006);
            }
            $written += $count;
        }
    }

    /**
     * Send a request message, its files read from disk while it is sent.
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    public function send(RequestMessage $message): void
    {
        foreach ($message->frames() as $frame) {
            $this->write($frame);
        }
    }

    /**
     * The next message or control frame, waiting at most $timeout seconds.
     *
     * @return array{0: int, 1: string}|null the opcode and the payload, null on timeout
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException when the connection is lost or closed
     */
    public function read(float $timeout): ?array
    {
        $deadline = microtime(true) + $timeout;

        while (true) {
            $frame = $this->frames->next();
            if ($frame !== null) {
                if ($frame[0] === Frames::CLOSE) {
                    $code = strlen($frame[1]) >= 2 ? unpack('n', $frame[1])[1] : 1005;
                    $reason = (string) substr($frame[1], 2);
                    if (! $this->closed) {
                        // answer the close, as RFC 6455 asks
                        try {
                            $this->write(Frames::close($code === 1005 ? 1000 : $code));
                        } catch (WebsocketException) {
                        }
                    }
                    $this->closeStream();
                    throw new WebsocketException($reason !== '' ? $reason : "The Bot API server closed the connection ({$code}).", closeCode: $code);
                }

                return $frame;
            }

            if ($this->closed) {
                throw new WebsocketException('The connection to the Bot API server was lost.', closeCode: 1006);
            }

            $left = $deadline - microtime(true);
            if ($left <= 0) {
                return null;
            }

            // a read that waits at most what is left: one call, no select before it
            $left = max($left, 0.001);
            stream_set_timeout($this->stream, (int) $left, (int) (fmod($left, 1) * 1_000_000));
            $data = @fread($this->stream, 65536);
            if ($data === false || $data === '') {
                if (! feof($this->stream) && (stream_get_meta_data($this->stream)['timed_out'] ?? false)) {
                    continue;
                }
                $this->closeStream();
                throw new WebsocketException('The connection to the Bot API server was lost.', closeCode: 1006);
            }
            $this->frames->append($data);
        }
    }

    /**
     * Close the connection with a close frame.
     */
    public function close(int $code = 1000): void
    {
        if ($this->closed) {
            return;
        }
        try {
            $this->write(Frames::close($code));
        } catch (WebsocketException) {
        }
        $this->closeStream();
    }

    public function isClosed(): bool
    {
        return $this->closed;
    }

    /**
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    private function handshake(string $key, float $timeout): void
    {
        $deadline = microtime(true) + $timeout;
        $buffer = '';
        while (($end = strpos($buffer, "\r\n\r\n")) === false) {
            if (microtime(true) > $deadline) {
                $this->closeStream();
                throw new WebsocketException('The Bot API server did not answer the WebSocket handshake.');
            }
            $data = @fread($this->stream, 8192);
            if ($data === false || ($data === '' && feof($this->stream))) {
                $this->closeStream();
                throw new WebsocketException('The Bot API server closed the connection during the WebSocket handshake.');
            }
            $buffer .= $data;
        }

        $lines = explode("\r\n", substr($buffer, 0, $end));
        $status = (int) (explode(' ', $lines[0])[1] ?? 0);
        $headers = [];
        foreach (array_slice($lines, 1) as $line) {
            [$name, $value] = explode(':', $line, 2) + [1 => ''];
            $headers[strtolower(trim($name))] = trim($value);
        }
        $rest = (string) substr($buffer, $end + 4);

        if ($status !== 101) {
            // the body of a refused handshake is the usual Bot API error
            $length = (int) ($headers['content-length'] ?? 0);
            while (strlen($rest) < $length && microtime(true) < $deadline) {
                $data = @fread($this->stream, $length - strlen($rest));
                if ($data === false || $data === '') {
                    break;
                }
                $rest .= $data;
            }
            $this->closeStream();
            $response = json_decode($rest, true);
            $response = is_array($response) ? $response : null;
            $description = $response['description'] ?? "HTTP {$status}";

            throw new WebsocketException($description, status: $status, response: $response);
        }

        if (($headers['sec-websocket-accept'] ?? '') !== base64_encode(sha1($key.'258EAFA5-E914-47DA-95CA-C5AB0DC85B11', true))) {
            $this->closeStream();
            throw new WebsocketException('The Bot API server answered the WebSocket handshake wrongly.');
        }

        $this->frames->append($rest);
    }

    private function closeStream(): void
    {
        if (! $this->closed) {
            $this->closed = true;
            @fclose($this->stream);
        }
    }
}
