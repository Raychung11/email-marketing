<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ApiKeyService;
use App\Services\SuppressionService;
use Tests\Support\TestCase;

/**
 * §48 — the REST API.
 *
 * The tenant is derived from the key. An integration is not a way around consent
 * or suppression, and the tests below are what keeps that true.
 */
final class ApiTest extends TestCase
{
    public function testARequestWithoutAKeyIsRejected(): void
    {
        $this->createOrganisation();

        $response = $this->apiRequest('GET', '/api/v1/contacts', '');

        $this->assertStatus(401, $response);
        $this->assertContainsString('API key is required', $response->body());
    }

    public function testAnInvalidKeyIsRejected(): void
    {
        $this->createOrganisation();

        $response = $this->apiRequest('GET', '/api/v1/contacts', 'aigh_not_a_real_key');

        $this->assertStatus(401, $response);
    }

    public function testTheKeyDecidesTheTenant(): void
    {
        $orgA = $this->createOrganisation();
        $orgB = $this->createOrganisation();

        $this->bindTenant($orgA['organisation_id']);
        $this->createContact(['email' => 'a-only@example.com']);
        $keyA = $this->issueKey($orgA['organisation_id'], ['contacts:read']);

        $this->bindTenant($orgB['organisation_id']);
        $this->createContact(['email' => 'b-only@example.com']);

        $response = $this->apiRequest('GET', '/api/v1/contacts', $keyA);
        $payload  = json_decode($response->body(), true);

        $this->assertStatus(200, $response);
        $this->assertCount(1, $payload['data']);
        $this->assertSame('a-only@example.com', $payload['data'][0]['email'], 'Only the key owner\'s contacts');
    }

    public function testScopesAreEnforcedPerEndpoint(): void
    {
        $org       = $this->createOrganisation();
        $readOnly  = $this->issueKey($org['organisation_id'], ['contacts:read']);

        $this->assertStatus(200, $this->apiRequest('GET', '/api/v1/contacts', $readOnly));

        $write = $this->apiRequest('POST', '/api/v1/contacts', $readOnly, ['email' => 'new@example.com']);

        $this->assertStatus(403, $write);
        $this->assertContainsString('contacts:write', $write->body(), 'The response names the missing scope');
    }

    public function testARevokedKeyStopsWorking(): void
    {
        $org = $this->createOrganisation();
        $this->bindTenant($org['organisation_id']);

        /** @var ApiKeyService $keys */
        $keys   = $this->container->make(ApiKeyService::class);
        $issued = $keys->create('Integration', ['contacts:read']);

        $this->assertStatus(200, $this->apiRequest('GET', '/api/v1/contacts', $issued['key']));

        $keys->revoke($issued['id']);

        $this->assertStatus(401, $this->apiRequest('GET', '/api/v1/contacts', $issued['key']));
    }

    public function testOnlyAHashOfTheKeyIsStored(): void
    {
        $org = $this->createOrganisation();
        $this->bindTenant($org['organisation_id']);

        /** @var ApiKeyService $keys */
        $keys   = $this->container->make(ApiKeyService::class);
        $issued = $keys->create('Integration', ['contacts:read']);

        $row = $this->connection->selectOne('SELECT * FROM api_keys WHERE id = ?', [$issued['id']]);

        $this->assertNotSame($issued['key'], (string) $row['key_hash'], 'The plaintext key is not stored');
        $this->assertSame(hash('sha256', $issued['key']), (string) $row['key_hash']);
        $this->assertContainsString((string) $row['key_prefix'], $issued['key'], 'Only a prefix is kept for display');
    }

    public function testContactsCanBeCreatedAndUpsertedThroughTheApi(): void
    {
        $org = $this->createOrganisation();
        $key = $this->issueKey($org['organisation_id'], ['contacts:read', 'contacts:write']);

        $created = $this->apiRequest('POST', '/api/v1/contacts', $key, [
            'email'      => 'api@example.com',
            'first_name' => 'Api',
            'country'    => 'US',
        ]);

        $this->assertStatus(201, $created);

        $payload = json_decode($created->body(), true);
        $this->assertSame('api@example.com', $payload['data']['email']);
        $this->assertNotNull($payload['data']['uuid'], 'Integrations address contacts by UUID');

        // Posting the same address again updates rather than erroring, which is
        // what an integration retry needs.
        $again = $this->apiRequest('POST', '/api/v1/contacts', $key, [
            'email'      => 'api@example.com',
            'first_name' => 'Updated',
        ]);

        $this->assertStatus(200, $again);
        $this->assertSame('Updated', json_decode($again->body(), true)['data']['first_name']);
    }

