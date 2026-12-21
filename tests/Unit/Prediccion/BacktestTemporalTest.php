<?php

namespace Tests\Unit\Prediccion;

use App\Database\DBPrediccion;
use App\Prediccion\BacktestTemporal;
use App\Prediccion\Estadistica;
use Tests\TestCase;

/**
 * BACKTEST TEMPORAL POR SEGMENTO (ítem #4): la parte pura del cálculo.
 *
 * La métrica que importa es la COBERTURA de la ventana que publica el API
 * (`[rápido, tardado]` contra la `ventana_cobertura` prometida) y la de la banda
 * p25–p75 del hueco calibrado (contra su 50 % nominal), aparte del error.
 */
class BacktestTemporalTest extends TestCase
{
    /** Fila mínima de backtest con lo que mira el resumen. */
    private function fila(array $valores = []): object
    {
        return (object) array_merge([
            'ventana_fuente' => 'residuos',
            'fuera_tope' => false,
            'error_min' => 0,
            'dentro' => true,
            'dentro_p25_p75' => true,
            'hito' => 'fin_descargue',
            'ruta' => 'RUT_A',
            'planta' => 'LOC_CARAL',
            'dia' => 1,
            'hora' => 9,
        ], $valores);
    }

    public function test_resumir_mide_error_y_cobertura_de_las_dos_bandas(): void
    {
        $filas = [
            // dentro de las dos bandas, a 10 min
            $this->fila(['error_min' => 10, 'dentro' => true, 'dentro_p25_p75' => true]),
            // dentro de la ventana, fuera del p25–p75, a 30 min
            $this->fila(['error_min' => -30, 'dentro' => true, 'dentro_p25_p75' => false,
                         'ventana_fuente' => 'p25_p75_hueco']),
            // fuera de todo, a 200 min
            $this->fila(['error_min' => 200, 'dentro' => false, 'dentro_p25_p75' => null]),
            // fuera del tope: no cuenta para nada
            $this->fila(['error_min' => 9999, 'dentro' => false, 'fuera_tope' => true]),
        ];

        $r = BacktestTemporal::resumir($filas, 70.0);

        $this->assertSame(3, $r['n'], 'la fila fuera del tope no entra');
        $this->assertSame(80, $r['mae']);        // (10 + 30 + 200) / 3
        $this->assertSame(60, $r['sesgo']);      // (10 - 30 + 200) / 3
        // ±1h y ±3h: entran 10 y -30 de 3 → 67 % en las dos tolerancias
        $this->assertSame(67, $r['pct_1h']);
        $this->assertSame(67, $r['pct_3h']);
        // la ventana publicada cubre 2 de 3
        $this->assertSame(67, $r['cobertura_ventana']);
        $this->assertSame(70.0, $r['cobertura_esperada'], 'la promesa sale de ventana_cobertura');
        // la banda p25–p75 sólo se evalúa en las filas que la tienen: 2 filas, 1 dentro
        $this->assertSame(2, $r['n_p25']);
        $this->assertSame(1, $r['dentro_p25']);
        $this->assertSame(50, $r['cobertura_p25_p75']);
        $this->assertSame(BacktestTemporal::COBERTURA_P25_P75_NOMINAL, $r['cobertura_p25_p75_nominal']);
        // de dónde salió la ventana publicada
        $this->assertSame(2, $r['fuentes']['residuos']);
        $this->assertSame(1, $r['fuentes']['p25_p75_hueco']);
    }

    public function test_resumir_sin_filas_no_inventa_nada(): void
    {
        $r = BacktestTemporal::resumir([], 70.0);

        $this->assertSame(0, $r['n']);
        $this->assertNull($r['mae']);
        $this->assertNull($r['cobertura_ventana'], 'sin n no hay porcentaje');
        $this->assertNull($r['cobertura_p25_p75']);
        $this->assertSame(0, $r['n_p25']);
    }

