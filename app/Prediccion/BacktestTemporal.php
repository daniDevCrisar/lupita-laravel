<?php

namespace App\Prediccion;

use App\Database\DBPrediccion;
use Carbon\Carbon;
use stdClass;

/**
 * BACKTEST TEMPORAL POR SEGMENTO (ítem #4 del plan de mejoras).
 *
 * La tabla de aciertos normal evalúa un tramo con la calibración de TODA la
 * historia anterior: sirve para saber si el motor acierta, pero no dice si
 * acierta IGUAL en cada momento ni en cada tipo de caso. Este backtest:
 *
 *  - NO hace random split: parte el rango en SEGMENTOS TEMPORALES consecutivos
 *    (de `dias` días cada uno) y, en cada segmento, corre `Servicio::backtest()`
 *    con `usar_compilados = false`, así el entrenamiento de un segmento es sólo
 *    lo anterior a él (las etapas salen de las referencias del tramo de
 *    aprendizaje, no de los compilados de todo el histórico, que mirarían el
 *    futuro que se está evaluando);
 *  - mide, dentro de cada segmento y también agrupado por SEGMENTO DE CASO:
 *    **error** (MAE, sesgo, ±1 h, ±3 h, ±6 h) y **cobertura de la ventana** que
 *    publica el API (`[rápido, tardado]`) contra la `ventana_cobertura` que
 *    promete (0,70 = 70 % por defecto);
 *  - valida aparte la banda **p25–p75 del hueco calibrado** (la que el API
 *    publica cuando no hay ventana medida): cuántas presentaciones reales caen
 *    adentro, contra su nominal del 50 %;
 *  - segmenta por **hito** del ancla, **ruta**, **planta** de carga, **día** de
 *    la semana y **hora** del ancla.
 *
 * Es de lectura: no escribe nada ni toca la configuración. El comando
 * `prediccion:backtest-temporal` (ver routes/console.php) lo muestra en tabla.
 */
final class BacktestTemporal
{
    /** Días por segmento temporal. */
    public const DIAS_SEGMENTO = 30;

    /** Segmentos de caso por los que se agrupa. */
    public const DIMENSIONES = ['hito', 'ruta', 'planta', 'dia', 'hora'];

    /** Nombre de la banda p25–p75: contiene el 50 % central de la distribución. */
    public const COBERTURA_P25_P75_NOMINAL = 50;

    /** Clave 1 = lunes … 7 = domingo (format('N')). */
    public const DIAS = [
        1 => 'lunes', 2 => 'martes', 3 => 'miércoles', 4 => 'jueves',
        5 => 'viernes', 6 => 'sábado', 7 => 'domingo',
    ];