    public function testInternalIdsAreNeverExposed(): void
    {
        $org = $this->createOrganisation();
        $this->bindTenant($org['organisation_id']);
        $this->createContact(['email' => 'hidden@example.com']);

        $key      = $this->issueKey($org['organisation_id'], ['contacts:read']);
        $response = $this->apiRequest('GET', '/api/v1/contacts', $key);
        $payload  = json_decode($response->body(), true);

        $this->assertFalse(array_key_exists('id', $payload['data'][0]), 'No internal primary key');
        $this->assertFalse(array_key_exists('organisation_id', $payload['data'][0]), 'No tenant key');
    }

    public function testAContactCreatedThroughTheApiWithNoConsentIsNotMarketable(): void
    {
        $org = $this->createOrganisation(['country' => 'AU']);
        $key = $this->issueKey($org['organisation_id'], ['contacts:read', 'contacts:write']);

        $created = $this->apiRequest('POST', '/api/v1/contacts', $key, [
            'email'   => 'api-au@example.com.au',
            'country' => 'AU',
        ]);

        $uuid     = json_decode($created->body(), true)['data']['uuid'];
        $response = $this->apiRequest('GET', '/api/v1/contacts/' . $uuid, $key);
        $payload  = json_decode($response->body(), true);

        $this->assertFalse(
            $payload['data']['eligibility']['allowed'],
            'An integration cannot conjure consent it has no evidence for'
        );
        $this->assertSame('AU_CONSENT_UNKNOWN', $payload['data']['eligibility']['reason']);
    }

    public function testConsentCanBeReportedWithEvidence(): void
    {
        $org = $this->createOrganisation(['country' => 'AU']);
        $key = $this->issueKey($org['organisation_id'], ['contacts:read', 'contacts:write']);

        $created = $this->apiRequest('POST', '/api/v1/contacts', $key, [
            'email'   => 'website-signup@example.com.au',
            'country' => 'AU',
            'consent' => [
                'status'           => 'granted',
                'consent_type'     => 'express',
                'source_reference' => 'checkout form',
                'consent_text'     => 'Email me maintenance reminders',
                'ip_address'       => '198.51.100.77',
            ],
        ]);

        $uuid    = json_decode($created->body(), true)['data']['uuid'];
        $payload = json_decode($this->apiRequest('GET', '/api/v1/contacts/' . $uuid, $key)->body(), true);

        $this->assertTrue($payload['data']['eligibility']['allowed'], 'With evidence, the contact is marketable');
        $this->assertSame('granted', $payload['data']['consent']['status']);
        $this->assertSame('198.51.100.77', $payload['data']['consent']['ip_address'], 'The evidence is retained');
    }

    public function testTheApiCannotClearASuppression(): void
    {
        $org = $this->createOrganisation(['country' => 'US']);
        $this->bindTenant($org['organisation_id']);

        /** @var SuppressionService $suppressions */
        $suppressions = $this->container->make(SuppressionService::class);
        $suppressions->suppressForComplaint('complained@example.com', 'ses');

        $key = $this->issueKey($org['organisation_id'], ['contacts:read', 'contacts:write']);

        // An integration reports an opt-in for an address that complained. The
        // consent record is appended — but the suppression stands.
        $created = $this->apiRequest('POST', '/api/v1/contacts', $key, [
            'email'   => 'complained@example.com',
            'country' => 'US',
            'consent' => ['status' => 'granted', 'consent_type' => 'express'],
        ]);

        $uuid    = json_decode($created->body(), true)['data']['uuid'];
        $payload = json_decode($this->apiRequest('GET', '/api/v1/contacts/' . $uuid, $key)->body(), true);

        $this->assertFalse($payload['data']['eligibility']['allowed']);
        $this->assertSame('SUPPRESSED_COMPLAINT', $payload['data']['eligibility']['reason']);

        $this->bindTenant($org['organisation_id']);
        $this->assertTrue($suppressions->isSuppressed('complained@example.com'));
    }

