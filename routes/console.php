<?php

use App\Database\DBPrediccion;
use App\Prediccion\Calibracion;
use App\Prediccion\Parametros;
use App\Prediccion\Servicio;
use Carbon\Carbon;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Qué datos hay realmente para predecir la hora de presenta para carga: sin
// estos números la tabla de aciertos no se puede interpretar (y el servidor,
// que no tiene consola, los lee con este mismo comando por SSH).
Artisan::command('prediccion:diagnostico {--dias=120}', function () {
    $dias = max(1, (int) $this->option('dias'));

    try {
        $datos = DBPrediccion::diagnostico($dias);
    } catch (\Throwable $e) {
        $this->error('Sin base de datos: ' . $e->getMessage());

        return 0;
    }

    $this->line(DBPrediccion::texto_diagnostico($datos, $dias));

    return 0;
})->purpose('Mide qué datos hay para predecir la hora de presenta para carga');

// Calibración del motor: corre la tabla de aciertos con varias combinaciones de
// parámetros sobre un tramo y elige la que mejor predice, comprobando después
// contra el tramo final (validación) que no se eligió por casualidad.
//
// El servidor no tiene consola: esto se corre en local (o por SSH con el mismo
// comando) y los valores elegidos se aplican con --aplicar, que los guarda en
// `prediccion_config` — la pantalla los lee de ahí sin tocar código.
Artisan::command(
    'prediccion:calibrar
     {--desde= : inicio del tramo de entrenamiento (Y-m-d)}
     {--hasta= : fin de todo el tramo (Y-m-d, por defecto hoy)}
     {--validar-desde= : inicio de la validación (por defecto los últimos 7 días)}
     {--validar-hasta= : fin de la validación (por defecto = --hasta)}
     {--limite=200 : filas por corrida}
     {--metrica=mae : mae | pct_1h | pct_3h | pct_ventana}
     {--n-minimo=20 : filas mínimas para que una corrida cuente}
     {--rejilla= : JSON con la rejilla, ej. {"spread_cadena":[0.2,0.3,0.5]}}
     {--preset= : rejilla con nombre: viaje | ventana | hueco (ver Calibracion::PRESETS)}
     {--aplicar : guarda los mejores valores en prediccion_config}',
    function () {
        $fecha = function (?string $valor, bool $fin = false): ?Carbon {
            $valor = trim((string) $valor);
            if ($valor === '') {
                return null;
            }

            try {
                $carbon = Carbon::parse($valor);
            } catch (\Throwable $e) {
                return null;
            }

            return $fin ? $carbon->endOfDay() : $carbon->startOfDay();
        };

        $hasta = $fecha($this->option('hasta'), true) ?? Carbon::now()->endOfDay();
        $desde = $fecha($this->option('desde')) ?? $hasta->copy()->subDays(29)->startOfDay();
        $valDesde = $fecha($this->option('validar-desde')) ?? $hasta->copy()->subDays(6)->startOfDay();
        $valHasta = $fecha($this->option('validar-hasta'), true) ?? $hasta->copy();
        $entHasta = $valDesde->copy()->subDay()->endOfDay();

        if ($desde->greaterThan($entHasta)) {
            $this->error('La ventana de entrenamiento quedó vacía: --desde ' . $desde->toDateString()
                . ' tiene que ser anterior a --validar-desde ' . $valDesde->toDateString() . '.');

            return 1;
        }
        if ($valDesde->greaterThan($valHasta)) {
            [$valDesde, $valHasta] = [$valHasta->copy()->startOfDay(), $valDesde->copy()->endOfDay()];
        }

        $metrica = (string) $this->option('metrica');
        if (!isset(Calibracion::METRICAS[$metrica])) {
            $this->error('Métrica desconocida: ' . $metrica . '. Usá: ' . implode(', ', array_keys(Calibracion::METRICAS)));

            return 1;
        }

        $limite = max(10, min(1000, (int) $this->option('limite')));
        $nMinimo = max(1, (int) $this->option('n-minimo'));

        $rejilla = Calibracion::REJILLA;

        // rejilla con nombre: no hace falta escribir JSON en la consola
        $preset = trim((string) $this->option('preset'));
        if ($preset !== '') {
            if (!isset(Calibracion::PRESETS[$preset])) {
                $this->error('--preset desconocido: ' . $preset . '. Usá: '
                    . implode(', ', array_keys(Calibracion::PRESETS)));

                return 1;
            }
            $rejilla = Calibracion::PRESETS[$preset];
        }

        $json = trim((string) $this->option('rejilla'));
        if ($json !== '') {
            $rejilla = json_decode($json, true);
            if (!is_array($rejilla)) {
                // comodidad para la consola: aceptar comillas simples
                $rejilla = json_decode(str_replace("'", '"', $json), true);
            }
            if (!is_array($rejilla) || $rejilla === []) {
                $this->error('--rejilla tiene que ser un JSON con listas, ej. {"spread_cadena":[0.2,0.3,0.5]} '
                    . '(con comillas dobles, o simples si la consola se las come)');

                return 1;
            }
        }

        $base = Parametros::cargar();

        // una clave que no existe en la configuración no movería nada: mejor decirlo
        $desconocidas = array_diff(array_keys($rejilla), array_keys((array) $base));
        if ($desconocidas !== []) {
            $this->error('Claves desconocidas en --rejilla: ' . implode(', ', $desconocidas)
                . '. Las que existen: ' . implode(', ', array_keys((array) $base)));

            return 1;
        }

        try {
            $combos = Calibracion::combinaciones($rejilla);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }

        $filtrosEnt = ['desde' => $desde->toDateString(), 'hasta' => $entHasta->toDateString(), 'limite' => $limite];
        $filtrosVal = ['desde' => $valDesde->toDateString(), 'hasta' => $valHasta->toDateString(), 'limite' => $limite];

        $this->line('Entrenamiento: ' . $desde->toDateString() . ' → ' . $entHasta->toDateString()
            . ' · validación: ' . $valDesde->toDateString() . ' → ' . $valHasta->toDateString()
            . ' · ' . $limite . ' filas por corrida');
        $this->line('Métrica: ' . $metrica . ' (' . Calibracion::METRICAS[$metrica]['etiqueta'] . ') · '
            . count($combos) . ' combinaciones');
        $this->newLine();

        // referencia: los parámetros que están en uso ahora mismo
        $actualEnt = Servicio::backtest($filtrosEnt, $base);
        $actualVal = Servicio::backtest($filtrosVal, $base);

        $resultados = [];
        $saltados = [];
        $this->output->progressStart(count($combos));

        foreach ($combos as $valores) {
            $parametros = Calibracion::con($base, $valores);

            try {
                $ent = Servicio::backtest($filtrosEnt, $parametros);
                $val = Servicio::backtest($filtrosVal, $parametros);
            } catch (\Throwable $e) {
                $saltados[] = Calibracion::etiqueta($valores) . ': ' . $e->getMessage();
                $this->output->progressAdvance();

                continue;
            }

            $resultados[] = (object) [
                'valores' => $valores,
                'etiqueta' => Calibracion::etiqueta($valores),
                'entrenamiento' => $ent->resumen_motor,
                'validacion' => $val->resumen_motor,
            ];

            $this->output->progressAdvance();
        }

        $this->output->progressFinish();
        $this->newLine();

        foreach ($saltados as $aviso) {
            $this->warn('Se salteó ' . $aviso);
        }

        if ($resultados === []) {
            $this->error('No terminó ninguna corrida: revisá la base y el rango.');

            return 1;
        }

        $filas = [];
        foreach ($resultados as $resultado) {
            $filas[] = [$resultado, Calibracion::puntaje($resultado->validacion, $metrica)];
        }

        usort($filas, fn (array $a, array $b) => $a[1] <=> $b[1]);

        $numero = function ($valor): string {
            return $valor === null ? '—' : (string) (int) round((float) $valor);
        };

        $tabla = [];
        foreach (array_slice($filas, 0, 15) as $i => [$resultado, $puntaje]) {
            $ent = $resultado->entrenamiento;
            $val = $resultado->validacion;
            $tabla[] = [
                $i + 1,
                $resultado->etiqueta,
                $numero($ent->mae_min ?? null),
                (int) ($ent->n ?? 0),
                $numero($val->mae_min ?? null),
                (int) ($val->n ?? 0),
                $numero($val->pct_180 ?? null),
                $numero($val->pct_ventana ?? null),
                $puntaje === INF ? '—' : round($puntaje, 1),
            ];
        }

        $this->table(
            ['#', 'parámetros', 'MAE ent', 'n ent', 'MAE val', 'n val', '±3 h val', '% ventana val', 'puntaje'],
            $tabla
        );

        // referencia: los parámetros que están en uso ahora mismo (sólo las
        // claves que se están moviendo, no las 17 de la configuración)
        $etiquetaBase = [];
        foreach (array_keys($rejilla) as $clave) {
            $etiquetaBase[$clave] = $base->{$clave} ?? null;
        }

        $this->line('Ahora mismo (' . Calibracion::etiqueta($etiquetaBase) . '):');
        $this->line('  entrenamiento: MAE ' . $numero($actualEnt->resumen_motor->mae_min ?? null)
            . ' · ±3 h ' . $numero($actualEnt->resumen_motor->pct_180 ?? null) . '%'
            . ' · % ventana ' . $numero($actualEnt->resumen_motor->pct_ventana ?? null) . '%'
            . ' (n=' . (int) ($actualEnt->resumen_motor->n ?? 0) . ')');
        $this->line('  validación:    MAE ' . $numero($actualVal->resumen_motor->mae_min ?? null)
            . ' · ±3 h ' . $numero($actualVal->resumen_motor->pct_180 ?? null) . '%'
            . ' · % ventana ' . $numero($actualVal->resumen_motor->pct_ventana ?? null) . '%'
            . ' (n=' . (int) ($actualVal->resumen_motor->n ?? 0) . ')');

        $mejor = Calibracion::mejor($resultados, $metrica, true, $nMinimo);
        if ($mejor === null) {
            $this->warn('Ninguna corrida llegó a ' . $nMinimo . ' filas en la validación: no hay con qué elegir. '
                . 'Mirá la tabla de aciertos con ese rango.');

            return 1;
        }

        $this->newLine();
        $this->info('Mejor combinación: ' . $mejor->etiqueta);
        $this->line('  validación: MAE ' . $numero($mejor->validacion->mae_min ?? null)
            . ' · ±3 h ' . $numero($mejor->validacion->pct_180 ?? null) . '%'
            . ' · % ventana ' . $numero($mejor->validacion->pct_ventana ?? null) . '%'
            . ' (n=' . (int) ($mejor->validacion->n ?? 0) . ')');

        $puntajeActual = Calibracion::puntaje($actualVal->resumen_motor, $metrica);
        $puntajeMejor = Calibracion::puntaje($mejor->validacion, $metrica);
        if ($puntajeActual !== INF && $puntajeMejor !== INF) {
            $this->line('  contra los parámetros actuales: ' . round($puntajeMejor - $puntajeActual, 1)
                . ' puntos de "' . $metrica . '" (negativo = mejor)');
        }

        if ($this->option('aplicar')) {
            try {
                Parametros::guardar($mejor->valores);
                $this->info('Guardado en `prediccion_config`: ' . Calibracion::etiqueta($mejor->valores));
            } catch (\Throwable $e) {
                $this->error('No se pudo guardar en `prediccion_config` (¿existe la tabla?): ' . $e->getMessage());

                return 1;
            }
        } else {
            $this->comment('No se guardó nada. Repetí con --aplicar para dejarlo en `prediccion_config`.');
        }

        return 0;
    }
)->purpose('Busca los parámetros del motor que mejor predicen (entrenamiento + validación)');

