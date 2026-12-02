<?php

namespace App\ElevenLabs;

use App\Database\DBColumns;
use App\Database\DBCore;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Prepara la llamada para `ProcesarLlamadaDani` y maneja el lote alrededor.
 *
 * Lo que hace (y nada más):
 *
 *   1. `camposParaLaLlamada()` resuelve la pestaña **Campos** de equivalencias
 *      (rutas del JSON, constantes y lo que calcula la app) → 51 columnas.
 *   2. `fila()` le pasa eso + el JSON a `ProcesarLlamadaDani::procesarLlamada()`
 *      y normaliza el resultado a las 51 columnas del contrato.
 *   3. `evaluar()` aplica las **políticas** (qué estados entran, vencidas, conductor,
 *      ya importada) para decidir si la llamada se manda a procesar.
 *   4. `insertar()`, `yaImportadas()`, `yaEnTemporal()` y `resumir()` son la
 *      fontanería del lote.
 *
 * NO decide motivos de fin ni banderas: eso es de `ProcesarLlamadaDani`.
 */
class TraductorElevenLabs
{
    /** Columnas que se muestran en la tabla de previsualizacion. */
    public const COLUMNAS_CLAVE = [
        'llamada_tipo',
        'ref',
        'origen',
        'destino',
        'telefono',
        'conductor',
        'fecha_prometida',
        'razon_finalizacion',
        'audio_duracion',
        'costo',
    ];

    /**
     * Motivos por los que una llamada NO se puede importar.
     * El texto es el que ve el usuario en la previsualizacion.
     */
    public const MOTIVOS = [
        'no_marcado_para_lote' => 'El asistente no está marcado para entrar al lote',
        'sin_tipo' => 'El asistente no tiene tipo de llamada asignado',
        'estado_no_final' => 'El estado de la llamada queda fuera de la política de importación',
        'sin_conductor' => 'Sin conductor: el pipeline descarta la llamada',
        'ya_importada' => 'Ya existe en llamadas (misma conversación)',
    ];

    public function __construct(
        private readonly ResolvedorMapeo $resolvedor,
        private readonly AgentesElevenLabs $agentes,
        private readonly OpcionesElevenLabs $opciones,
    ) {
    }

    /** Avisos que deja `fila()` para que `evaluar()` los reporte. */
    private array $notas = [];

    /**
     * Las 51 columnas de `tmp_lotes_det` con lo que resuelve la pestaña Campos.
     *
     * Es lo que recibe tu `procesarLlamada()` como `$llamadaConCampos`.
     *
     * @return array<string, string>
     */
    public function camposParaLaLlamada(array $detalle): array
    {
        $this->notas = [];
        $resuelto = $this->resolvedor->resolver($detalle);
        $campos = [];

        foreach (DBColumns::tmpLotesDet() as $columna) {
            $campos[$columna] = (string) ($resuelto[$columna]['valor'] ?? '');
        }

        // En inbound `carrier_name` viene vacío. Antes de dejar la llamada sin
        // conductor se busca en la base por teléfono; si aparece, se usa el nombre
        // real (el pipeline empareja por nombre). Si no aparece queda vacío y la
        // política `sin_conductor` lo dice: no se inventa un nombre.
        if (trim($campos['conductor']) === '') {
            $porTelefono = $this->conductorPorTelefono($campos['telefono']);

            if ($porTelefono !== null) {
                $campos['conductor'] = $porTelefono;
                $this->notas[] = 'Conductor resuelto por teléfono desde la base';
            }
        }

        return $campos;
    }

    /**
     * La fila final: lo que devuelve tu `procesarLlamada()`.
     *
     * Se normaliza a las 51 columnas (lo que no devuelvas queda '') para que el
     * insert no falle.
     *
     * @param  array<string, string>  $campos  lo que devolvió `camposParaLaLlamada()`
     * @return array<string, string>
     */
    public function filaDesdeCampos(array $detalle, array $campos): array
    {
        // Se resuelve aquí (y no en el constructor) para que el resto del módulo
        // —Campos, Políticas, la pantalla— siga funcionando mientras se edita la
        // clase de `procesarLlamada()`.
        $devuelta = app(ProcesarLlamadaDani::class)->procesarLlamada($detalle, $campos);
        $fila = [];

        foreach (DBColumns::tmpLotesDet() as $columna) {
            $fila[$columna] = (string) ($devuelta[$columna] ?? '');
        }

        return $fila;
    }

