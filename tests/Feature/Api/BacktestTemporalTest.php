<?php

namespace Tests\Feature\Api;

use App\Prediccion\BacktestTemporal;
use App\Prediccion\Servicio;
use Carbon\Carbon;
use Tests\TestCase;

/**
 * BACKTEST TEMPORAL POR SEGMENTO — contra la base real (rangos chicos).
 *
 * Lo que se verifica:
 *  - el rango se parte en segmentos TEMPORALES consecutivos, sin random split;
 *  - cada segmento corre con `usar_compilados = false` (no mira compilados de
 *    todo el histórico, que serían futuro del tramo evaluado);
 *  - el resumen mide error y las dos coberturas (ventana publicada y p25–p75);
 *  - las filas de `Servicio::backtest()` traen los segmentos y la banda p25–p75.
 */
class BacktestTemporalTest extends TestCase
{
    public function test_el_rango_se_parte_en_segmentos_temporales_consecutivos(): void
    {
        $datos = BacktestTemporal::correr([
            'desde' => '2026-11-17',
            'hasta' => '2026-11-23',
            'dias' => 4,
            'limite' => 4,
        ]);

        $this->assertSame('2026-11-17', $datos->parametros->desde);
        $this->assertSame('2026-11-23', $datos->parametros->hasta);
        $this->assertSame(4, $datos->parametros->dias);
        $this->assertFalse((bool) $datos->parametros->usar_compilados,
            'el backtest temporal no usa los compilados de todo el histórico');
        $this->assertSame(70.0, (float) $datos->parametros->cobertura_esperada);
        $this->assertSame(50, $datos->parametros->cobertura_p25_p75_nominal);

        // 17..20 y 21..23: consecutivos, en orden, sin huecos ni solapes
        $this->assertCount(2, $datos->segmentos);
        $this->assertSame('2026-11-17', $datos->segmentos[0]->desde);
        $this->assertSame('2026-11-20', $datos->segmentos[0]->hasta);
        $this->assertSame('2026-11-21', $datos->segmentos[1]->desde);
        $this->assertSame('2026-11-23', $datos->segmentos[1]->hasta);

        $siguiente = Carbon::parse($datos->segmentos[0]->hasta)->addDay()->toDateString();
        $this->assertSame($siguiente, $datos->segmentos[1]->desde,
            'el segmento siguiente arranca al día siguiente: no hay random split');

        if ($datos->global->n === 0) {
            $this->markTestSkipped('el rango no tiene referencias con pares en la base');
        }

        // el global es la suma de los segmentos
        $suma = array_sum(array_map(fn ($segmento) => (int) $segmento->n, $datos->segmentos));
        $this->assertSame($suma, (int) $datos->global->n);
        $this->assertSame($suma, (int) $datos->filas);

        // cada segmento trae su resumen y sus cinco dimensiones de segmento
        foreach ($datos->segmentos as $segmento) {
            $this->assertArrayHasKey('n', $segmento->resumen);
            $this->assertArrayHasKey('mae', $segmento->resumen);
            $this->assertArrayHasKey('cobertura_ventana', $segmento->resumen);
            $this->assertArrayHasKey('cobertura_p25_p75', $segmento->resumen);

            foreach (BacktestTemporal::DIMENSIONES as $dimension) {
                $this->assertArrayHasKey($dimension, $segmento->dimensiones,
                    'falta la dimensión ' . $dimension . ' en el segmento');
            }
        }
    }

    public function test_el_backtest_expone_los_segmentos_y_la_banda_p25_p75(): void
    {
        $b = Servicio::backtest([
            'desde' => '2026-11-10',
            'hasta' => '2026-11-23',
            'limite' => 6,
            'usar_compilados' => false,
        ]);

        if (count($b->filas) === 0) {
            $this->markTestSkipped('el rango no tiene referencias con pares en la base');
        }

        foreach ($b->filas as $fila) {
            $this->assertObjectHasProperty('ruta', $fila);
            $this->assertObjectHasProperty('planta', $fila);
            $this->assertObjectHasProperty('hito', $fila);
            $this->assertObjectHasProperty('dia', $fila);
            $this->assertObjectHasProperty('hora', $fila);
            $this->assertObjectHasProperty('p25', $fila);
            $this->assertObjectHasProperty('p75', $fila);
            $this->assertObjectHasProperty('dentro_p25_p75', $fila);
            $this->assertObjectHasProperty('ventana_fuente', $fila);

            $this->assertSame('fin_descargue', $fila->hito);
            $this->assertGreaterThanOrEqual(1, $fila->dia);
            $this->assertLessThanOrEqual(7, $fila->dia);
            $this->assertGreaterThanOrEqual(0, $fila->hora);
            $this->assertLessThanOrEqual(23, $fila->hora);

            // la banda p25–p75 se arma desde el ancla, no desde la normal
            if ($fila->p25 !== null && $fila->p75 !== null) {
                $this->assertGreaterThanOrEqual($fila->ancla->getTimestamp(), $fila->p25->getTimestamp());
                $this->assertGreaterThan($fila->p25->getTimestamp(), $fila->p75->getTimestamp());
            }
        }

        $resumen = BacktestTemporal::resumir($b->filas, 70.0);
        $this->assertArrayHasKey('cobertura_ventana', $resumen);
        $this->assertArrayHasKey('cobertura_p25_p75', $resumen);
        $this->assertSame(70.0, $resumen['cobertura_esperada']);
        $this->assertSame(50, $resumen['cobertura_p25_p75_nominal']);
        $this->assertGreaterThan(0, $resumen['n']);
    }
}
