<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `origen` y `destino` tambien van en MAYUSCULAS y sin tildes — SOLO CONFIGURACION.
 *
 * QUE PASABA
 * La regla del sistema es "todo en MAYUSCULAS y sin tildes" (2026-11-30) y la
 * aplican las transformaciones de texto, pero `origen` y `destino` estaban en
 * `ninguna`, asi que salian tal cual los manda la IA: `Malambo`,
 * `Cartagena De Indias`.
 *
 * El historico de VAPI, en cambio, tiene esos campos en mayusculas y sin tildes
 * (los 22 origenes y 60 destinos cargados, sin una sola tilde), asi que importar
 * en minusculas rompe la agrupacion por origen/destino de los reportes.
 *
 * `texto` ahora deja el valor en MAYUSCULAS y SIN TILDES, o sea que basta con
 * apuntar esas dos columnas a esa transformacion. Es configuracion: no toca
 * ninguna llamada ni lote ya procesado.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('elevenlabs_mapeos_campo')
            ->whereIn('campo_destino', ['origen', 'destino'])
            ->where('transformacion', 'ninguna')
            ->update(['transformacion' => 'texto', 'updated_at' => now()]);
    }

    public function down(): void
    {
        DB::table('elevenlabs_mapeos_campo')
            ->whereIn('campo_destino', ['origen', 'destino'])
            ->update(['transformacion' => 'ninguna', 'updated_at' => now()]);
    }
};
