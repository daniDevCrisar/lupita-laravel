<?php

namespace App\Prediccion;

use App\Database\DBPrediccion;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Puente entre las referencias de la base y el modelo GradientBoosting
 * entrenado que vive en `app/ModeloGBR`.
 *
 * Replica el criterio con el que se evaluó el modelo durante el entrenamiento
 * (script Python):
 *  - se ordenan las refs por placa y `presenta_para_carga`;
 *  - cada ref se compara contra la ref inmediatamente anterior de la misma
 *    placa (el "viaje previo");
 *  - del viaje previo se toma el primer hito disponible en el orden de etapas
 *    fin_descargue, inicio_descargue, qr_llegada_destino, inicio_ruta,
 *    fin_de_carga, inicio_de_carga, presenta_para_carga;
 *  - las features categóricas del viaje previo son su trt, conductor y placa;
 *  - la planta y sus métricas salen de la ruta de la ref actual;
 *  - la banda se elige por el horizonte real (presenta actual - hito ancla);
 *  - se calculan seis escenarios (perfecta, rápido, normal, consenso,
 *    base_ajustada y tardado) con los cuantiles p10/p25/p50/p85;
 *  - el KPI descarta los errores absolutos mayores a 7 días.
 */
class ModeloGbr
{
    public const BANDAS = ['0_24h', '24_72h', '72h_mas'];

    public const ETIQUETAS_BANDA = [
        '0_24h' => '0 a 24 h',
        '24_72h' => '24 a 72 h',
        '72h_mas' => '72 h o mas',
    ];

    public const ESCENARIOS = ['perfecta', 'rapido', 'normal', 'consenso', 'base_ajustada', 'tardado'];

    public const ETIQUETAS_ESCENARIO = [
        'perfecta' => 'Perfecta (p10)',
        'rapido' => 'Rapido (p25)',
        'normal' => 'Normal (p50)',
        'consenso' => 'Consenso',
        'base_ajustada' => 'Base ajustada',
        'tardado' => 'Tardado (p85)',
    ];

    /** Columnas numericas de planta que trae el modelo entrenado. */
    public const FEATURES_PLANTA = [
        'planta_prom_fuera_carga_min',
        'planta_prom_dentro_carga_min',
        'planta_prom_espera_min',
        'planta_p82_fuera_min',
        'planta_p82_dentro_min',
        'planta_tope_fuera_min',
        'planta_tope_dentro_min',
    ];

    /** Orden de prioridad con el que el entrenamiento detecta el hito del ancla. */
    private const ETAPAS_ANCLA = [
        'fin_descargue',
        'inicio_descargue',
        'qr_llegada_destino',
        'inicio_ruta',
        'fin_de_carga',
        'inicio_de_carga',
        'presenta_para_carga',
    ];

    /** El KPI del entrenamiento descarta errores absolutos mayores a 7 dias. */
    private const TOPE_KPI_MIN = 10080;

    private static $modelo = null;

    private static function modelo(): \ModeloLogistica
    {
        if (self::$modelo === null) {
            require_once app_path('ModeloGBR/ModeloLogistica.php');
            self::$modelo = new \ModeloLogistica(app_path('ModeloGBR/modelo_data.php'));
        }

        return self::$modelo;
    }

