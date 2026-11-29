<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Integration credentials sealed in the browser (§0.1 tier): each blob is AES-256-GCM under a per-credential key
     * from the owner's vault key ring, so the server can only open it while a request carries that key.
     * Expand-only: the older server-key-encrypted columns (discord_access_token, discord_refresh_token,
     * telegram_session, steam_api_key, vrcx_base_url, vrcx_api_key) stay until the owners' clients have moved their
     * credentials over, and are dropped in a later release.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('discord_credentials_ciphertext')->nullable();
            $table->text('telegram_session_ciphertext')->nullable();
            $table->text('steam_api_key_ciphertext')->nullable();
            $table->text('vrcx_credentials_ciphertext')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn([
                'discord_credentials_ciphertext',
                'telegram_session_ciphertext',
                'steam_api_key_ciphertext',
                'vrcx_credentials_ciphertext',
            ]);
        });
    }
};
