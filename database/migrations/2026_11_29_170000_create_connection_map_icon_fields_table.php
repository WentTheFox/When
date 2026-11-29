<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Which custom fields show their icon-rule icons around a connection's circle on the map. Only field ids live
     * here, never anything about the connections or the rules themselves (§0.1): the rules and values are E2EE and
     * evaluated in the browser, exactly as for the list.
     */
    public function up(): void
    {
        Schema::create('connection_map_icon_fields', function (Blueprint $table) {
            $table->uuid('user_id');
            $table->uuid('definition_id');
            $table->timestampTz('created_at')->nullable();

            $table->primary(['user_id', 'definition_id']);
            $table->foreign('user_id')->references('id')->on('users')->cascadeOnDelete();
            $table->foreign('definition_id')->references('id')->on('connection_attribute_definitions')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('connection_map_icon_fields');
    }
};