    /**
     * Predicción de un par ancla -> ref. Devuelve el escenario pedido (por
     * defecto normal = p50) y ademas todos los escenarios calculados.
     */
    public static function predecir(
        string $refAncla,
        string $refObjetivo,
        ?string $banda = null,
        ?string $escenario = 'normal'
    ): stdClass {
        $salida = self::salidaVacia($escenario);

        $refAncla = strtoupper(trim($refAncla));
        $refObjetivo = strtoupper(trim($refObjetivo));

        if ($refAncla === '') {
            $salida->error = 'Elegi la referencia ancla.';

            return $salida;
        }
        if ($refObjetivo === '') {
            $salida->error = 'Elegi la referencia a predecir.';

            return $salida;
        }

        $ancla = DBPrediccion::ref($refAncla);
        if ($ancla === null) {
            $salida->error = 'La referencia ancla ' . $refAncla . ' no existe en la base.';

            return $salida;
        }

        $objetivo = DBPrediccion::ref($refObjetivo);
        if ($objetivo === null) {
            $salida->error = 'La referencia a predecir ' . $refObjetivo . ' no existe en la base.';

            return $salida;
        }

        $resultado = self::predecirEscenarios($ancla, $objetivo, $banda);
        if (!$resultado->ok) {
            $salida->error = $resultado->error;

            return $salida;
        }

        $escenario = self::escenarioValido($escenario) ?? 'normal';
        $item = $resultado->escenarios[$escenario] ?? null;
        if ($item === null) {
            $salida->error = 'No se pudo calcular el escenario ' . $escenario . '.';

            return $salida;
        }

        $salida->ok = true;
        $salida->ancla = $resultado->ancla;
        $salida->objetivo = $resultado->objetivo;
        $salida->hito = $resultado->hito;
        $salida->evento = $resultado->evento;
        $salida->edad_min = (int) round(
            (Carbon::now()->getTimestamp() - $resultado->evento->getTimestamp()) / 60
        );
        $salida->banda = $resultado->banda;
        $salida->banda_auto = $resultado->banda_auto;
        $salida->escenario = $escenario;
        $salida->ruta = $resultado->ruta;
        $salida->ruta_elegida = $resultado->ruta_elegida;
        $salida->candidatos = $resultado->candidatos;
        $salida->planta_clave = $resultado->planta_clave;
        $salida->fecha_objetivo_referencia = $resultado->fecha_objetivo_referencia;
        $salida->features = $resultado->features;
        $salida->escenarios = $resultado->escenarios;
        $salida->minutos = $item->minutos;
        $salida->presenta = $item->presenta;
        $salida->real = $resultado->real;
        $salida->error_min = $item->error_min;

        return $salida;
    }

    /**
     * Aplica el uso del modelo del entrenamiento a un par de filas ya cargadas:
     * hito ancla por prioridad, features del viaje previo, ruta candidata y los
     * seis escenarios.
     */
    public static function predecirEscenarios(
        stdClass $ancla,
        stdClass $objetivo,
        ?string $bandaForzada = null
    ): stdClass {
        $salida = (object) [
            'ok' => false,
            'error' => null,
            'ancla' => $ancla,
            'objetivo' => $objetivo,
            'hito' => null,
            'evento' => null,
            'horizonte_min' => null,
            'banda' => null,
            'banda_auto' => null,
            'banda_forzada' => self::bandaValida($bandaForzada),
            'ruta' => null,
            'ruta_elegida' => null,
            'candidatos' => [],
            'planta_clave' => null,
            'fecha_objetivo_referencia' => null,
            'features' => [],
            'escenarios' => [],
            'real' => null,
        ];

        $hito = self::eventoAncla($ancla);
        $evento = $hito !== null ? self::fecha($ancla->{$hito} ?? null) : null;
        if ($hito === null || $evento === null) {
            $salida->error = 'La referencia ancla no tiene ningun hito con fecha: no se puede usar como ancla.';

            return $salida;
        }

        $real = self::fecha($objetivo->presenta_para_carga ?? null);
        $fechaObjetivo = $real
            ?? self::fecha($objetivo->compromiso_carga ?? null)
            ?? self::fecha($objetivo->fecha_despachador ?? null)
            ?? Carbon::now();

        $horizonte = ($fechaObjetivo->getTimestamp() - $evento->getTimestamp()) / 60;
        $bandaAuto = self::clasificarBanda($horizonte);
        $banda = self::bandaValida($bandaForzada) ?? $bandaAuto;

        try {
            $modelo = self::modelo();
        } catch (\Throwable $e) {
            $salida->error = 'No se pudo cargar el modelo entrenado: ' . $e->getMessage();

            return $salida;
        }

        $rutaPrev = self::textoCat($ancla->ruta_id ?? null, 'SIN_RUTA');
        $rutaCurr = self::textoCat($objetivo->ruta_id ?? null, 'SIN_RUTA');
        $candidatos = self::rutasCandidatas($rutaPrev, $rutaCurr);
        $plantaClave = self::plantaClave($rutaCurr) ?? 'SIN_PLANTA';

        $rutaElegida = null;
        foreach ($candidatos as $candidato) {
            if ($modelo->tieneRuta($banda, $candidato)) {
                $rutaElegida = $candidato;
                break;
            }
        }

        $features = self::features($modelo, $ancla, $hito, $evento, $rutaCurr, $plantaClave);

        try {
            $cuantiles = $modelo->predecirCuantiles(
                $banda,
                $features,
                $rutaElegida,
                ['perfecto', 'rapido', 'normal', 'tardado']
            );
        } catch (\Throwable $e) {
            $salida->error = 'El modelo no pudo predecir: ' . $e->getMessage();

            return $salida;
        }

        $v10 = (float) ($cuantiles['perfecto'] ?? 0.0);
        $v25 = (float) ($cuantiles['rapido'] ?? 0.0);
        $v50 = (float) ($cuantiles['normal'] ?? 0.0);
        $v85 = (float) ($cuantiles['tardado'] ?? 0.0);

        [$rapido, $normal, $tardado] = self::ordenar([$v25, $v50, $v85]);

        $stats = $modelo->estadisticas($banda, $rutaElegida);
        $perfecta = min($v10, $rapido);
        $baseAjustada = $normal + ((float) ($stats['mean'] ?? 0.0) - (float) ($stats['p50'] ?? 0.0));
        $consenso = ($rapido + $normal + $baseAjustada) / 3.0;

        $minutos = [
            'perfecta' => $perfecta,
            'rapido' => $rapido,
            'normal' => $normal,
            'consenso' => $consenso,
            'base_ajustada' => $baseAjustada,
            'tardado' => $tardado,
        ];

        $escenarios = [];
        foreach ($minutos as $clave => $min) {
            $min = round((float) $min, 2);
            $presenta = $evento->copy()->addSeconds((int) round($min * 60));
            $error = $real !== null
                ? (float) (($presenta->getTimestamp() - $real->getTimestamp()) / 60)
                : null;

            $escenarios[$clave] = (object) [
                'minutos' => $min,
                'presenta' => $presenta,
                'error_min' => $error,
            ];
        }

        $salida->ok = true;
        $salida->hito = $hito;
        $salida->evento = $evento;
        $salida->horizonte_min = (int) round($horizonte);
        $salida->banda = $banda;
        $salida->banda_auto = $bandaAuto;
        $salida->ruta = $rutaCurr;
        $salida->ruta_elegida = $rutaElegida;
        $salida->candidatos = $candidatos;
        $salida->planta_clave = $plantaClave;
        $salida->fecha_objetivo_referencia = $fechaObjetivo;
        $salida->features = $features;
        $salida->escenarios = $escenarios;
        $salida->real = $real;

        return $salida;
    }

