<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Grocy Importer contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\GrocyCompanion\Service;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Exception\RequestException;
use OCA\GrocyCompanion\Exception\SetupException;

/**
 * HTTP client for the Grocy REST API (v1).
 *
 * Authentication is the GROCY-API-KEY header (no basic auth). Every response
 * body is decoded with ExactJson so numbers keep their exact decimal form
 * (equivalent of the CLI's parse_float=Decimal).
 */
final class GrocyClient {
    /** Seconds, per HTTP request (CLI: REQUEST_TIMEOUT). */
    public const REQUEST_TIMEOUT = 30;

    private readonly Client $guzzle;

    public function __construct(
        private readonly string $baseUrl,
        private readonly string $apiKey,
        ?Client $guzzle = null,
    ) {
        $this->guzzle = $guzzle
            ?? new Client([
                'timeout' => self::REQUEST_TIMEOUT,
                'connect_timeout' => self::REQUEST_TIMEOUT,
            ]);
    }

    /**
     * Absolute URL for a /api path (grocy_url in the CLI).
     */
    public function url(string $path): string {
        return rtrim($this->baseUrl, '/') . '/api/' . ltrim($path, '/');
    }

    /**
     * GET an API path, return the decoded JSON (numbers as exact strings).
     *
     * @throws SetupException on connection, authentication or HTTP errors
     */
    public function get(string $path, string $label): mixed {
        $url = $this->url($path);
        try {
            $response = $this->guzzle->request('GET', $url, [
                'headers' => ['GROCY-API-KEY' => $this->apiKey],
            ]);
        } catch (ConnectException $e) {
            throw new SetupException(sprintf('%s: cannot reach %s (%s)', $label, $url, $e->getMessage()));
        } catch (RequestException $e) {
            if ($e->getResponse() !== null) {
                // HTTP error with a body: let the status handling below report it
                $status = $e->getResponse()->getStatusCode();
                $body = (string)$e->getResponse()->getBody();
                return self::throwHttpError($label, 'GET', $url, $status, $body);
            }
            throw new SetupException(sprintf('%s: cannot reach %s (%s)', $label, $url, $e->getMessage()));
        }

        $status = $response->getStatusCode();
        $body = (string)$response->getBody();
        if ($status === 401 || $status === 403) {
            throw new SetupException(sprintf(
                '%s: authentication failed (HTTP %d) for %s — check the configured credentials',
                $label,
                $status,
                $url,
            ));
        }
        if ($status !== 200) {
            return self::throwHttpError($label, 'GET', $url, $status, $body);
        }
        try {
            return ExactJson::decode($body);
        } catch (\Throwable) {
            throw new SetupException(sprintf('%s: GET %s did not return valid JSON', $label, $url));
        }
    }

    /**
     * POST a JSON body to an API path. The caller passes the exact JSON
     * body (amounts kept as exact decimal literals); the response's
     * status and body are returned for the caller to judge.
     *
     * @return array{status: int, body: string}
     * @throws \RuntimeException when the connection itself fails
     */
    public function post(string $path, string $bodyJson): array {
        return $this->write('POST', $path, $bodyJson);
    }

    /**
     * PUT a JSON body to an API path — as post(), for the endpoints
     * that edit an object in place.
     *
     * @return array{status: int, body: string}
     * @throws \RuntimeException when the connection itself fails
     */
    public function put(string $path, string $bodyJson): array {
        return $this->write('PUT', $path, $bodyJson);
    }

    /**
     * POST a stock entry. The caller passes the exact JSON body built by
     * RowPipeline::stockBodyJson (amount kept as an exact decimal literal).
     *
     * @return array{status: int, body: string}
     * @throws \RuntimeException when the connection itself fails
     */
    public function addStock(string $productId, string $bodyJson): array {
        return $this->write('POST', 'stock/products/' . $productId . '/add', $bodyJson);
    }

    /**
     * @return array{status: int, body: string}
     * @throws \RuntimeException when the connection itself fails
     */
    private function write(string $method, string $path, string $bodyJson): array {
        $url = $this->url($path);
        try {
            $response = $this->guzzle->request($method, $url, [
                'headers' => [
                    'GROCY-API-KEY' => $this->apiKey,
                    'Content-Type' => 'application/json',
                ],
                'body' => $bodyJson,
            ]);
        } catch (ConnectException $e) {
            throw new \RuntimeException($e->getMessage());
        } catch (RequestException $e) {
            if ($e->getResponse() !== null) {
                return [
                    'status' => $e->getResponse()->getStatusCode(),
                    'body' => (string)$e->getResponse()->getBody(),
                ];
            }
            throw new \RuntimeException($e->getMessage());
        }
        return [
            'status' => $response->getStatusCode(),
            'body' => (string)$response->getBody(),
        ];
    }

    /**
     * @return never
     */
    private static function throwHttpError(string $label, string $method, string $url, int $status, string $body): never {
        throw new SetupException(sprintf(
            '%s: %s %s returned HTTP %d: %s',
            $label,
            $method,
            $url,
            $status,
            mb_substr($body, 0, 200),
        ));
    }
}