    /**
     * Atajo: campos + `procesarLlamada()`. Útil para probar una llamada suelta.
     *
     * En el flujo normal la app va por pasos (campos → políticas → procesar), porque
     * las políticas filtran ANTES de llamar a tu función.
     *
     * @return array<string, string>
     */
    public function fila(array $detalle): array
    {
        return $this->filaDesdeCampos($detalle, $this->camposParaLaLlamada($detalle));
    }

    /**
     * ¿La llamada lleva demasiado tiempo en un estado que no cierra?
     *
     * Es una **política** (pestaña Política): si el estado está en «Estados que pueden
     * quedar vencidos» y pasaron más de «Minutos para dar por vencida» desde
     * `metadata.start_time_unix_secs`, la llamada se puede importar igual.
     *
     * Ya NO dice qué motivo de fin ponerle: eso lo decide `ProcesarLlamadaDani`.
     *
     * @return array{estado: string, minutos: int, limite: int}|null
     */
    public function vencimiento(array $detalle, ?Carbon $ahora = null): ?array
    {
        $limite = $this->opciones->minutosParaVencer();

        if ($limite <= 0) {
            return null; // desactivado
        }

        $estado = trim((string) ($detalle['status'] ?? ''));

        if ($estado === '' || ! in_array($estado, $this->opciones->estadosQueVencen(), true)) {
            return null;
        }

        // Si el estado ya entra por la política normal, no hace falta: se importa igual.
        if ($this->opciones->estadoEsImportable($estado)) {
            return null;
        }

        $inicio = $detalle['metadata']['start_time_unix_secs'] ?? null;

        if (! is_numeric($inicio) || (int) $inicio <= 0) {
            return null; // sin hora de inicio no se puede medir
        }

        $minutos = (int) floor(((($ahora ?? Carbon::now())->timestamp) - (int) $inicio) / 60);

        if ($minutos <= $limite) {
            return null;
        }

        return ['estado' => $estado, 'minutos' => $minutos, 'limite' => $limite];
    }

    /**
     * Nombre del conductor que ya tiene ese teléfono en `tlf_conductores`.
     */
    public function conductorPorTelefono(string $telefono): ?string
    {
        $telefono = preg_replace('/[^0-9]/', '', $telefono) ?? '';

        if ($telefono === '') {
            return null;
        }

        $fila = DB::table('tlf_conductores as t')
            ->join('conductores as c', 'c.id', '=', 't.conductor_id')
            ->where('t.telefono', $telefono)
            ->orderByDesc('c.activo')
            ->orderBy('c.id')
            ->select('c.nombres')
            ->first();

        return $fila && trim((string) $fila->nombres) !== '' ? (string) $fila->nombres : null;
    }

    /**
     * Políticas: ¿esta llamada se manda a `procesarLlamada()`?
     *
     * Son las mismas que aplica el pipeline, dichas en voz alta:
     * `DBTmpLlamadas` descarta la llamada sin conductor y auto-clasifica cuando
     * `llamada_tipo` es 0. Mejor saberlo antes de crear el lote.
     *
     * @param  array<string, string>  $fila
     * @return array{incluye: bool, motivos: array<int, string>, avisos: array<int, string>}
     */
    public function evaluar(array $detalle, array $fila, bool $yaImportada = false): array
    {
        $motivos = [];
        $avisos = [];

        $agente = $this->agenteDe((string) ($detalle['agent_id'] ?? ''));

        if (! $agente) {
            $motivos[] = 'sin_tipo';
        } elseif (! $agente->incluir_en_lote) {
            $motivos[] = 'no_marcado_para_lote';
        }

        if (($fila['llamada_tipo'] ?? '') === '') {
            $motivos[] = 'sin_tipo';
        }

        $vencida = $this->vencimiento($detalle);

        if (! $this->opciones->estadoEsImportable($detalle['status'] ?? null) && $vencida === null) {
            $motivos[] = 'estado_no_final';
        }

        if ($vencida !== null) {
            $avisos[] = sprintf(
                'Vencida: la llamada está en «%s» desde hace %d min (límite %d) → entra igual al lote',
                $vencida['estado'],
                $vencida['minutos'],
                $vencida['limite']
            );
        }

        if (trim((string) ($fila['conductor'] ?? '')) === '') {
            $motivos[] = 'sin_conductor';
        }

        if ($yaImportada) {
            $motivos[] = 'ya_importada';
        }

        if (trim((string) ($fila['mensajes_conten'] ?? '')) === '') {
            $avisos[] = 'La llamada no tiene transcripción (se importaría sin mensajes)';
        }

        if (trim((string) ($fila['ref'] ?? '')) === '') {
            $avisos[] = 'Sin referencia de viaje';
        }

        if (trim((string) ($fila['fecha_prometida'] ?? '')) === '') {
            $avisos[] = 'Sin fecha prometida interpretable';
        }

        return [
            'incluye' => $motivos === [],
            'motivos' => array_values(array_unique($motivos)),
            'avisos' => array_values(array_unique(array_merge($this->notas, $avisos))),
        ];
    }