// Qué mecanismo del motor aporta y cuál resta. Corre la tabla de aciertos con cada
// variante (parámetros pisados en memoria, no toca prediccion_config) y muestra el
// MAE de cada una; después compara el motor contra reglas de una línea (mediana de
// la placa / del par de rutas) calculadas sólo con información pasada.
//
// El 14/11/2026 este comando mostró que el motor completo (MAE 1.568) era peor que
// la mediana simple de la placa (1.116) y que el factor de día restaba 131 min.
Artisan::command(
    'prediccion:ablacion
     {--desde= : inicio del tramo (Y-m-d, por defecto hace 90 días)}
     {--hasta= : fin del tramo (Y-m-d, por defecto hoy)}
     {--limite=600 : filas por corrida (más filas = más ruido pero más confianza)}
     {--recientes=20 : pares recientes para el baseline de la mediana}
     {--sin-baselines : sólo la tabla de ablaciones}',
    function () {
        $desde = (string) $this->option('desde') ?: Carbon::now()->subDays(90)->toDateString();
        $hasta = (string) $this->option('hasta') ?: Carbon::now()->toDateString();
        $limite = max(10, min(1000, (int) $this->option('limite')));

        $this->info('Ablación del motor · ' . $desde . ' -> ' . $hasta . ' · ' . $limite . ' filas por corrida');
        $this->comment('Los parámetros se pisan en memoria: no se guarda nada.');

        try {
            $tabla = \App\Prediccion\Ablacion::correr(
                ['desde' => $desde, 'hasta' => $hasta, 'limite' => $limite]);
        } catch (\Throwable $e) {
            $this->error('No se pudo correr la ablación: ' . $e->getMessage());

            return 1;
        }

        $this->newLine();
        $this->line(sprintf('  %-28s %6s %8s %7s %7s %8s %8s', 'variante', 'n', 'MAE', '&plusmn;3h', '&plusmn;6h', 'ventana', 'vs en uso'));
        foreach ($tabla['filas'] as $fila) {
            if ($fila['error'] !== null) {
                $this->warn(sprintf('  %-28s  no corrió: %s', $fila['nombre'], $fila['error']));

                continue;
            }

            $delta = $fila['delta'];
            $marca = $delta === null ? '' : ($delta < -1 ? 'mejor ' . number_format($delta, 0)
                : ($delta > 1 ? 'peor +' . number_format($delta, 0) : 'igual'));

            $this->line(sprintf('  %-28s %6d %8s %6s%% %6s%% %7s%% %8s',
                $fila['nombre'], $fila['n'], $fila['mae'] ?? '—',
                $fila['pct_180'] ?? '—', $fila['pct_360'] ?? '—', $fila['pct_ventana'] ?? '—', $marca));
        }

        $this->newLine();
        $this->comment('"vs en uso" es el MAE de la variante menos el de la primera fila: negativo = mejora.');

        if ($this->option('sin-baselines')) {
            return 0;
        }

        try {
            $base = \App\Prediccion\Ablacion::baselines(
                ['desde' => $desde, 'hasta' => $hasta, 'limite' => $limite], (int) $this->option('recientes'));
        } catch (\Throwable $e) {
            $this->error('No se pudieron calcular los baselines: ' . $e->getMessage());

            return 1;
        }

        $this->newLine();
        $this->info('Contra reglas de una línea (sólo información pasada a cada ancla):');
        $this->line(sprintf('  %-28s %6s %8s %7s', 'predictor', 'n', 'MAE', '&plusmn;3h'));
        foreach ($base['filas'] as $fila) {
            $this->line(sprintf('  %-28s %6d %8s %6s%%', $fila['nombre'], $fila['n'],
                $fila['mae'] ?? '—', $fila['pct_180'] ?? '—'));
        }
        $this->newLine();
        $this->comment('Si "motor completo" no le gana a "mediana de la placa", lo que se apiló arriba del '
            . 'calibrador está restando.');

        return 0;
    }
)->purpose('Mide qué mecanismo del motor aporta y cuál resta (y contra qué baseline)');

