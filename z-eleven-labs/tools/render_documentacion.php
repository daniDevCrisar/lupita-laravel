<?php

/**
 * Renderiza la vista `elevenlabs.documentacion` a HTML plano, autenticando como admin.
 *
 * Es el paso 1 de las comprobaciones de la documentación: el HTML compilado por
 * Blade se guarda en `_render_documentacion.html` y el verificador en Node
 * (`verificar_render_modal.mjs`) comprueba que las tablas salen del código.
 *
 *   php z-eleven-labs/tools/render_documentacion.php [archivo.md]
 *   node z-eleven-labs/tools/verificar_render_modal.mjs
 */

require __DIR__ . '/../../vendor/autoload.php';

$app = require_once __DIR__ . '/../../bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Http\Controllers\ElevenLabsController;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

$admin = User::whereHas('roles', fn ($q) => $q->where('name', 'admin'))->first()
    ?: User::first();

if (! $admin) {
    fwrite(STDERR, "No hay usuarios en la base para autenticar.\n");
    exit(1);
}

Auth::login($admin);

$archivo = (string) ($argv[1] ?? '');

$query = $archivo !== '' ? ['doc' => $archivo] : [];

$controller = app(ElevenLabsController::class);
$html = $controller->documentacion(Request::create('/eleven-labs/documentacion', 'GET', $query))->render();

$destino = __DIR__ . '/_render_documentacion.html';
file_put_contents($destino, $html);

fwrite(STDOUT, 'HTML renderizado: ' . strlen($html) . ' bytes -> ' . $destino . PHP_EOL);
fwrite(STDOUT, 'Documento: ' . ($archivo !== '' ? $archivo : '(el primero)') . PHP_EOL);
