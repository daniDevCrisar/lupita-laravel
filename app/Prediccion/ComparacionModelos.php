<?php

namespace App\Prediccion;

use stdClass;
use App\Http\Controllers\PrediccionController;
use App\Database\DBPrediccion;

class ComparacionModelos
{
    public const TOPE_KPI_MIN = 10080;

    public static function comparar(array $filtros = []): stdClass
    {
        $limite = (int) ($filtros['limite'] ?? 0);

        $limiteActual = ($limite === 0) ? 10000 : $limite;

        if ($limite !== 0 && !in_array($limite, PrediccionController::FILAS_ACIERTOS, true)) {
            $limiteActual = 40;
        }

        $comunes = [
            'desde' => $filtros['desde'] ?? null,
            'hasta' => $filtros['hasta'] ?? null,
            'placa' => trim((string) ($filtros['placa'] ?? '')),
        ];

        $hitoForzado = $filtros['hito'] ?? null;

        $actual = Servicio::backtest($comunes + [
                'limite' => $limiteActual,
                'horizonte_max_h' => 0,
                'hito' => $hitoForzado,
            ]);

        $gbr = ModeloGbr::backtest($comunes + [
                'limite' => 10000,
                'banda' => 'auto',
                'hito' => $hitoForzado,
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
        $soloMismoUbigeo = $filtros['solo_mismo_ubigeo'] ?? false;

        // Cache local de refs para evitar queries repetidas en solo_mismo_ubigeo
        $refCache = [];

        foreach ($actual->filas as $filaActual) {
            $ref = (string) ($filaActual->ref ?? '');
            $anclaRef = (string) ($filaActual->ancla_ref ?? '');

            if ($soloMismoUbigeo) {
                if (!isset($refCache[$anclaRef])) $refCache[$anclaRef] = DBPrediccion::ref($anclaRef);
                if (!isset($refCache[$ref])) $refCache[$ref] = DBPrediccion::ref($ref);

                $anclaData = $refCache[$anclaRef];
                $actualData = $refCache[$ref];

                $rutaAncla = $anclaData->ruta_id ?? '';
                $rutaActual = $actualData->ruta_id ?? '';

                $partesAncla = explode('-', str_replace('RUT_', '', $rutaAncla));
                $destinoAncla = $partesAncla[1] ?? '';

                $partesActual = explode('-', str_replace('RUT_', '', $rutaActual));
                $origenActual = $partesActual[0] ?? '';

                if ($destinoAncla === '' || $origenActual === '' || $destinoAncla !== $origenActual) {
                    continue;
                }
            }

            $filaGbr = $porRef[$ref] ?? null;

            if ($filaGbr === null || (string) ($filaGbr->ancla_ref ?? '') !== $anclaRef) {
                $conAnclaActual = ModeloGbr::predecir($anclaRef, $ref, 'auto');
                if (!$conAnclaActual->ok) {
                    $sinGbr++;
                    continue;
                }
                $filaGbr = self::filaGbrDesdeResultado($conAnclaActual, $anclaRef);
            }

            $errorActual = $filaActual->error_min !== null ? (float) $filaActual->error_min : null;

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
                    'escenarios' => (object) [
                        'normal' => $filaActual->error_min ?? null,
                        'perfecta' => $filaActual->error_perfecta_min ?? null,
                        'rapido' => $filaActual->error_rapido_min ?? null,
                        'tardado' => $filaActual->error_tardado_min ?? null,
                        'base_ajustada' => $filaActual->error_probable_min ?? null,
                        'consenso' => $filaActual->error_consenso_min ?? null,
                    ],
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

        $kpisBanda = [];
        foreach (ModeloGbr::BANDAS as $banda) {
            $kpisBanda[$banda] = (object) [
                'actual' => (object) [],
                'gbr' => (object) [],
            ];

            foreach ($escenariosList as $esc) {
                // Actual por escenario
                $erroresActualEsc = [];
                foreach ($filas as $fila) {
                    if ($fila->banda !== $banda) continue;
                    $err = $fila->actual->escenarios->{$esc} ?? null;
                    if ($err !== null && abs($err) <= self::TOPE_KPI_MIN) {
                        $erroresActualEsc[] = $err;
                    }
                }
                $kpisBanda[$banda]->actual->{$esc} = Aciertos::resumir($erroresActualEsc);

                // GBR por escenario (como ya lo tenías)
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
