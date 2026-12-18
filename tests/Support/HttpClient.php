<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use CurlHandle;
use RuntimeException;
use SensitiveParameter;

final readonly class HttpClient
{
    public function __construct(#[SensitiveParameter] private ?string $token = null, private string $base = 'http://app:8000')
    {
    }

    public function request(string $method, string $path, ?array $data = null, array $extraHeaders = []): HttpResponse
    {
        $handle = curl_init($this->base . $path);
        $headers = [];
        $outgoing = ['Accept: application/json', 'Content-Type: application/json', ...$extraHeaders];
        if ($this->token !== null) {
            $outgoing[] = 'Authorization: Bearer ' . $this->token;
        }
        curl_setopt_array($handle, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => $outgoing, CURLOPT_HEADERFUNCTION => static function (CurlHandle $handle, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$key, $value] = explode(':', $line, 2);
                    $headers[strtolower(trim($key))] = trim($value);
                }

                return strlen($line);
            }]);
        if ($data !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, json_encode($data, JSON_THROW_ON_ERROR));
        }
        $body = curl_exec($handle);
        if ($body === false) {
            throw new RuntimeException(curl_error($handle));
        }
        $status = curl_getinfo($handle, CURLINFO_RESPONSE_CODE);

        return new HttpResponse($status, json_decode($body, true, 64, JSON_THROW_ON_ERROR), $headers);
    }
}
