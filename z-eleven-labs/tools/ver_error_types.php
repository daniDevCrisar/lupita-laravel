<?php

/**
 * ¿Qué dice el `error_type` de las llamadas que NO cambiaron de estado?
 *
 * Lista las conversaciones de un rango, pide el detalle de las que no están `done`
 * y arma:
 *   1. status × call_result
 *   2. status × error_type (con el código)
 *   3. el cruce completo, con un `conversation_id` de ejemplo por combinación
 *
 * Solo LEE (GET a la API): no escribe nada.
 *
 *   php z-eleven-labs/tools/ver_error_types.php 2026-11-28 2026-12-01
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$desde = $argv[1] ?? '2026-11-28';
$hasta = $argv[2] ?? '2026-12-01';

$cliente = $app->make(\App\ElevenLabs\ElevenLabsClient::class);
$agentes = $app->make(\App\ElevenLabs\AgentesElevenLabs::class);

$desdeUnix = (new \Carbon\Carbon($desde.' 00:00:00', 'America/Lima'))->timestamp;
$hastaUnix = (new \Carbon\Carbon($hasta.' 23:59:59', 'America/Lima'))->timestamp;

$listado = [];

foreach ($agentes->todos() as $agente) {
    try {
        $resultado = $cliente->conversaciones($desdeUnix, $hastaUnix, (string) $agente->agent_id);
    } catch (\Throwable $e) {
        printf("agente %s fallo: %s\n", $agente->agent_id, $e->getMessage());

        continue;
    }

    foreach ($resultado['conversations'] ?? [] as $c) {
        $listado[(string) ($c['conversation_id'] ?? '')] = $c;
    }
}

printf("listado %s..%s: %d conversaciones\n", $desde, $hasta, count($listado));

$porEstado = [];
$matriz = [];
$cruce = [];
$detalles = 0;

foreach ($listado as $id => $c) {
    $estado = strtolower((string) ($c['status'] ?? ''));
    $porEstado[$estado] = ($porEstado[$estado] ?? 0) + 1;

    if ($estado === 'done') {
        continue;
    }

    try {
        $detalle = $cliente->detalle($id);
    } catch (\Throwable $e) {
        continue;
    }

    $detalles++;

    $marcado = trim((string) ($detalle['metadata']['phone_call']['call_result'] ?? ''));
    $marcado = $marcado === '' ? '(vacio)' : $marcado;

    $error = $detalle['metadata']['error'] ?? null;
    $tipo = is_array($error) ? trim((string) ($error['error_type'] ?? '')) : '';
    $tipo = $tipo === '' ? '(sin error_type)' : $tipo;
    $codigo = is_array($error) ? (string) ($error['code'] ?? '') : '';
    $claveError = $codigo === '' ? $tipo : $tipo . ' (' . $codigo . ')';

    $matriz[$estado][$claveError] = ($matriz[$estado][$claveError] ?? 0) + 1;

    $fila = $estado . ' | ' . $marcado . ' | ' . $claveError;
    $cruce[$fila] = ($cruce[$fila] ?? 0) + 1;
    $ejemplo[$fila] ??= (string) $id;
}

ksort($porEstado);
printf("estados: %s · detalles pedidos: %d\n", json_encode($porEstado), $detalles);

// ---- 1. status × call_result
$columnas = [];
foreach ($matriz as $fila) {
    foreach (array_keys($fila) as $k) {
        $columnas[$k] = true;
    }
}
$columnas = array_keys($columnas);
sort($columnas);

// ---- 2. status × error_type
printf("\n== status × error_type (de las que no estan done) ==\n\n");
printf("%-14s", 'status');

foreach ($columnas as $col) {
    printf(" %-46s", $col);
}

echo "\n";

foreach ($matriz as $estado => $fila) {
    printf("%-14s", $estado);

    foreach ($columnas as $col) {
        printf(" %-46s", $fila[$col] ?? '·');
    }

    echo "\n";
}

// ---- 3. cruce completo
printf("\n== cruce: status | call_result | error_type ==\n\n");
arsort($cruce);

foreach ($cruce as $fila => $n) {
    printf("  %4d  %-70s ej: %s\n", $n, $fila, $ejemplo[$fila] ?? '');
}

// ---- el caso puntual
printf("\n== las que no cambiaron de estado: ¿traen error_type? ==\n\n");

foreach (['initiated', 'in-progress', 'processing'] as $estado) {
    if (! isset($matriz[$estado])) {
        printf("  %-12s (no hubo en el rango)\n", $estado);

        continue;
    }

    $conError = 0;
    $sinError = 0;

    foreach ($matriz[$estado] as $tipo => $n) {
        if ($tipo === '(sin error_type)') {
            $sinError += $n;
        } else {
            $conError += $n;
        }
    }

    printf(
        "  %-12s con error_type: %-4d  ·  sin error_type: %-4d\n",
        $estado,
        $conError,
        $sinError
    );
}
