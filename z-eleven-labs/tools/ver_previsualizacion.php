<?php

/**
 * Muestra lo que la UI recibiria para una conversacion: la fila clave que devuelve
 * /previsualizar y el id de razon que el pipeline asignaria. Solo LEE.
 *
 *   php z-eleven-labs/tools/ver_previsualizacion.php CONV_XXXX
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Database\Tmp\DBTmpLlamadas;
use App\Http\Controllers\ElevenLabsController;
use App\ElevenLabs\TraductorElevenLabs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

$id = mb_strtoupper(trim($argv[1] ?? ''));

if ($id === '') {
    fwrite(STDERR, "Falta el conversation_id\n");
    exit(1);
}

// 1) Lo que responde el endpoint de previsualizacion (lo que pinta la tabla).
$controlador = app(ElevenLabsController::class);
$respuesta = $controlador->previsualizar(Request::create('/eleven-labs/previsualizar', 'POST', [
    'conversation_ids' => [$id],
]));

$datos = json_decode((string) $respuesta->getContent(), true);
$llamada = $datos['llamadas'][0] ?? null;

printf("previsualizar (%d bytes):\n", strlen((string) $respuesta->getContent()));

if ($llamada === null) {
    printf("  errores: %s\n", json_encode($datos['errores'] ?? [], JSON_UNESCAPED_UNICODE));

    return;
}

printf("  status        : %s\n", $llamada['status']);
printf("  incluye       : %s\n", $llamada['incluye'] ? 'si' : 'no');
printf("  motivos       : %s\n", implode(' · ', $llamada['motivos']) ?: '(ninguno)');
printf("  avisos        : %s\n", implode(' · ', $llamada['avisos']) ?: '(ninguno)');

foreach ($llamada['clave'] as $columna => $valor) {
    printf("  %-22s %s\n", $columna, $valor === '' || $valor === null ? '(VACIO)' : $valor);
}

// 2) El id de razon que el pipeline le pondria a esa fila.
$nombre = $llamada['clave']['razon_finalizacion'];

// El pipeline instancia la clase en su constructor (ahi carga la tabla de razones).
new DBTmpLlamadas();
$idRazon = DBTmpLlamadas::obtener_id_razon($nombre);

printf("\npipeline: razon \"%s\" -> razon_finalizacion_id = %s\n", $nombre, var_export($idRazon, true));

$razon = DB::table('razones_finalizacion')->where('name', $nombre)->first();
printf("razones_finalizacion: %s\n", $razon ? ('id ' . $razon->id . ' · ' . $razon->nombre) : '(no existe esa razon)');

// 3) Cuantas filas de tmp_lotes_det siguen con esa razon vieja.
$porRazon = DB::table('tmp_lotes_det')
    ->select('razon_finalizacion', DB::raw('COUNT(*) as n'))
    ->where('lote_id', '202612010831542591')
    ->groupBy('razon_finalizacion')
    ->orderByDesc('n')
    ->get();

printf("\nlote 202612010831542591 (importado antes del cambio):\n");

foreach ($porRazon as $fila) {
    printf("  %-52s %d\n", $fila->razon_finalizacion === '' ? '(vacio)' : $fila->razon_finalizacion, $fila->n);
}
