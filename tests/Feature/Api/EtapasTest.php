<?php

namespace Tests\Feature\Api;

use App\Database\DBPrediccion;
use App\Prediccion\Estadistica;
use App\Prediccion\Frescura;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Etapas E2..E6 por ruta (con los items #5 y #6 del plan de mejoras):
 *  - el VIAJE (e4) sale del compilado del módulo de tiempos
 *    (`tiempos_ruta_promedio`) SOLO si el compilado está vigente (`Frescura`,
 *    14 días) y `usar_compilados` está en true; si no, sale de las referencias;
 *  - el resto de las etapas son MEDIANAS de `referencias` (no promedios, que los
 *    inflan las colas de 20 h y los viajes raros);
 *  - TODO valor local (mediana de la ruta o compilado) se ENCOGE hacia la mediana
 *    global de su etapa con `Estadistica::contraccion` (w = n/(n+k), k = 8): una
 *    ruta con pocas muestras no manda con su número crudo.
 */
class EtapasTest extends TestCase
{
    /** Mediana global (todas las rutas) de cada etapa en la ventana: la misma que usa etapas_por_ruta. */
    private function medianaGlobal(Carbon $desde, Carbon $hasta): array
    {
        $valores = ['e2' => [], 'e3' => [], 'e4' => [], 'e5' => [], 'e6' => []];

        $filas = DB::select("
            SELECT TIMESTAMPDIFF(MINUTE, presenta_para_carga, inicio_de_carga) AS e2,
                   TIMESTAMPDIFF(MINUTE, inicio_de_carga, inicio_ruta) AS e3,
                   TIMESTAMPDIFF(MINUTE, inicio_ruta, qr_llegada_destino) AS e4,
                   TIMESTAMPDIFF(MINUTE, qr_llegada_destino, inicio_descargue) AS e5,
                   TIMESTAMPDIFF(MINUTE, inicio_descargue, fin_descargue) AS e6
            FROM referencias
            WHERE ruta_id IS NOT NULL AND ruta_id <> ''
              AND presenta_para_carga BETWEEN ? AND ?
        ", [$desde->toDateTimeString(), $hasta->toDateTimeString()]);

        foreach ($filas as $fila) {
            foreach (array_keys($valores) as $clave) {
                $valor = $fila->{$clave};
                if ($valor === null) {
                    continue;
                }
                $valor = (int) $valor;
                if ($valor >= 0 && $valor <= DBPrediccion::TOPE_ETAPA) {
                    $valores[$clave][] = $valor;
                }
            }
        }

        return array_map(static fn (array $lista) => Estadistica::mediana($lista), $valores);
    }

    public function test_el_viaje_sale_del_compilado_vigente_y_se_encoge_hacia_el_global(): void
    {
        $hasta = Carbon::now();
        $desde = $hasta->copy()->subDays(120);
        $etapas = DBPrediccion::etapas_por_ruta($desde, $hasta);
        $compilados = DBPrediccion::promedios_ruta();
        $global = $this->medianaGlobal($desde, $hasta);

        $ruta = null;
        $compilado = null;
        foreach ($etapas as $id => $fila) {
            $c = $compilados[(string) $id] ?? null;
            if ($c === null || (int) ($c->viajes ?? 0) < 3) {
                continue;
            }
            // un compilado vencido (más de Frescura::DIAS días) NO manda
            if (Frescura::medir($c->actualizado_en ?? null)->stale) {
                continue;
            }
            if (($fila['e4'] ?? null) === null) {
                continue;
            }
            $ruta = (string) $id;
            $compilado = $c;
            break;
        }

        if ($ruta === null) {
            $this->markTestSkipped('no hay rutas con compilado vigente y con refs en la ventana');
        }

        $esperado = (int) round((float) Estadistica::contraccion(
            (float) ($compilado->mediana_min ?? $compilado->prom_min),
            $global['e4'],
            (int) $compilado->viajes));

        $this->assertSame(
            $esperado,
            $etapas[$ruta]['e4'],
            'e4 = compilado del módulo de tiempos encogido hacia el global (w = n/(n+8))'
        );
    }

    public function test_sin_compilados_las_etapas_salen_solo_de_las_refs(): void
    {
        $hasta = Carbon::now();
        $desde = $hasta->copy()->subDays(120);

        // usar_compilados = false es lo que usa el backtest temporal: sin
        // tiempos_ruta_promedio ni tiempos_planta_promedio
        $etapas = DBPrediccion::etapas_por_ruta($desde, $hasta, false);
        $global = $this->medianaGlobal($desde, $hasta);

        $ruta = null;
        foreach ($etapas as $id => $fila) {
            if ((int) ($fila['n'] ?? 0) >= 40 && ($fila['e4'] ?? null) !== null) {
                $ruta = (string) $id;
                break;
            }
        }

        if ($ruta === null) {
            $this->markTestSkipped('no hay una ruta con muestra suficiente');
        }

        // e4 de las refs, sin compilado: mediana local encogida hacia el global
        $valores = [];
        foreach (DB::select("
            SELECT TIMESTAMPDIFF(MINUTE, inicio_ruta, qr_llegada_destino) AS e4
            FROM referencias
            WHERE ruta_id = ? AND presenta_para_carga BETWEEN ? AND ?
              AND inicio_ruta IS NOT NULL AND qr_llegada_destino IS NOT NULL
        ", [$ruta, $desde->toDateTimeString(), $hasta->toDateTimeString()]) as $fila) {
            $valor = (int) $fila->e4;
            if ($valor >= 0 && $valor <= DBPrediccion::TOPE_ETAPA) {
                $valores[] = $valor;
            }
        }

        $this->assertNotSame([], $valores);
        $this->assertSame(
            (int) round((float) Estadistica::contraccion(Estadistica::mediana($valores), $global['e4'], count($valores))),
            $etapas[$ruta]['e4'],
            'sin compilados, e4 es la mediana de las refs encogida hacia el global'
        );

        // e2 (presenta -> inicio de carga) no tiene compilado de ruta: sin
        // compilados de planta tiene que ser la MEDIANA de las refs, no el promedio
        $valoresE2 = [];
        foreach (DB::select("
            SELECT TIMESTAMPDIFF(MINUTE, presenta_para_carga, inicio_de_carga) AS e2
            FROM referencias
            WHERE ruta_id = ? AND presenta_para_carga BETWEEN ? AND ?
              AND inicio_de_carga IS NOT NULL
        ", [$ruta, $desde->toDateTimeString(), $hasta->toDateTimeString()]) as $fila) {
            $valor = (int) $fila->e2;
            if ($valor >= 0 && $valor <= DBPrediccion::TOPE_ETAPA) {
                $valoresE2[] = $valor;
            }
        }

        if ($valoresE2 !== [] && ($etapas[$ruta]['e2'] ?? null) !== null) {
            $this->assertSame(
                (int) round((float) Estadistica::contraccion(
                    Estadistica::mediana($valoresE2), $global['e2'], count($valoresE2))),
                $etapas[$ruta]['e2'],
                'sin compilados, e2 es la mediana de las refs encogida hacia el global'
            );
        }
    }
}
