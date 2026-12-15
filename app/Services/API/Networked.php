<?php

namespace App\Services\API;

use GuzzleHttp\Client;
use Illuminate\Support\Facades\Log;

/**
 * Networked Service - Handles HTTP operations for API communication
 * 
 * Uses existing lcegateway config for backward compatibility
 */
class Networked
{
    /**
     * Little Caesars asks every reporting API call (Token and GetReportBlobs) to carry
     * this header, so their bot protection can tell our exports from bot traffic
     * (API Data Update, December 9th, 2026). Not needed on the blob download.
     */
    public const SOURCE_HEADER = 'x-lce-source';
    public const SOURCE_VALUE = 'cv-data-export';

    /**
     * Fetch OAuth access token (existing implementation)
     */
    public function fetchAccessToken(Client $http): string
    {
        $url = rtrim(config('services.lcegateway.portal_server'), '/') . '/Token';

        try {
            $response = $http->post($url, [
                'form_params' => [
                    'grant_type' => 'password',
                    'UserName' => config('services.lcegateway.username'),
                    'Password' => config('services.lcegateway.password'),
                ],
                'headers' => [
                    'Accept' => 'application/json,text/plain,*/*',
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    self::SOURCE_HEADER => self::SOURCE_VALUE,
                ],
                'timeout' => 60,
                'connect_timeout' => 15,
                'http_errors' => false,
            ]);

            $status = $response->getStatusCode();
            if ($status >= 400) {
                throw new \RuntimeException("Token endpoint returned HTTP {$status}");
            }

            $body = json_decode((string) $response->getBody(), true);
            $token = $body['access_token'] ?? null;

            if (!$token) {
                throw new \RuntimeException('access_token missing in token response');
            }

            return $token;

        } catch (\Exception $e) {
            Log::error("Failed to fetch access token: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Get report blob URI from API (existing implementation)
     */
    public function getReportBlobUri(
        Client $http,
        string $url,
        string $hmacHeader,
        string $bearer
    ): string {

        try {
            $resp = $http->get($url, [
                'headers' => [
                    'HMacAuthorizationHeader' => $hmacHeader,
                    'Authorization' => 'bearer ' . $bearer,
                    'Content-Type' => 'application/json',
                    self::SOURCE_HEADER => self::SOURCE_VALUE,
                ],
                'http_errors' => false,
                'timeout' => 90,
                'connect_timeout' => 15,
                'stream' => true,
            ]);

            $status = $resp->getStatusCode();
            if ($status >= 400) {
                throw new \RuntimeException("GetReportBlobs returned HTTP {$status}");
            }

            $bodyString = (string) $resp->getBody();
            $decodedOnce = json_decode($bodyString, true);
            $data = is_string($decodedOnce) ? json_decode($decodedOnce, true) : $decodedOnce;

            if (empty($data[0]['ReportBlobUri'])) {
                throw new \RuntimeException('ReportBlobUri not found in response');
            }

            return $data[0]['ReportBlobUri'];

        } catch (\Exception $e) {
            Log::error("Failed to get blob URI: " . $e->getMessage());
            throw $e;
        }
    }

    /**
     * Download ZIP file from blob URI (existing implementation)
     */
    public function downloadZip(Client $http, string $downloadUrl): string
    {
        $timestamp = time();
        $zipPath = storage_path('app') . DIRECTORY_SEPARATOR . "temp_report_{$timestamp}.zip";

        try {
            $http->get($downloadUrl, [
                'sink' => $zipPath,
                'timeout' => 600, // 10 minutes
                'connect_timeout' => 20,
                'http_errors' => false,
            ]);

            if (!is_file($zipPath) || filesize($zipPath) === 0) {
                throw new \RuntimeException('Downloaded ZIP is empty or missing');
            }

            $fileSize = filesize($zipPath);

            return $zipPath;

        } catch (\Exception $e) {
            Log::error("Failed to download ZIP: " . $e->getMessage());

            // Cleanup partial download
            if (file_exists($zipPath)) {
                @unlink($zipPath);
            }

            throw $e;
        }
    }
}