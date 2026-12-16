<?php

namespace App\Prediccion;

use App\Database\DBPrediccion;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use stdClass;

class ModeloGbr
{
    // 1. NUEVAS BANDAS
    public const BANDAS = ['0_12h', '12_24h', '24_48h', '48h_mas'];

    public const ETIQUETAS_BANDA = [
        '0_12h' => '0 a 12 h',
        '12_24h' => '12 a 24 h',
        '24_48h' => '24 a 48 h',
        '48h_mas' => '48 h o más',
    ];

    // 2. ELIMINAMOS LOS ESCENARIOS
    // (El modelo nuevo no tiene escenarios múltiples)

    public const FEATURES_PLANTA = [
        'planta_prom_fuera_carga_min',
        'planta_prom_dentro_carga_min',
        'planta_prom_espera_min',
        'planta_p82_fuera_min',
        'planta_p82_dentro_min',
        'planta_tope_fuera_min',
        'planta_tope_dentro_min',
    ];

    private const ETAPAS_ANCLA = [
        'fin_descargue', 'inicio_descargue', 'qr_llegada_destino',
        'inicio_ruta', 'fin_de_carga', 'inicio_de_carga', 'presenta_para_carga',
    ];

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

    public static function predecir(
        string $refAncla,
        string $refObjetivo,
        ?string $banda = null,
        bool $soloRutaCompilada = false
    ): stdClass {
        $salida = self::salidaVacia();

        $refAncla = strtoupper(trim($refAncla));
        $refObjetivo = strtoupper(trim($refObjetivo));

        if ($refAncla === '') { $salida->error = 'Elegí la referencia ancla.'; return $salida; }
        if ($refObjetivo === '') { $salida->error = 'Elegí la referencia a predecir.'; return $salida; }

        $ancla = DBPrediccion::ref($refAncla);
        if ($ancla === null) { $salida->error = "La referencia ancla {$refAncla} no existe."; return $salida; }

        $objetivo = DBPrediccion::ref($refObjetivo);
        if ($objetivo === null) { $salida->error = "La referencia a predecir {$refObjetivo} no existe."; return $salida; }

        $resultado = self::predecirEscenarios($ancla, $objetivo, $banda, $soloRutaCompilada);
        if (!$resultado->ok) { $salida->error = $resultado->error; return $salida; }

        $salida->ok = true;
        $salida->ancla = $resultado->ancla;
        $salida->objetivo = $resultado->objetivo;
        $salida->hito = $resultado->hito;
        $salida->evento = $resultado->evento;
        $salida->edad_min = (int) round((Carbon::now()->getTimestamp() - $resultado->evento->getTimestamp()) / 60);
        $salida->banda = $resultado->banda;
        $salida->banda_auto = $resultado->banda_auto;
        $salida->ruta = $resultado->ruta;
        $salida->ruta_objetivo = $resultado->ruta_objetivo;
        $salida->ruta_elegida = $resultado->ruta_elegida;
        $salida->candidatos = $resultado->candidatos;
        $salida->planta_clave = $resultado->planta_clave;
        $salida->fecha_objetivo_referencia = $resultado->fecha_objetivo_referencia;
        $salida->features = $resultado->features;

        // 3. ASIGNACIÓN PLANA DE LA PREDICCIÓN
        $salida->minutos = $resultado->minutos;
        $salida->presenta = $resultado->presenta;
        $salida->real = $resultado->real;

        // Calcular el error si hay fecha real
        if ($resultado->real !== null && $resultado->presenta !== null) {
            $salida->error_min = ($resultado->presenta->getTimestamp() - $resultado->real->getTimestamp()) / 60;
        }

        return $salida;
    }

