<?php

/**
 * Prueba el EJEMPLO (`z-eleven-labs/ejemplo_procesar_llamada.php`) con los casos
 * reales. Sirve de varita para el día que corrijas tu clase: si el ejemplo da
 * esto, tu clase debería dar lo mismo.
 *
 *   php z-eleven-labs/tools/probar_ejemplo.php
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

require __DIR__.'/../ejemplo_procesar_llamada.php';

use App\ElevenLabs\OpcionesElevenLabs;
use App\ElevenLabs\TraductorElevenLabs;

$opciones = app(OpcionesElevenLabs::class);

// [motivo, marcado, error_type, duracion, hablo, status, razón esperada, origen esperado]
$casos = [
    ['', '', 'call_initialization_error', 0, 0, 'failed', 'TWILIO-FAILED-TO-CONNECT-CALL', '2'],
    ['All LLMs have failed', 'answered', '', 28, 0, 'failed', 'ASSISTANT-ENDED-CALL', '1'],
    ['', '', 'llm_error', 28, 0, 'failed', 'ASSISTANT-ENDED-CALL', '1'],
    ['No user message received for a long period of time.', 'answered', 'client_disconnected', 60, 0, 'failed', 'TWILIO-FAILED-TO-CONNECT-CALL', '2'],
    ['No user message received for a long period of time.', 'answered', 'client_disconnected', 60, 1, 'failed', 'CUSTOMER-ENDED-CALL', '0'],
    ['end_call tool was called.', 'answered', '', 40, 1, 'done', 'ASSISTANT-ENDED-CALL', '0'],
    ['voicemail_detection tool was called.', 'answered', '', 25, 1, 'done', 'ASSISTANT-ENDED-CALL', '0'],
    ['Call ended by remote party', 'answered', '', 40, 1, 'done', 'CUSTOMER-ENDED-CALL', '0'],
    ['Missing required dynamic variables: reference', 'answered', '', 30, 1, 'failed', 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE', '3'],
    ['Worker not available', 'answered', '', 30, 1, 'failed', 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE', '3'],
    ['Call exceeded max duration', 'answered', '', 300, 1, 'done', 'EXCEEDED-MAX-DURATION', ''],
    ['', 'no_answer', '', 0, 0, 'initiated', 'CUSTOMER-DID-NOT-ANSWER', '0'],
    ['', 'busy', '', 0, 0, 'initiated', 'CUSTOMER-BUSY', '0'],
    ['', 'failed', '', 0, 0, 'initiated', 'TWILIO-FAILED-TO-CONNECT-CALL', '2'],
    ['', 'failed', '', 0, 0, 'failed', 'TWILIO-FAILED-TO-CONNECT-CALL', '2'],
    ['', 'voicemail', '', 0, 0, 'done', 'CUSTOMER-DID-NOT-ANSWER', '0'],
    ['', '', '', 0, 0, 'initiated', 'UNKNOWN', ''],
    ['', 'answered', '', 30, 1, 'done', 'UNKNOWN', ''],
];

$traductor = app(TraductorElevenLabs::class);
$ejemplo = new EjemploProcesarLlamada();
$fallos = 0;

foreach ($casos as $caso) {
    [$motivo, $marcado, $tipoError, $duracion, $hablo, $estado, $razonEsperada, $origenEsperado] = $caso;

    $detalle = [
        'conversation_id' => 'conv_ejemplo',
        'agent_id' => 'agent_ejemplo',
        'status' => $estado,
        'metadata' => [
            'start_time_unix_secs' => in_array($estado, ['done', 'failed'], true)
                ? now()->subMinutes(5)->timestamp
                : now()->subMinutes($opciones->minutosParaVencer() + 60)->timestamp,
            'call_duration_secs' => $duracion,
            'phone_call' => ['direction' => 'outbound', 'call_result' => $marcado],
            'termination_reason' => $motivo,
            'error' => $tipoError === '' ? [] : ['error_type' => $tipoError, 'code' => 1002],
        ],
        'analysis' => ['transcript_summary' => 'Resumen de la llamada.'],
        'transcript' => $hablo
            ? [['role' => 'agent', 'message' => 'Hola.'], ['role' => 'user', 'message' => 'Alo.']]
            : [['role' => 'agent', 'message' => 'Hola.']],
    ];

    $fila = $ejemplo->procesarLlamada($detalle, $traductor->camposParaLaLlamada($detalle));

    $bien = $fila['razon_finalizacion'] === $razonEsperada
        && (string) $fila['error_origen'] === $origenEsperado;

    if (! $bien) {
        $fallos++;
    }

    printf(
        "%s %-46s => %-48s origen=%s\n",
        $bien ? 'OK  ' : 'FALLA',
        mb_substr(($motivo === '' ? '(sin motivo)' : $motivo) . ' | ' . ($marcado === '' ? '(sin marcado)' : $marcado) . ' | ' . $estado, 0, 46),
        $fila['razon_finalizacion'],
        $fila['error_origen'] === '' ? '(vacio)' : $fila['error_origen']
    );

    if (! $bien) {
        printf("       esperado: %s / %s\n", $razonEsperada, $origenEsperado === '' ? '(vacio)' : $origenEsperado);
    }
}

printf("\n%d casos, %d fallos\n", count($casos), $fallos);

exit($fallos === 0 ? 0 : 1);
