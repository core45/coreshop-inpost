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

    /** Share of items without a usable name tolerated before the fetch counts as broken. */
    private const float MAX_MALFORMED_SHARE = 0.01;

    /** Share of the API's own count that must arrive, when it reports one. */
    private const float MIN_COUNT_SHARE = 0.99;

    /**
     * The list is complete only when every page arrives with the same total_pages, every page
     * but the last is as full as page 1 (which shows the page size the API really uses), the
     * last page is not empty, almost every item has a storable name (non-empty, valid UTF-8, at most 255 characters), and, when the API reports a total
     * count, almost all of it arrived. Anything else is a partial list that would mark real
     * points non-operating, so it is refused.
     *
     * Gives up after config('inpost.points.deadline_seconds', 1500) in total, below the schedule's overlap lock.
     *
     * @return array<string, array<string, mixed>> API items keyed by point name; empty when the API reports no pages
     *
     * @throws PointsFetchFailed
     */
    public function fetchAll(): array
    {
        $deadline = microtime(true) + max(1, (int) config('inpost.points.deadline_seconds', 1500));
        $result = $this->fetchOnce($deadline);

        // The API list shifts while it is paged (a point added or removed moves items across a
        // page boundary), so a list shorter than the API's own count is fetched once more.
        if ($result['reported'] !== null && count($result['points']) < $result['reported']) {
            $result = $this->fetchOnce($deadline);
        }

        $reported = $result['reported'];

        if ($reported !== null && count($result['points']) < $reported * self::MIN_COUNT_SHARE) {
            throw PointsFetchFailed::incomplete(count($result['points'])." points arrived, the API reports {$reported}");
        }

        return $result['points'];
    }

    /**
     * One pass over every page.
     *
     * @return array{points: array<string, array<string, mixed>>, reported: int|null}
     *
     * @throws PointsFetchFailed
     */
    private function fetchOnce(float $deadline): array
    {
        $first = $this->fetchPage(1);
        $totalPages = $first['total_pages'];

        if ($totalPages < 1) {
            return ['points' => [], 'reported' => null];
        }

        if ($totalPages > self::MAX_PAGES) {
            throw PointsFetchFailed::invalidBody(1, "total_pages {$totalPages} is above ".self::MAX_PAGES);
        }

        $pageSize = count($first['items']);
        $points = [];
        $received = 0;
        $malformed = 0;

        for ($page = 1; $page <= $totalPages; $page++) {
            if (microtime(true) > $deadline) {
                throw PointsFetchFailed::incomplete("the overall fetch deadline passed before page {$page} of {$totalPages}");
            }

            $body = $page === 1 ? $first : $this->fetchPage($page);
            $items = $body['items'];

            if ($body['total_pages'] !== $totalPages) {
                throw PointsFetchFailed::incomplete("total_pages changed from {$totalPages} to {$body['total_pages']} on page {$page}");
            }

            if ($items === [] || ($page < $totalPages && count($items) < $pageSize)) {
                throw PointsFetchFailed::incomplete('page '.$page.' of '.$totalPages.' has '.count($items).' items, page 1 had '.$pageSize);
            }

            $received += count($items);
            $malformed += $this->collect($points, $items);
        }

        if ($malformed > $received * self::MAX_MALFORMED_SHARE) {
            throw PointsFetchFailed::incomplete("{$malformed} of {$received} items have no usable name");
        }

        return ['points' => $points, 'reported' => $first['count']];
    }

    /**
     * @param  array<string, array<string, mixed>>  $points
     * @param  list<mixed>  $items
     * @return int items skipped because they have no usable name
     */
    private function collect(array &$points, array $items): int
    {
        $skipped = 0;

        foreach ($items as $item) {
            $name = is_array($item) ? ($item['name'] ?? null) : null;

            if (!is_array($item) || !is_string($name) || trim($name) === '' || mb_strlen(trim($name)) > PointsSynchronizer::MAX_NAME_LENGTH || !mb_check_encoding($name, 'UTF-8')) {
                $skipped++;

                continue;
            }

            /** @var array<string, mixed> $item */
            $points[trim($name)] = $item;
        }

        return $skipped;
    }

    /**
     * @return array{total_pages: int, count: int|null, items: list<mixed>}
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
     * @return array{total_pages: int, count: int|null, items: list<mixed>}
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

        $count = $body['count'] ?? null;

        return ['total_pages' => $totalPages, 'count' => is_int($count) && $count > 0 ? $count : null, 'items' => $items];
    }

    private function perPage(): int
    {
        return max(1, min(self::MAX_PER_PAGE, (int) config('inpost.points.per_page', self::MAX_PER_PAGE)));
    }
}
