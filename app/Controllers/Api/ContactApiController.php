<?php

declare(strict_types=1);

namespace App\Controllers\Api;

use App\Compliance\ComplianceService;
use App\Core\Clock;
use App\Core\Config;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\ContactRepository;
use App\Services\ConsentService;
use App\Services\ContactService;
use App\Services\SuppressionService;
use App\Support\TenantContext;

/**
 * /api/v1/contacts
 *
 * Note what the API deliberately cannot do: it cannot grant consent it has no
 * evidence for, and it cannot clear a suppression. A contact created through the
 * API with no consent payload gets an explicit `unknown` consent record, which
 * means marketing sending stays blocked in jurisdictions that require a basis —
 * the same behaviour as the UI, because an integration is not a loophole.
 */
final class ContactApiController
{
    public function __construct(
        private readonly ContactService $contacts,
        private readonly ContactRepository $repository,
        private readonly ConsentService $consent,
        private readonly ComplianceService $compliance,
        private readonly SuppressionService $suppressions,
        private readonly TenantContext $tenant,
        private readonly Config $config,
        private readonly Clock $clock,
    ) {
    }

    public function index(Request $request): Response
    {
        $perPage = max(1, min($request->int('per_page', 50), 200));
        $page    = max(1, $request->int('page', 1));

        $result = $this->contacts->paginate([
            'search'    => $request->string('search'),
            'status'    => $request->string('status'),
            'country'   => $request->string('country'),
            'consent'   => $request->string('consent'),
            'tag_id'    => $request->int('tag_id'),
            'list_id'   => $request->int('list_id'),
        ], $page, $perPage);

        return Response::json([
            'data' => array_map([$this, 'present'], $result['rows']),
            'meta' => [
                'page'     => $result['page'],
                'per_page' => $result['per_page'],
                'total'    => $result['total'],
                'pages'    => $result['pages'],
            ],
        ]);
    }

    public function show(Request $request): Response
    {
        $contact = $this->repository->findByUuid((string) $request->route('uuid'));

        if ($contact === null) {
            return Response::json(['error' => ['code' => 'NOT_FOUND', 'message' => 'Contact not found.']], 404);
        }

        $decision = $this->compliance->canSendMarketingEmail($this->tenant->organisation(), $contact);

        return Response::json([
            'data' => array_merge($this->present($contact), [
                'consent'     => $this->consent->current((int) $contact['id']),
                'eligibility' => $decision->toArray(),
            ]),
        ]);
    }

    /**
     * Create or update by email (upsert), which is what an integration almost
     * always wants.
     *
     * A consent payload is honoured either way. For somebody already on file it
     * is weighed against what they have told us before — see
     * ConsentService::applyReported() — and `meta.consent` says what became of
     * it, so an integration can tell "recorded" from "they opted out earlier".
     */
    public function store(Request $request): Response
    {
        $email = $request->string('email');

        if (!is_valid_email($email)) {
            return Response::json([
                'error' => [
                    'code'    => 'VALIDATION_FAILED',
                    'message' => 'A valid email address is required.',
                    'errors'  => ['email' => ['A valid email address is required.']],
                ],
            ], 422);
        }

        $attributes = [
            'email'           => $email,
            'first_name'      => $request->string('first_name') ?: null,
            'last_name'       => $request->string('last_name') ?: null,
            'phone'           => $request->string('phone') ?: null,
            'company'         => $request->string('company') ?: null,
            'job_title'       => $request->string('job_title') ?: null,
            'country'         => $request->string('country') ?: null,
            'state'           => $request->string('state') ?: null,
            'city'            => $request->string('city') ?: null,
            'postcode'        => $request->string('postcode') ?: null,
            'source'          => $request->string('source', 'api'),
            'source_detail'   => $request->string('source_detail') ?: null,
            'customer_status' => $request->string('customer_status') ?: null,
            'lifecycle_stage' => $request->string('lifecycle_stage') ?: null,
        ];

        $attributes = array_filter($attributes, static fn ($value): bool => $value !== null);

        $existing = $this->repository->findByEmail($email);

        $evidence = $this->consentEvidenceFrom($request);

        if ($existing !== null) {
            $contactId = (int) $existing['id'];
            $this->contacts->update($contactId, $attributes);

            // Decided from the records themselves, not from the cached columns.
            $outcome = $evidence === []
                ? 'not_reported'
                : $this->consent->applyReported($contactId, $evidence, $this->suppressions->isSuppressed($email));

            $contact = $this->repository->find($contactId);

            return Response::json([
                'data' => $this->present($contact ?? $existing),
                'meta' => ['consent' => $outcome],
            ], 200);
        }

        $contactId = $this->contacts->create($attributes, $evidence);
        $contact   = $this->repository->find($contactId);

        return Response::json([
            'data' => $this->present($contact ?? []),
            'meta' => ['consent' => $evidence === [] ? 'not_reported' : 'recorded'],
        ], 201);
    }

