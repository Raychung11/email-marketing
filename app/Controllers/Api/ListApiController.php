<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Core\Request;
use App\Core\Response;
use App\Repositories\ContactRepository;
use App\Repositories\ListRepository;
use App\Services\ContactService;

/**
 * /api/v1/lists/{slug}/contacts
 *
 * Being on a list is not permission to be emailed. The compliance gate still
 * decides that for every message, so this never looks at consent.
 */
final class ListApiController
{
    public function __construct(
        private readonly ListRepository $lists,
        private readonly ContactRepository $contacts,
        private readonly ContactService $service,
    ) {
    }

    public function addContact(Request $request): Response
    {
        $list = $this->lists->findBySlug((string) $request->route('slug'));

        if ($list === null) {
            return Response::json(['error' => ['code' => 'LIST_NOT_FOUND', 'message' => 'There is no list with that name.']], 404);
        }

        $contact = $this->contacts->findByUuid($request->string('contact_uuid'));

        if ($contact === null) {
            return Response::json(['error' => ['code' => 'CONTACT_NOT_FOUND', 'message' => 'Contact not found.']], 404);
        }

        $added = $this->service->addToList((int) $contact['id'], (int) $list['id']);

        // Repeating the call is safe, which is what a retry needs.
        return Response::json([
            'data' => ['list' => (string) $list['slug'], 'contact_uuid' => (string) $contact['uuid'], 'added' => $added],
        ], $added ? 201 : 200);
    }
}
