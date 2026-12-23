<?php

declare(strict_types=1);

use App\Database\Connection;
use App\Database\Migration;
use App\Database\Schema\Blueprint;
use App\Database\Schema\Schema;

/**
 * Rate-limit counters for hosts without Redis.
 *
 * Shared hosting has no Redis, and the in-process fallback forgets every count
 * at the end of each request, so without this table every throttle on login,
 * signup, password reset and the public forms does nothing. The key is a hash
 * of the limiter key, so its length is fixed whatever the caller passes.
 */
return new class extends Migration {
    public function up(Schema $schema, Connection $connection): void
    {
        $schema->create('rate_limits', static function (Blueprint $table): void {
            $table->string('key_hash', 64);
            $table->integer('hits')->default(0);
            $table->bigInteger('expires_at');

            $table->unique('key_hash');
            $table->index('expires_at');
        });
    }

    public function down(Schema $schema, Connection $connection): void
    {
        $schema->drop('rate_limits');
    }
};