    public static function predecirEscenarios(
        stdClass $ancla,
        stdClass $objetivo,
        ?string $bandaForzada = null,
        bool $soloRutaCompilada = false
    ): stdClass {
        $salida = (object) [
            'ok' => false, 'error' => null, 'ancla' => $ancla, 'objetivo' => $objetivo,
            'hito' => null, 'evento' => null, 'horizonte_min' => null,
            'banda' => null, 'banda_auto' => null, 'banda_forzada' => self::bandaValida($bandaForzada),
            'ruta' => null, 'ruta_objetivo' => null, 'ruta_elegida' => null, 'candidatos' => [], 'planta_clave' => null,
            'fecha_objetivo_referencia' => null, 'features' => [],
            'minutos' => null, 'presenta' => null, 'real' => null,
        ];

        $hito = self::eventoAncla($ancla);
        $evento = $hito !== null ? self::fecha($ancla->{$hito} ?? null) : null;
        if ($hito === null || $evento === null) {
            $salida->error = 'La referencia ancla no tiene ningún hito con fecha válida.';
            return $salida;
        }

        // 1. Obtener la fecha real si existe
        $real = self::fecha($objetivo->presenta_para_carga ?? null);

        // 2. Calcular el horizonte y definir la fecha objetivo
        if ($real !== null) {
            // Si ya presentó, usamos la fecha real para calcular el horizonte
            $horizonte = ($real->getTimestamp() - $evento->getTimestamp()) / 60;
            $fechaObjetivo = $real;
        } else {
            // Si no ha presentado, calculamos el horizonte con el tiempo transcurrido hasta AHORA
            $ahora = Carbon::now();
            $horizonte = ($ahora->getTimestamp() - $evento->getTimestamp()) / 60;

            // Para el reporte, usamos el compromiso o el ahora
            $fechaObjetivo = self::fecha($objetivo->compromiso_carga ?? null) ?? $ahora;
        }

        $bandaAuto = self::clasificarBanda($horizonte);
        $banda = self::bandaValida($bandaForzada) ?? $bandaAuto;



        try { $modelo = self::modelo(); }
        catch (\Throwable $e) { $salida->error = 'No se pudo cargar el modelo: ' . $e->getMessage(); return $salida; }

        $rutaPrev = self::textoCat($ancla->ruta_id ?? null, 'SIN_RUTA');
        $rutaCurr = self::textoCat($objetivo->ruta_id ?? null, 'SIN_RUTA');

        // El camino que importa para la PRESENTACION no es la ruta del viaje
        // nuevo, sino el regreso desde donde quedó el viaje ancla hasta la
        // planta donde debe cargar la ref objetivo.
        $rutaRetorno = self::rutaRetorno($ancla, $objetivo, $rutaPrev, $rutaCurr);
        $candidatos = $rutaRetorno !== null ? [$rutaRetorno] : [];
        $plantaClave = self::plantaClave($rutaCurr) ?? 'SIN_PLANTA';

        if ($soloRutaCompilada && $rutaRetorno !== null && !$modelo->tieneRuta($banda, $rutaRetorno)) {
            $salida->error = "La ruta de retorno {$rutaRetorno} no está compilada en la banda {$banda}; no se estima tiempo.";
            $salida->ruta = $rutaRetorno;
            $salida->ruta_objetivo = $rutaCurr;
            $salida->candidatos = $candidatos;
            $salida->planta_clave = $plantaClave;
            return $salida;
        }

        $rutaElegida = null;
        foreach ($candidatos as $candidato) {
            if ($modelo->tieneRuta($banda, $candidato)) {
                $rutaElegida = $candidato;
                break;
            }
        }

        $features = self::features($modelo, $ancla, $hito, $evento, $rutaCurr, $plantaClave);

        try {
            // 4. LLAMADA AL NUEVO MODELO (SOLO 1 PREDICCIÓN)
            $minutos = $modelo->predecir($banda, $features, $rutaElegida);
        } catch (\Throwable $e) {
            $salida->error = 'El modelo falló al predecir: ' . $e->getMessage();
            return $salida;
        }

        $presenta = $evento->copy()->addSeconds((int) round($minutos * 60));

        $salida->ok = true;
        $salida->hito = $hito;
        $salida->evento = $evento;
        $salida->horizonte_min = (int) round($horizonte);
        $salida->banda = $banda;
        $salida->banda_auto = $bandaAuto;
        $salida->ruta = $rutaRetorno ?? $rutaCurr;
        $salida->ruta_objetivo = $rutaCurr;
        $salida->ruta_elegida = $rutaElegida;
        $salida->candidatos = $candidatos;
        $salida->planta_clave = $plantaClave;
        $salida->fecha_objetivo_referencia = $fechaObjetivo;
        $salida->features = $features;

        $salida->minutos = $minutos;
        $salida->presenta = $presenta;
        $salida->real = $real;

        return $salida;
    }