    public function testCsrfDoesNotApplyToApiRequests(): void
    {
        $org = $this->createOrganisation();
        $key = $this->issueKey($org['organisation_id'], ['contacts:write']);

        // The API authenticates with a bearer token, not a cookie, so there is no
        // CSRF surface — and requiring a token would make it unusable.
        $response = $this->apiRequest('POST', '/api/v1/contacts', $key, ['email' => 'nocsrf@example.com']);

        $this->assertStatus(201, $response);
    }

    public function testRateLimitHeadersAreReturned(): void
    {
        $org = $this->createOrganisation();
        $key = $this->issueKey($org['organisation_id'], ['contacts:read']);

        $headers = $this->apiRequest('GET', '/api/v1/contacts', $key)->headers();

        $this->assertTrue(isset($headers['X-RateLimit-Limit']));
        $this->assertTrue(isset($headers['X-RateLimit-Remaining']));
    }

    public function testPingIsAvailableWithoutAKey(): void
    {
        $response = $this->apiRequest('GET', '/api/v1/ping', '');

        $this->assertStatus(200, $response);
        $this->assertContainsString('"ok":true', $response->body());
    }

    // ------------------------------------------- consent for people already on file

    public function testConsentReportedForAnExistingContactIsRecorded(): void
    {
        $org = $this->createOrganisation(['country' => 'MY']);
        $key = $this->issueKey($org['organisation_id'], ['contacts:read', 'contacts:write']);
        $this->createContact(['email' => 'known@example.test', 'country' => 'MY']);

        $response = $this->apiRequest('POST', '/api/v1/contacts', $key, $this->signup('known@example.test'));
        $payload  = json_decode($response->body(), true);

        $this->assertStatus(200, $response);
        $this->assertSame('recorded', $payload['meta']['consent']);
        $this->assertTrue($payload['data']['marketing_consent']);

        $shown = $this->apiRequest('GET', '/api/v1/contacts/' . $payload['data']['uuid'], $key);
        $shown = json_decode($shown->body(), true)['data'];

        $this->assertTrue($shown['eligibility']['allowed'], 'They agreed, so they can be emailed');
        $this->assertSame('Email me the free price snapshot.', $shown['consent']['consent_text']);

        // A retry changes nothing and adds no second record.
        $again = $this->apiRequest('POST', '/api/v1/contacts', $key, $this->signup('known@example.test'));
        $this->assertSame('already_granted', json_decode($again->body(), true)['meta']['consent']);
        $this->assertSame(1, $this->consentRows('known@example.test', 'granted'));
    }

    public function testReportedConsentCannotOverrideAnUnsubscribe(): void
    {
        $org = $this->createOrganisation(['country' => 'MY']);
        $key = $this->issueKey($org['organisation_id'], ['contacts:read', 'contacts:write']);
        $id  = $this->createContact(['email' => 'left@example.test', 'country' => 'MY'], ['status' => 'granted']);

        $this->container->make(\App\Services\ConsentService::class)->withdraw($id);
        $this->container->make(SuppressionService::class)->suppressForUnsubscribe('left@example.test');

        $payload = json_decode(
            $this->apiRequest('POST', '/api/v1/contacts', $key, $this->signup('left@example.test'))->body(),
            true
        );

        $this->assertSame('refused_suppressed', $payload['meta']['consent']);
        $this->assertTrue($payload['data']['suppressed']);
        $this->assertFalse($payload['data']['marketing_consent']);
        $this->assertSame(1, $this->consentRows('left@example.test', 'granted'), 'Only the original grant');
    }

    public function testReportedConsentCannotOverrideARefusal(): void
    {
        $org = $this->createOrganisation(['country' => 'MY']);
        $key = $this->issueKey($org['organisation_id'], ['contacts:write']);
        $id  = $this->createContact(['email' => 'no@example.test', 'country' => 'MY']);
        $this->container->make(\App\Services\ConsentService::class)->deny($id);

        $payload = json_decode(
            $this->apiRequest('POST', '/api/v1/contacts', $key, $this->signup('no@example.test'))->body(),
            true
        );

        $this->assertSame('refused_opted_out', $payload['meta']['consent']);
        $this->assertFalse($payload['data']['marketing_consent']);
    }

