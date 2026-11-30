<?php
/**
 * Genera el SQL autocontenido SOLO de la configuracion del modulo Eleven Labs:
 * estructura + filas de las tablas de configuracion.
 *
 * No incluye llamadas, lotes, transcripciones ni datos personales.
 *
 * Uso:  php z-eleven-labs/tools/generar_config_sql.php
 * Sale: z-eleven-labs/sql/configuracion_elevenlabs.sql
 *
 * Cada corrida borra y vuelve a crear esas tablas y reinserta las filas, asi que
 * correr el resultado dos veces deja lo mismo. Despues de cambiar cualquier
 * opcion o regla desde la pantalla, hay que volver a generar el archivo.
 */
require __DIR__ . '/../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$pdo = DB::connection()->getPdo();

$tablas = [
    'elevenlabs_agentes' => 'agent_id',
    'elevenlabs_mapeos_campo' => 'id',
    'elevenlabs_mapeos_regla' => 'id',
    'elevenlabs_opciones' => 'clave',
];

$conteos = [];
foreach ($tablas as $tabla => $orden) {
    $conteos[$tabla] = DB::table($tabla)->count();
}

$fks = DB::select(
    "select TABLE_NAME t, COLUMN_NAME c, REFERENCED_TABLE_NAME r
     from information_schema.KEY_COLUMN_USAGE
     where TABLE_SCHEMA = database() and REFERENCED_TABLE_NAME in ('"
     . implode("','", array_keys($tablas)) . "')"
);

$lineas = [];
$lineas[] = '-- ===========================================================================';
$lineas[] = '-- Configuracion del modulo Eleven Labs';
$lineas[] = '--';
$lineas[] = '-- QUE TRAE: estructura + filas de las tablas de configuracion del modulo.';
$lineas[] = '-- NO TRAE: llamadas, lotes, transcripciones ni datos personales.';
$lineas[] = '--';
foreach ($conteos as $tabla => $n) {
    $lineas[] = sprintf('--   %-24s %3d fila(s)', $tabla, $n);
}
$lineas[] = '--';
$lineas[] = '-- GENERADO: ' . now()->format('Y-m-d H:i:s') . ' desde ' . DB::connection()->getDatabaseName();
$lineas[] = '--';
$lineas[] = '-- COMO USARLO';
$lineas[] = '--   mysql -u USUARIO -p TU_BASE < configuracion_elevenlabs.sql';
$lineas[] = '--';
$lineas[] = '--   Es re-ejecutable: cada corrida borra y vuelve a crear las tablas de';
$lineas[] = '--   configuracion con exactamente lo de este volcado. Correrlo dos veces deja';
$lineas[] = '--   el mismo resultado.';
$lineas[] = '--';
$lineas[] = '-- QUE NO TOCA: llamadas, tmp_lotes, tmp_lotes_det, scoring, mensajes ni ninguna';
$lineas[] = '-- otra tabla. Tampoco crea el modulo (eso son las migraciones).';
$lineas[] = '--';
$lineas[] = '-- SI PREFIERES MIGRACIONES en vez de este archivo, las que crean y ajustan';
$lineas[] = '-- estas tablas son, en orden:';
$lineas[] = '--   2026_11_19_150000_create_elevenlabs_agentes_table';
$lineas[] = '--   2026_11_19_160000_create_elevenlabs_mapeos_tables';
$lineas[] = '--   2026_11_19_170000_ordena_elevenlabs_mapeos_regla';
$lineas[] = '--   2026_11_20_100000_rutas_candidatas_en_mapeos_campo';
$lineas[] = '--   2026_11_20_110000_cadenas_de_rutas_candidatas';
$lineas[] = '--   2026_11_20_130000_agrega_comparacion_diferente';
$lineas[] = '--   2026_11_20_150000_agrega_comparacion_else';
$lineas[] = '--   2026_11_20_160000_create_elevenlabs_opciones_table';
$lineas[] = '--   2026_11_28_100000_opciones_de_llamadas_vencidas';
$lineas[] = '--   (y los seeders ElevenLabsPermissionSeeder + ElevenLabsMapeoSeeder, que este';
$lineas[] = '--   archivo reemplaza: los datos de abajo ya son el resultado final).';
$lineas[] = '--';
$lineas[] = '-- OJO: reemplaza la configuracion que hubiera en produccion por esta.';
$lineas[] = '-- ===========================================================================';
$lineas[] = '';
$lineas[] = 'SET NAMES utf8mb4;';
$lineas[] = 'SET FOREIGN_KEY_CHECKS = 0;';
$lineas[] = '';

foreach (array_keys($tablas) as $tabla) {
    $crear = DB::select('SHOW CREATE TABLE `' . $tabla . '`')[0];

    $lineas[] = '-- ---------------------------------------------------------------- ' . $tabla;
    $lineas[] = 'DROP TABLE IF EXISTS `' . $tabla . '`;';
    $lineas[] = $crear->{'Create Table'} . ';';
    $lineas[] = '';
}

$lineas[] = 'START TRANSACTION;';
$lineas[] = '';

foreach ($tablas as $tabla => $orden) {
    $filas = DB::table($tabla)->orderBy($orden)->get();

    $lineas[] = '-- ' . $tabla . ' (' . count($filas) . ' filas)';

    if ($filas->isEmpty()) {
        $lineas[] = '';

        continue;
    }

    $columnas = array_keys((array) $filas->first());
    $lista = implode(', ', array_map(fn ($c) => '`' . $c . '`', $columnas));

    foreach ($filas as $fila) {
        $valores = [];
        foreach ((array) $fila as $valor) {
            if ($valor === null) {
                $valores[] = 'NULL';
            } elseif (is_bool($valor)) {
                $valores[] = $valor ? '1' : '0';
            } elseif (is_int($valor) || is_float($valor)) {
                $valores[] = (string) $valor;
            } else {
                $valores[] = $pdo->quote((string) $valor);
            }
        }

        $lineas[] = 'INSERT INTO `' . $tabla . '` (' . $lista . ') VALUES (' . implode(', ', $valores) . ');';
    }

    $lineas[] = '';
}

foreach (['elevenlabs_mapeos_campo', 'elevenlabs_mapeos_regla'] as $tabla) {
    $max = (int) DB::table($tabla)->max('id');
    if ($max > 0) {
        $lineas[] = 'ALTER TABLE `' . $tabla . '` AUTO_INCREMENT = ' . ($max + 1) . ';';
    }
}
$lineas[] = '';
$lineas[] = 'COMMIT;';
$lineas[] = '';
$lineas[] = 'SET FOREIGN_KEY_CHECKS = 1;';
$lineas[] = '';
$lineas[] = '-- ---------------------------------------------------------------------------';
$lineas[] = '-- 5) COMPROBACION. Ejecutar despues de cargar el archivo.';
$lineas[] = '--';
$lineas[] = '-- 5.1 Conteos: tienen que coincidir con los del encabezado.';
$lineas[] = '-- ---------------------------------------------------------------------------';
$lineas[] = 'SELECT \'agentes\' AS tabla, COUNT(*) AS filas FROM elevenlabs_agentes';
$lineas[] = 'UNION ALL SELECT \'campos\', COUNT(*) FROM elevenlabs_mapeos_campo';
$lineas[] = 'UNION ALL SELECT \'reglas\', COUNT(*) FROM elevenlabs_mapeos_regla';
$lineas[] = 'UNION ALL SELECT \'opciones\', COUNT(*) FROM elevenlabs_opciones;';
$lineas[] = '';
$lineas[] = '-- ---------------------------------------------------------------------------';
$lineas[] = '-- 5.2 Referencias (COMENTADO: usa tablas que este archivo no trae).';
$lineas[] = '--     Copia y corre estas dos consultas DESPUES de cargar el archivo: tienen';
$lineas[] = '--     que devolver CERO filas. Si devuelven algo, esta configuracion apunta a';
$lineas[] = '--     tipos de llamada o motivos de fin que esa base NO tiene, y esas reglas';
$lineas[] = '--     quedarian inertes sin avisar.';
$lineas[] = '-- ---------------------------------------------------------------------------';

$tiposUsados = DB::table('elevenlabs_agentes')
    ->whereNotNull('tipo_llamada_id')
    ->distinct()
    ->orderBy('tipo_llamada_id')
    ->pluck('tipo_llamada_id')
    ->all();

$razonesUsadas = array_unique(array_merge(
    DB::table('elevenlabs_mapeos_regla')
        ->where('campo_destino', 'razon_finalizacion')
        ->pluck('valor_destino')->all(),
    // el motivo configurado para las llamadas vencidas
    DB::table('elevenlabs_opciones')->where('clave', 'motivo_vencida')->pluck('valor')->all()
));
sort($razonesUsadas);

if ($tiposUsados !== []) {
    $primero = array_shift($tiposUsados);
    $derivada = 'SELECT ' . (int) $primero . ' AS requerido';
    foreach ($tiposUsados as $id) {
        $derivada .= ' UNION ALL SELECT ' . (int) $id;
    }

    $lineas[] = '-- SELECT \'tipo_llamada_id inexistente\' AS problema, r.requerido';
    $lineas[] = '-- FROM (' . $derivada . ') r';
    $lineas[] = '-- LEFT JOIN tipos_llamada t ON t.id = r.requerido';
    $lineas[] = '-- WHERE t.id IS NULL;';
    $lineas[] = '';
}

if ($razonesUsadas !== []) {
    $primera = array_shift($razonesUsadas);
    $derivada = 'SELECT ' . $pdo->quote($primera) . ' AS requerido';
    foreach ($razonesUsadas as $nombre) {
        $derivada .= ' UNION ALL SELECT ' . $pdo->quote($nombre);
    }

    $lineas[] = '-- SELECT \'razon_finalizacion inexistente\' AS problema, r.requerido';
    $lineas[] = '-- FROM (' . $derivada . ') r';
    $lineas[] = '-- LEFT JOIN razones_finalizacion z ON z.name = r.requerido';
    $lineas[] = '-- WHERE z.name IS NULL;';
    $lineas[] = '';
}

$lineas[] = '-- ---------------------------------------------------------------------------';
$lineas[] = '';
$lineas[] = '-- ===========================================================================';
$lineas[] = '-- 6) OPCIONAL (comentado a proposito): permisos del modulo (Spatie).';
$lineas[] = '--';
$lineas[] = '-- Sin estos permisos la pantalla no aparece en el menu y las rutas responden';
$lineas[] = '-- 403 aunque la configuracion este cargada. NO vienen activos porque tocan';
$lineas[] = '-- tablas compartidas con el resto de la app (permissions / role_has_permissions).';
$lineas[] = '-- Descomenta el bloque y ajusta la lista de roles si en esa base se llaman';
$lineas[] = '-- distinto a admin / editor.';
$lineas[] = '--';
$lineas[] = '-- Son idempotentes: no duplican el permiso ni la asignacion, y asignan por';
$lineas[] = '-- NOMBRE de rol (los ids cambian entre bases).';
$lineas[] = '-- ---------------------------------------------------------------------------';
$lineas[] = '-- INSERT INTO `permissions` (`name`, `guard_name`, `created_at`, `updated_at`)';
$lineas[] = '-- SELECT \'ver eleven labs\', \'web\', NOW(), NOW()';
$lineas[] = '-- WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `name` = \'ver eleven labs\' AND `guard_name` = \'web\');';
$lineas[] = '--';
$lineas[] = '-- INSERT INTO `permissions` (`name`, `guard_name`, `created_at`, `updated_at`)';
$lineas[] = '-- SELECT \'escuchar audio eleven labs\', \'web\', NOW(), NOW()';
$lineas[] = '-- WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `name` = \'escuchar audio eleven labs\' AND `guard_name` = \'web\');';
$lineas[] = '--';
$lineas[] = '-- INSERT INTO `permissions` (`name`, `guard_name`, `created_at`, `updated_at`)';
$lineas[] = '-- SELECT \'importar eleven labs\', \'web\', NOW(), NOW()';
$lineas[] = '-- WHERE NOT EXISTS (SELECT 1 FROM `permissions` WHERE `name` = \'importar eleven labs\' AND `guard_name` = \'web\');';
$lineas[] = '--';
$lineas[] = '-- INSERT INTO `role_has_permissions` (`permission_id`, `role_id`)';
$lineas[] = '-- SELECT p.`id`, r.`id`';
$lineas[] = '-- FROM `permissions` p';
$lineas[] = '-- INNER JOIN `roles` r ON r.`name` IN (\'admin\', \'editor\')';
$lineas[] = '-- WHERE p.`name` IN (\'ver eleven labs\', \'escuchar audio eleven labs\', \'importar eleven labs\')';
$lineas[] = '--   AND p.`guard_name` = \'web\'';
$lineas[] = '--   AND NOT EXISTS (';
$lineas[] = '--       SELECT 1 FROM `role_has_permissions` rp';
$lineas[] = '--       WHERE rp.`permission_id` = p.`id` AND rp.`role_id` = r.`id`';
$lineas[] = '--   );';
$lineas[] = '-- ===========================================================================';

$carpeta = __DIR__ . '/../sql';
if (! is_dir($carpeta)) {
    mkdir($carpeta, 0777, true);
}

$archivo = $carpeta . '/configuracion_elevenlabs.sql';
file_put_contents($archivo, implode(PHP_EOL, $lineas) . PHP_EOL);

echo 'Tablas volcadas:' . PHP_EOL;
foreach ($conteos as $tabla => $n) {
    printf("  %-26s %d fila(s)\n", $tabla, $n);
}
echo 'FKs que apuntan a estas tablas: ' . count($fks) . PHP_EOL;
echo PHP_EOL . 'SQL generado: ' . realpath($archivo) . PHP_EOL;
printf("  %d lineas, %.1f KB\n", substr_count(file_get_contents($archivo), PHP_EOL), filesize($archivo) / 1024);
