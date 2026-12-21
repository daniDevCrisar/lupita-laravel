<?php

namespace Tests\Feature\Api;

use App\Database\DBPrediccion;
use App\Prediccion\Estadistica;
use App\Prediccion\Servicio;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Cruce de las APIs compiladas con los tiempos de la placa/chofer:
 *  - viaje: compilado de la ruta mezclado con lo que esa placa tarda en ella;
 *  - cola y descargue: compilado por PLANTA cuando la ruta termina en una planta.
 */
class CruceFuentesTest extends TestCase
{
    public function test_el_viaje_de_una_placa_en_una_ruta_es_la_mediana_de_sus_viajes(): void
    {
        $hasta = Carbon::now();
        $desde = $hasta->copy()->subDays(120);

        $fila = DB::selectOne("
            SELECT placa, ruta_id, COUNT(*) AS n
            FROM referencias
            WHERE placa <> '' AND ruta_id IS NOT NULL AND ruta_id <> ''
              AND presenta_para_carga BETWEEN ? AND ?
              AND inicio_ruta IS NOT NULL AND qr_llegada_destino IS NOT NULL
            GROUP BY placa, ruta_id
            HAVING n >= 2
            ORDER BY n DESC
            LIMIT 1
        ", [$desde->toDateTimeString(), $hasta->toDateTimeString()]);

        if ($fila === null) {
            $this->markTestSkipped('no hay placa+ruta con dos viajes medidos');
        }

        $valores = [];
        foreach (DB::select("
            SELECT TIMESTAMPDIFF(MINUTE, inicio_ruta, qr_llegada_destino) AS e4
            FROM referencias
            WHERE placa = ? AND ruta_id = ? AND presenta_para_carga BETWEEN ? AND ?
              AND inicio_ruta IS NOT NULL AND qr_llegada_destino IS NOT NULL
        ", [$fila->placa, $fila->ruta_id, $desde->toDateTimeString(), $hasta->toDateTimeString()]) as $viaje) {
            $valor = (int) $viaje->e4;
            if ($valor >= 0 && $valor <= DBPrediccion::TOPE_ETAPA) {
                $valores[] = $valor;
            }
        }

        $viaje = DBPrediccion::viaje_placa((string) $fila->placa, (string) $fila->ruta_id, $desde, $hasta);

        $this->assertSame(count($valores), $viaje['n']);
        $this->assertSame((int) round((float) Estadistica::mediana($valores)), $viaje['mediana']);
    }

    public function test_la_cola_y_el_descargue_salen_del_compilado_por_planta(): void
    {
        $hasta = Carbon::now();
        $desde = $hasta->copy()->subDays(120);
        $etapas = DBPrediccion::etapas_por_ruta($desde, $hasta);
        $plantas = DBPrediccion::promedios_planta();
        $rutas = DBPrediccion::rutas();

        $ruta = null;
        $planta = null;
        foreach ($rutas as $id => $filaRuta) {
            $destino = (string) ($filaRuta->destino_id ?? '');
            $p = $destino !== '' ? ($plantas[$destino] ?? null) : null;
            if ($p === null || $p->prom_fuera_descarga_min === null || $p->prom_dentro_descarga_min === null) {
                continue;
            }
            // un compilado vencido no manda (item #6: frescura de compilados)
            if (\App\Prediccion\Frescura::medir($p->actualizado_en ?? null)->stale) {
                continue;
            }
            if (!isset($etapas[(string) $id])) {
                continue;
            }
            $ruta = (string) $id;
            $planta = $p;
            break;
        }

        if ($ruta === null) {
            $this->markTestSkipped('no hay rutas que terminen en una planta con descarga compilada y vigente');
        }

        // el valor NO es el compilado crudo: se ENCOGE hacia la mediana global de
        // las referencias (item #5: contracción jerárquica, w = n/(n+k))
        $global = $this->medianaGlobal($desde, $hasta);
        $n = (int) ($planta->viajes_descarga ?? $planta->viajes ?? 0);

        $esperadoE5 = (int) round((float) Estadistica::contraccion(
            (float) $planta->prom_fuera_descarga_min, $global['e5'], $n));
        $esperadoE6 = (int) round((float) Estadistica::contraccion(
            (float) $planta->prom_dentro_descarga_min, $global['e6'], $n));

        $this->assertSame($esperadoE5, $etapas[$ruta]['e5'], 'e5 = compilado de planta encogido hacia el global');
        $this->assertSame($esperadoE6, $etapas[$ruta]['e6'], 'e6 = compilado de planta encogido hacia el global');
    }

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

    public function test_el_cruce_del_viaje_premia_a_la_placa_con_muestra(): void
    {
        // compilado 1.185 (19 h 45) y una placa que hace 2.106 en esa ruta: con
        // 5 viajes propios la mezcla queda en 1.761, no en el promedio de la flota
        $this->assertSame(1761, Servicio::mezclar_viaje(1185, 2106, 5, 3));
    }
}