    public function testAReportedWithdrawalIsAlwaysRecorded(): void
    {
        $org = $this->createOrganisation(['country' => 'MY']);
        $key = $this->issueKey($org['organisation_id'], ['contacts:write']);
        $this->createContact(['email' => 'stop@example.test', 'country' => 'MY'], ['status' => 'granted']);

        $payload = json_decode($this->apiRequest('POST', '/api/v1/contacts', $key, [
            'email'   => 'stop@example.test',
            'consent' => ['status' => 'withdrawn'],
        ])->body(), true);

        $this->assertSame('recorded', $payload['meta']['consent']);
        $this->assertFalse($payload['data']['marketing_consent']);
    }

    public function testAnUpsertWithoutConsentLeavesConsentAlone(): void
    {
        $org = $this->createOrganisation(['country' => 'MY']);
        $key = $this->issueKey($org['organisation_id'], ['contacts:write']);
        $this->createContact(['email' => 'quiet@example.test', 'country' => 'MY'], ['status' => 'granted']);

        $payload = json_decode($this->apiRequest('POST', '/api/v1/contacts', $key, [
            'email' => 'quiet@example.test', 'company' => 'Example Foods',
        ])->body(), true);

        $this->assertSame('not_reported', $payload['meta']['consent']);
        $this->assertTrue($payload['data']['marketing_consent']);
    }

    public function testTheConsentCarriesTheMomentThePersonAgreed(): void
    {
        $org  = $this->createOrganisation(['country' => 'MY']);
        $key  = $this->issueKey($org['organisation_id'], ['contacts:read', 'contacts:write']);
        $body = $this->signup('late@example.test');

        // The test clock reads 12:00 UTC on 15 June. This is 10:30 UTC.
        $body['consent']['consented_at'] = '2026-06-15T18:30:00+08:00';
        $uuid  = json_decode($this->apiRequest('POST', '/api/v1/contacts', $key, $body)->body(), true)['data']['uuid'];
        $shown = json_decode($this->apiRequest('GET', '/api/v1/contacts/' . $uuid, $key)->body(), true);
        $this->assertSame('2026-06-15 10:30:00', $shown['data']['consent']['consented_at']);

        $body['email'] = 'ahead@example.test';
        $body['consent']['consented_at'] = '2026-06-15T12:03:00Z';
        $uuid  = json_decode($this->apiRequest('POST', '/api/v1/contacts', $key, $body)->body(), true)['data']['uuid'];
        $shown = json_decode($this->apiRequest('GET', '/api/v1/contacts/' . $uuid, $key)->body(), true);
        $this->assertSame('2026-06-15 12:00:00', $shown['data']['consent']['consented_at'], 'Never in the future');

        $body['email'] = 'odd@example.test';
        $body['consent']['consented_at'] = '15/06/2026';
        $this->assertStatus(422, $this->apiRequest('POST', '/api/v1/contacts', $key, $body));
        $this->assertSame(0, $this->consentRows('odd@example.test', 'granted'), 'Refused before anything is saved');
    }

    // ------------------------------------------------------- lists and opt-outs

    public function testAContactCanBePutOnAListOnce(): void
    {
        $org = $this->createOrganisation();
        $key = $this->issueKey($org['organisation_id'], ['contacts:write', 'lists:write']);
        $this->bindTenant($org['organisation_id']);
        $listId = $this->container->make(\App\Repositories\ListRepository::class)->create('Price snapshot');

        $uuid = json_decode(
            $this->apiRequest('POST', '/api/v1/contacts', $key, ['email' => 'list@example.test'])->body(),
            true
        )['data']['uuid'];

        $path = '/api/v1/lists/price-snapshot/contacts';
        $this->assertStatus(201, $this->apiRequest('POST', $path, $key, ['contact_uuid' => $uuid]));
        $this->assertStatus(200, $this->apiRequest('POST', $path, $key, ['contact_uuid' => $uuid]), 'A retry is safe');

        $row = $this->connection->selectOne('SELECT contact_count FROM lists WHERE id = ?', [$listId]);
        $this->assertSame(1, (int) $row['contact_count']);

        $this->assertStatus(404, $this->apiRequest('POST', '/api/v1/lists/nope/contacts', $key, ['contact_uuid' => $uuid]));
        $this->assertStatus(404, $this->apiRequest('POST', $path, $key, ['contact_uuid' => 'nobody']));
    }

