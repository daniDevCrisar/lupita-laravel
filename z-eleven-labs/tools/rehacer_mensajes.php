<?php
/**
 * Reescribe `mensajes` de las llamadas ya importadas con el formato actual de
 * `MensajesTranscripcion` (MAYUSCULAS y sin signos).
 *
 * POR QUE EXISTE
 * Los turnos se guardan al procesar el lote. Cuando cambia la forma de armar la
 * transcripcion (2026-11-30: mayusculas y sin puntuacion), las llamadas que ya
 * estaban en la base se quedan con el texto viejo hasta que se reimportan. Esto
 * lo arregla sin tocar lotes ni llamadas: vuelve a pedir el detalle a la API y
 * reescribe solo `mensajes` (que ahora es idempotente: borra e inserta).
 *
 * Uso:
 *   php z-eleven-labs/tools/rehacer_mensajes.php --dry     (solo muestra)
 *   php z-eleven-labs/tools/rehacer_mensajes.php           (lo hace)
 *
 * Solo toma llamadas de ElevenLabs (`id_plataforma = 2`). Las de VAPI no se
 * tocan: su transcripcion vino del Excel y no se puede reconstruir desde la API.
 */
require __DIR__ . '/../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Database\Tmp\DBTmpLlamadas;
use App\ElevenLabs\ElevenLabsClient;
use App\ElevenLabs\ElevenLabsException;
use App\ElevenLabs\MensajesTranscripcion;
use Illuminate\Support\Facades\DB;

$dry = in_array('--dry', $argv, true);

/** @var ElevenLabsClient $cliente */
$cliente = $app->make(ElevenLabsClient::class);
$mensajes = $app->make(MensajesTranscripcion::class);

$llamadas = DB::table('llamadas')
    ->where('id_plataforma', 2)
    ->orderBy('vapi_id')
    ->get(['vapi_id']);

echo ($dry ? 'MODO PRUEBA (no escribe nada)' : 'REESCRIBIENDO') . PHP_EOL;
echo 'llamadas de ElevenLabs: ' . count($llamadas) . PHP_EOL . PHP_EOL;

$reescritas = 0;
$saltadas = 0;
$errores = 0;
$turnosAntes = 0;
$turnosDespues = 0;

foreach ($llamadas as $llamada) {
    $id = (string) $llamada->vapi_id;

    try {
        $detalle = $cliente->detalle($id);
    } catch (ElevenLabsException $e) {
        $errores++;
        echo "  ERROR {$id}: " . mb_substr($e->getMessage(), 0, 100) . PHP_EOL;

        continue;
    }

    $transcript = is_array($detalle['transcript'] ?? null) ? $detalle['transcript'] : [];
    $texto = $mensajes->construir($transcript);

    if (trim($texto) === '') {
        $saltadas++;
        echo "  sin transcripcion, se deja como esta: {$id}" . PHP_EOL;

        continue;
    }

    $antes = DB::table('mensajes')->where('vapi_id', $id)->count();

    if (! $dry) {
        DBTmpLlamadas::guardar_mensajes($id, $texto);
    }

    $despues = $dry ? count($mensajes->turnos($transcript)) : DB::table('mensajes')->where('vapi_id', $id)->count();

    $turnosAntes += $antes;
    $turnosDespues += $despues;
    $reescritas++;

    if ($reescritas <= 5 || $antes !== $despues) {
        printf("  %s  turnos %d -> %d\n", $id, $antes, $despues);
    }
}

echo PHP_EOL . 'resumen:' . PHP_EOL;
printf("  reescritas   : %d\n", $reescritas);
printf("  sin cambios  : %d\n", $saltadas);
printf("  con error    : %d\n", $errores);
printf("  turnos antes : %d\n", $turnosAntes);
printf("  turnos ahora : %d\n", $turnosDespues);

if ($dry) {
    echo PHP_EOL . 'Nada escrito (--dry). Volve a correrlo sin --dry para aplicarlo.' . PHP_EOL;
}