    public function test_dimensiones_agrupan_y_ordenan(): void
    {
        $filas = [
            $this->fila(['ruta' => 'RUT_B', 'dia' => 3, 'hora' => 14]),
            $this->fila(['ruta' => 'RUT_A', 'dia' => 1, 'hora' => 9]),
            $this->fila(['ruta' => 'RUT_A', 'dia' => 1, 'hora' => 9]),
        ];

        $d = BacktestTemporal::dimensiones($filas, 70.0);

        foreach (BacktestTemporal::DIMENSIONES as $dimension) {
            $this->assertArrayHasKey($dimension, $d, 'falta la dimensión ' . $dimension);
        }

        // ruta: de más casos a menos
        $this->assertSame(['RUT_A', 'RUT_B'], array_column($d['ruta']['filas'], 'clave'));
        $this->assertSame([2, 1], array_column($d['ruta']['filas'], 'n'));

        // día: orden natural (lunes antes que miércoles aunque tenga más casos)
        $this->assertSame(['lunes', 'miércoles'], array_column($d['dia']['filas'], 'clave'));

        // hora: natural, con formato de dos dígitos
        $this->assertSame(['09 h', '14 h'], array_column($d['hora']['filas'], 'clave'));

        // hito y planta salen de las filas
        $this->assertSame(['fin_descargue'], array_column($d['hito']['filas'], 'clave'));
        $this->assertSame(['LOC_CARAL'], array_column($d['planta']['filas'], 'clave'));

        // una fila por segmento trae TODAS las métricas del resumen
        $fila = $d['ruta']['filas'][0];
        $this->assertArrayHasKey('mae', $fila);
        $this->assertArrayHasKey('cobertura_ventana', $fila);
        $this->assertArrayHasKey('cobertura_p25_p75', $fila);
        $this->assertArrayHasKey('cobertura_esperada', $fila);
    }

    public function test_dimensiones_pueden_restringirse_y_truncarse(): void
    {
        $filas = [
            $this->fila(['ruta' => 'RUT_A']),
            $this->fila(['ruta' => 'RUT_B']),
            $this->fila(['ruta' => 'RUT_C']),
        ];

        $d = BacktestTemporal::dimensiones($filas, 70.0, ['dimensiones' => ['ruta'], 'max_filas' => 2]);

        $this->assertSame(['ruta'], array_keys($d));
        $this->assertCount(2, $d['ruta']['filas'], 'se trunca a las N más frecuentes');
        $this->assertSame(3, $d['ruta']['total'], 'pero se sabe cuántos segmentos hay');
    }

    public function test_clave_del_dia_y_de_la_hora(): void
    {
        $this->assertSame('lunes', BacktestTemporal::clave($this->fila(['dia' => 1]), 'dia'));
        $this->assertSame('domingo', BacktestTemporal::clave($this->fila(['dia' => 7]), 'dia'));
        $this->assertSame('09 h', BacktestTemporal::clave($this->fila(['hora' => 9]), 'hora'));
        $this->assertSame('sin ruta', BacktestTemporal::clave($this->fila(['ruta' => null]), 'ruta'));
    }

    public function test_el_hito_del_ancla_sale_del_catalogo_remanente(): void
    {
        // el backtest evalúa con el ancla cerrada (fin_descargue): el segmento
        // "hito" tiene ese valor; el catálogo del remanente condicional es el otro
        $this->assertArrayHasKey('inicio_ruta', DBPrediccion::HITOS_REMANENTE);
        $this->assertArrayNotHasKey('fin_descargue', DBPrediccion::HITOS_REMANENTE,
            'fin_descargue no tiene remanente: el viaje ya terminó');
    }

    public function test_la_contraccion_y_la_frescura_estan_disponibles_para_el_backtest(): void
    {
        // el backtest temporal apoya en elles: contracción de medias y el guardia
        // de frescura de los compilados
        $this->assertEqualsWithDelta(50.0, Estadistica::contraccion(0, 100, 8, 8), 1e-9,
            'n=8 con k=8 es la mitad');
        $this->assertEqualsWithDelta(40.0, Estadistica::contraccion(40, null, 8), 1e-9,
            'sin global queda el valor local');
        $this->assertNull(Estadistica::contraccion(null, 100, 8), 'sin local no inventa');
        $this->assertTrue(class_exists(\App\Prediccion\Frescura::class));
    }
}