    /**
     * Aciertos con el mismo criterio del entrenamiento: pares consecutivos por
     * placa, features del viaje previo y KPI por banda/escenario.
     *
     * Filtros: desde, hasta, placa, limite, banda (auto o forzada), escenario y
     * solo_validos (oculta filas fuera del KPI del escenario elegido).
     */
    public static function backtest(array $filtros = []): stdClass
    {
        $desde = self::fecha($filtros['desde'] ?? null);
        $desde = $desde !== null ? $desde->copy()->startOfDay() : null;
        $hasta = self::fecha($filtros['hasta'] ?? null);
        $hasta = $hasta !== null ? $hasta->copy()->endOfDay() : null;
        if ($desde !== null && $hasta !== null && $hasta->lessThan($desde)) {
            [$desde, $hasta] = [$hasta->copy()->startOfDay(), $desde->copy()->endOfDay()];
        }

        $placaFiltro = strtoupper(trim((string) ($filtros['placa'] ?? '')));
        $pedido = (int) ($filtros['limite'] ?? 40);
        $limite = $pedido <= 0 ? 2000 : max(1, min(2000, $pedido));
        $bandaForzada = self::bandaValida($filtros['banda'] ?? null);
        $escenario = self::escenarioValido($filtros['escenario'] ?? null) ?? 'normal';
        $soloValidos = !empty($filtros['solo_validos']);

        $pares = [];
        $sinAncla = 0;
        $horizonteNegativo = 0;

        foreach (self::gruposPorPlaca() as $placa => $grupo) {
            if ($placaFiltro !== '' && $placa !== $placaFiltro) {
                continue;
            }
            if (count($grupo) < 2) {
                continue;
            }

            for ($i = 1; $i < count($grupo); $i++) {
                $prev = $grupo[$i - 1];
                $curr = $grupo[$i];

                $real = self::fecha($curr->presenta_para_carga ?? null);
                if ($real === null) {
                    continue;
                }
                if ($desde !== null && $real->lessThan($desde)) {
                    continue;
                }
                if ($hasta !== null && $real->greaterThan($hasta)) {
                    continue;
                }

                $hito = self::eventoAncla($prev);
                $evento = $hito !== null ? self::fecha($prev->{$hito} ?? null) : null;
                if ($hito === null || $evento === null) {
                    $sinAncla++;
                    continue;
                }

                $horizonte = ($real->getTimestamp() - $evento->getTimestamp()) / 60;
                if ($horizonte < 0) {
                    $horizonteNegativo++;
                    continue;
                }

                $pares[] = (object) [
                    'prev' => $prev,
                    'curr' => $curr,
                    'placa' => $placa,
                    'real' => $real,
                    'evento' => $evento,
                    'hito' => $hito,
                    'horizonte' => $horizonte,
                    'banda_auto' => self::clasificarBanda($horizonte),
                ];
            }
        }

        usort($pares, static function (stdClass $a, stdClass $b): int {
            $cmp = $b->real->getTimestamp() <=> $a->real->getTimestamp();
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp((string) ($b->curr->ref ?? ''), (string) ($a->curr->ref ?? ''));
        });

        $totalCandidatos = count($pares);
        $pares = array_slice($pares, 0, $limite);

        $filas = [];
        $errores = [];
        $bandas = [];
        $fallos = 0;

        foreach ($pares as $par) {
            $resultado = self::predecirEscenarios($par->prev, $par->curr, $bandaForzada);
            if (!$resultado->ok) {
                $fallos++;
                continue;
            }

            $banda = $resultado->banda;
            $bandas[$banda] = true;
            $errores[$banda] ??= array_fill_keys(self::ESCENARIOS, []);

            foreach (self::ESCENARIOS as $clave) {
                $error = $resultado->escenarios[$clave]->error_min ?? null;
                if ($error !== null) {
                    $errores[$banda][$clave][] = $error;
                }
            }

            $filas[] = (object) [
                'ref' => (string) ($par->curr->ref ?? ''),
                'placa' => $par->placa,
                'conductor' => $par->prev->conductor_id ?? null,
                'trt' => $par->prev->trt_id ?? null,
                'ancla_ref' => (string) ($par->prev->ref ?? ''),
                'ancla' => $resultado->evento,
                'hito' => $resultado->hito,
                'ruta' => $resultado->ruta,
                'ruta_elegida' => $resultado->ruta_elegida,
                'planta' => $resultado->planta_clave,
                'banda' => $banda,
                'banda_auto' => $resultado->banda_auto,
                'horizonte_min' => (int) round($par->horizonte),
                'real' => $par->real,
                'escenarios' => $resultado->escenarios,
                'features' => $resultado->features,
            ];
        }

        $kpis = [];
        foreach ($errores as $banda => $porEscenario) {
            foreach ($porEscenario as $clave => $lista) {
                $kpis[$banda][$clave] = self::kpi($lista);
            }
        }

        $fueraKpi = 0;
        foreach ($filas as $fila) {
            $error = $fila->escenarios[$escenario]->error_min ?? null;
            if ($error !== null && abs($error) > self::TOPE_KPI_MIN) {
                $fueraKpi++;
            }
        }

        $filasTabla = $filas;
        if ($soloValidos) {
            $filasTabla = array_values(array_filter($filas, static function (stdClass $fila) use ($escenario) {
                $error = $fila->escenarios[$escenario]->error_min ?? null;

                return $error !== null && abs($error) <= self::TOPE_KPI_MIN;
            }));
        }

        return (object) [
            'filas' => $filasTabla,
            'todas_filas' => $filas,
            'kpis' => $kpis,
            'bandas' => array_keys($bandas),
            'banda_forzada' => $bandaForzada,
            'escenario' => $escenario,
            'desde' => $desde,
            'hasta' => $hasta,
            'limite' => $limite,
            'limite_pedido' => $pedido,
            'total_candidatos' => $totalCandidatos,
            'evaluadas' => count($filas),
            'sin_ancla' => $sinAncla,
            'horizonte_negativo' => $horizonteNegativo,
            'fallos' => $fallos,
            'fuera_kpi' => $fueraKpi,
            'tope_kpi_min' => self::TOPE_KPI_MIN,
        ];
    }

