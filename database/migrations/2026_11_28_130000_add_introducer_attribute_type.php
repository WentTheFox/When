<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * 'introducer' definitions list the connections and sources the connection led to meeting or discovering, as ONE
     * ordinary E2EE value in connection_attribute_values.value_ciphertext (the same padded id list as 'relationship',
     * but one-way: nothing is mirrored onto the targets). No new column, only the type constraint widens.
     */
    public function up(): void
    {
        $this->setTypes("'text', 'textarea', 'date', 'number', 'url', 'email', 'phone', 'radio', 'identifier', 'connection', 'identifier_list', 'boolean', 'country', 'list', 'link_list', 'relationship', 'language', 'timezone', 'introducer'");
    }

    public function down(): void
    {
        DB::table('connection_attribute_definitions')->where('type', 'introducer')->delete();
        $this->setTypes("'text', 'textarea', 'date', 'number', 'url', 'email', 'phone', 'radio', 'identifier', 'connection', 'identifier_list', 'boolean', 'country', 'list', 'link_list', 'relationship', 'language', 'timezone'");
    }

    private function setTypes(string $list): void
    {
        DB::statement('ALTER TABLE connection_attribute_definitions DROP CONSTRAINT connection_attribute_definitions_type_check');
        DB::statement(
            'ALTER TABLE connection_attribute_definitions ADD CONSTRAINT '.
            'connection_attribute_definitions_type_check '."CHECK (type IN ($list))"
        );
    }
};
