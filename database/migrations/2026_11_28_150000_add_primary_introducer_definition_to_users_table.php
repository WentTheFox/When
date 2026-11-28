<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * users.primary_introducer_definition_id picks the introducer field a source's "introduced to by" connections are
     * written to (and read from), since there can be several introducer fields. The server only remembers which field
     * it is. nullOnDelete so removing the field quietly turns the feature off. Nullable column: expand-only.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->foreignUuid('primary_introducer_definition_id')->nullable()
                ->constrained('connection_attribute_definitions')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropConstrainedForeignId('primary_introducer_definition_id');
        });
    }
};