    /**
     * Corre el backtest temporal completo.
     *
     * @param  array{desde?: string, hasta?: string, dias?: int, limite?: int,
     *               placa?: string, planta?: string, horizonte_max_h?: int,
     *               dimensiones?: array<int, string>, max_filas?: int}  $filtros
     */
    public static function correr(array $filtros = []): stdClass
    {
        $desde = (self::carbon($filtros['desde'] ?? null) ?? Carbon::now()->subDays(89))->startOfDay();
        $hasta = (self::carbon($filtros['hasta'] ?? null) ?? Carbon::now())->endOfDay();

        if ($hasta->lessThan($desde)) {
            [$desde, $hasta] = [$hasta->copy(), $desde->copy()];
        }

        $dias = max(1, (int) ($filtros['dias'] ?? self::DIAS_SEGMENTO));
        $limite = max(1, (int) ($filtros['limite'] ?? 200));
        $placa = trim((string) ($filtros['placa'] ?? ''));
        $planta = trim((string) ($filtros['planta'] ?? ''));
        $horizonte = max(0, (int) ($filtros['horizonte_max_h'] ?? 0));

        $p = Parametros::cargar();
        $esperada = round(100 * (float) ($p->ventana_cobertura ?? 0.7), 1);

        $segmentos = [];
        $todas = [];
        $cursor = $desde->copy();

        while ($cursor->lessThanOrEqualTo($hasta)) {
            $fin = $cursor->copy()->addDays($dias - 1)->endOfDay();
            if ($fin->greaterThan($hasta)) {
                $fin = $hasta->copy();
            }

            $corrida = Servicio::backtest(array_filter([
                'desde' => $cursor->toDateString(),
                'hasta' => $fin->toDateString(),
                'limite' => $limite,
                'placa' => $placa,
                'planta' => $planta,
                'horizonte_max_h' => $horizonte,
                // sin compilados de todo el histórico: el segmento se evalúa con lo
                // anterior a él, no con lo que pasó después
                'usar_compilados' => false,
            ], static fn ($valor) => $valor !== '' && $valor !== null));

            $filas = is_array($corrida->filas ?? null) ? $corrida->filas : [];
            $todas = array_merge($todas, $filas);

            $segmentos[] = (object) [
                'desde' => $cursor->toDateString(),
                'hasta' => $fin->toDateString(),
                'n' => count($filas),
                'resumen' => self::resumir($filas, $esperada),
                'dimensiones' => self::dimensiones($filas, $esperada, $filtros),
            ];

            $cursor = $fin->copy()->addDay()->startOfDay();

            // los compilados/etapas de este segmento ya no hacen falta: soltar los
            // caches estáticos de DBPrediccion para que un rango largo no acumule
            // una tabla por segmento en memoria
            DBPrediccion::olvidar();
        }

        return (object) [
            'parametros' => (object) [
                'desde' => $desde->toDateString(),
                'hasta' => $hasta->toDateString(),
                'dias' => $dias,
                'limite' => $limite,
                'usar_compilados' => false,
                'cobertura_esperada' => $esperada,
                'cobertura_p25_p75_nominal' => self::COBERTURA_P25_P75_NOMINAL,
            ],
            'segmentos' => $segmentos,
            'global' => (object) [
                'n' => count($todas),
                'resumen' => self::resumir($todas, $esperada),
                'dimensiones' => self::dimensiones($todas, $esperada, $filtros),
            ],
            'filas' => count($todas),
        ];
    }

    /**
     * Métricas de un grupo de filas del backtest.
     *
     * `cobertura_ventana` = % de presentaciones reales dentro de `[rápido, tardado]`
     * (la ventana que publica el API); `cobertura_esperada` es la `ventana_cobertura`
     * configurada (la que la API dice cubrir). `cobertura_p25_p75` = % de reales
     * dentro de `[ancla + p25, ancla + p75]` del hueco calibrado, contra el 50 %
     * nominal de una banda p25–p75.
     *
     * @param  array<int, object>  $filas  filas de Servicio::backtest()
     * @return array<string, mixed>
     */
    public static function resumir(array $filas, ?float $coberturaEsperada = null): array
    {
        $errores = [];
        $dentros = [];
        $nP25 = 0;
        $dentroP25 = 0;
        $fuentes = ['residuos' => 0, 'p25_p75_hueco' => 0, 'otras' => 0];
        $nFilas = 0;

        foreach ($filas as $fila) {
            if (!is_object($fila) || ($fila->fuera_tope ?? false)) {
                continue;
            }

            $nFilas++;

            $fuente = (string) ($fila->ventana_fuente ?? '');
            if (isset($fuentes[$fuente])) {
                $fuentes[$fuente]++;
            } elseif ($fuente !== '') {
                $fuentes['otras']++;
            }

            if (($fila->error_min ?? null) !== null && ($fila->dentro ?? null) !== null) {
                $errores[] = (int) $fila->error_min;
                $dentros[] = (bool) $fila->dentro;
            }

            if (($fila->dentro_p25_p75 ?? null) !== null) {
                $nP25++;

                if ($fila->dentro_p25_p75) {
                    $dentroP25++;
                }
            }
        }

        $resumen = Aciertos::resumir($errores, $dentros);

        return [
            'n' => $resumen->n,
            'n_filas' => $nFilas,
            'mae' => $resumen->mae_min,
            'sesgo' => $resumen->sesgo_min,
            'mediana' => $resumen->mediana_error_min,
            'pct_1h' => $resumen->pct_60,
            'pct_3h' => $resumen->pct_180,
            'pct_6h' => $resumen->pct_360,
            'cobertura_ventana' => $resumen->pct_ventana,
            'dentro_ventana' => $resumen->dentro_ventana,
            'cobertura_esperada' => $coberturaEsperada,
            'n_p25' => $nP25,
            'dentro_p25' => $dentroP25,
            'cobertura_p25_p75' => $nP25 > 0 ? (int) round(100 * $dentroP25 / $nP25) : null,
            'cobertura_p25_p75_nominal' => self::COBERTURA_P25_P75_NOMINAL,
            'fuentes' => $fuentes,
        ];
    }

