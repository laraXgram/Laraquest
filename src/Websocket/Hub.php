<?php

namespace LaraGram\Laraquest\Websocket;

use CURLFile;
use CURLStringFile;

/**
 * The local socket through which the processes of an application send
 * their calls over the WebSocket subscription another process holds (the
 * Surge process of a bot connection).
 *
 * Messages are a 4-byte length and the message. A call is a type byte and
 * its body: "T" and the text message of the subscription itself, built and
 * numbered by the caller, which the hub only frames and sends; or "F" and a
 * JSON request with files, which the hub reads from disk while it sends
 * them. The response is the "data" of the subscription's response, as the
 * server sent it. A process outside coroutines keeps its connection open
 * from call to call.
 */
class Hub
{
    /** The longest a call waits for its response. */
    public const CALL_TIMEOUT = 300;

    /** The response that sends a call over HTTP instead: the hub could not send it. */
    public const FALLBACK = '{"@fallback":true}';

    /** @var array<string, resource> open connections of this process, by socket path */
    private static array $connections = [];

    private static int $counter = 0;

    /**
     * The socket of a bot connection of the application in $basePath. Socket
     * paths are short (108 bytes), so it is a hash in the temporary directory.
     */
    public static function socketPath(string $basePath, string $connection): string
    {
        return rtrim(sys_get_temp_dir(), '/').'/laragram-ws-'.substr(sha1($basePath."\0".$connection), 0, 16).'.sock';
    }

    /**
     * Send a call through the hub.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>|null the response, or null when the call was not sent (no hub, or it could not send it)
     */
    public static function call(string $socketPath, string $method, array $params, bool $noResponse): ?array
    {
        if (! file_exists($socketPath)) {
            return null;
        }

        // unique among the calls of every process using the subscription
        $id = $noResponse ? null : getmypid().'-'.++self::$counter;
        $request = self::hasFiles($params)
            ? 'F'.json_encode(['id' => $id, 'method' => $method, 'params' => self::encodeParams($params)], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)
            : 'T'.RequestMessage::make($id, $method, $params)->head;
        $frame = pack('N', strlen($request)).$request;

        // a connection is kept only where one call runs at a time
        $persistent = ! (class_exists(\Swoole\Coroutine::class, false) && \Swoole\Coroutine::getCid() > 0);

        $socket = null;
        for ($attempt = 0; $attempt < 2 && $socket === null; $attempt++) {
            $socket = $persistent ? self::reusable($socketPath) : null;
            $socket ??= self::connect($socketPath);
            if ($socket === null) {
                return null;
            }
            if (! self::writeAll($socket, $frame)) {
                // the hub got nothing: a new connection may send it
                self::forget($socketPath, $socket);
                $socket = null;
            }
        }
        if ($socket === null) {
            return null;
        }

        if ($persistent) {
            self::$connections[$socketPath] = $socket;
        }

        $response = self::readMessage($socket);

        if ($response === null || ! $persistent) {
            self::forget($socketPath, $socket);
        }

        if ($response === null) {
            return ['ok' => false, 'error_code' => 0, 'description' => 'The WebSocket subscription did not answer.', 'network' => true];
        }
        if ($response === self::FALLBACK) {
            return null;
        }

        $data = json_decode($response, true);
        if (! is_array($data)) {
            return ['ok' => false, 'error_code' => 0, 'description' => 'Malformed response from the WebSocket subscription.', 'network' => true];
        }
        unset($data['id']);

        return ['ok' => ! isset($data['error_code'])] + $data;
    }

    /**
     * Read a length-prefixed message; what was read past it stays in $buffer.
     *
     * @param  resource  $socket
     */
    public static function readMessage($socket, string &$buffer = ''): ?string
    {
        while (true) {
            if (strlen($buffer) >= 4) {
                $length = unpack('N', $buffer)[1];
                if (strlen($buffer) >= 4 + $length) {
                    $message = substr($buffer, 4, $length);
                    $buffer = (string) substr($buffer, 4 + $length);

                    return $message;
                }
            }
            // usually the whole message in one read
            $chunk = @fread($socket, 65536);
            if ($chunk === false || $chunk === '') {
                return null;
            }
            $buffer .= $chunk;
        }
    }

    /**
     * @param  resource  $socket
     */
    public static function writeAll($socket, string $bytes): bool
    {
        $written = 0;
        $length = strlen($bytes);
        while ($written < $length) {
            $count = @fwrite($socket, $written === 0 ? $bytes : substr($bytes, $written));
            if ($count === false || $count === 0) {
                return false;
            }
            $written += $count;
        }

        return true;
    }

    /**
     * The parameters of a call with files as the hub receives them back.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed> the parameters with the files as CURLFile objects again
     */
    public static function decodeParams(array $params): array
    {
        foreach ($params as $name => $value) {
            if (is_array($value) && isset($value['@file'])) {
                $params[$name] = new CURLFile($value['@file'], $value['mime'] ?: '', $value['filename'] ?: '');
            } elseif (is_array($value) && isset($value['@data'])) {
                $params[$name] = new CURLStringFile((string) base64_decode($value['@data']), $value['filename'] ?: 'file', $value['mime'] ?: 'application/octet-stream');
            }
        }

        return $params;
    }

    /**
     * The open connection to the hub, unless the hub went away meanwhile.
     *
     * @return resource|null
     */
    private static function reusable(string $socketPath)
    {
        $socket = self::$connections[$socketPath] ?? null;
        if ($socket === null) {
            return null;
        }

        // between calls the hub sends nothing: anything readable means it closed
        $read = [$socket];
        $write = $except = null;
        if (@stream_select($read, $write, $except, 0) !== 0) {
            self::forget($socketPath, $socket);

            return null;
        }

        return $socket;
    }

    /**
     * @return resource|null
     */
    private static function connect(string $socketPath)
    {
        $socket = @stream_socket_client('unix://'.$socketPath, $errno, $error, 1.0);
        if ($socket === false) {
            if ($errno === 111) {
                // ECONNREFUSED: left behind by a process that is gone
                @unlink($socketPath);
            }

            return null;
        }
        stream_set_timeout($socket, self::CALL_TIMEOUT);

        return $socket;
    }

    /**
     * @param  resource  $socket
     */
    private static function forget(string $socketPath, $socket): void
    {
        if ((self::$connections[$socketPath] ?? null) === $socket) {
            unset(self::$connections[$socketPath]);
        }
        @fclose($socket);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private static function hasFiles(array $params): bool
    {
        foreach ($params as $value) {
            if ($value instanceof CURLFile || $value instanceof CURLStringFile) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function encodeParams(array $params): array
    {
        foreach ($params as $name => $value) {
            if ($value instanceof CURLStringFile) {
                $params[$name] = ['@data' => base64_encode($value->data), 'filename' => $value->postname, 'mime' => $value->mime];
            } elseif ($value instanceof CURLFile) {
                $params[$name] = ['@file' => realpath($value->getFilename()) ?: $value->getFilename(), 'filename' => $value->getPostFilename(), 'mime' => $value->getMimeType()];
            }
        }

        return $params;
    }
}