    public function update(Request $request): Response
    {
        $contact = $this->repository->findByUuid((string) $request->route('uuid'));

        if ($contact === null) {
            return Response::json(['error' => ['code' => 'NOT_FOUND', 'message' => 'Contact not found.']], 404);
        }

        $attributes = array_filter([
            'first_name'      => $request->input('first_name'),
            'last_name'       => $request->input('last_name'),
            'phone'           => $request->input('phone'),
            'company'         => $request->input('company'),
            'job_title'       => $request->input('job_title'),
            'country'         => $request->input('country'),
            'state'           => $request->input('state'),
            'city'            => $request->input('city'),
            'postcode'        => $request->input('postcode'),
            'customer_status' => $request->input('customer_status'),
            'lifecycle_stage' => $request->input('lifecycle_stage'),
        ], static fn ($value): bool => $value !== null);

        $this->contacts->update((int) $contact['id'], $attributes);

        $updated = $this->repository->find((int) $contact['id']);

        return Response::json(['data' => $this->present($updated ?? $contact)]);
    }

    public function destroy(Request $request): Response
    {
        $contact = $this->repository->findByUuid((string) $request->route('uuid'));

        if ($contact === null) {
            return Response::json(['error' => ['code' => 'NOT_FOUND', 'message' => 'Contact not found.']], 404);
        }

        $this->contacts->delete((int) $contact['id']);

        return Response::noContent();
    }

    /**
     * Record consent with evidence.
     *
     * An integration CAN record a consent grant — that is how a website form or a
     * checkout reports an opt-in — but it must supply the evidence, and the record
     * is appended to the history like any other.
     */
    public function recordConsent(Request $request): Response
    {
        $contact = $this->repository->findByUuid((string) $request->route('uuid'));

        if ($contact === null) {
            return Response::json(['error' => ['code' => 'NOT_FOUND', 'message' => 'Contact not found.']], 404);
        }

        $status = $request->string('status', 'granted');

        if (!in_array($status, ['granted', 'withdrawn', 'denied', 'unknown'], true)) {
            return Response::json([
                'error' => ['code' => 'VALIDATION_FAILED', 'message' => 'status must be granted, withdrawn, denied or unknown.'],
            ], 422);
        }

        $evidence = [
            'channel'          => $request->string('channel', 'email'),
            'consent_type'     => $request->string('consent_type', 'express'),
            'source'           => 'api',
            'source_reference' => $request->string('source_reference') ?: null,
            'consent_text'     => $request->string('consent_text') ?: null,
            'ip_address'       => $request->string('contact_ip') ?: null,
            'user_agent'       => $request->string('contact_user_agent') ?: null,
            'consented_at'     => $this->consentedAt($request->string('consented_at')),
        ];

        match ($status) {
            'granted'   => $this->consent->grant((int) $contact['id'], $evidence),
            'withdrawn' => $this->consent->withdraw((int) $contact['id'], $evidence),
            'denied'    => $this->consent->deny((int) $contact['id'], $evidence),
            default     => $this->consent->recordUnknown((int) $contact['id'], $evidence),
        };

        return Response::json([
            'data' => [
                'contact_uuid' => $contact['uuid'],
                'consent'      => $this->consent->current((int) $contact['id'], (string) $evidence['channel']),
            ],
        ], 201);
    }

