<?php

namespace App\Prediccion;

use stdClass;
use App\Http\Controllers\PrediccionController;
use App\Database\DBPrediccion;

class ComparacionModelos
{
    /** Tope de error absoluto del KPI del entrenamiento GBR. */
    public const TOPE_KPI_MIN = 10080;

    public static function comparar(array $filtros = []): stdClass
    {
        $limite = (int) ($filtros['limite'] ?? 0);

        // Si el límite es 0 (todas), pedimos 10000 al motor actual y al GBR
        $limiteActual = ($limite === 0) ? 10000 : $limite;

        if ($limite !== 0 && !in_array($limite, PrediccionController::FILAS_ACIERTOS, true)) {
            $limiteActual = 40;
        }

        $comunes = [
            'desde' => $filtros['desde'] ?? null,
            'hasta' => $filtros['hasta'] ?? null,
            'placa' => trim((string) ($filtros['placa'] ?? '')),
        ];

        // NUEVO: extraemos el hito forzado
        $hitoForzado = $filtros['hito'] ?? null;

        // 1. Correr el motor actual (Le pasamos el hito si tu clase Servicio lo soporta)
        $actual = Servicio::backtest($comunes + [
                'limite' => $limiteActual,
                'horizonte_max_h' => 0,
                'hito' => $hitoForzado, // <-- NUEVO
            ]);

        // 2. Correr el nuevo modelo GBR (Le pasamos el hito)
        $gbr = ModeloGbr::backtest($comunes + [
                'limite' => 10000,
                'banda' => 'auto',
                'hito' => $hitoForzado, // <-- NUEVO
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
        $escenariosList = ['perfecta', 'rapido', 'normal', 'consenso', 'base_ajustada', 'tardado'];
        // NUEVO: Leer el filtro de la vista
        $soloMismoUbigeo = $filtros['solo_mismo_ubigeo'] ?? false;


        foreach ($actual->filas as $filaActual) {
            $ref = (string) ($filaActual->ref ?? '');
            $anclaRef = (string) ($filaActual->ancla_ref ?? '');

            // --- PEGAR AQUÍ EL FILTRO ---
            if ($soloMismoUbigeo) {
                // Buscamos las rutas en la base de datos (porque el backtest viejo no las trae)
                $anclaData = \App\Database\DBPrediccion::ref($anclaRef);
                $actualData = \App\Database\DBPrediccion::ref($ref);

                $rutaAncla = $anclaData->ruta_id ?? '';
                $rutaActual = $actualData->ruta_id ?? '';

                // Extraemos el destino del ancla y el origen de la nueva ruta
                $partesAncla = explode('-', str_replace('RUT_', '', $rutaAncla));
                $destinoAncla = $partesAncla[1] ?? '';

                $partesActual = explode('-', str_replace('RUT_', '', $rutaActual));
                $origenActual = $partesActual[0] ?? '';

                // Si no coinciden, saltamos esta fila
                if ($destinoAncla === '' || $origenActual === '' || $destinoAncla !== $origenActual) {
                    continue;
                }
            }
            // -----------------------------

            // A partir de aquí, sigue el código normal que ya tenías:


            $filaGbr = $porRef[$ref] ?? null;

            // Si el GBR no tiene esta ref o usó otra ancla, la recalculamos 1 a 1
            if ($filaGbr === null || (string) ($filaGbr->ancla_ref ?? '') !== $anclaRef) {
                $conAnclaActual = ModeloGbr::predecir($anclaRef, $ref, 'auto');
                if (!$conAnclaActual->ok) {
                    $sinGbr++;
                    continue;
                }
                $filaGbr = self::filaGbrDesdeResultado($conAnclaActual, $anclaRef);
            }

            $errorActual = $filaActual->error_min !== null ? (float) $filaActual->error_min : null;

            // Extraer los 6 escenarios y calcular el error de cada uno
            $escenariosConError = [];
            foreach ($escenariosList as $clave) {
                $escData = $filaGbr->escenarios[$clave] ?? null;
                $err = null;
                $presenta = null;

                if ($escData && isset($escData->presenta)) {
                    $presenta = $escData->presenta;
                    $realTs = strtotime((string)$filaActual->real);
                    $predTs = strtotime((string)$presenta);
                    if ($realTs && $predTs) {
                        $err = ($predTs - $realTs) / 60;
                    }
                }

                $escenariosConError[$clave] = (object) [
                    'presenta' => $presenta,
                    'error_min' => $err
                ];
            }

            $filas[] = (object) [
                'ref' => $ref,
                'placa' => (string) ($filaActual->placa ?? ''),
                'ancla_ref' => (string) ($filaActual->ancla_ref ?? ''),
                'ancla' => $filaGbr->ancla ?? null,
                'hito' => $filaGbr->hito ?? null,
                'banda' => $filaGbr->banda ?? 'auto',
                'horizonte_min' => (int) ($filaActual->horizonte_min ?? 0),
                'real' => $filaActual->real,
                'actual' => (object) [
                    'presenta' => $filaActual->predicho,
                    'error_min' => $errorActual,
                ],
                'gbr' => (object) [
                    'escenarios' => $escenariosConError
                ],
                'ruta_elegida' => $filaGbr->ruta_elegida ?? null,
                'ruta' => $filaGbr->ruta ?? null,
                'planta' => $filaGbr->planta ?? null,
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
            $g = $fila->gbr->escenarios['normal']->error_min ?? null;

            if ($a === null || $g === null) continue;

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
            if ($absA < $absG) $ganaActual++;
            elseif ($absG < $absA) $ganaGbr++;
            else $empates++;
        }

        $resumenActual = Aciertos::resumir($erroresActual);
        $resumenGbr = Aciertos::resumir($erroresGbr);

        // --- NUEVO: CALCULAR KPIs POR BANDA Y ESCENARIO ---
        $kpisBanda = [];

        foreach (ModeloGbr::BANDAS as $banda) {
            $erroresActualBanda = $porBanda[$banda]['actual'] ?? [];

            $kpisBanda[$banda] = (object)[
                'actual' => Aciertos::resumir($erroresActualBanda),
                'gbr' => (object)[]
            ];

            foreach ($escenariosList as $esc) {
                $erroresGbrEsc = [];

                foreach ($filas as $fila) {
                    if ($fila->banda !== $banda) continue;

                    $err = $fila->gbr->escenarios[$esc]->error_min ?? null;
                    if ($err !== null && abs($err) <= self::TOPE_KPI_MIN) {
                        $erroresGbrEsc[] = $err;
                    }
                }

                $kpisBanda[$banda]->gbr->{$esc} = Aciertos::resumir($erroresGbrEsc);
            }
        }
        // ---------------------------------------------------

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
            'comparables' => count($filas),
            'actual_evaluadas' => count($actual->filas),
            'gbr_evaluadas' => count($gbr->todas_filas),
            'sin_gbr' => $sinGbr,
            'gbr_sin_actual' => count(array_diff_key($porRef, $refsActuales)),
            'desde' => $actual->desde,
            'hasta' => $actual->hasta,
            'limite' => $limiteActual,
            'tope_kpi_min' => self::TOPE_KPI_MIN,
        ];
    }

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
            'escenarios' => $resultado->escenarios ?? [],
        ];
    }
}