    /** Ref historica (solo las que ya presentaron) agrupada por placa normalizada. */
    private static function gruposPorPlaca(): array
    {
        $filas = DB::select(
            "SELECT r.ref, r.trt_id, r.conductor_id, r.ruta_id, r.placa,
                    r.fin_descargue, r.inicio_descargue, r.qr_llegada_destino, r.inicio_ruta,
                    r.fin_de_carga, r.inicio_de_carga, r.presenta_para_carga,
                    r.compromiso_carga, r.fecha_despachador
             FROM referencias r
             WHERE r.presenta_para_carga IS NOT NULL
               AND CAST(r.presenta_para_carga AS CHAR) NOT LIKE '0000-00-00%'
             ORDER BY UPPER(r.placa) ASC, r.presenta_para_carga ASC, r.ref ASC"
        );

        $grupos = [];
        foreach ($filas as $fila) {
            $placa = strtoupper(trim((string) ($fila->placa ?? '')));
            if ($placa === '') {
                continue;
            }
            $grupos[$placa][] = $fila;
        }

        return $grupos;
    }

    /** Primer hito no vacio en el orden de prioridad del entrenamiento. */
    private static function eventoAncla($fila): ?string
    {
        foreach (self::ETAPAS_ANCLA as $etapa) {
            $valor = is_object($fila) ? ($fila->{$etapa} ?? null) : ($fila[$etapa] ?? null);
            if ($valor === null || $valor === '') {
                continue;
            }
            if (self::fecha($valor) !== null) {
                return $etapa;
            }
        }

        return null;
    }

