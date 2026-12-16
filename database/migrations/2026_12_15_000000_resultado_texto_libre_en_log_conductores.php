<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        DB::statement('ALTER TABLE log_conductores MODIFY resultado TEXT NULL');
    }

    public function down(): void
    {
        DB::statement('UPDATE log_conductores SET resultado = LEFT(resultado, 20) WHERE resultado IS NOT NULL');
        DB::statement('ALTER TABLE log_conductores MODIFY resultado VARCHAR(20) NULL');
    }
};
