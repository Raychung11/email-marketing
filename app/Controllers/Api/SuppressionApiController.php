<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\SuppressionRepository;

/**
 * GET /api/v1/suppressions?since=2026-12-24T00:00:00Z&page=1
 *
 * An opt-out here is news to every other system that writes to the same people.
 * A caller keeps the `created_at` of the last row it saw and asks again from
 * there; the boundary is inclusive, so a row may come back twice and none is
 * missed.
 */
final class SuppressionApiController
{
    private const PER_PAGE = 200;

    public function __construct(private readonly SuppressionRepository $suppressions)
    {
    }

    public function index(Request $request): Response
    {
        $since = $request->string('since');
        $at    = $since === '' ? 0 : strtotime($since);

        if ($at === false) {
            return Response::json([
                'error' => ['code' => 'VALIDATION_FAILED', 'message' => 'since must be a date and time, such as 2026-12-24T00:00:00Z.'],
            ], 422);
        }

        $page = max(1, $request->int('page', 1));
        $rows = $this->suppressions->activeSince(gmdate('Y-m-d H:i:s', $at), $page, self::PER_PAGE);

        return Response::json([
            'data' => array_map(static fn (array $row): array => [
                'email'      => (string) $row['email_normalized'],
                'reason'     => (string) $row['reason'],
                'created_at' => str_replace(' ', 'T', (string) $row['created_at']) . 'Z',
            ], $rows),
            'meta' => ['page' => $page, 'per_page' => self::PER_PAGE, 'more' => count($rows) === self::PER_PAGE],
        ]);
    }
}
