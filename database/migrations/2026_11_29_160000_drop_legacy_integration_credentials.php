<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Drops the server-encrypted Discord/Telegram/Steam/VRCX credentials. Since 2026_11_29_150000 every connection is sealed in
     * the browser (discord_credentials_ciphertext, telegram_session_ciphertext, steam_api_key_ciphertext,
     * vrcx_credentials_ciphertext), and a check on production found no row still holding one of these. The code stopped
     * reading them in the same release, so it is safe for this to run after the new code is live.
     *
     * Down only restores the empty columns: the values are gone, and owners connect again.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['discord_access_token', 'discord_refresh_token', 'telegram_session', 'steam_api_key', 'vrcx_base_url', 'vrcx_api_key']);
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('discord_access_token')->nullable();
            $table->text('discord_refresh_token')->nullable();
            $table->text('telegram_session')->nullable();
            $table->text('steam_api_key')->nullable();
            $table->text('vrcx_base_url')->nullable();
            $table->text('vrcx_api_key')->nullable();
        });
    }
};