    /** Features con las mismas reglas del script de entrenamiento. */
    private static function features(
        \ModeloLogistica $modelo,
        stdClass $ancla,
        string $hito,
        Carbon $evento,
        string $rutaCurr,
        string $plantaClave
    ): array {
        $features = [
            'trt_id' => self::idCategorico($ancla->trt_id ?? null),
            'conductor_id' => self::idCategorico($ancla->conductor_id ?? null),
            'placa' => self::placa($ancla->placa ?? null),
            'etapa_base' => $hito,
            'planta_clave' => $plantaClave,
            'hora_evento' => (int) $evento->format('G'),
            'dia_semana_evento' => (int) $evento->format('N') - 1,
        ];

        $plantaFeatures = $modelo->featuresPlanta($rutaCurr);
        foreach (self::FEATURES_PLANTA as $clave) {
            $valor = $plantaFeatures[$clave] ?? null;
            if (is_float($valor) && is_nan($valor)) {
                $valor = null;
            }
            $features[$clave] = $valor;
        }

        return $features;
    }

    /** Rutas candidatas en el orden del entrenamiento. */
    private static function rutasCandidatas(string $rutaPrev, string $rutaCurr): array
    {
        [$_, $destinoPrev] = self::extraerOrigenDestino($rutaPrev);
        [$origenNext, $_] = self::extraerOrigenDestino($rutaCurr);

        $dir = null;
        $inv = null;
        if ($destinoPrev !== null && $origenNext !== null && $destinoPrev !== $origenNext) {
            $dir = 'RUT_' . $destinoPrev . '-' . $origenNext;
            $inv = 'RUT_' . $origenNext . '-' . $destinoPrev;
        }

        $salida = [];
        foreach ([$rutaCurr, $dir, $inv, $rutaPrev] as $candidato) {
            if ($candidato !== null && trim((string) $candidato) !== '') {
                $salida[] = (string) $candidato;
            }
        }

        return $salida;
    }

    /** (origen, destino) en mayusculas, sin el prefijo RUT_. */
    private static function extraerOrigenDestino(string $ruta): array
    {
        $limpia = strtoupper(trim($ruta));
        if (str_starts_with($limpia, 'RUT_')) {
            $limpia = substr($limpia, 4);
        }
        if (!str_contains($limpia, '-')) {
            return [null, null];
        }

        [$origen, $destino] = explode('-', $limpia, 2);
        $origen = trim($origen);
        $destino = trim($destino);

        return [$origen !== '' ? $origen : null, $destino !== '' ? $destino : null];
    }

    /** Clave de planta (origen de la ruta) tal como se guardo en el modelo. */
    public static function plantaClave(?string $ruta): ?string
    {
        $ruta = trim((string) $ruta);
        if ($ruta === '') {
            return null;
        }

        self::modelo(); // deja cargada la clase con normalizarClave()

        [$origen] = self::extraerOrigenDestino($ruta);
        $clave = \ModeloLogistica::normalizarClave($origen ?? $ruta);

        return $clave !== '' ? $clave : null;
    }

    /** Banda por horizonte con los cortes exactos del entrenamiento. */
    private static function clasificarBanda(float $horizonte): string
    {
        $abs = abs($horizonte);
        if ($abs <= 1440.0) {
            return '0_24h';
        }
        if ($abs <= 4320.0) {
            return '24_72h';
        }

        return '72h_mas';
    }

