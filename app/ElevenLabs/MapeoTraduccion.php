<?php

namespace App\ElevenLabs;

use App\Database\DBColumns;
use Illuminate\Support\Facades\DB;

/**
 * Repositorio de la pestaña **Campos** de equivalencias (ElevenLabs → tmp_lotes_det).
 *
 * Es lo único que se configura por base de datos:
 *
 *   columna destino  <-  ruta del JSON (varias candidatas), una constante,
 *                        o lo que calcula la app
 *
 * Las REGLAS ya no existen (2026-12-02). Lo que decidían (motivo de fin, banderas,
 * quién colgó, errores) lo decide `ProcesarLlamadaDani::procesarLlamada()`, que
 * recibe el JSON completo y las columnas ya resueltas aquí.
 */
class MapeoTraduccion
{
    public const TRANSFORMACIONES = [
        'ninguna' => 'Sin transformar',
        // Todas las de texto dejan el valor en MAYÚSCULAS y SIN TILDES, que es la
        // convención del sistema (ver App\ElevenLabs\Texto).
        'texto' => 'Texto (MAYÚSCULAS, sin tildes)',
        'numero' => 'Número',
        'telefono' => 'Teléfono (solo dígitos)',
        'segundos_a_ms' => 'Segundos → milisegundos',
        'mayusculas' => 'MAYÚSCULAS sin tildes',
        'minusculas' => 'minúsculas',
        'truncar_255' => 'Recortar a 255',
        'mayusculas_255' => 'MAYÚSCULAS sin tildes y recortar a 255',
        'json' => 'JSON compacto',
        'fecha_texto' => 'Fecha en texto natural → dd/mm/aaaa HH:mm',
        'veredicto_ia' => 'Veredicto de la IA (success → TRUE, resto → FALSE)',
        'booleano_0_1' => 'Booleano → 1 / 0',
        'texto_booleano' => 'Booleano → "true" / "false"',
        'alfanumerico' => 'Placa: solo letras y números, en MAYÚSCULAS',
    ];

    /** @return array<int, object> */
    public function campos(): array
    {
        return DB::table('elevenlabs_mapeos_campo')->orderBy('orden')->get()->all();
    }

    /**
     * YA NO SE USA (2026-12-02): existía para el desplegable de "valor destino" de
     * la pestaña Reglas. Al quitar las reglas nadie lo llama (el payload de `/mapeo`
     * todavía manda la clave `razones`, pero el JS ya no la lee). Se deja por si se
     * vuelve a necesitar; se puede borrar con su clave del payload.
     *
     * Nombres exactos de `razones_finalizacion`.
     *
     * El pipeline (`DBTmpLlamadas::obtener_id_razon`) compara EXACTO y sensible a
     * mayúsculas contra esa columna: si `procesarLlamada()` devuelve un nombre que no
     * está aquí, la llamada queda como DESCONOCIDA. Se ofrecen en la previsualización
     * para que se puedan verificar.
     *
     * @return array<int, object>
     */
    public function razones(): array
    {
        return DB::table('razones_finalizacion')
            ->select('id', 'name', 'nombre')
            ->orderBy('id')
            ->get()
            ->all();
    }

    /**
     * Guarda las filas de la pestaña "Campos".
     *
     * Nunca toca las de `tipo_origen = calculado`: son documentación del contrato, no
     * configuración. Un `campo_destino` que no exista en DBColumns se ignora, para que
     * un POST manipulado no meta columnas inventadas.
     *
     * @param  array<int, array<string, mixed>>  $filas
     * @return int  filas actualizadas
     */
    public function guardarCampos(array $filas): int
    {
        $validas = DBColumns::tmpLotesDet();
        $transformaciones = array_keys(self::TRANSFORMACIONES);
        $actualizadas = 0;

        DB::transaction(function () use ($filas, $validas, $transformaciones, &$actualizadas) {
            foreach ($filas as $fila) {
                $destino = (string) ($fila['campo_destino'] ?? '');
                if (! in_array($destino, $validas, true)) {
                    continue;
                }

                $actual = DB::table('elevenlabs_mapeos_campo')->where('campo_destino', $destino)->first();
                if (! $actual || $actual->tipo_origen === 'calculado') {
                    continue;
                }

                $transformacion = (string) ($fila['transformacion'] ?? 'ninguna');
                if (! in_array($transformacion, $transformaciones, true)) {
                    $transformacion = 'ninguna';
                }

                $actualizadas += DB::table('elevenlabs_mapeos_campo')
                    ->where('campo_destino', $destino)
                    ->update([
                        // Varias rutas candidatas, una por linea (ResolvedorMapeo::candidatas)
                        'ruta_origen' => $this->limpiar($fila['ruta_origen'] ?? null, 2000),
                        'valor_constante' => $this->limpiar($fila['valor_constante'] ?? null, 255),
                        'transformacion' => $transformacion,
                        'valor_por_defecto' => $this->limpiar($fila['valor_por_defecto'] ?? null, 255),
                        'activo' => ! empty($fila['activo']),
                        'updated_at' => now(),
                    ]);
            }
        });

        return $actualizadas;
    }

    private function limpiar(mixed $valor, int $max): ?string
    {
        if ($valor === null) {
            return null;
        }

        $texto = trim((string) $valor);

        return $texto === '' ? null : mb_substr($texto, 0, $max);
    }
}
