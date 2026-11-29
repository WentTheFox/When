<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A source's previous names (it was renamed, or goes by another name too): ONE padded, newline-separated list in a
     * client-vault E2EE blob under the source's own key, like the other list values. Only the browser reads it, to find
     * the source by any of them in searches and pickers. Nullable column: expand-only.
     */
    public function up(): void
    {
        Schema::table('connection_sources', function (Blueprint $table) {
            $table->text('previous_names_ciphertext')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('connection_sources', function (Blueprint $table) {
            $table->dropColumn('previous_names_ciphertext');
        });
    }
};