    /** Compatibilidad: banda a partir de dos fechas. */
    public static function bandaPara(Carbon $evento, Carbon $objetivo): string
    {
        return self::clasificarBanda(($objetivo->getTimestamp() - $evento->getTimestamp()) / 60);
    }

    /** KPI del entrenamiento sobre una lista de errores firmados. */
    private static function kpi(array $errores): stdClass
    {
        $n = count($errores);
        $salida = (object) [
            'n' => $n,
            'n_validos' => 0,
            'mae_min' => null,
            'mediana_abs_min' => null,
            'sesgo_min' => null,
            'p90_abs_min' => null,
            'peor_abs_min' => null,
            'pct_30' => null,
            'pct_60' => null,
            'pct_120' => null,
            'pct_180' => null,
            'pct_360' => null,
            'pct_720' => null,
        ];

        if ($n === 0) {
            return $salida;
        }

        $validos = [];
        foreach ($errores as $error) {
            if (abs($error) <= self::TOPE_KPI_MIN) {
                $validos[] = (float) $error;
            }
        }

        $salida->sesgo_min = round(array_sum($errores) / $n, 2);
        if ($validos === []) {
            return $salida;
        }

        $absolutos = array_map('abs', $validos);
        $m = count($absolutos);
        $salida->n_validos = $m;
        $salida->mae_min = round(array_sum($absolutos) / $m, 2);
        $salida->mediana_abs_min = round((float) Estadistica::mediana($absolutos), 2);
        $salida->p90_abs_min = round((float) Estadistica::cuantil($absolutos, 0.90), 2);
        $salida->peor_abs_min = round(max($absolutos), 2);

        foreach ([30, 60, 120, 180, 360, 720] as $tolerancia) {
            $cumplen = 0;
            foreach ($absolutos as $valor) {
                if ($valor <= $tolerancia) {
                    $cumplen++;
                }
            }
            $salida->{'pct_' . $tolerancia} = round(100 * $cumplen / $m, 2);
        }

        return $salida;
    }

    /** Estructura de salida del modo de un solo par. */
    private static function salidaVacia(?string $escenario): stdClass
    {
        return (object) [
            'ok' => false,
            'error' => null,
            'ancla' => null,
            'objetivo' => null,
            'hito' => null,
            'evento' => null,
            'edad_min' => null,
            'banda' => null,
            'banda_auto' => null,
            'escenario' => $escenario,
            'ruta' => null,
            'ruta_elegida' => null,
            'candidatos' => [],
            'planta_clave' => null,
            'fecha_objetivo_referencia' => null,
            'features' => [],
            'escenarios' => [],
            'minutos' => null,
            'presenta' => null,
            'real' => null,
            'error_min' => null,
        ];
    }

    private static function bandaValida(?string $banda): ?string
    {
        return $banda !== null && in_array($banda, self::BANDAS, true) ? $banda : null;
    }

    private static function escenarioValido(?string $escenario): ?string
    {
        return $escenario !== null && in_array($escenario, self::ESCENARIOS, true) ? $escenario : null;
    }

    /** Ordena tres valores de menor a mayor. */
    private static function ordenar(array $valores): array
    {
        sort($valores, SORT_NUMERIC);

        return $valores;
    }

    /** Equivalente a limpiar_cat() del script de entrenamiento. */
    private static function textoCat($valor, string $fallback): string
    {
        if ($valor === null) {
            return $fallback;
        }

        $texto = trim((string) $valor);
        if (in_array($texto, ['', 'None', 'nan', 'NaN', '<NA>'], true)) {
            return $fallback;
        }

        return $texto;
    }

    /** ID categorico con el formato del entrenamiento (`326` -> `326.0`). */
    private static function idCategorico($valor): ?string
    {
        if ($valor === null || $valor === '') {
            return null;
        }
        if (is_numeric($valor)) {
            return number_format((float) $valor, 1, '.', '');
        }

        $texto = mb_strtoupper(trim((string) $valor), 'UTF-8');

        return $texto !== '' ? $texto : null;
    }

    private static function placa($valor): ?string
    {
        $texto = mb_strtoupper(trim((string) $valor), 'UTF-8');

        return $texto !== '' ? $texto : null;
    }

    private static function fecha($valor): ?Carbon
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        $texto = trim((string) $valor);
        if ($texto === '' || str_starts_with($texto, '0000')) {
            return null;
        }

        try {
            return Carbon::parse($texto);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
