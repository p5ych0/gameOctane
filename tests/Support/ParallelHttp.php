<?php

declare(strict_types=1);

namespace P5ych0\GameOctane\Tests\Support;

use CurlHandle;
use RuntimeException;
use SensitiveParameter;

final readonly class ParallelHttp
{
    public function commands(array $first, array $second): array
    {
        $handles = [$this->handle('http://app:8000/commands', getenv('ADA_TOKEN'), $first),
            $this->handle('http://peer:8000/commands', getenv('BOHDAN_TOKEN'), $second)];
        $multi = curl_multi_init();
        foreach ($handles as $handle) {
            curl_multi_add_handle($multi, $handle);
        }
        do {
            $status = curl_multi_exec($multi, $running);
            if ($running > 0) {
                curl_multi_select($multi, 1.0);
            }
        } while ($running > 0 && $status === CURLM_OK);
        if ($status !== CURLM_OK) {
            throw new RuntimeException('Concurrent HTTP transport failed.');
        }
        $results = [];
        foreach ($handles as $handle) {
            $results[] = new HttpResponse(curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                json_decode(curl_multi_getcontent($handle), true, 64, JSON_THROW_ON_ERROR), []);
            curl_multi_remove_handle($multi, $handle);
        }

        return $results;
    }

    private function handle(string $url, #[SensitiveParameter] string $token, array $body): CurlHandle
    {
        $handle = curl_init($url);
        curl_setopt_array($handle, [CURLOPT_POST => true, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30,
            CURLOPT_POSTFIELDS => json_encode($body, JSON_THROW_ON_ERROR),
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Content-Type: application/json', 'Authorization: Bearer ' . $token]]);

        return $handle;
    }
}
