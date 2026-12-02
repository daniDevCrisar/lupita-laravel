<?php

/**
 * Columnas reales de tmp_lotes_det / llamadas y la fila de una conversacion.
 * Solo LEE.
 *
 *   php z-eleven-labs/tools/ver_guardado.php CONV_XXXX
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$id = strtoupper(trim($argv[1] ?? ''));

if ($id === '') {
    fwrite(STDERR, "Falta el conversation_id\n");
    exit(1);
}

$colsTemp = Schema::getColumnListing('tmp_lotes_det');
$colsLl = Schema::getColumnListing('llamadas');

printf("tmp_lotes_det: %d columnas · %s\n\n", count($colsTemp), implode(', ', $colsTemp));
printf("llamadas: %d columnas\n\n", count($colsLl));

$temporal = DB::table('tmp_lotes_det')->whereRaw('UPPER(vapi_id) = ?', [$id])->get();

printf("tmp_lotes_det con vapi_id = %s: %d fila(s)\n", $id, $temporal->count());

foreach ($temporal as $fila) {
    foreach ((array) $fila as $columna => $valor) {
        if (in_array($columna, ['mensajes_conten', 'ia_result_comments_text', 'analisis_audio'], true)) {
            $valor = mb_substr((string) $valor, 0, 60);
        }
        printf("  %-30s %s\n", $columna, $valor === null || $valor === '' ? '(vacio)' : $valor);
    }
}

$r = DB::table('llamadas')->whereRaw('UPPER(vapi_id) = ?', [$id])->get();

printf("\nllamadas con ese vapi_id: %d fila(s)\n", $r->count());

foreach ($r as $fila) {
    foreach (['id', 'vapi_id', 'razon_finalizacion_id', 'error_origen', 'error_tecnico_llamada', 'conductor_no_contesta', 'conductor_mala_senal', 'buzon_de_voz', 'analisis_transcripcion', 'created_at'] as $columna) {
        $valor = $fila->{$columna} ?? '(no existe)';
        printf("  %-30s %s\n", $columna, $valor === null || $valor === '' ? '(vacio)' : $valor);
    }
}

if ($temporal->isEmpty() && $r->isEmpty()) {
    echo "\nNo esta ni en el lote temporal ni en llamadas.\n";
}
