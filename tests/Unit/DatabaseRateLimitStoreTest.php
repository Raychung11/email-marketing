<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\DatabaseRateLimitStore;
use Tests\Support\TestCase;

/**
 * Rate limits on hosts with no Redis.
 *
 * Each new store instance stands in for a new request. The in-process store
 * forgot every count between requests, which made every throttle a no-op on
 * shared hosting; this one has to remember.
 */
final class DatabaseRateLimitStoreTest extends TestCase
{
    public function testCountsSurviveFromOneRequestToTheNext(): void
    {
        $this->store()->increment('login|203.0.113.10', 300);
        $this->store()->increment('login|203.0.113.10', 300);

        $this->assertSame(3, $this->store()->increment('login|203.0.113.10', 300));
        $this->assertSame(3, $this->store()->get('login|203.0.113.10'));
    }

    public function testTheWindowResetsOnceItHasPassed(): void
    {
        $this->store()->increment('register|203.0.113.10', 60);
        $this->store()->increment('register|203.0.113.10', 60);

        $this->clock->travel('+61 seconds');

        $this->assertSame(0, $this->store()->get('register|203.0.113.10'));
        $this->assertSame(1, $this->store()->increment('register|203.0.113.10', 60));
    }

    public function testKeysAreKeptApartAndCanBeCleared(): void
    {
        $this->store()->increment('a', 60);
        $this->store()->increment('b', 60);
        $this->store()->forget('a');

        $this->assertSame(0, $this->store()->get('a'));
        $this->assertSame(1, $this->store()->get('b'));
        $this->assertSame(60, $this->store()->ttl('b'));
    }

    /** The route throttle on registration actually stops a burst now. */
    public function testTheSignupThrottleHoldsAcrossRequests(): void
    {
        $statuses = [];

        for ($i = 0; $i < 12; $i++) {
            $statuses[] = $this->post('/register', [])->status();
        }

        $this->assertTrue(in_array(429, $statuses, true), 'the eleventh signup attempt in an hour is refused');
    }

    private function store(): DatabaseRateLimitStore
    {
        return new DatabaseRateLimitStore($this->connection, $this->clock);
    }
}
