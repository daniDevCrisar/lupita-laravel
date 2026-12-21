<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tiempos_planta_promedio', function (Blueprint $table) {
            $table->unsignedSmallInteger('p25_fuera_carga_min')->nullable()->after('prom_espera_min');
            $table->unsignedSmallInteger('p75_fuera_carga_min')->nullable()->after('p25_fuera_carga_min');
            $table->unsignedSmallInteger('p25_dentro_carga_min')->nullable()->after('p75_fuera_carga_min');
            $table->unsignedSmallInteger('p75_dentro_carga_min')->nullable()->after('p25_dentro_carga_min');
            $table->unsignedSmallInteger('p25_fuera_descarga_min')->nullable()->after('p75_dentro_carga_min');
            $table->unsignedSmallInteger('p75_fuera_descarga_min')->nullable()->after('p25_fuera_descarga_min');
            $table->unsignedSmallInteger('p25_dentro_descarga_min')->nullable()->after('p75_fuera_descarga_min');
            $table->unsignedSmallInteger('p75_dentro_descarga_min')->nullable()->after('p25_dentro_descarga_min');
            $table->unsignedSmallInteger('p25_fuera_min')->nullable()->after('p75_dentro_descarga_min');
            $table->unsignedSmallInteger('p75_fuera_min')->nullable()->after('p25_fuera_min');
            $table->unsignedSmallInteger('p25_dentro_min')->nullable()->after('p75_fuera_min');
            $table->unsignedSmallInteger('p75_dentro_min')->nullable()->after('p25_dentro_min');
        });
    }

    public function down(): void
    {
        Schema::table('tiempos_planta_promedio', function (Blueprint $table) {
            $table->dropColumn([
                'p25_fuera_carga_min', 'p75_fuera_carga_min',
                'p25_dentro_carga_min', 'p75_dentro_carga_min',
                'p25_fuera_descarga_min', 'p75_fuera_descarga_min',
                'p25_dentro_descarga_min', 'p75_dentro_descarga_min',
                'p25_fuera_min', 'p75_fuera_min',
                'p25_dentro_min', 'p75_dentro_min',
            ]);
        });
    }
};
