<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Opciones para dar por vencidas las llamadas que se quedan en `initiated`.
 *
 * EL PROBLEMA (medido el 2026-11-28)
 * No todas las llamadas terminan: en 14 dias hubo 935 llamadas, de las cuales
 * **350 quedaron en `initiated`** con `call_duration_secs = 0` y
 * `message_count = 0`. Son llamadas que nunca se conectaron y que ElevenLabs
 * deja ahi para siempre (no pasan a `failed`). Con la politica anterior se
 * descartaban en silencio y el conductor nunca aparecia como "no contactado".
 *
 * LA REGLA NUEVA
 * Una llamada cuyo estado este en `estados_que_vencen` y que lleve mas de
 * `minutos_para_vencer` minutos desde su inicio **entra al lote** (aunque su
 * estado no este en `estados_a_importar`) y se marca como error:
 *
 *   - `error_tecnico_llamada = 1`  (bandera de error tecnico del sistema)
 *   - `razon_finalizacion = motivo_vencida`, por defecto
 *     `TWILIO-FAILED-TO-CONNECT-CALL` ("Error de conexion"), que ademas hace que
 *     el pipeline deje `error_origen = 2` automaticamente.
 *
 * POR QUE TRES OPCIONES Y NO UN SI/NO
 *   - los minutos dependen de cuanto tarda en considerarse muerta una llamada;
 *   - que estados vencen: `initiated` es el caso de hoy, pero `in-progress` y
 *     `processing` tambien pueden quedarse colgados (enum de la API);
 *   - el motivo de fin es una decision de negocio y tiene que existir en
 *     `razones_finalizacion` (se elige de la lista real).
 *
 * Se siembran con la regla ya activa: 60 minutos y `initiated`. Los valores se
 * pueden cambiar desde Equivalencias → Politica sin tocar codigo.
 */
return new class extends Migration
{
    public function up(): void
    {
        $ahora = now();

        $nuevas = [
            [
                'clave' => 'minutos_para_vencer',
                'valor' => '60',
                'etiqueta' => 'Minutos para dar por vencida una llamada',
                'ayuda' => 'Una llamada que lleva mas de estos minutos sin terminar se importa marcada como error. 0 = desactivado.',
            ],
            [
                'clave' => 'estados_que_vencen',
                'valor' => 'initiated',
                'etiqueta' => 'Estados que pueden quedar vencidos',
                'ayuda' => 'Solo aplica a estados que NO esten en «Estados que entran al lote»: a esos ya entran siempre.',
            ],
            [
                'clave' => 'motivo_vencida',
                'valor' => 'TWILIO-FAILED-TO-CONNECT-CALL',
                'etiqueta' => 'Motivo de fin para una llamada vencida',
                'ayuda' => 'Se elige de razones_finalizacion. Ese motivo ademas fija el error de origen en el pipeline.',
            ],
        ];

        foreach ($nuevas as $fila) {
            $existe = DB::table('elevenlabs_opciones')->where('clave', $fila['clave'])->exists();
            if ($existe) {
                continue; // no pisa lo que el usuario ya haya configurado
            }

            DB::table('elevenlabs_opciones')->insert($fila + [
                'created_at' => $ahora,
                'updated_at' => $ahora,
            ]);
        }
    }

    public function down(): void
    {
        DB::table('elevenlabs_opciones')->whereIn('clave', [
            'minutos_para_vencer',
            'estados_que_vencen',
            'motivo_vencida',
        ])->delete();
    }
};
