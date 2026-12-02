<?php

/**
 * Prueba la clase de referencia `RazonFinalizacionReferencia`
 * (`z-eleven-labs/referencia_razon_finalizacion.php`) con los mismos casos que
 * usaba el módulo. Solo LEE: no toca la base ni la API.
 *
 *   php z-eleven-labs/tools/probar_referencia_razon.php
 */

require __DIR__.'/../referencia_razon_finalizacion.php';

$detalle = static function (
    string $estado = 'done',
    string $marcado = '',
    string $motivo = '',
    string $tipoError = '',
    string $resumen = '',
    array $turnos = [],
    int $duracion = 30,
): array {
    return [
        'status' => $estado,
        'metadata' => [
            'phone_call' => ['call_result' => $marcado],
            'termination_reason' => $motivo,
            'error' => $tipoError === '' ? [] : ['error_type' => $tipoError],
            'call_duration_secs' => $duracion,
        ],
        'analysis' => ['transcript_summary' => $resumen],
        'transcript' => $turnos,
    ];
};

$ref = new RazonFinalizacionReferencia();

$casos = [
    // [descripcion, detalle, razon, origen, tecnico, mala_senal]
    ['SIP 484: no se pudo inicializar', $detalle('failed', 'failed', '', 'call_initialization_error'), 'TWILIO-FAILED-TO-CONNECT-CALL', '2', '', '0'],
    ['All LLMs have failed: la IA colgó', $detalle('failed', 'answered', 'All LLMs have failed', 'llm_error'), 'ASSISTANT-ENDED-CALL', '1', '1', '0'],
    ['desconexión SIN voz: error de red', $detalle('failed', 'answered', 'No user message received for a long period of time.', 'client_disconnected'), 'TWILIO-FAILED-TO-CONNECT-CALL', '2', '1', '0'],
    ['desconexión CON voz: mala señal', $detalle('failed', 'answered', 'No user message received for a long period of time.', 'client_disconnected', '', [['role' => 'user', 'message' => 'Alo?']]), 'CUSTOMER-ENDED-CALL', '0', '', '1'],
    ['faltan variables de la plantilla', $detalle('failed', 'answered', 'Missing required dynamic variables: reference'), 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE', '3', '1', '0'],
    ['end_call tool: cerró la IA', $detalle('done', 'answered', 'end_call tool was called.'), 'ASSISTANT-ENDED-CALL', '', '', '0'],
    ['voicemail_detection: cerró la IA', $detalle('done', 'answered', 'voicemail_detection tool was called.'), 'ASSISTANT-ENDED-CALL', '', '', '0'],
    ['remote party: colgó el conductor', $detalle('done', 'answered', 'Call ended by remote party'), 'CUSTOMER-ENDED-CALL', '', '', '0'],
    ['call_result no_answer', $detalle('done', 'no_answer'), 'CUSTOMER-DID-NOT-ANSWER', '0', '', '0'],
    ['call_result busy', $detalle('done', 'busy'), 'CUSTOMER-BUSY', '0', '', '0'],
    ['call_result failed', $detalle('done', 'failed'), 'TWILIO-FAILED-TO-CONNECT-CALL', '2', '', '0'],
    ['call_result voicemail', $detalle('done', 'voicemail'), 'CUSTOMER-DID-NOT-ANSWER', '0', '', '0'],
    ['max duration', $detalle('done', 'answered', 'Call exceeded max duration'), 'EXCEEDED-MAX-DURATION', '', '', '0'],
    ['worker not available', $detalle('failed', 'answered', 'Worker not available'), 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE', '', '', '0'],
    ['la IA no generó el resumen', $detalle('done', 'answered', '', '', "Summary couldn't be generated for this call."), 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE', '3', '1', '0'],
    ['llamada normal contestada', $detalle('done', 'answered'), 'UNKNOWN', '', '', '0'],
];

$fallos = 0;

foreach ($casos as [$descripcion, $entrada, $razon, $origen, $tecnico, $malaSenal]) {
    $d = $ref->procesar($entrada);

    $bien = $d['razon'] === $razon
        && $d['error_origen'] === $origen
        && $d['error_tecnico'] === $tecnico
        && $d['mala_senal'] === $malaSenal;

    if (! $bien) {
        $fallos++;
    }

    printf(
        "%s %-40s => %-52s origen=%-3s tecnico=%-3s mala_senal=%s\n",
        $bien ? 'OK  ' : 'FALLA',
        $descripcion,
        $d['razon'],
        $d['error_origen'] === '' ? '(vacio)' : $d['error_origen'],
        $d['error_tecnico'] === '' ? '(vacio)' : $d['error_tecnico'],
        $d['mala_senal']
    );
}

// La condición 13 (vencida) necesita el dato de la política.
$vencida = new RazonFinalizacionReferencia(['estado' => 'initiated', 'minutos' => 120, 'limite' => 30]);
$d = $vencida->procesar($detalle('initiated'));

$bien = $d['razon'] === 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE' && $d['error_origen'] === '3';
$fallos += $bien ? 0 : 1;

printf("\n%s %-40s => %-52s origen=%s\n", $bien ? 'OK  ' : 'FALLA', 'vencida sin dato del marcado', $d['razon'], $d['error_origen']);
printf("nota: %s\n", $d['nota']);

printf("\n%d casos, %d fallos\n", count($casos) + 1, $fallos);

exit($fallos === 0 ? 0 : 1);
