<?php

/**
 * Muestra los turnos de una conversacion real (quien hablo y que dijo). Solo LEE.
 *
 *   php z-eleven-labs/tools/ver_turnos.php CONV_XXXX [max]
 */

require __DIR__.'/../../vendor/autoload.php';

$app = require __DIR__.'/../../bootstrap/app.php';
$app->make(\Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$id = $argv[1] ?? '';
$max = (int) ($argv[2] ?? 12);

if ($id === '') {
    fwrite(STDERR, "Falta el conversation_id\n");
    exit(1);
}

$detalle = $app->make(\App\ElevenLabs\ElevenLabsClient::class)->detalle($id);
$turnos = (array) ($detalle['transcript'] ?? []);

printf("%s · status=%s · has_user_audio=%s · turnos=%d\n\n", $id, (string) ($detalle['status'] ?? ''), var_export($detalle['has_user_audio'] ?? null, true), count($turnos));

foreach (array_slice($turnos, 0, $max) as $t) {
    printf("[%4ss] %-6s %s\n", (string) ($t['time_in_call_secs'] ?? '?'), (string) ($t['role'] ?? '?'), mb_substr((string) ($t['message'] ?? ''), 0, 110));
}