    public function testListsAndOptOutsStayInsideTheirOwnBusiness(): void
    {
        $mine = $this->createOrganisation();
        $this->bindTenant($mine['organisation_id']);
        $this->container->make(\App\Repositories\ListRepository::class)->create('Private list');
        $this->container->make(SuppressionService::class)->suppressForUnsubscribe('mine@example.test');

        $other = $this->createOrganisation();
        $key   = $this->issueKey($other['organisation_id'], ['contacts:write', 'lists:write', 'suppressions:read']);
        $uuid  = json_decode(
            $this->apiRequest('POST', '/api/v1/contacts', $key, ['email' => 'theirs@example.test'])->body(),
            true
        )['data']['uuid'];

        $this->assertStatus(404, $this->apiRequest('POST', '/api/v1/lists/private-list/contacts', $key, ['contact_uuid' => $uuid]));
        $this->assertNotContainsString('mine@example.test', $this->apiRequest('GET', '/api/v1/suppressions', $key)->body());
    }

    public function testOptOutsCanBeReadSinceAMoment(): void
    {
        $org = $this->createOrganisation();
        $key = $this->issueKey($org['organisation_id'], ['suppressions:read']);
        $this->bindTenant($org['organisation_id']);

        $suppressions = $this->container->make(SuppressionService::class);
        $suppressions->suppressForUnsubscribe('first@example.test');
        $this->connection->execute("UPDATE suppressions SET created_at = '2026-06-01 00:00:00'");
        $suppressions->suppressForComplaint('second@example.test', 'ses');

        $all = json_decode($this->apiRequest('GET', '/api/v1/suppressions', $key)->body(), true);
        $this->assertCount(2, $all['data']);
        $this->assertSame('first@example.test', $all['data'][0]['email'], 'Oldest first');
        $this->assertFalse($all['meta']['more']);
        $this->assertFalse(array_key_exists('id', $all['data'][0]));

        // Asking again from the last row seen returns it once more, and nothing older.
        $since = json_decode($this->apiRequest(
            'GET',
            '/api/v1/suppressions',
            $key,
            ['since' => $all['data'][1]['created_at']]
        )->body(), true);
        $this->assertSame(['second@example.test'], array_column($since['data'], 'email'));
        $this->assertSame('complaint', $since['data'][0]['reason']);
    }

    public function testAKeyForContactsCannotReadOptOutsOrTouchLists(): void
    {
        $org = $this->createOrganisation();
        $key = $this->issueKey($org['organisation_id'], ['contacts:write']);

        $this->assertStatus(403, $this->apiRequest('GET', '/api/v1/suppressions', $key));
        $this->assertStatus(403, $this->apiRequest('POST', '/api/v1/lists/any/contacts', $key, []));
    }

    /** @return array<string,mixed> */
    private function signup(string $email): array
    {
        return [
            'email'   => $email,
            'consent' => [
                'status'       => 'granted',
                'consent_type' => 'express',
                'consent_text' => 'Email me the free price snapshot.',
            ],
        ];
    }

    private function consentRows(string $email, string $status): int
    {
        return (int) $this->connection->selectOne(
            'SELECT COUNT(*) AS n FROM contact_consents cc JOIN contacts c ON c.id = cc.contact_id
             WHERE c.email = ? AND cc.status = ?',
            [$email, $status]
        )['n'];
    }

    /** @param array<int,string> $scopes */
    private function issueKey(int $organisationId, array $scopes): string
    {
        $this->bindTenant($organisationId);

        /** @var ApiKeyService $keys */
        $keys = $this->container->make(ApiKeyService::class);

        return $keys->create('Test integration', $scopes)['key'];
    }
}
