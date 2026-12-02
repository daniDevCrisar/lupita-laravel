<?php

/**
 * Matriz `status` × `call_result` de las llamadas que NO están `done`: dice qué
 * combinaciones existen de verdad (¿initiated + voicemail?, ¿failed + failed?…).
 * Solo LEE (GET a la API): no escribe nada.
 *
 *   php z-eleven-labs/tools/ver_combinaciones.php 2026-11-29 2026-12-01
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$desde = $argv[1] ?? '2026-11-29';
$hasta = $argv[2] ?? '2026-12-01';

$cliente = $app->make(\App\ElevenLabs\ElevenLabsClient::class);
$agentes = $app->make(\App\ElevenLabs\AgentesElevenLabs::class);

$desdeUnix = (new \Carbon\Carbon($desde.' 00:00:00', 'America/Lima'))->timestamp;
$hastaUnix = (new \Carbon\Carbon($hasta.' 23:59:59', 'America/Lima'))->timestamp;

$listado = [];
$porEstadoListado = [];

foreach ($agentes->todos() as $agente) {
    try {
        $resultado = $cliente->conversaciones($desdeUnix, $hastaUnix, (string) $agente->agent_id);
    } catch (\Throwable $e) {
        printf("agente %s fallo: %s\n", $agente->agent_id, $e->getMessage());

        continue;
    }

    foreach ($resultado['conversations'] ?? [] as $c) {
        $id = (string) ($c['conversation_id'] ?? '');
        $estado = strtolower((string) ($c['status'] ?? ''));
        $listado[$id] = $c;
        $porEstadoListado[$estado] = ($porEstadoListado[$estado] ?? 0) + 1;
    }
}

ksort($porEstadoListado);
printf("listado %s..%s: %d conversaciones · %s\n", $desde, $hasta, count($listado), json_encode($porEstadoListado));

$matriz = [];
$errores = 0;

foreach ($listado as $id => $c) {
    $estado = strtolower((string) ($c['status'] ?? ''));

    // Las `done` no hacen falta para esta duda: siempre traen call_result normal.
    if ($estado === 'done') {
        continue;
    }

    try {
        $detalle = $cliente->detalle($id);
    } catch (\Throwable $e) {
        $errores++;

        continue;
    }

    $marcado = trim((string) ($detalle['metadata']['phone_call']['call_result'] ?? ''));

    if ($marcado === '') {
        $marcado = '(vacio)';
    }

    $matriz[$estado][$marcado] = ($matriz[$estado][$marcado] ?? 0) + 1;
}

printf("detalles pedidos: %d · errores: %d\n\n", array_sum(array_map('array_sum', $matriz)), $errores);

$marcados = [];

foreach ($matriz as $fila) {
    foreach (array_keys($fila) as $marcado) {
        $marcados[$marcado] = true;
    }
}

$marcados = array_keys($marcados);
sort($marcados);

printf("%-14s", 'status \\ call_result');

foreach ($marcados as $marcado) {
    printf(" %-14s", $marcado);
}

echo "\n";

foreach ($matriz as $estado => $fila) {
    printf("%-14s", $estado);

    foreach ($marcados as $marcado) {
        printf(" %-14s", $fila[$marcado] ?? '·');
    }

    echo "\n";
}

// ¿El caso que se pregunta?
printf("\ninitiated + voicemail: %s\n", isset($matriz['initiated']['voicemail']) ? 'SÍ existe' : 'NO existe en esta ventana');
printf("failed (status) + failed (marcado): %s\n", isset($matriz['failed']['failed']) ? 'SÍ existe' : 'NO existe');
printf("failed (status) + reached: %s\n", json_encode($matriz['failed'] ?? []));
