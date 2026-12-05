<?php

namespace App\Prediccion;

use stdClass;

/**
 * Compara el motor actual con el modelo GBR sobre las MISMAS referencias.
 *
 * El motor actual usa como ancla el `fin_descargue` del viaje anterior. El GBR
 * usa el primer hito disponible del viaje anterior con la prioridad del
 * entrenamiento; cuando ese viaje tiene `fin_descargue`, ambos ven el mismo
 * ancla. Por eso la comparacion se hace por `ref` objetivo: son las refs que
 * los dos modelos pudieron evaluar, contra la misma `presenta_para_carga` real.
 *
 * Las metricas se calculan sobre la interseccion y con el mismo tope de KPI del
 * entrenamiento (7 dias) para los dos modelos. Asi la diferencia de MAE no sale
 * de medir con varas distintas.
 */
class ComparacionModelos
{
    /** Tope de error absoluto del KPI del entrenamiento GBR. */
    public const TOPE_KPI_MIN = 10080;

    /**
     * @param  array{desde?:?string,hasta?:?string,placa?:?string,limite?:int|string,escenario?:?string}  $filtros
     */
    public static function comparar(array $filtros = []): stdClass
    {
        $escenario = in_array(($filtros['escenario'] ?? null), ModeloGbr::ESCENARIOS, true)
            ? (string) $filtros['escenario']
            : 'normal';

        $limite = (int) ($filtros['limite'] ?? 40);
        if (!in_array($limite, \App\Http\Controllers\PrediccionController::FILAS_ACIERTOS, true)) {
            $limite = 40;
        }

        $comunes = [
            'desde' => $filtros['desde'] ?? null,
            'hasta' => $filtros['hasta'] ?? null,
            'placa' => trim((string) ($filtros['placa'] ?? '')),
        ];

        // El motor actual se corre con el limite pedido. El GBR se corre con su
        // tope para que la interseccion no se pierda por filas que el motor
        // actual descarta (sin ruta, hueco fuera de dominio, etc.).
        $actual = Servicio::backtest($comunes + [
            'limite' => $limite,
            'horizonte_max_h' => 0,
        ]);

        $gbr = ModeloGbr::backtest($comunes + [
            'limite' => 2000,
            'banda' => 'auto',
            'escenario' => $escenario,
            'solo_validos' => false,
        ]);

        $porRef = [];
        foreach ($gbr->todas_filas as $fila) {
            $ref = (string) ($fila->ref ?? '');
            if ($ref !== '') {
                $porRef[$ref] = $fila;
            }
        }

        $refsActuales = [];
        foreach ($actual->filas as $filaActual) {
            $refsActuales[(string) ($filaActual->ref ?? '')] = true;
        }

        $filas = [];
        $sinGbr = 0;

        foreach ($actual->filas as $filaActual) {
            $ref = (string) ($filaActual->ref ?? '');
            $anclaRef = (string) ($filaActual->ancla_ref ?? '');
            $filaGbr = $porRef[$ref] ?? null;

            // Si el GBR no entro en su tope de 2000, o si un empate de
            // `presenta_para_carga` le hizo elegir otra ancla, se recalcula con
            // la MISMA ancla del motor actual para no comparar refs distintas.
            if ($filaGbr === null || (string) ($filaGbr->ancla_ref ?? '') !== $anclaRef) {
                $conAnclaActual = ModeloGbr::predecir($anclaRef, $ref, 'auto', $escenario);
                if (!$conAnclaActual->ok) {
                    $sinGbr++;
                    continue;
                }
                $filaGbr = self::filaGbrDesdeResultado($conAnclaActual, $anclaRef);
            }

            $errorActual = $filaActual->error_min !== null ? (float) $filaActual->error_min : null;
            $escenarioGbr = $filaGbr->escenarios[$escenario] ?? null;
            $errorGbr = $escenarioGbr->error_min ?? null;
            $errorGbr = $errorGbr !== null ? (float) $errorGbr : null;

            $filas[] = (object) [
                'ref' => $ref,
                'placa' => (string) ($filaActual->placa ?? ''),
                'ancla_ref' => (string) ($filaActual->ancla_ref ?? ''),
                'ancla' => $filaGbr->ancla,
                'hito' => $filaGbr->hito,
                'banda' => $filaGbr->banda,
                'horizonte_min' => (int) ($filaActual->horizonte_min ?? 0),
                'real' => $filaActual->real,
                'actual' => (object) [
                    'presenta' => $filaActual->predicho,
                    'error_min' => $errorActual,
                ],
                'gbr' => (object) [
                    'presenta' => $escenarioGbr->presenta ?? null,
                    'error_min' => $errorGbr,
                ],
                'ruta_elegida' => $filaGbr->ruta_elegida,
                'ruta' => $filaGbr->ruta,
                'planta' => $filaGbr->planta,
            ];
        }

        $erroresActual = [];
        $erroresGbr = [];
        $porBanda = [];
        $ganaActual = 0;
        $ganaGbr = 0;
        $empates = 0;
        $fueraKpi = 0;

        foreach ($filas as $fila) {
            $a = $fila->actual->error_min;
            $g = $fila->gbr->error_min;
            if ($a === null || $g === null) {
                continue;
            }

            if (abs($a) > self::TOPE_KPI_MIN || abs($g) > self::TOPE_KPI_MIN) {
                $fueraKpi++;
                continue;
            }

            $erroresActual[] = $a;
            $erroresGbr[] = $g;

            $banda = (string) ($fila->banda ?? '');
            $porBanda[$banda] ??= ['actual' => [], 'gbr' => []];
            $porBanda[$banda]['actual'][] = $a;
            $porBanda[$banda]['gbr'][] = $g;

            $absA = abs($a);
            $absG = abs($g);
            if ($absA < $absG) {
                $ganaActual++;
            } elseif ($absG < $absA) {
                $ganaGbr++;
            } else {
                $empates++;
            }
        }

        $resumenActual = Aciertos::resumir($erroresActual);
        $resumenGbr = Aciertos::resumir($erroresGbr);

        $kpisBanda = [];
        foreach (ModeloGbr::BANDAS as $banda) {
            $datos = $porBanda[$banda] ?? ['actual' => [], 'gbr' => []];
            $kpisBanda[$banda] = (object) [
                'actual' => Aciertos::resumir($datos['actual']),
                'gbr' => Aciertos::resumir($datos['gbr']),
            ];
        }

        $deltaMae = null;
        if ($resumenActual->mae_min !== null && $resumenGbr->mae_min !== null) {
            $deltaMae = (int) $resumenActual->mae_min - (int) $resumenGbr->mae_min;
        }

        return (object) [
            'filas' => $filas,
            'resumen' => (object) [
                'n' => count($erroresActual),
                'actual' => $resumenActual,
                'gbr' => $resumenGbr,
                'delta_mae_min' => $deltaMae,
                'gana_actual' => $ganaActual,
                'gana_gbr' => $ganaGbr,
                'empates' => $empates,
                'fuera_kpi' => $fueraKpi,
            ],
            'kpis_banda' => $kpisBanda,
            'escenario' => $escenario,
            'comparables' => count($filas),
            'actual_evaluadas' => count($actual->filas),
            'gbr_evaluadas' => count($gbr->todas_filas),
            'sin_gbr' => $sinGbr,
            'gbr_sin_actual' => count(array_diff_key($porRef, $refsActuales)),
            'desde' => $actual->desde,
            'hasta' => $actual->hasta,
            'limite' => $limite,
            'tope_kpi_min' => self::TOPE_KPI_MIN,
        ];
    }

    /** Adapta el resultado de `ModeloGbr::predecir()` a una fila de comparacion. */
    private static function filaGbrDesdeResultado(stdClass $resultado, string $anclaRef): stdClass
    {
        return (object) [
            'ancla_ref' => $anclaRef,
            'ancla' => $resultado->evento,
            'hito' => $resultado->hito,
            'banda' => $resultado->banda,
            'ruta' => $resultado->ruta,
            'ruta_elegida' => $resultado->ruta_elegida,
            'planta' => $resultado->planta_clave,
            'escenarios' => $resultado->escenarios,
        ];
    }
}
