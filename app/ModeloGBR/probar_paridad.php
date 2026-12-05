<?php
require __DIR__ . '/ModeloLogistica.php';

$m = new ModeloLogistica(__DIR__ . '/modelo_data.php');
$casos = json_decode(file_get_contents(__DIR__ . '/pruebas_paridad.json'), true);

$maxErr = 0.0;
foreach ($casos as $c) {
    foreach ($c['filas'] as $i => $fila) {
        $p = $m->predecir($c['banda'], $fila);
        $maxErr = max($maxErr, abs($p - $c['esperado'][$i]));
    }
}
echo "Error máximo absoluto: $maxErr\n";
echo $maxErr < 1e-6 ? "OK, paridad total\n" : "REVISAR: hay diferencias\n";
