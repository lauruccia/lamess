<?php

declare(strict_types=1);

namespace App\Domain\System;

use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Carica un file su uno spazio compatibile S3 (Backblaze B2, Amazon S3…) con la firma AWS Signature V4.
 * Fa solo «PUT»: basta una chiave di sola scrittura, che non può leggere né cancellare le copie già salvate.
 */
final class ObjectStorageClient
{
    public function __construct(
        private readonly string $endpoint,
        private readonly string $bucket,
        private readonly string $keyId,
        private readonly string $keySecret,
    ) {}

    public function put(string $key, string $file): void
    {
        $base = rtrim(preg_match('#^https?://#i', $this->endpoint) === 1 ? $this->endpoint : 'https://'.$this->endpoint, '/');
        if (! str_starts_with(strtolower($base), 'https://')) {
            throw new RuntimeException('L\'indirizzo dello spazio esterno deve iniziare con https://.');
        }
        $host = (string) parse_url($base, PHP_URL_HOST);
        $path = '/'.rawurlencode($this->bucket).'/'.implode('/', array_map('rawurlencode', explode('/', $key)));
        $sha = (string) hash_file('sha256', $file);
        $date = gmdate('Ymd\THis\Z', now()->getTimestamp());

        $response = Http::withHeaders([
            'x-amz-content-sha256' => $sha,
            'x-amz-date' => $date,
            'Authorization' => self::authorization($host, $path, $sha, $date, self::region($host), $this->keyId, $this->keySecret),
        ])->withBody(Utils::streamFor(Utils::tryFopen($file, 'rb')), 'application/octet-stream')
            ->connectTimeout(20)->timeout(1800)->put($base.$path);

        if (! $response->successful()) {
            $code = preg_match('#<Code>([^<]+)</Code>#', $response->body(), $m) === 1 ? ' '.$m[1] : '';
            throw new RuntimeException("Lo spazio esterno ha rifiutato il file (HTTP {$response->status()}{$code}).");
        }
    }

    /** s3.eu-central-003.backblazeb2.com → eu-central-003; s3.eu-south-1.amazonaws.com → eu-south-1. */
    public static function region(string $host): string
    {
        return preg_match('/^s3[.-]([a-z0-9-]+)\.[a-z0-9-]+\.[a-z.]+$/i', $host, $m) === 1 ? strtolower($m[1]) : 'us-east-1';
    }

    public static function authorization(string $host, string $path, string $sha, string $date, string $region, string $keyId, string $keySecret): string
    {
        $signed = 'host;x-amz-content-sha256;x-amz-date';
        $canonical = "PUT\n{$path}\n\nhost:{$host}\nx-amz-content-sha256:{$sha}\nx-amz-date:{$date}\n\n{$signed}\n{$sha}";
        $day = substr($date, 0, 8);
        $scope = "{$day}/{$region}/s3/aws4_request";
        $signingKey = 'AWS4'.$keySecret;
        foreach ([$day, $region, 's3', 'aws4_request'] as $part) {
            $signingKey = hash_hmac('sha256', $part, $signingKey, true);
        }
        $signature = hash_hmac('sha256', "AWS4-HMAC-SHA256\n{$date}\n{$scope}\n".hash('sha256', $canonical), $signingKey);

        return "AWS4-HMAC-SHA256 Credential={$keyId}/{$scope}, SignedHeaders={$signed}, Signature={$signature}";
    }
}