    /**
     * Inserta las filas en `tmp_lotes_det`.
     *
     * `vapi_id` es la PRIMARY KEY de esa tabla, así que `insertOrIgnore` deja fuera
     * las que ya estaban: reintentar una importación no duplica nada.
     *
     * @param  array<int, array<string, string>>  $filas
     * @return int  filas realmente insertadas
     */
    public function insertar(array $filas): int
    {
        if ($filas === []) {
            return 0;
        }

        $columnas = DBColumns::tmpLotesDet();

        $ordenadas = [];
        foreach ($filas as $fila) {
            $ordenada = [];
            foreach ($columnas as $columna) {
                $ordenada[] = (string) ($fila[$columna] ?? '');
            }
            $ordenadas[] = $ordenada;
        }

        return DBCore::insertBatch('tmp_lotes_det', $columnas, $ordenadas);
    }

    /**
     * Ids que ya están en `tmp_lotes_det` (de cualquier lote).
     *
     * @param  array<int, string>  $ids
     * @return array<string, true>
     */
    public function yaEnTemporal(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return DB::table('tmp_lotes_det')
            ->whereIn('vapi_id', $ids)
            ->pluck('vapi_id')
            ->mapWithKeys(fn ($id) => [$id => true])
            ->all();
    }

    /**
     * Ids de conversación que ya están en `llamadas`, por cualquiera de las dos
     * columnas (el id se escribe en `vapi_id` y en `el_id`).
     *
     * @param  array<int, string>  $ids
     * @return array<string, true>
     */
    public function yaImportadas(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        $filas = DB::table('llamadas')
            ->select('vapi_id', 'el_id')
            ->whereIn('vapi_id', $ids)
            ->orWhereIn('el_id', $ids)
            ->get();

        $encontradas = [];
        foreach ($filas as $fila) {
            if ($fila->vapi_id !== null) {
                $encontradas[$fila->vapi_id] = true;
            }
            if ($fila->el_id !== null) {
                $encontradas[$fila->el_id] = true;
            }
        }

        return $encontradas;
    }

    /**
     * Resumen de una previsualizacion.
     *
     * @param  array<int, array<string, mixed>>  $llamadas
     * @return array{total:int, incluidas:int, fuera:int, motivos: array<string,int>, avisos:int}
     */
    public function resumir(array $llamadas): array
    {
        $resumen = [
            'total' => count($llamadas),
            'incluidas' => 0,
            'fuera' => 0,
            'motivos' => [],
            'avisos' => 0,
        ];

        foreach ($llamadas as $llamada) {
            if ($llamada['incluye']) {
                $resumen['incluidas']++;

                continue;
            }

            $resumen['fuera']++;

            foreach ($llamada['motivos'] as $motivo) {
                $resumen['motivos'][$motivo] = ($resumen['motivos'][$motivo] ?? 0) + 1;
            }
        }

        foreach ($llamadas as $llamada) {
            $resumen['avisos'] += count($llamada['avisos']);
        }

        return $resumen;
    }

    private function agenteDe(string $agentId): ?object
    {
        if ($agentId === '') {
            return null;
        }

        return DB::table('elevenlabs_agentes')->where('agent_id', $agentId)->first();
    }
}
