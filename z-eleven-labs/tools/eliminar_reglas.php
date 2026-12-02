<?php

/**
 * Elimina la configuración que el módulo ya NO usa (2026-12-02):
 *
 *   - todas las filas de `elevenlabs_mapeos_regla` (las reglas)
 *   - la opción `motivo_vencida` (el motivo de fin de una llamada vencida)
 *
 * Antes de borrar deja un respaldo con los INSERT en
 * `z-eleven-labs/sql/reglas_eliminadas_<fecha>.sql`, para poder volver atrás.
 *
 *   php z-eleven-labs/tools/eliminar_reglas.php            (solo muestra)
 *   php z-eleven-labs/tools/eliminar_reglas.php --aplicar  (respalda y borra)
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$aplicar = in_array('--aplicar', $argv, true);

$reglas = DB::table('elevenlabs_mapeos_regla')->orderBy('prioridad')->get();
$opciones = DB::table('elevenlabs_opciones')->where('clave', 'motivo_vencida')->get();

printf("reglas: %d fila(s)\n", $reglas->count());
printf("opciones a borrar (motivo_vencida): %d fila(s)\n\n", $opciones->count());

foreach ($reglas as $r) {
    printf("  id %-4s prio %-4s %-34s %-12s %-40s -> %s = %s\n",
        $r->id, $r->prioridad, $r->ruta_origen, $r->comparacion,
        mb_substr((string) $r->valor_origen, 0, 40), $r->campo_destino, $r->valor_destino);
}

if (! $aplicar) {
    echo "\n(solo lectura: agrega --aplicar para respaldar y borrar)\n";
    exit(0);
}

// ---- respaldo en SQL (solo INSERT, con los datos actuales)
$sql = "-- Respaldo de la configuración que se eliminó el ".date('Y-m-d H:i')."\n";
$sql .= "-- (reglas de equivalencias y la opción motivo_vencida)\n\n";

foreach ($reglas as $r) {
    $valores = array_map(static function ($valor) {
        return $valor === null ? 'NULL' : "'".str_replace("'", "''", (string) $valor)."'";
    }, (array) $r);

    $sql .= "INSERT INTO `elevenlabs_mapeos_regla` (`".implode('`, `', array_keys((array) $r))."`) VALUES ("
        .implode(', ', $valores).");\n";
}

foreach ($opciones as $o) {
    $valores = array_map(static function ($valor) {
        return $valor === null ? 'NULL' : "'".str_replace("'", "''", (string) $valor)."'";
    }, (array) $o);

    $sql .= "INSERT INTO `elevenlabs_opciones` (`".implode('`, `', array_keys((array) $o))."`) VALUES ("
        .implode(', ', $valores).");\n";
}

$destino = __DIR__.'/../sql/reglas_eliminadas_'.date('Ymd_His').'.sql';
file_put_contents($destino, $sql);
printf("\nrespaldo: %s (%d bytes)\n", $destino, strlen($sql));

$borradas = DB::table('elevenlabs_mapeos_regla')->delete();
$opcionesBorradas = DB::table('elevenlabs_opciones')->where('clave', 'motivo_vencida')->delete();

printf("borradas: %d reglas · %d opción(es)\n", $borradas, $opcionesBorradas);
