<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /** The composite unique index treats null roles as distinct, so close that gap with a partial index. */
    public function up(): void
    {
        DB::statement('CREATE UNIQUE INDEX rota_assignments_null_role_unique ON rota_assignments (rota_date_id, person_id) WHERE rota_role_id IS NULL');
    }

    public function down(): void
    {
        DB::statement('DROP INDEX rota_assignments_null_role_unique');
    }
};