    public static function backtest(array $filtros = []): stdClass
    {
        $desde = self::fecha($filtros['desde'] ?? null); $desde = $desde?->copy()->startOfDay();
        $hasta = self::fecha($filtros['hasta'] ?? null); $hasta = $hasta?->copy()->endOfDay();

        $placaFiltro = strtoupper(trim((string) ($filtros['placa'] ?? '')));
        $pedido = (int) ($filtros['limite'] ?? 40);
        // Si el límite es 0 (todas), lo subimos a 10000
        $limite = $pedido <= 0 ? 10000 : max(1, min(10000, $pedido));

        $bandaForzada = self::bandaValida($filtros['banda'] ?? null);

        $pares = [];
        $sinAncla = 0; $horizonteNegativo = 0;

        foreach (self::gruposPorPlaca() as $placa => $grupo) {
            if ($placaFiltro !== '' && $placa !== $placaFiltro) continue;
            if (count($grupo) < 2) continue;

            for ($i = 1; $i < count($grupo); $i++) {
                $prev = $grupo[$i - 1]; $curr = $grupo[$i];
                $real = self::fecha($curr->presenta_para_carga ?? null);
                if ($real === null) continue;
                if ($desde && $real->lessThan($desde)) continue;
                if ($hasta && $real->greaterThan($hasta)) continue;

                $hito = self::eventoAncla($prev);
                $evento = $hito !== null ? self::fecha($prev->{$hito} ?? null) : null;
                if ($hito === null || $evento === null) { $sinAncla++; continue; }

                $horizonte = ($real->getTimestamp() - $evento->getTimestamp()) / 60;
                if ($horizonte < 0) { $horizonteNegativo++; continue; }

                $pares[] = (object) [
                    'prev' => $prev, 'curr' => $curr, 'placa' => $placa,
                    'real' => $real, 'evento' => $evento, 'hito' => $hito,
                    'horizonte' => $horizonte, 'banda_auto' => self::clasificarBanda($horizonte),
                ];
            }
        }

        usort($pares, fn($a, $b) => $b->real->getTimestamp() <=> $a->real->getTimestamp());
        $totalCandidatos = count($pares);
        $pares = array_slice($pares, 0, $limite);

        $filas = []; $errores = []; $bandas = []; $fallos = 0;

        foreach ($pares as $par) {
            $resultado = self::predecirEscenarios($par->prev, $par->curr, $bandaForzada);
            if (!$resultado->ok) {
                $fallos++;
                continue;
            }

            $banda = $resultado->banda;
            $bandas[$banda] = true;

            // --- NUEVO: CALCULAR TODOS LOS ESCENARIOS ---
            $modeloLogistica = self::modelo();
            $stats = $modeloLogistica->estadisticas($banda, $resultado->ruta_elegida);

            $minNormal = $resultado->minutos;
            $minPerfecta = $stats['p10'] ?? $minNormal;
            $minRapido = $stats['p25'] ?? $minNormal;
            $minTardado = $stats['p85'] ?? $minNormal;

            $sesgo = ($stats['mean'] ?? 0) - ($stats['p50'] ?? 0);
            $minBaseAjustada = $minNormal + $sesgo;
            $minConsenso = ($minRapido + $minNormal + $minBaseAjustada) / 3.0;

            $minutos = [
                'perfecta' => $minPerfecta,
                'rapido' => $minRapido,
                'normal' => $minNormal,
                'consenso' => $minConsenso,
                'base_ajustada' => $minBaseAjustada,
                'tardado' => $minTardado,
            ];

            $escenarios = [];
            foreach ($minutos as $clave => $min) {
                $presenta = $resultado->evento->copy()->addSeconds((int) round($min * 60));
                $error = ($presenta->getTimestamp() - $par->real->getTimestamp()) / 60;

                $escenarios[$clave] = (object)[
                    'minutos' => $min,
                    'presenta' => $presenta,
                    'error_min' => $error
                ];

                // Guardamos el error para el KPI
                $errores[$banda][$clave][] = $error;
            }

            $filas[] = (object) [
                'ref' => (string) ($par->curr->ref ?? ''),
                'placa' => $par->placa,
                'conductor' => $par->prev->conductor_id ?? null,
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
                'escenarios' => $escenarios, // <-- AQUÍ GUARDAMOS LOS 6 ESCENARIOS
                'features' => $resultado->features,
            ];
        }

        $kpis = [];
        foreach ($errores as $banda => $porEscenario) {
            foreach ($porEscenario as $clave => $lista) {
                $kpis[$banda][$clave] = self::kpi($lista);
            }
        }

        return (object) [
            'filas' => $filas,
            'todas_filas' => $filas,
            'kpis' => $kpis,
            'bandas' => array_keys($bandas),
            'banda_forzada' => $bandaForzada,
            'desde' => $desde, 'hasta' => $hasta, 'limite' => $limite,
            'total_candidatos' => $totalCandidatos,
            'evaluadas' => count($filas),
            'sin_ancla' => $sinAncla,
            'horizonte_negativo' => $horizonteNegativo,
            'fallos' => $fallos,
            'tope_kpi_min' => self::TOPE_KPI_MIN,
        ];
    }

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
            if ($placa !== '') $grupos[$placa][] = $fila;
        }
        return $grupos;
    }

    private static function eventoAncla($fila): ?string
    {
        foreach (self::ETAPAS_ANCLA as $etapa) {
            $valor = is_object($fila) ? ($fila->{$etapa} ?? null) : ($fila[$etapa] ?? null);
            if ($valor !== null && $valor !== '' && self::fecha($valor) !== null) {
                return $etapa;
            }
        }
        return null;
    }

    private static function features(\ModeloLogistica $modelo, stdClass $ancla, string $hito, Carbon $evento, string $rutaCurr, string $plantaClave): array
    {
        $features = [
            'placa' => self::placa($ancla->placa ?? null),
            'etapa_base' => $hito,
            'planta_clave' => $plantaClave,
            'hora_evento' => (int) $evento->format('G'),
            'dia_semana_evento' => (int) $evento->format('N') - 1,
        ];

        // --- LÓGICA DE TRASLADO CON UBIGEOS ---

        $rutaPrev = self::textoCat($ancla->ruta_id ?? null, 'SIN_RUTA');
        [$_, $destinoPrev] = self::extraerOrigenDestino($rutaPrev);
        [$origenCurr, $_] = self::extraerOrigenDestino($rutaCurr);

        $ubigeoDestino = self::obtenerUbigeo($destinoPrev);
        $ubigeoOrigen = self::obtenerUbigeo($origenCurr);

        $mismoUbigeo = false;
        if ($ubigeoDestino && $ubigeoOrigen) {
            $mismoUbigeo = ($ubigeoDestino === $ubigeoOrigen);
        } else {
            $mismoUbigeo = ($destinoPrev && $origenCurr && $destinoPrev === $origenCurr);
        }

        if ($mismoUbigeo) {
            // Si es el mismo ubigeo, forzamos 15 minutos.
            $features['ruta_tiempo_final'] = 15.0;
            \Log::info("GBR: Mismo ubigeo detectado ({$destinoPrev} -> {$origenCurr}). Forzando ruta_tiempo_final = 15.0");
        } else {
            // Si es diferente, calculamos el viaje normal.
            $features['ruta_tiempo_final'] = self::calcularTiempoRuta($rutaCurr, $evento, $modelo);
            \Log::info("GBR: Diferente ubigeo ({$destinoPrev} -> {$origenCurr}). Tiempo calculado = {$features['ruta_tiempo_final']}");
        }

        $plantaFeatures = $modelo->featuresPlanta($rutaCurr);
        foreach (self::FEATURES_PLANTA as $clave) {
            $valor = $plantaFeatures[$clave] ?? null;
            $features[$clave] = (is_float($valor) && is_nan($valor)) ? null : $valor;
        }

        return $features;
    }

    private static function obtenerUbigeo(?string $plantaId): ?string
    {
        if (!$plantaId) return null;
        $plantaId = strtoupper(trim($plantaId));

        // Asume que tu tabla se llama 'locales' y el id es 'LOC_...'
        $local = DB::table('locales')->where('id', $plantaId)->first();
        return $local ? $local->distrito_ubigeo : null;
    }

    /**
     * Calcula el tiempo de ruta final (75% general + 25% horario) * 0.75 si va vacío.
     * Esta lógica debe coincidir con el script de Python.
     */
    private static function calcularTiempoRuta(string $ruta, Carbon $evento, \ModeloLogistica $modelo): float
    {
        // Este método idealmente debería estar dentro de ModeloLogistica para leer los arrays guardados.
        // Aquí hacemos una aproximación usando los datos que tengamos.

        // 1. Obtener promedio base de la ruta
        $base = 0;
        // (NOTA: Debes asegurarte de que ModeloLogistica tenga un método para leer indice_rutas)
        // $base = $modelo->getRutaPromedio($ruta) ?? 0;

        // 2. Obtener promedio de horario
        $h = 0;
        // $h = $modelo->getHorarioPromedio($ruta, $evento->dayOfWeek, $evento->hour) ?? 0;

        // 3. Mezcla (75% / 25%)
        $ajustado = ($base * 0.75) + ($h * 0.25);

        // 4. Factor vacío (0.75)
        return $ajustado * 0.75;
    }

    private static function rutaRetorno(stdClass $ancla, stdClass $objetivo, string $rutaPrev, string $rutaCurr): ?string
    {
        [$origenPrev, $destinoPrev] = self::extraerOrigenDestino($rutaPrev);
        [$origenCurr, $destinoCurr] = self::extraerOrigenDestino($rutaCurr);

        $desde = self::plantaDesde($ancla->destino_id ?? null) ?? $destinoPrev;
        $hasta = self::plantaDesde($objetivo->origen_id ?? null) ?? $origenCurr;

        if ($desde === null || $hasta === null || $desde === $hasta) {
            return null;
        }

        return 'RUT_' . $desde . '-' . $hasta;
    }

    private static function plantaDesde($valor): ?string
    {
        $texto = strtoupper(trim((string) $valor));
        if ($texto === '' || in_array($texto, ['NONE', 'NAN', 'N/A', '<NA>', 'SIN_PLANTA'], true)) {
            return null;
        }

        self::modelo();
        $clave = \ModeloLogistica::normalizarClave($texto);

        return $clave !== '' ? $clave : null;
    }

    private static function rutasCandidatas(string $rutaPrev, string $rutaCurr): array
    {
        [$_, $destinoPrev] = self::extraerOrigenDestino($rutaPrev);
        [$origenNext, $_] = self::extraerOrigenDestino($rutaCurr);

        $dir = null; $inv = null;
        if ($destinoPrev !== null && $origenNext !== null && $destinoPrev !== $origenNext) {
            $dir = 'RUT_' . $destinoPrev . '-' . $origenNext;
            $inv = 'RUT_' . $origenNext . '-' . $destinoPrev;
        }

        $salida = [];
        foreach ([$rutaCurr, $dir, $inv, $rutaPrev] as $candidato) {
            if ($candidato !== null && trim((string) $candidato) !== '') $salida[] = (string) $candidato;
        }
        return $salida;
    }

    private static function extraerOrigenDestino(string $ruta): array
    {
        $limpia = strtoupper(trim($ruta));
        if (str_starts_with($limpia, 'RUT_')) $limpia = substr($limpia, 4);
        if (!str_contains($limpia, '-')) return [null, null];

        [$origen, $destino] = explode('-', $limpia, 2);
        return [trim($origen) ?: null, trim($destino) ?: null];
    }

    public static function plantaClave(?string $ruta): ?string
    {
        $ruta = trim((string) $ruta);
        if ($ruta === '') return null;
        self::modelo();
        [$origen] = self::extraerOrigenDestino($ruta);
        $clave = \ModeloLogistica::normalizarClave($origen ?? $ruta);
        return $clave !== '' ? $clave : null;
    }

    private static function clasificarBanda(float $horizonte): string
    {
        $abs = abs($horizonte);
        if ($abs <= 720.0) return '0_12h';
        if ($abs <= 1440.0) return '12_24h';
        if ($abs <= 2880.0) return '24_48h';
        return '48h_mas';
    }

    private static function kpi(array $errores): stdClass
    {
        $n = count($errores);
        $salida = (object) [
            'n' => $n, 'n_validos' => 0, 'mae_min' => null, 'mediana_abs_min' => null, 'sesgo_min' => null,
            'p90_abs_min' => null, 'peor_abs_min' => null,
            'pct_30' => null, 'pct_60' => null, 'pct_120' => null, 'pct_180' => null, 'pct_360' => null, 'pct_720' => null,
        ];

        if ($n === 0) return $salida;

        // 1. Filtramos para quedarnos solo con los errores "válidos" (menores a 7 días)
        $validos = [];
        foreach ($errores as $error) {
            if (abs($error) <= self::TOPE_KPI_MIN) {
                $validos[] = (float) $error;
            }
        }

        // 2. El sesgo se calcula con los errores válidos, no con todos
        if (count($validos) > 0) {
            $salida->sesgo_min = round(array_sum($validos) / count($validos), 2);
        } else {
            $salida->sesgo_min = null;
        }

        if ($validos === []) return $salida;

        // 3. El resto de métricas se calculan con los válidos
        $absolutos = array_map('abs', $validos);
        $m = count($absolutos);
        $salida->n_validos = $m;
        $salida->mae_min = round(array_sum($absolutos) / $m, 2);
        $salida->mediana_abs_min = round((float) Estadistica::mediana($absolutos), 2);
        $salida->p90_abs_min = round((float) Estadistica::cuantil($absolutos, 0.90), 2);
        $salida->peor_abs_min = round(max($absolutos), 2);

        foreach ([30, 60, 120, 180, 360, 720] as $tol) {
            $cumplen = count(array_filter($absolutos, fn($v) => $v <= $tol));
            $salida->{'pct_' . $tol} = round(100 * $cumplen / $m, 2);
        }

        return $salida;
    }

    private static function salidaVacia(): stdClass
    {
        return (object) [
            'ok' => false, 'error' => null, 'ancla' => null, 'objetivo' => null,
            'hito' => null, 'evento' => null, 'edad_min' => null, 'banda' => null, 'banda_auto' => null,
            'ruta' => null, 'ruta_objetivo' => null, 'ruta_elegida' => null, 'candidatos' => [], 'planta_clave' => null,
            'fecha_objetivo_referencia' => null, 'features' => [], 'minutos' => null, 'presenta' => null,
            'real' => null, 'error_min' => null,
        ];
    }

    private static function bandaValida(?string $banda): ?string
    {
        return $banda !== null && in_array($banda, self::BANDAS, true) ? $banda : null;
    }

    private static function textoCat($valor, string $fallback): string
    {
        if ($valor === null) return $fallback;
        $texto = trim((string) $valor);
        if (in_array($texto, ['', 'None', 'nan', 'NaN', '<NA>'], true)) return $fallback;
        return $texto;
    }

    private static function placa($valor): ?string
    {
        $texto = mb_strtoupper(trim((string) $valor), 'UTF-8');
        return $texto !== '' ? $texto : null;
    }

    private static function fecha($valor): ?Carbon
    {
        if ($valor === null || $valor === '') return null;
        $texto = trim((string) $valor);
        if ($texto === '' || str_starts_with($texto, '0000')) return null;
        try { return Carbon::parse($texto); } catch (\Throwable $e) { return null; }
    }
}
