<?php

namespace Perfbase\Slim\Buffer;

/**
 * One POST of a bulk body, with ext-curl (which perfbase/php-sdk requires).
 * Slim has no HTTP client of its own.
 */
class Uploader
{
    /**
     * @param array<string, string> $headers
     * @param resource $body
     * @return array{0: int, 1: string}|null Status and body, or null when there was no answer
     */
    public function post(
        string $url,
        array $headers,
        $body,
        int $length,
        int $connectTimeout,
        int $timeout,
        ?string $proxy
    ): ?array {
        $lines = ['Expect:'];
        foreach ($headers as $name => $value) {
            $lines[] = $name . ': ' . $value;
        }

        $curl = curl_init($url);
        if ($curl === false) {
            return null;
        }

        curl_setopt_array($curl, [
            // An upload reads from the stream; the method stays POST.
            CURLOPT_UPLOAD => true,
            CURLOPT_CUSTOMREQUEST => 'POST',
            CURLOPT_INFILE => $body,
            CURLOPT_INFILESIZE => $length,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_CONNECTTIMEOUT => $connectTimeout,
            CURLOPT_TIMEOUT => $timeout,
        ]);
        if ($proxy !== null) {
            curl_setopt($curl, CURLOPT_PROXY, $proxy);
        }

        $answer = curl_exec($curl);

        return is_string($answer) ? [(int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE), $answer] : null;
    }
}
