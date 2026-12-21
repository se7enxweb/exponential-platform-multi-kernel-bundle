<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\FastCgi;

/**
 * FastCGI 1.0 record encoding and decoding (the parts a responder client needs).
 */
final class Protocol
{
    /**
     * @var int
     */
    public const VERSION = 1;

    /**
     * @var int
     */
    public const BEGIN_REQUEST = 1;
    /**
     * @var int
     */
    public const ABORT_REQUEST = 2;
    /**
     * @var int
     */
    public const END_REQUEST = 3;
    /**
     * @var int
     */
    public const PARAMS = 4;
    /**
     * @var int
     */
    public const STDIN = 5;
    /**
     * @var int
     */
    public const STDOUT = 6;
    /**
     * @var int
     */
    public const STDERR = 7;

    /**
     * @var int
     */
    public const ROLE_RESPONDER = 1;
    /**
     * @var int
     */
    public const FLAG_KEEP_CONN = 1;

    /**
     * @var int
     */
    public const REQUEST_COMPLETE = 0;
    /**
     * @var int
     */
    public const CANT_MPX_CONN = 1;
    /**
     * @var int
     */
    public const OVERLOADED = 2;
    /**
     * @var int
     */
    public const UNKNOWN_ROLE = 3;

    /**
     * @var int
     */
    public const MAX_CONTENT = 65535;
    /**
     * @var int
     */
    public const HEADER_LENGTH = 8;

    public static function record(int $type, int $requestId, string $content = ''): string
    {
        $length = \strlen($content);
        if ($length > self::MAX_CONTENT) {
            throw new \LengthException('A FastCGI record holds at most 65535 bytes.');
        }
        $padding = (8 - ($length % 8)) % 8;

        return pack('CCnnCx', self::VERSION, $type, $requestId, $length, $padding) . $content . str_repeat("\0", $padding);
    }

    /** A stream (PARAMS or STDIN) split into records and closed with an empty record. */
    public static function stream(int $type, int $requestId, string $content): string
    {
        $out = '';
        // str_split('') is [''] before PHP 8.2: an empty stream is only its terminating record.
        foreach ('' === $content ? [] : str_split($content, self::MAX_CONTENT - 7) as $chunk) {
            $out .= self::record($type, $requestId, $chunk);
        }

        return $out . self::record($type, $requestId);
    }

    public static function beginRequest(int $requestId, bool $keepConnection = false): string
    {
        return self::record(self::BEGIN_REQUEST, $requestId, pack('nCxxxxx', self::ROLE_RESPONDER, $keepConnection ? self::FLAG_KEEP_CONN : 0));
    }

    /** @param array<string, string> $params */
    public static function encodeParams(array $params): string
    {
        $out = '';
        foreach ($params as $name => $value) {
            $name = (string) $name;
            $value = (string) $value;
            $out .= self::encodeLength(\strlen($name)) . self::encodeLength(\strlen($value)) . $name . $value;
        }

        return $out;
    }

    /** @return array<string, string> */
    public static function decodeParams(string $data): array
    {
        $params = [];
        $offset = 0;
        $length = \strlen($data);
        while ($offset < $length) {
            $nameLength = self::decodeLength($data, $offset);
            $valueLength = self::decodeLength($data, $offset);
            $params[substr($data, $offset, $nameLength)] = (string) substr($data, $offset + $nameLength, $valueLength);
            $offset += $nameLength + $valueLength;
        }

        return $params;
    }

    private static function encodeLength(int $length): string
    {
        return $length < 128 ? \chr($length) : pack('N', $length | 0x80000000);
    }

    private static function decodeLength(string $data, int &$offset): int
    {
        $first = \ord($data[$offset]);
        if ($first < 128) {
            ++$offset;

            return $first;
        }
        $long = unpack('N', (string) substr($data, $offset, 4));
        $value = (false === $long ? 0 : (int) $long[1]) & 0x7FFFFFFF;
        $offset += 4;

        return $value;
    }

    /** @return array{version: int, type: int, requestId: int, contentLength: int, paddingLength: int} */
    public static function decodeHeader(string $header): array
    {
        if (self::HEADER_LENGTH !== \strlen($header)) {
            throw new FastCgiException('Truncated FastCGI record header.');
        }
        $h = unpack('Cversion/Ctype/nrequestId/ncontentLength/CpaddingLength/Creserved', $header);
        if (false === $h) {
            throw new FastCgiException('Malformed FastCGI record header.', \Exponential\MultiKernel\Proxy\UpstreamException::PROTOCOL);
        }

        return [
            'version' => $h['version'],
            'type' => $h['type'],
            'requestId' => $h['requestId'],
            'contentLength' => $h['contentLength'],
            'paddingLength' => $h['paddingLength'],
        ];
    }
}