    /** @return array<string,mixed> */
    private function consentEvidenceFrom(Request $request): array
    {
        $consent = $request->input('consent');

        if (!is_array($consent)) {
            return [];
        }

        return [
            'status'           => (string) ($consent['status'] ?? 'unknown'),
            'consent_type'     => (string) ($consent['consent_type'] ?? 'express'),
            'source'           => 'api',
            'source_reference' => isset($consent['source_reference']) ? (string) $consent['source_reference'] : null,
            'consent_text'     => isset($consent['consent_text']) ? (string) $consent['consent_text'] : null,
            'ip_address'       => isset($consent['ip_address']) ? (string) $consent['ip_address'] : null,
            'user_agent'       => isset($consent['user_agent']) ? (string) $consent['user_agent'] : null,
            'consented_at'     => $this->consentedAt((string) ($consent['consented_at'] ?? '')),
        ];
    }

    /**
     * When the person agreed, in UTC, or null for "now".
     *
     * A website that could not reach us reports the consent later, and the record
     * has to carry the moment the person agreed rather than the moment the message
     * got through. A date that cannot be read is refused: a consent stamped with a
     * guessed time is worse evidence than an error somebody has to fix. One ahead
     * of our clock becomes "now", because two servers a minute apart is ordinary.
     */
    private function consentedAt(string $value): ?string
    {
        if (trim($value) === '') {
            return null;
        }

        // A full timestamp with its offset. A bare local time would be read as
        // UTC and land eight hours out for a Malaysian site.
        if (preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(Z|[+-]\d{2}:\d{2})$/', $value) !== 1
            || strtotime($value) === false
        ) {
            throw new ValidationException([
                'consent.consented_at' => ['consented_at must look like 2026-12-24T10:15:00+08:00.'],
            ]);
        }

        $at  = (int) strtotime($value);
        $now = $this->clock->timestamp();

        return gmdate('Y-m-d H:i:s', min($at, $now));
    }

    /**
     * Public representation.
     *
     * Internal ids never leave the application; integrations address contacts by
     * UUID. The cached compliance mirrors are exposed as hints with clear names,
     * and the authoritative eligibility decision is on the show endpoint.
     *
     * @param array<string,mixed> $contact
     * @return array<string,mixed>
     */
    private function present(array $contact): array
    {
        return [
            'uuid'            => $contact['uuid'] ?? null,
            'email'           => $contact['email'] ?? null,
            'first_name'      => $contact['first_name'] ?? null,
            'last_name'       => $contact['last_name'] ?? null,
            'phone'           => $contact['phone'] ?? null,
            'company'         => $contact['company'] ?? null,
            'job_title'       => $contact['job_title'] ?? null,
            'country'         => $contact['country'] ?? null,
            'state'           => $contact['state'] ?? null,
            'city'            => $contact['city'] ?? null,
            'postcode'        => $contact['postcode'] ?? null,
            'source'          => $contact['source'] ?? null,
            'customer_status' => $contact['customer_status'] ?? null,
            'lifecycle_stage' => $contact['lifecycle_stage'] ?? null,
            'lead_score'      => isset($contact['lead_score']) ? (int) $contact['lead_score'] : 0,
            'customer_value'  => isset($contact['customer_value']) ? (float) $contact['customer_value'] : 0.0,
            'total_revenue'   => isset($contact['total_revenue']) ? (float) $contact['total_revenue'] : 0.0,
            'purchase_count'  => isset($contact['purchase_count']) ? (int) $contact['purchase_count'] : 0,
            'currency'        => $contact['currency'] ?? $this->tenant->currency(),
            'marketing_consent' => (bool) ($contact['marketing_consent_cache'] ?? false),
            'suppressed'      => (bool) ($contact['is_suppressed_cache'] ?? false),
            'created_at'      => $contact['created_at'] ?? null,
            'updated_at'      => $contact['updated_at'] ?? null,
        ];
    }
}