    /**
     * Agrupa las filas por cada dimensión de segmento.
     *
     * @param  array<int, object>  $filas
     * @param  array<string, mixed>  $filtros  usa `dimensiones` y `max_filas`
     * @return array<string, array{titulo: string, total: int, filas: array<int, array<string, mixed>>}>
     */
    public static function dimensiones(array $filas, ?float $coberturaEsperada = null,
                                       array $filtros = []): array
    {
        $pedidas = $filtros['dimensiones'] ?? self::DIMENSIONES;
        $pedidas = is_array($pedidas) ? $pedidas : self::DIMENSIONES;
        $maximo = max(1, (int) ($filtros['max_filas'] ?? 30));

        $salida = [];

        foreach (self::DIMENSIONES as $dimension) {
            if ($pedidas !== [] && !in_array($dimension, $pedidas, true)) {
                continue;
            }

            $grupos = [];
            foreach ($filas as $fila) {
                if (!is_object($fila)) {
                    continue;
                }
                $grupos[self::clave($fila, $dimension)][] = $fila;
            }

            // día y hora se leen en orden natural; el resto, de más casos a menos
            if ($dimension === 'dia' || $dimension === 'hora') {
                ksort($grupos, SORT_NATURAL);
            } else {
                uasort($grupos, static fn (array $a, array $b) => count($b) <=> count($a));
            }

            $filasDim = [];
            foreach ($grupos as $clave => $lista) {
                $filasDim[] = array_merge(['clave' => (string) $clave], self::resumir($lista, $coberturaEsperada));
            }

            $salida[$dimension] = [
                'titulo' => self::titulo($dimension),
                'total' => count($grupos),
                'filas' => array_slice($filasDim, 0, $maximo),
            ];
        }

        return $salida;
    }

    /** Clave del segmento de una fila para la dimensión pedida. */
    public static function clave(object $fila, string $dimension): string
    {
        return match ($dimension) {
            'hito' => (string) ($fila->hito ?? 'sin hito'),
            'ruta' => (string) ($fila->ruta ?? 'sin ruta'),
            'planta' => (string) ($fila->planta ?? 'sin planta'),
            'dia' => self::DIAS[(int) ($fila->dia ?? 0)] ?? 'sin días',
            'hora' => isset($fila->hora) && $fila->hora !== null
                ? sprintf('%02d h', (int) $fila->hora)
                : 'sin hora',
            default => '—',
        };
    }

    /** Cómo se llama cada dimensión en pantalla. */
    public static function titulo(string $dimension): string
    {
        return match ($dimension) {
            'hito' => 'Por hito del ancla',
            'ruta' => 'Por ruta',
            'planta' => 'Por planta de carga',
            'dia' => 'Por día de la semana (del ancla)',
            'hora' => 'Por hora del ancla',
            default => 'Por ' . $dimension,
        };
    }

    private static function carbon($valor): ?Carbon
    {
        if ($valor instanceof Carbon) {
            return $valor->copy();
        }

        if (!is_string($valor) || trim($valor) === '') {
            return null;
        }

        try {
            return Carbon::parse($valor);
        } catch (\Throwable $e) {
            return null;
        }
    }
}
