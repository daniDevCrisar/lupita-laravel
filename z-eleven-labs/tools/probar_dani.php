<?php

/**
 * Prueba `ProcesarLlamadaDani::procesarLlamada($json, $llamadaConCampos)` con una
 * llamada armada desde la línea de comandos. Como la clase tiene un `dd()` para
 * depurar, el resultado se ve en el volcado: este script NO lo quita.
 *
 *   php z-eleven-labs/tools/probar_dani.php "motivo|marcado|error_type|duracion|hablo|status"
 *
 *   motivo      termination_reason ("" = vacío)
 *   marcado     call_result (answered|voicemail|busy|no_answer|failed|"")
 *   error_type  error_type ("" = sin error)
 *   duracion    segundos (por defecto 30)
 *   hablo       1 = el conductor habló (hay turnos role=user), 0 = no
 *   status      done|failed|initiated (por defecto done)
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\ElevenLabs\OpcionesElevenLabs;
use App\ElevenLabs\ProcesarLlamadaDani;
use App\ElevenLabs\TraductorElevenLabs;

// Los campos van en UN argumento separado por «|» para que PowerShell no se coma
// los vacíos:   "motivo|marcado|error_type|duracion|hablo|status"
$partes = explode('|', (string) ($argv[1] ?? ''));

$motivo = (string) ($partes[0] ?? '');
$marcado = (string) ($partes[1] ?? '');
$tipoError = (string) ($partes[2] ?? '');
$duracion = (int) ($partes[3] ?? 30);
$hablo = (string) ($partes[4] ?? '0') === '1';
$estado = (string) ($partes[5] ?? 'done');

$opciones = app(OpcionesElevenLabs::class);

$detalle = [
    'conversation_id' => 'conv_prueba_dani',
    'agent_id' => 'agent_prueba',
    'agent_name' => 'Asistente de prueba',
    'status' => $estado,
    'has_audio' => true,
    'has_user_audio' => true,
    'metadata' => [
        'start_time_unix_secs' => $estado === 'done' || $estado === 'failed'
            ? now()->subMinutes(5)->timestamp
            : now()->subMinutes($opciones->minutosParaVencer() + 60)->timestamp,
        'call_duration_secs' => $duracion,
        'cost_fiat' => 0.02,
        'phone_call' => [
            'direction' => 'outbound',
            'call_result' => $marcado,
            'external_number' => '51917036530',
        ],
        'termination_reason' => $motivo,
        'error' => $tipoError === '' ? [] : ['error_type' => $tipoError, 'code' => 1002],
    ],
    'analysis' => [
        'call_successful' => 'success',
        'transcript_summary' => 'La IA dejo un mensaje.',
        'call_summary_title' => 'LLAMADA SIN RESPUESTA',
    ],
    'transcript' => $hablo
        ? [
            ['role' => 'agent', 'message' => 'Hola, le habla Maria.'],
            ['role' => 'user', 'message' => 'Alo, digame.'],
        ]
        : [
            ['role' => 'agent', 'message' => 'Hola, le habla Maria.'],
        ],
];

$traductor = app(TraductorElevenLabs::class);
$campos = $traductor->camposParaLaLlamada($detalle);

printf(
    "CASO motivo=%s | marcado=%s | error_type=%s | dur=%d | hablo=%d | status=%s\n",
    $motivo === '' ? '(vacio)' : $motivo,
    $marcado === '' ? '(vacio)' : $marcado,
    $tipoError === '' ? '(vacio)' : $tipoError,
    $duracion,
    $hablo ? 1 : 0,
    $estado
);

$fila = app(ProcesarLlamadaDani::class)->procesarLlamada($detalle, $campos);

foreach ([
    'razon_finalizacion', 'error_origen', 'error_tecnico_llamada',
    'conductor_no_contesta', 'conductor_cuelga', 'conductor_mala_senal',
    'buzon_de_voz', 'entro_llamada', 'type', 'analisis_transcripcion', 'ia_se_confunde',
] as $columna) {
    printf("  %-26s %s\n", $columna, $fila[$columna] === '' ? '(vacio)' : $fila[$columna]);
}
