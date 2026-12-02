<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Identificar las llamadas NO CONTESTADAS de ElevenLabs.
 *
 * QUE PASABA (medido sobre llamadas reales, 2026-12-01)
 * La API marca el resultado del marcado en `metadata.phone_call.call_result` con
 * estos valores (documentacion oficial del endpoint de detalle):
 *
 *     answered · voicemail · busy · no_answer · failed
 *
 * Y las reglas del modulo comparaban contra **`no-answer`** (con guion), que la
 * API **nunca** manda. Como esas llamadas traen `termination_reason` vacio, no
 * coincidia ninguna regla de razon y caia el `else` (prioridad 998) -> `UNKNOWN`.
 * Resultado: **ninguna llamada quedaba como "no contesto"**; en 30 llamadas sin
 * respuesta del muestreo habia 8 con `no_answer` y las 30 terminaban en
 * DESCONOCIDO o como error de conexion.
 *
 * Ademas **no existia ninguna regla** que escribiera `conductor_no_contesta`, que
 * es la bandera que usan los reportes para contar "fallos de contacto"
 * (`no_contesta_f`) y el filtro de la API de llamadas. Siempre quedaba en 0.
 *
 * QUE HACE ESTA MIGRACION (solo configuracion: `elevenlabs_mapeos_regla`)
 *  1. Corrige el valor de comparacion `no-answer` -> `no_answer` en las dos
 *     reglas que miran `call_result` (prioridades 4 y 14).
 *  2. Agrega la regla que enciende la bandera:
 *     `call_result = no_answer` -> `conductor_no_contesta = 1`.
 *
 * QUE NO HACE
 *  - **No toca** ninguna llamada, mensaje ni lote ya procesado. Aplica a las
 *    importaciones nuevas; para verlo en los lotes viejos hay que eliminarlos y
 *    reimportarlos (esa funcion la usa el usuario, no esta migracion).
 *  - **No agrega la regla de `busy`**: el usuario pidio expresamente no aplicarla.
 *
 * ORDEN DE LAS REGLAS DE `razon_finalizacion`
 * La 4 (`call_result = no_answer`) gana sobre la 5 (`status = failed`), asi que
 * una llamada `failed` que Twilio reporta como "no contesta" queda como
 * CUSTOMER-DID-NOT-ANSWER y no como error de conexion.
 */
return new class extends Migration
{
    /** Clave estable de la regla que crea esta migracion (para poder revertirla). */
    private const CLAVE_BANDERA = 'no_contestada_bandera';

    public function up(): void
    {
        // 1) el valor real de la API es `no_answer`, con guion bajo
        DB::table('elevenlabs_mapeos_regla')
            ->where('ruta_origen', 'like', '%call_result%')
            ->where('valor_origen', 'no-answer')
            ->update(['valor_origen' => 'no_answer', 'updated_at' => now()]);

        // 2) bandera "no contesto"
        $existe = DB::table('elevenlabs_mapeos_regla')->where('clave', self::CLAVE_BANDERA)->exists();

        if (! $existe) {
            DB::table('elevenlabs_mapeos_regla')->insert([
                'clave' => self::CLAVE_BANDERA,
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
    }

    public function down(): void
    {
        DB::table('elevenlabs_mapeos_regla')->where('clave', self::CLAVE_BANDERA)->delete();

        DB::table('elevenlabs_mapeos_regla')
            ->where('ruta_origen', 'like', '%call_result%')
            ->where('valor_origen', 'no_answer')
            ->update(['valor_origen' => 'no-answer', 'updated_at' => now()]);
    }
};
