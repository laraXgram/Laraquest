<?php

namespace LaraGram\Laraquest\Websocket;

use CURLFile;
use CURLStringFile;

/**
 * A Bot API call as a message of a WebSocket subscription.
 *
 * Without files it is a text message, {"id", "method", "body"}. With files
 * it is a binary message: the length of a header, the header (the request
 * with a "files" list, each file named in the body as "attach://<name>"),
 * then the bytes of each file, read from disk while they are sent.
 */
class RequestMessage
{
    /** The bytes of a file read at once. */
    public const CHUNK = 256 << 10;

    /**
     * @param  string  $head  the whole text message, or the binary message up to the first file
     * @param  list<array{path?: string, data?: string, size: int}>  $files
     */
    private function __construct(
        public readonly bool $binary,
        public readonly string $head,
        public readonly array $files,
    ) {
    }

    /**
     * @param  string|null  $id  null for a call that gets no response
     * @param  array<string, mixed>  $params  the parameters as Laraquest sends them: scalars, JSON strings and files
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    public static function make(?string $id, string $method, array $params): self
    {
        $body = [];
        $headerFiles = [];
        $files = [];

        foreach ($params as $name => $value) {
            if ($value instanceof CURLStringFile) {
                $headerFiles[] = ['name' => (string) $name, 'filename' => $value->postname, 'size' => strlen($value->data), 'mime_type' => $value->mime];
                $files[] = ['data' => $value->data, 'size' => strlen($value->data)];
                $body[$name] = 'attach://'.$name;
            } elseif ($value instanceof CURLFile) {
                $path = $value->getFilename();
                $size = @filesize($path);
                if ($size === false || ! is_readable($path)) {
                    throw new WebsocketException("The file {$path} can't be read.");
                }
                $headerFiles[] = ['name' => (string) $name, 'filename' => $value->getPostFilename() ?: basename($path), 'size' => $size, 'mime_type' => $value->getMimeType() ?: ''];
                $files[] = ['path' => $path, 'size' => $size];
                $body[$name] = 'attach://'.$name;
            } else {
                $body[$name] = $value;
            }
        }

        $request = ($id === null ? [] : ['id' => $id]) + ['method' => $method, 'body' => (object) $body];

        if ($files === []) {
            return new self(false, self::json($request), []);
        }

        $header = self::json($request + ['files' => $headerFiles]);

        return new self(true, pack('N', strlen($header)).$header, $files);
    }

    /**
     * The message as frames, the bytes of the files read as the frames are taken.
     *
     * @return \Generator<int, string>
     */
    public function frames(): \Generator
    {
        if (! $this->binary) {
            yield Frames::encode(Frames::TEXT, $this->head);

            return;
        }

        $pending = $this->head;
        $first = true;

        foreach ($this->files as $file) {
            foreach (self::chunks($file) as $chunk) {
                if (strlen($pending) >= self::CHUNK) {
                    yield Frames::encode($first ? Frames::BINARY : Frames::CONTINUATION, $pending, false);
                    $first = false;
                    $pending = '';
                }
                $pending .= $chunk;
            }
        }

        yield Frames::encode($first ? Frames::BINARY : Frames::CONTINUATION, $pending, true);
    }

    /**
     * @param  array{path?: string, data?: string, size: int}  $file
     * @return \Generator<int, string>
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    private static function chunks(array $file): \Generator
    {
        if (isset($file['data'])) {
            for ($offset = 0; $offset < $file['size']; $offset += self::CHUNK) {
                yield substr($file['data'], $offset, self::CHUNK);
            }

            return;
        }

        $handle = @fopen($file['path'], 'rb');
        if ($handle === false) {
            throw new WebsocketException("The file {$file['path']} can't be read.");
        }

        try {
            $left = $file['size'];
            while ($left > 0) {
                $chunk = fread($handle, min(self::CHUNK, $left));
                if ($chunk === false || $chunk === '') {
                    throw new WebsocketException("The file {$file['path']} changed while it was sent.");
                }
                $left -= strlen($chunk);
                yield $chunk;
            }
        } finally {
            fclose($handle);
        }
    }

    private static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
    }
}
