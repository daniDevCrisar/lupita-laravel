<?php

/**
 * Comprueba que el ANÁLISIS DE LA TRANSCRIPCIÓN se ejecuta antes de mandar la
 * llamada a `procesarLlamada()`, y qué deja en `$llamadaConCampos`.
 *
 * Solo LEE: usa los fixtures de `z-eleven-labs/fixtures` (JSON real) y el
 * resolvedor; no llama a `ProcesarLlamadaDani` ni escribe nada.
 *
 *   php z-eleven-labs/tools/ver_analisis.php
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\ElevenLabs\ResolvedorMapeo;

$resolvedor = $app->make(ResolvedorMapeo::class);

foreach (glob(__DIR__.'/../fixtures/*.json') ?: [] as $archivo) {
    $datos = json_decode((string) file_get_contents($archivo), true);

    if (! is_array($datos)) {
        printf("%s: no se pudo leer\n", basename($archivo));

        continue;
    }

    $llamadas = array_is_list($datos) ? $datos : [$datos];

    foreach ($llamadas as $detalle) {
        if (! is_array($detalle) || ! isset($detalle['status'])) {
            continue;
        }

        $campos = $resolvedor->resolver($detalle);

        $motivo = (string) ($detalle['metadata']['termination_reason'] ?? '');
        $turnosUser = 0;

        foreach ((array) ($detalle['transcript'] ?? []) as $turno) {
            if (mb_strtolower(trim((string) ($turno['role'] ?? ''))) === 'user') {
                $turnosUser++;
            }
        }

        printf(
            "%-18s %-9s turnos usuario=%-2d motivo=%-32s\n    analisis=%-18s no_habla=%-4s mensajes=%s\n",
            basename($archivo),
            (string) ($detalle['status'] ?? ''),
            $turnosUser,
            mb_substr($motivo === '' ? '(vacio)' : $motivo, 0, 32),
            ($campos['analisis_transcripcion']['valor'] ?? '') === '' ? '(vacio)' : $campos['analisis_transcripcion']['valor'],
            ($campos['conductor_contesta_pero_no_habla']['valor'] ?? '') === '' ? '-' : $campos['conductor_contesta_pero_no_habla']['valor'],
            mb_substr((string) ($campos['mensajes_conten']['valor'] ?? ''), 0, 40)
        );
    }
}

// ---- casos armados: los que dependen de QUIÉN cerró la llamada -------------
printf("\n-- casos armados (el motivo de fin decide NO HABLA / CUELGA) --\n");

$armado = static function (string $motivo, array $turnos, int $duracion): array {
    return [
        'conversation_id' => 'conv_analisis',
        'agent_id' => 'agent_analisis',
        'status' => 'done',
        'metadata' => [
            'termination_reason' => $motivo,
            'call_duration_secs' => $duracion,
            'phone_call' => ['call_result' => 'answered'],
        ],
        'transcript' => $turnos,
    ];
};

$soloBot = [['role' => 'agent', 'message' => 'Buenos dias, le llamo de Logistica Masters.']];

$casos = [
    ['cerro la IA, el conductor no hablo', $armado('end_call tool was called.', $soloBot, 30), 'NO HABLA', '1'],
    ['cerro el conductor en < 20 s', $armado('Call ended by remote party', $soloBot, 12), 'CUELGA', ''],
    ['cerro el conductor despues de 20 s', $armado('Call ended by remote party', $soloBot, 40), 'NO HABLA', '1'],
    ['la IA detecto buzon', $armado('voicemail_detection tool was called.', [['role' => 'user', 'message' => 'Deje su mensaje despues del tono.']], 25), 'BUZON', ''],
];

$fallos = 0;

foreach ($casos as [$descripcion, $detalle, $analisisEsperado, $noHablaEsperado]) {
    $campos = $resolvedor->resolver($detalle);
    $analisis = (string) ($campos['analisis_transcripcion']['valor'] ?? '');
    $noHabla = (string) ($campos['conductor_contesta_pero_no_habla']['valor'] ?? '');

    $bien = $analisis === $analisisEsperado && $noHabla === $noHablaEsperado;

    if (! $bien) {
        $fallos++;
    }

    printf(
        "%s %-40s analisis=%-10s no_habla=%s\n",
        $bien ? 'OK  ' : 'FALLA',
        $descripcion,
        $analisis === '' ? '(vacio)' : $analisis,
        $noHabla === '' ? '-' : $noHabla
    );

    if (! $bien) {
        printf("       esperado: %s / %s\n", $analisisEsperado, $noHablaEsperado === '' ? '-' : $noHablaEsperado);
    }
}

printf("\n%d casos armados, %d fallos\n", count($casos), $fallos);

exit($fallos === 0 ? 0 : 1);
