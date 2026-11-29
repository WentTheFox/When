<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Steam friends import (§0.2 tier, APP_KEY-encrypted at rest; the browser alone can encrypt a connection's
     * name, so it does the linking). Every owner supplies their own Steam Web API key, so there is no operator setup.
     *
     * users.steam_api_key: the owner's key, encrypted (cast) and hidden like the Discord tokens. steam_id is the
     * profile whose friends list is read (a SteamID64), steam_user_id_definition_id the identifier / identifier-list
     * custom field chosen for Steam ids (registered in FieldFeatures).
     *
     * steam_friends remembers every friend a sync has seen, so a friend is only ever "new" once: 'pending' (waiting
     * for the owner), 'created' (linked to a connection) or 'dismissed'. steam_user_id_hash is the keyed lookup key.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('steam_api_key')->nullable();
            $table->text('steam_id')->nullable();
            $table->text('steam_account_name')->nullable();
            $table->timestampTz('steam_synced_at')->nullable();
            $table->foreignUuid('steam_user_id_definition_id')->nullable()
                ->constrained('connection_attribute_definitions')->nullOnDelete();
        });

        Schema::create('steam_friends', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('steam_user_id_hash', 64);
            $table->text('steam_user_id');
            $table->text('persona_name')->nullable();
            $table->text('avatar_url')->nullable();
            $table->timestampTz('friend_since')->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestampTz('synced_at')->nullable();
            $table->timestampsTz();

            $table->unique(['user_id', 'steam_user_id_hash']);
            $table->index(['user_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('steam_friends');

        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('steam_user_id_definition_id');
            $table->dropColumn(['steam_api_key', 'steam_id', 'steam_account_name', 'steam_synced_at']);
        });
    }
};
