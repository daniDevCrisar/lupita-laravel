<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Los analisis IA se guardan en MAYUSCULAS — SOLO CONFIGURACION.
 *
 * QUE CAMBIA (y nada mas)
 * Las dos columnas del analisis que escribe la IA pasan de `truncar_255` a
 * **`mayusculas_255`** (transformacion nueva): MAYUSCULAS y recorte a 255, que es
 * el ancho de la columna.
 *
 *   ia_result_comments_text      <- analysis.transcript_summary
 *   ia_result_delay_reason_desc  <- analysis.call_summary_title
 *
 * QUE NO HACE
 * **No reescribe datos ya guardados.** Lo que ya esta en `llamadas` y en
 * `tmp_lotes_det` se queda como esta; el formato nuevo aplica a las
 * importaciones nuevas. Para rehacer un lote ya procesado se usa **Eliminar
 * lote** y se reimporta el rango.
 *
 * `analisis_transcripcion` no aparece aqui porque es una columna calculada: la
 * pone en mayusculas `AnalizadorTranscripcion::sintaxis()`.
 *
 * `analisis_audio` tampoco: es la nota que escribe el revisor a mano, no un
 * analisis de la IA.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('elevenlabs_mapeos_campo')
            ->whereIn('campo_destino', ['ia_result_comments_text', 'ia_result_delay_reason_desc'])
            ->update(['transformacion' => 'mayusculas_255', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('elevenlabs_mapeos_campo')
            ->whereIn('campo_destino', ['ia_result_comments_text', 'ia_result_delay_reason_desc'])
            ->update(['transformacion' => 'truncar_255', 'updated_at' => now()]);
    }
};
