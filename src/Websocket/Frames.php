<?php

namespace LaraGram\Laraquest\Websocket;

/**
 * RFC 6455 frames as a client sends and reads them: frames it sends are
 * masked, and the messages it reads are put back together from their frames.
 */
class Frames
{
    public const CONTINUATION = 0x0;
    public const TEXT = 0x1;
    public const BINARY = 0x2;
    public const CLOSE = 0x8;
    public const PING = 0x9;
    public const PONG = 0xA;

    /** The largest message read; the server sends nothing near it. */
    private const MAX_MESSAGE_SIZE = 256 << 20;

    private string $buffer = '';

    /** Where the unread bytes of the buffer start: frames are taken without copying the rest. */
    private int $offset = 0;

    private ?int $messageOpcode = null;

    private string $message = '';

    /**
     * A masked frame.
     */
    public static function encode(int $opcode, string $payload, bool $fin = true): string
    {
        $length = strlen($payload);
        $head = chr(($fin ? 0x80 : 0) | $opcode);

        if ($length < 126) {
            $head .= chr(0x80 | $length);
        } elseif ($length < 65536) {
            $head .= chr(0x80 | 126).pack('n', $length);
        } else {
            $head .= chr(0x80 | 127).pack('J', $length);
        }

        $key = random_bytes(4);

        return $head.$key.($payload ^ str_repeat($key, intdiv($length, 4) + 1));
    }

    /**
     * A close frame with its status code.
     */
    public static function close(int $code = 1000, string $reason = ''): string
    {
        return self::encode(self::CLOSE, pack('n', $code).$reason);
    }

    /**
     * Add bytes read from the connection.
     */
    public function append(string $data): void
    {
        if ($this->offset > 0 && $this->offset >= strlen($this->buffer) >> 1) {
            $this->buffer = (string) substr($this->buffer, $this->offset);
            $this->offset = 0;
        }
        $this->buffer .= $data;
    }

    /**
     * The next whole message or control frame.
     *
     * @return array{0: int, 1: string}|null the opcode and the payload, or null when more bytes are needed
     *
     * @throws \LaraGram\Laraquest\Websocket\WebsocketException
     */
    public function next(): ?array
    {
        while (true) {
            $start = $this->offset;
            $length = strlen($this->buffer) - $start;
            if ($length < 2) {
                return null;
            }

            $first = ord($this->buffer[$start]);
            $second = ord($this->buffer[$start + 1]);
            $size = $second & 0x7F;
            $head = 2;

            if ($size === 126) {
                if ($length < 4) {
                    return null;
                }
                $size = unpack('n', $this->buffer, $start + 2)[1];
                $head = 4;
            } elseif ($size === 127) {
                if ($length < 10) {
                    return null;
                }
                $size = unpack('J', $this->buffer, $start + 2)[1];
                $head = 10;
            }

            if ($size > self::MAX_MESSAGE_SIZE) {
                throw new WebsocketException('The server sent a frame that is too large.');
            }

            $mask = ($second & 0x80) !== 0 ? 4 : 0;
            if ($length < $head + $mask + $size) {
                return null;
            }

            $payload = substr($this->buffer, $start + $head + $mask, $size);
            if ($mask !== 0) {
                $key = substr($this->buffer, $start + $head, 4);
                $payload ^= str_repeat($key, intdiv($size, 4) + 1);
                $payload = substr($payload, 0, $size);
            }
            $this->offset = $start + $head + $mask + $size;
            if ($this->offset === strlen($this->buffer)) {
                $this->buffer = '';
                $this->offset = 0;
            }

            $opcode = $first & 0x0F;
            $fin = ($first & 0x80) !== 0;

            if ($opcode >= 0x8) {
                return [$opcode, $payload];
            }

            if ($opcode !== self::CONTINUATION) {
                $this->messageOpcode = $opcode;
                $this->message = $payload;
            } elseif ($this->messageOpcode !== null) {
                $this->message .= $payload;
            } else {
                throw new WebsocketException('The server sent a continuation frame without a message.');
            }

            if (strlen($this->message) > self::MAX_MESSAGE_SIZE) {
                throw new WebsocketException('The server sent a message that is too large.');
            }

            if ($fin) {
                $message = [$this->messageOpcode, $this->message];
                $this->messageOpcode = null;
                $this->message = '';

                return $message;
            }
        }
    }
}
