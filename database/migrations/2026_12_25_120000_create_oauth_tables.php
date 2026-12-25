<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * AI apps connected through OAuth (AiConnections). A connection owns one API token, and everything issued for it
 * hangs below that token by cascading foreign keys, so every path that deletes an API token also ends the app's login.
 * Additive only: an older release never reads these tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('oauth_clients', static function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->string('name');
            $table->string('secret')->nullable();
            $table->string('provider')->nullable();
            $table->text('redirect_uris');
            $table->text('grant_types');
            $table->boolean('revoked');
            // The last consent; null for a client that registered and never got one.
            $table->timestampTz('connected_at')->nullable();
            $table->timestampsTz();
        });
        // For PruneOAuth: apps that never connected, by registration, and the others by their last consent.
        DB::statement('CREATE INDEX oauth_clients_never_connected_index ON oauth_clients (created_at) WHERE connected_at IS NULL');
        DB::statement('CREATE INDEX oauth_clients_connected_at_index ON oauth_clients (connected_at) WHERE connected_at IS NOT NULL');
        Schema::create('oauth_connections', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('oauth_client_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('personal_access_token_id')->unique()->constrained()->cascadeOnDelete();
            $table->timestampTz('created_at');
            $table->unique(['user_id', 'oauth_client_id']);
        });
        Schema::create('oauth_auth_codes', static function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->foreignId('oauth_connection_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id');
            $table->foreignUuid('client_id');
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestampTz('expires_at')->index();
        });
        Schema::create('oauth_access_tokens', static function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->foreignId('oauth_connection_id')->index()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id');
            $table->foreignUuid('client_id');
            $table->string('name')->nullable();
            $table->text('scopes')->nullable();
            $table->boolean('revoked');
            $table->timestampsTz();
            $table->timestampTz('expires_at')->index();
        });
        Schema::create('oauth_refresh_tokens', static function (Blueprint $table): void {
            $table->char('id', 80)->primary();
            $table->char('access_token_id', 80)->index();
            $table->foreign('access_token_id')->references('id')->on('oauth_access_tokens')->cascadeOnDelete();
            $table->boolean('revoked');
            $table->timestampTz('expires_at')->index();
        });
        // One row, written once: the keys that sign and encrypt what the tables above name (OAuthKeys).
        Schema::create('oauth_keys', static function (Blueprint $table): void {
            $table->unsignedSmallInteger('id')->primary();
            $table->text('private_key');
            $table->text('public_key');
            $table->text('encryption_key');
            $table->timestampTz('created_at');
        });
    }

    public function down(): void
    {
        foreach (['oauth_keys', 'oauth_refresh_tokens', 'oauth_access_tokens', 'oauth_auth_codes', 'oauth_connections', 'oauth_clients'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
