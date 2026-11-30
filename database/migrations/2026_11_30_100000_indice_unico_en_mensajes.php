<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Pone una llave unica en `mensajes` por (vapi_id, orden) — SOLO ESTRUCTURA.
 *
 * POR QUE
 * `mensajes` no tenia nada que impidiera guardar el mismo turno dos veces. Los
 * duplicados que aparecieron el 2026-11-30 ya no pueden volver por codigo:
 * `DBTmpLlamadas::guardar_mensajes()` borra los turnos de la llamada antes de
 * insertar y `DBTmpLotes::eliminarLote()` borra los mensajes del lote. El indice
 * es la red de seguridad a nivel de base.
 *
 * QUE NO HACE
 * **No borra datos.** Si la base ya tiene duplicados, el indice no se crea y la
 * migracion lo informa: limpiar filas de lotes ya procesados es decision del
 * usuario (para eso esta Eliminar lote + reimportar). Con el codigo actual los
 * duplicados nuevos no se producen, asi que el indice es una mejora, no un
 * requisito.
 */
return new class extends Migration
{
    public function up(): void
    {
        $existe = DB::select(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mensajes' AND INDEX_NAME = 'uniq_mensajes_vapi_orden'"
        );

        if ($existe) {
            return;
        }

        $duplicados = (int) DB::select(
            'SELECT COUNT(*) n FROM (SELECT vapi_id, orden FROM mensajes GROUP BY vapi_id, orden HAVING COUNT(*) > 1) x'
        )[0]->n;

        if ($duplicados > 0) {
            // No se toca la data: se avisa y se sigue. El indice se puede crear
            // despues, cuando el usuario haya limpiado esos lotes.
            fwrite(STDERR, sprintf(
                "AVISO: no se creo uniq_mensajes_vapi_orden porque hay %d grupos (vapi_id, orden) duplicados.\n"
                . "       No se borro nada. Para limpiarlos: eliminar el lote y reimportarlo.\n",
                $duplicados
            ));

            return;
        }

        DB::statement('ALTER TABLE `mensajes` ADD UNIQUE KEY `uniq_mensajes_vapi_orden` (`vapi_id`, `orden`)');
    }

    public function down(): void
    {
        $existe = DB::select(
            "SELECT 1 FROM information_schema.STATISTICS
             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'mensajes' AND INDEX_NAME = 'uniq_mensajes_vapi_orden'"
        );

        if ($existe) {
            DB::statement('ALTER TABLE `mensajes` DROP INDEX `uniq_mensajes_vapi_orden`');
        }
    }
};
