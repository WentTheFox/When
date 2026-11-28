<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * users.introduced_by_definition_id picks the relationship field that lists, on a connection, whoever's introducer
     * field names it (the connection that introduced you). The server only remembers which field it is; the browser
     * writes the entries. nullOnDelete so removing the field quietly turns the feature off. Nullable column: expand-only.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignUuid('introduced_by_definition_id')->nullable()
                ->constrained('connection_attribute_definitions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('introduced_by_definition_id');
        });
    }
};
