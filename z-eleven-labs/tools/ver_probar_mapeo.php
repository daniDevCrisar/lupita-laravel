<?php

/**
 * Lo que devuelve el modal «Probar» para una conversación real: lo que ya está
 * procesado (Campos) y lo que devuelve `ProcesarLlamadaDani::procesarLlamada()`.
 * Solo LEE (un GET a la API + la base).
 *
 *   php z-eleven-labs/tools/ver_probar_mapeo.php CONV_XXXX [columna...]
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\ElevenLabsController;
use Illuminate\Http\Request;

$id = trim($argv[1] ?? '');
$solo = array_slice($argv, 2);

if ($id === '') {
    fwrite(STDERR, "Falta el conversation_id\n");
    exit(1);
}

$respuesta = app(ElevenLabsController::class)->probarMapeo(Request::create('/eleven-labs/mapeo/probar', 'POST', [
    'conversation_id' => $id,
]));

$datos = json_decode((string) $respuesta->getContent(), true);

if (! ($datos['ok'] ?? false)) {
    printf("error: %s\n", json_encode($datos, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT));
    exit(1);
}

printf("%s · agente %s · inicio %s\n\n", $datos['conversation_id'], $datos['agente'], $datos['inicio_local']);
printf("%-30s %-40s %-40s\n", 'COLUMNA', 'CAMPOS (YA PROCESADO)', 'TU FUNCION (SE GUARDA)');

$llenas = 0;
$tocadas = 0;

foreach ($datos['filas'] as $fila) {
    if ($fila['fila'] !== '') {
        $llenas++;
    }

    if ($fila['campos'] !== $fila['fila']) {
        $tocadas++;
    }

    if ($solo !== [] && ! in_array($fila['campo'], $solo, true)) {
        continue;
    }

    $marca = $fila['campos'] === $fila['fila'] ? ' ' : '≠';

    printf(
        "%s %-29s %-40s %-40s\n",
        $marca,
        $fila['campo'],
        $fila['campos'] === '' ? '(vacio)' : mb_substr($fila['campos'], 0, 40),
        $fila['fila'] === '' ? '(vacio)' : mb_substr($fila['fila'], 0, 40)
    );
}

printf("\n%d columnas con valor · %d cambiadas por tu función\n", $llenas, $tocadas);
