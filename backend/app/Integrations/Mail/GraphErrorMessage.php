<?php

namespace App\Integrations\Mail;

/**
 * Turns the Graph bridge's exception text (a prefix, Microsoft's raw JSON and a status code)
 * into "code: message", using the innermost, most specific message. Works on JSON that was
 * cut short, so values stored before this existed read the same way. Anything else is kept.
 */
final class GraphErrorMessage
{
    private const STRING = '"((?:[^"\\\\]|\\\\.)*)"';

    public static function readable(string $raw): string
    {
        // Sign-in (token) errors: {"error":"invalid_client","error_description":"AADSTS…\r\nTrace ID: …"}
        if (preg_match('/"error"\s*:\s*'.self::STRING.'/', $raw, $code) === 1
            && preg_match('/"error_description"\s*:\s*'.self::STRING.'/', $raw, $description) === 1) {
            return self::join(self::decode($code[1]), strtok(self::decode($description[1]), "\r\n") ?: '');
        }

        // Graph errors: {"error":{"code":"…","message":"…","innererror":{…"message":"…"}}}
        if (preg_match('/"code"\s*:\s*'.self::STRING.'/', $raw, $code) === 1) {
            preg_match_all('/"message"\s*:\s*'.self::STRING.'/', $raw, $messages);

            return self::join(self::decode($code[1]), self::decode((string) end($messages[1])));
        }

        return $raw;
    }

    private static function join(string $code, string $message): string
    {
        return trim($message) === '' ? $code : $code.': '.trim($message);
    }

    private static function decode(string $jsonString): string
    {
        return json_decode('"'.$jsonString.'"') ?? stripslashes($jsonString);
    }
}
