<?php

/**
 * Comprueba el lado de la app del flujo nuevo, SIN llamar a `procesarLlamada()`:
 * campos (lo ya procesado) y políticas (si la llamada se manda a procesar).
 * Solo LEE (un GET a la API + la base).
 *
 *   php z-eleven-labs/tools/ver_campos_y_politicas.php CONV_XXXX
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\ElevenLabs\TraductorElevenLabs;

$id = trim($argv[1] ?? '');

if ($id === '') {
    fwrite(STDERR, "Falta el conversation_id\n");
    exit(1);
}

$detalle = $app->make(\App\ElevenLabs\ElevenLabsClient::class)->detalle($id);
$traductor = $app->make(TraductorElevenLabs::class);

$campos = $traductor->camposParaLaLlamada($detalle);
$evaluacion = $traductor->evaluar($detalle, $campos);

printf("%s · status %s · agente %s\n\n", $id, (string) ($detalle['status'] ?? ''), (string) ($detalle['agent_name'] ?? ''));

$llenas = 0;
foreach ($campos as $columna => $valor) {
    if ($valor !== '') {
        $llenas++;
    }
}

printf("columnas: %d · con valor: %d · vacías: %d\n\n", count($campos), $llenas, count($campos) - $llenas);

foreach ($campos as $columna => $valor) {
    if ($valor === '') {
        continue;
    }

    printf("  %-30s %s\n", $columna, mb_substr($valor, 0, 70));
}

printf("\npolíticas: %s\n", $evaluacion['incluye'] ? 'ENTRA al lote' : 'FUERA');
printf("  motivos: %s\n", $evaluacion['motivos'] === [] ? '(ninguno)' : implode(' · ', $evaluacion['motivos']));
printf("  avisos : %s\n", $evaluacion['avisos'] === [] ? '(ninguno)' : implode(' · ', $evaluacion['avisos']));

$vacias = array_keys(array_filter($campos, static fn ($v) => $v === ''));
printf("\nlas llena tu función (%d): %s\n", count($vacias), implode(', ', $vacias));
