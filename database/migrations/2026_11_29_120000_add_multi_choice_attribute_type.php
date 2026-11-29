<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * 'multi_choice' definitions are a choice field (options_ciphertext holds the {"choices": [...]} blob) whose value is
     * several of them: ONE ordinary E2EE value in connection_attribute_values.value_ciphertext, the same padded
     * newline-separated list as 'list'. No new column, only the type constraint widens.
     */
    public function up(): void
    {
        $this->setTypes("'text', 'textarea', 'date', 'number', 'url', 'email', 'phone', 'radio', 'identifier', 'connection', 'identifier_list', 'boolean', 'country', 'list', 'link_list', 'relationship', 'language', 'timezone', 'introducer', 'source', 'multi_choice'");
    }

    public function down(): void
    {
        DB::table('connection_attribute_definitions')->where('type', 'multi_choice')->delete();
        $this->setTypes("'text', 'textarea', 'date', 'number', 'url', 'email', 'phone', 'radio', 'identifier', 'connection', 'identifier_list', 'boolean', 'country', 'list', 'link_list', 'relationship', 'language', 'timezone', 'introducer', 'source'");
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
