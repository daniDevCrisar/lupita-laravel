<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Elimina la regla `no_contestada_bandera` de la base.
 *
 * POR QUE
 * La bandera `conductor_no_contesta` se resuelve en **codigo**
 * (`TraductorElevenLabs::fila()`: un if/else sobre `metadata.phone_call.call_result`),
 * porque el usuario pidio que esa decision no dependa de reglas ni prioridades. La
 * regla que se habia creado en la migracion `2026_12_01_100000` ya no se usa: el
 * codigo la pisa siempre. Se borra para no dejar configuracion muerta en la
 * pantalla de Equivalencias.
 *
 * QUE MAS NO TOCA
 * - Las dos reglas de `call_result = no_answer` (razon de finalizacion y
 *   `entro_llamada`) **se quedan**: esas si se usan para las llamadas que la
 *   plataforma cerro.
 * - Ninguna llamada, mensaje ni lote se modifican.
 */
return new class extends Migration
{
    private const CLAVE = 'no_contestada_bandera';

    public function up(): void
    {
        DB::table('elevenlabs_mapeos_regla')->where('clave', self::CLAVE)->delete();
    }

    public function down(): void
    {
        $existe = DB::table('elevenlabs_mapeos_regla')->where('clave', self::CLAVE)->exists();

        if ($existe) {
            return;
        }

        DB::table('elevenlabs_mapeos_regla')->insert([
            'clave' => self::CLAVE,
            'ruta_origen' => 'metadata.phone_call.call_result',
            'comparacion' => 'igual',
            'valor_origen' => 'no_answer',
            'campo_destino' => 'conductor_no_contesta',
            'valor_destino' => '1',
            'prioridad' => 20,
            'descripcion' => 'El conductor no contesto (Twilio reporta no_answer).',
            'activo' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
};