// BACKTEST TEMPORAL POR SEGMENTO (ítem #4): parte el rango en segmentos de días
// (sin random split) y en cada uno evalúa el motor con lo anterior a él — sin
// compilados de todo el histórico — midiendo error y cobertura de la ventana
// publicada y de la banda p25–p75 del hueco, por hito, ruta, planta, día y hora.
Artisan::command(
    'prediccion:backtest-temporal
     {--desde= : inicio del rango (Y-m-d; por defecto hace 90 días)}
     {--hasta= : fin del rango (Y-m-d; por defecto hoy)}
     {--dias=30 : días por segmento temporal}
     {--limite=200 : filas evaluadas por segmento}
     {--placa= : sólo esta placa}
     {--planta= : sólo esta planta de carga}
     {--horizonte=0 : tope de horizonte en horas (0 = sin tope)}',
    function () {
        $datos = \App\Prediccion\BacktestTemporal::correr([
            'desde' => $this->option('desde'),
            'hasta' => $this->option('hasta'),
            'dias' => (int) $this->option('dias'),
            'limite' => (int) $this->option('limite'),
            'placa' => (string) $this->option('placa'),
            'planta' => (string) $this->option('planta'),
            'horizonte_max_h' => (int) $this->option('horizonte'),
        ]);

        $p = $datos->parametros;
        $num = fn ($valor, $sufijo = '') => $valor === null ? '—' : $valor . $sufijo;

        $this->info('Backtest temporal por segmento (walk-forward, sin random split) '
            . $p->desde . ' → ' . $p->hasta . ' · segmentos de ' . $p->dias . ' días · '
            . 'compilados: ' . ($p->usar_compilados ? 'sí' : 'no'));
        $this->comment('La ventana publicada [rápido, tardado] promete cubrir '
            . $num($p->cobertura_esperada, ' %') . '; la banda p25–p75 del hueco, '
            . $num($p->cobertura_p25_p75_nominal, ' %') . ' nominal.');
        $this->newLine();

        $linea = function (string $etiqueta, array $r) {
            $this->line(sprintf(
                '  %-22s %5d %8s %7s %6s %6s %6s %7s %8s %6s',
                mb_substr($etiqueta, 0, 22),
                (int) $r['n'],
                $r['mae'] ?? '—',
                $r['sesgo'] ?? '—',
                isset($r['pct_1h']) ? $r['pct_1h'] . '%' : '—',
                isset($r['pct_3h']) ? $r['pct_3h'] . '%' : '—',
                isset($r['pct_6h']) ? $r['pct_6h'] . '%' : '—',
                isset($r['cobertura_ventana']) ? $r['cobertura_ventana'] . '%' : '—',
                isset($r['cobertura_p25_p75']) ? $r['cobertura_p25_p75'] . '%' : '—',
                (int) ($r['n_p25'] ?? 0)
            ));
        };

        $cabecera = function () {
            $this->line(sprintf('  %-22s %5s %8s %7s %6s %6s %6s %7s %8s %6s',
                'segmento', 'n', 'MAE', 'sesgo', '±1h', '±3h', '±6h', 'ventana', 'p25–p75', 'n p25'));
        };

        $this->comment('== Por segmento temporal ==');
        $cabecera();
        foreach ($datos->segmentos as $segmento) {
            $linea($segmento->desde . '→' . $segmento->hasta, $segmento->resumen);
        }
        $linea('TOTAL', $datos->global->resumen);

        foreach (['hito', 'ruta', 'planta', 'dia', 'hora'] as $dimension) {
            $bloque = $datos->global->dimensiones[$dimension] ?? null;
            if ($bloque === null) {
                continue;
            }

            $this->newLine();
            $this->comment('== ' . $bloque['titulo'] . ' (' . $bloque['total'] . ' segmentos) ==');
            $cabecera();
            foreach ($bloque['filas'] as $fila) {
                $linea($fila['clave'], $fila);
            }
        }

        $this->newLine();
        $this->comment('"ventana" = % de reales dentro de [rápido, tardado]; "p25–p75" = % de reales dentro de '
            . '[ancla + p25, ancla + p75] del hueco calibrado (nominal 50 %).');
        $this->comment('Si la cobertura real queda lejos de la prometida en un segmento, ahí es donde la API no '
            . 'cumple lo que dice.');

        return 0;
    }
)->purpose('Backtest temporal por segmento con cobertura de la ventana y de la banda p25–p75');
