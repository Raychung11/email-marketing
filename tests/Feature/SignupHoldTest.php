<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\Support\TestCase;

/**
 * Self-service signups send nothing until the operator releases them.
 *
 * Every customer sends through one shared Amazon SES account, so a single
 * stranger mailing a bought list can get it suspended for everybody. Signing up
 * still lets them set everything up; it does not let them send.
 */
final class SignupHoldTest extends TestCase
{
    public function testASelfServiceSignupStartsWithSendingHeld(): void
    {
        $response = $this->post('/register', [
            'organisation_name'     => 'Brand New Co',
            'email'                 => 'founder@brandnew.example',
            'password'              => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
            'country'               => 'US',
            'timezone'              => 'UTC',
            'currency'              => 'USD',
        ]);

        $this->assertStatus(302, $response);

        $organisation = $this->connection->selectOne(
            "SELECT * FROM organisations WHERE name = 'Brand New Co'"
        ) ?? [];

        $this->assertSame(1, (int) ($organisation['sending_paused'] ?? 0), 'sending is held');
        $this->assertContainsString('reviewed', (string) ($organisation['sending_paused_reason'] ?? ''));
    }

    public function testTheHoldCanBeSwitchedOff(): void
    {
        $this->container->make(\App\Core\Config::class)->set('antiabuse.hold_new_signups', false);

        $this->post('/register', [
            'organisation_name'     => 'Trusted Launch Co',
            'email'                 => 'founder@trusted.example',
            'password'              => 'correct horse battery staple',
            'password_confirmation' => 'correct horse battery staple',
            'country'               => 'US',
            'timezone'              => 'UTC',
            'currency'              => 'USD',
        ]);

        $organisation = $this->connection->selectOne(
            "SELECT * FROM organisations WHERE name = 'Trusted Launch Co'"
        ) ?? [];

        $this->assertSame(0, (int) ($organisation['sending_paused'] ?? 1));
    }

    /** Accounts the operator creates directly are not held. */
    public function testAnAccountCreatedByTheOperatorIsNotHeld(): void
    {
        $org = $this->createOrganisation();

        $organisation = $this->connection->selectOne(
            'SELECT * FROM organisations WHERE id = ?',
            [$org['organisation_id']]
        ) ?? [];

        $this->assertSame(0, (int) ($organisation['sending_paused'] ?? 1));
    }
}
