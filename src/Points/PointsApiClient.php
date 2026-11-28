<?php

declare(strict_types=1);

namespace Core45\InPost\Points;

use Core45\InPost\Exceptions\PointsFetchFailed;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Reads the whole InPost points list (config('inpost.points.api_url')), page by page, with
 * Laravel's Http client. Either every page arrives and validates, or PointsFetchFailed is
 * thrown and the caller writes nothing.
 */
final class PointsApiClient
{
    /** The API refuses larger pages. */
    public const int MAX_PER_PAGE = 500;

    /** Far above the real list (~70 pages of 500); stops a runaway total_pages. */
    private const int MAX_PAGES = 2000;

    /**
     * @return array<string, array<string, mixed>> API items keyed by point name; empty when the API reports no pages
     *
     * @throws PointsFetchFailed
     */
    public function fetchAll(): array
    {
        $first = $this->fetchPage(1);
        $totalPages = $first['total_pages'];

        if ($totalPages < 1) {
            return [];
        }

        if ($totalPages > self::MAX_PAGES) {
            throw PointsFetchFailed::invalidBody(1, "total_pages {$totalPages} is above ".self::MAX_PAGES);
        }

        $points = [];
        $this->collect($points, $first['items']);

        for ($page = 2; $page <= $totalPages; $page++) {
            $this->collect($points, $this->fetchPage($page)['items']);
        }

        return $points;
    }

    /**
     * @param  array<string, array<string, mixed>>  $points
     * @param  list<mixed>  $items
     */
    private function collect(array &$points, array $items): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }

            $name = $item['name'] ?? null;

            if (!is_string($name) || trim($name) === '') {
                continue;
            }

            /** @var array<string, mixed> $item */
            $points[trim($name)] = $item;
        }
    }

    /**
     * @return array{total_pages: int, items: list<mixed>}
     *
     * @throws PointsFetchFailed
     */
    private function fetchPage(int $page): array
    {
        try {
            $response = Http::acceptJson()
                ->timeout(max(1, (int) config('inpost.points.timeout', 30)))
                ->retry(max(1, 1 + (int) config('inpost.points.retries', 2)), 500, throw: false)
                ->get((string) config('inpost.points.api_url'), [
                    'page' => $page,
                    'per_page' => $this->perPage(),
                ]);
        } catch (ConnectionException $exception) {
            throw PointsFetchFailed::unreachable($page, $exception);
        }

        return $this->validate($page, $response);
    }

    /**
     * @return array{total_pages: int, items: list<mixed>}
     *
     * @throws PointsFetchFailed
     */
    private function validate(int $page, Response $response): array
    {
        if (!$response->successful()) {
            throw PointsFetchFailed::badStatus($page, $response->status());
        }

        $body = $response->json();

        if (!is_array($body)) {
            throw PointsFetchFailed::invalidBody($page, 'not a JSON object');
        }

        $totalPages = $body['total_pages'] ?? null;
        $items = $body['items'] ?? null;

        if (!is_int($totalPages) || $totalPages < 0) {
            throw PointsFetchFailed::invalidBody($page, 'total_pages missing or not a non-negative integer');
        }

        if (!is_array($items) || !array_is_list($items)) {
            throw PointsFetchFailed::invalidBody($page, 'items missing or not a list');
        }

        return ['total_pages' => $totalPages, 'items' => $items];
    }

    private function perPage(): int
    {
        return max(1, min(self::MAX_PER_PAGE, (int) config('inpost.points.per_page', self::MAX_PER_PAGE)));
    }
}
