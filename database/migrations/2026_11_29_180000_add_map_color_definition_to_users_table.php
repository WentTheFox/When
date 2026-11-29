<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * users.map_color_definition_id picks the custom field whose icon rules colour a connection's circle on the map:
     * the colour of the first rule that applies and has one. The rules and values are E2EE and evaluated in the
     * browser, so the server only remembers which field it is. nullOnDelete so removing the field quietly turns the
     * feature off.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignUuid('map_color_definition_id')->nullable()
                ->constrained('connection_attribute_definitions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('map_color_definition_id');
        });
    }
};
