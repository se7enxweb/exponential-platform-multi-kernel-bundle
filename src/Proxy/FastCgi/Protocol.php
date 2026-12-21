<?php

declare(strict_types=1);

namespace Exponential\MultiKernel\Proxy\FastCgi;

/**
 * FastCGI 1.0 record encoding and decoding (the parts a responder client needs).
 */
final class Protocol
{
    public const int VERSION = 1;

    public const int BEGIN_REQUEST = 1;
    public const int ABORT_REQUEST = 2;
    public const int END_REQUEST = 3;
    public const int PARAMS = 4;
    public const int STDIN = 5;
    public const int STDOUT = 6;
    public const int STDERR = 7;

    public const int ROLE_RESPONDER = 1;
    public const int FLAG_KEEP_CONN = 1;

    public const int REQUEST_COMPLETE = 0;
    public const int CANT_MPX_CONN = 1;
    public const int OVERLOADED = 2;
    public const int UNKNOWN_ROLE = 3;

    public const int MAX_CONTENT = 65535;
    public const int HEADER_LENGTH = 8;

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
            $params[substr($data, $offset, $nameLength)] = substr($data, $offset + $nameLength, $valueLength);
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
        $long = unpack('N', substr($data, $offset, 4));
        $value = (false === $long ? 0 : (int) $long[1]) & 0x7FFFFFFF;
        $offset += 4;

        return $value;
    }

    /** @return array{version: int, type: int, requestId: int, contentLength: int, paddingLength: int} */
    public static function decodeHeader(string $header): array
    {
        if (\strlen($header) !== self::HEADER_LENGTH) {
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
