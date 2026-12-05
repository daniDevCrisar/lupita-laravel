@extends('layouts.app')

@section('title', 'Aciertos del modelo GBR')

@section('content')
    @php
        $b = $aciertos;
        $fmtMin = function ($min) {
            if ($min === null) {
                return '—';
            }
            $abs = (int) round(abs($min));
            $texto = $abs >= 60
                ? intdiv($abs, 60) . ' h ' . str_pad((string) ($abs % 60), 2, '0', STR_PAD_LEFT) . ' min'
                : $abs . ' min';
            return ($min < 0 ? '-' : '') . $texto;
        };
        $signo = function ($min) use ($fmtMin) {
            if ($min === null) {
                return '—';
            }
            return ($min > 0 ? '+' : ($min < 0 ? '-' : '')) . $fmtMin(abs($min));
        };
        $colorError = function ($min) {
            if ($min === null) {
                return 'secondary';
            }
            $abs = abs($min);
            return $abs <= 60 ? 'success' : ($abs <= 180 ? 'warning text-dark' : ($abs <= 720 ? 'info text-dark' : 'danger'));
        };
        $coloresBanda = ['0_24h' => 'success', '24_72h' => 'info text-dark', '72h_mas' => 'warning text-dark'];
        $num = fn ($valor) => $valor === null ? '—' : number_format((float) $valor, 2, ',', '.');
        $pct = fn ($valor) => $valor === null ? '—' : number_format((float) $valor, 1, ',', '.') . '%';
        $bandasOrden = array_values(array_intersect(\App\Prediccion\ModeloGbr::BANDAS, $b->bandas));
        $rango = 'toda la historia';
        if ($b->desde !== null && $b->hasta !== null) {
            $rango = $b->desde->format('d/m/Y') . ' – ' . $b->hasta->format('d/m/Y');
        } elseif ($b->desde !== null) {
            $rango = 'desde ' . $b->desde->format('d/m/Y');
        } elseif ($b->hasta !== null) {
            $rango = 'hasta ' . $b->hasta->format('d/m/Y');
        }
    @endphp

    <div class="row mb-2">
        <div class="col-12">
            <h1><i class="bi bi-bullseye"></i> Aciertos del modelo GBR</h1>
            <p class="text-muted small mb-1">
                Se replica el criterio de evaluaci&oacute;n del entrenamiento: las refs se ordenan por
                <strong>placa</strong> y <code>presenta_para_carga</code>; cada ref se compara contra la ref
                inmediatamente anterior de la misma placa. Del viaje ancla se toma el
                <strong>primer hito disponible</strong> en el orden
                <code>fin_descargue</code>, <code>inicio_descargue</code>, <code>qr_llegada_destino</code>,
                <code>inicio_ruta</code>, <code>fin_de_carga</code>, <code>inicio_de_carga</code>,
                <code>presenta_para_carga</code>.
            </p>
            <p class="text-muted small mb-0">
                El error es <code>predicho − real</code>. La banda autom&aacute;tica se elige con el horizonte real y
                se calculan los seis escenarios. El KPI descarta errores absolutos mayores a
                <strong>10080 minutos (7 d&iacute;as)</strong>, igual que el entrenamiento.
                <a href="{{ route('lupita.prediccion.modelo') }}">&larr; Probar un par ancla &rarr; ref</a>
                &middot;
                <a href="{{ route('lupita.prediccion.aciertos') }}">Aciertos del motor viejo &rarr;</a>
                &middot;
                <a href="{{ route('lupita.prediccion.comparacion') }}">Comparar actual vs GBR &rarr;</a>
            </p>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route('lupita.prediccion.modelo.aciertos') }}" class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label">Desde</label>
                    <input type="date" name="fecha_inicio" class="form-control" value="{{ $filtros['desde'] }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Hasta</label>
                    <input type="date" name="fecha_fin" class="form-control" value="{{ $filtros['hasta'] }}">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Placa</label>
                    <input type="text" name="placa" class="form-control" value="{{ $filtros['placa'] }}" maxlength="20">
                </div>
                <div class="col-md-2">
                    <label class="form-label" title="Automática = la banda que corresponde al horizonte real de cada fila">Banda</label>
                    <select name="banda" class="form-select">
                        <option value="auto" @selected($filtros['banda'] === 'auto')>Autom&aacute;tica</option>
                        @foreach($bandas as $clave => $etiqueta)
                            <option value="{{ $clave }}" @selected($filtros['banda'] === $clave)>{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Escenario</label>
                    <select name="escenario" class="form-select">
                        @foreach($escenarios as $clave => $etiqueta)
                            <option value="{{ $clave }}" @selected($b->escenario === $clave)>{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" title="Cuántas refs se evalúan (las más recientes)">Refs a evaluar</label>
                    <select name="limite" class="form-select">
                        @foreach(\App\Http\Controllers\PrediccionController::FILAS_ACIERTOS as $opcion)
                            <option value="{{ $opcion }}" @selected((int) $filtros['limite'] === $opcion)>
                                {{ $opcion === 0 ? 'Hasta 2000 (todas)' : $opcion }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" name="solo_validos" value="1"
                               id="solo_validos" @checked($solo_validos ?? false)>
                        <label class="form-check-label small" for="solo_validos">
                            Ocultar filas fuera del KPI del escenario elegido
                        </label>
                    </div>
                    <button class="btn btn-primary w-100 mt-2"><i class="bi bi-arrow-repeat"></i> Correr la tabla</button>
                    <div class="text-muted" style="font-size:.7rem">
                        @if(($calculo_ms ?? 0) > 250)
                            calculada ahora en {{ number_format(($calculo_ms ?? 0) / 1000, 1, ',', '.') }} s ·
                        @else
                            servida de cach&eacute; (menos de 10 min) ·
                        @endif
                        <a href="{{ route('lupita.prediccion.modelo.aciertos', array_merge(request()->query(), ['refrescar' => 1])) }}">
                            recalcular
                        </a>
                    </div>
                </div>
            </form>
        </div>
    </div>

    <div class="row g-3 mb-3">
        <div class="col-12">
            <div class="card border-primary">
                <div class="card-header bg-primary text-white"><strong>KPI por banda y escenario</strong></div>
                <div class="card-body py-2">
                    <div class="small text-muted mb-2">
                        Rango: <strong>{{ $rango }}</strong>
                        &middot; {{ $b->evaluadas }} pares evaluados de {{ $b->total_candidatos }} candidatos
                        &middot; tope KPI {{ $b->tope_kpi_min }} min
                        @if($b->sin_ancla > 0)
                            &middot; <span class="badge bg-dark">{{ $b->sin_ancla }} sin ancla</span>
                        @endif
                        @if($b->horizonte_negativo > 0)
                            &middot; <span class="badge bg-dark">{{ $b->horizonte_negativo }} horizonte negativo</span>
                        @endif
                        @if($b->fallos > 0)
                            &middot; <span class="badge bg-danger">{{ $b->fallos }} con error</span>
                        @endif
                        @if($b->fuera_kpi > 0)
                            &middot; <span class="badge bg-warning text-dark">{{ $b->fuera_kpi }} fuera del KPI ({{ $b->escenario }})</span>
                        @endif
                        &middot; banda
                        @if($b->banda_forzada === null)
                            autom&aacute;tica por fila
                        @else
                            forzada <span class="badge bg-{{ $coloresBanda[$b->banda_forzada] ?? 'secondary' }}">{{ $b->banda_forzada }}</span>
                        @endif
                    </div>

                    <div class="table-responsive">
                        <table class="table table-sm table-bordered align-middle mb-0">
                            <thead class="table-light">
                                <tr>
                                    <th rowspan="2" class="align-middle">Banda</th>
                                    <th rowspan="2" class="align-middle">Escenario</th>
                                    <th rowspan="2" class="text-end align-middle">n</th>
                                    <th rowspan="2" class="text-end align-middle">n KPI</th>
                                    <th rowspan="2" class="text-end align-middle">MAE</th>
                                    <th rowspan="2" class="text-end align-middle">Mediana abs</th>
                                    <th rowspan="2" class="text-end align-middle">Sesgo</th>
                                    <th rowspan="2" class="text-end align-middle">P90 abs</th>
                                    <th rowspan="2" class="text-end align-middle">Peor abs</th>
                                    <th colspan="6" class="text-center">% dentro de tolerancia</th>
                                </tr>
                                <tr>
                                    <th class="text-end">±30m</th>
                                    <th class="text-end">±1h</th>
                                    <th class="text-end">±2h</th>
                                    <th class="text-end">±3h</th>
                                    <th class="text-end">±6h</th>
                                    <th class="text-end">±12h</th>
                                </tr>
                            </thead>
                            <tbody>
                                @forelse($bandasOrden as $banda)
                                    @foreach($escenarios as $clave => $etiqueta)
                                        @php $k = $b->kpis[$banda][$clave] ?? null; @endphp
                                        <tr class="{{ $clave === $b->escenario ? 'table-primary' : '' }}">
                                            @if($loop->first)
                                                <td rowspan="{{ count($escenarios) }}" class="align-middle">
                                                    <span class="badge bg-{{ $coloresBanda[$banda] ?? 'secondary' }}">{{ $banda }}</span>
                                                </td>
                                            @endif
                                            <td>{{ $etiqueta }}</td>
                                            <td class="text-end">{{ $k->n ?? 0 }}</td>
                                            <td class="text-end">{{ $k->n_validos ?? 0 }}</td>
                                            <td class="text-end text-nowrap">{{ $num($k->mae_min ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $num($k->mediana_abs_min ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $num($k->sesgo_min ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $num($k->p90_abs_min ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $num($k->peor_abs_min ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $pct($k->pct_30 ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $pct($k->pct_60 ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $pct($k->pct_120 ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $pct($k->pct_180 ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $pct($k->pct_360 ?? null) }}</td>
                                            <td class="text-end text-nowrap">{{ $pct($k->pct_720 ?? null) }}</td>
                                        </tr>
                                    @endforeach
                                @empty
                                    <tr>
                                        <td colspan="15" class="text-center text-muted py-3">
                                            Sin pares evaluables con estos filtros.
                                        </td>
                                    </tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    <div class="small text-muted mt-2">
                        n = pares con error calculable. n KPI = errores absolutos &le; {{ $b->tope_kpi_min }} min.
                        MAE, mediana, P90 y peor usan solo n KPI; el sesgo usa todos los errores.
                        Los minutos negativos indican que el modelo predijo antes que la realidad.
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card">
        <div class="card-header d-flex flex-wrap justify-content-between gap-2">
            <div>
                <strong>Detalle de pares evaluados</strong>
                <div class="small text-muted">
                    <span class="text-success fw-bold">Real</span> = <code>referencias.presenta_para_carga</code>.
                    Cada columna de escenario muestra la presenta estimada y el error contra la real.
                </div>
            </div>
            <span class="small text-muted">
                @if(($filas_candidatas ?? 0) > count($filas_tabla ?? []))
                    <span class="badge bg-light text-dark">
                        mostrando {{ count($filas_tabla ?? []) }} de {{ $filas_candidatas }}
                    </span>
                @else
                    {{ count($filas_tabla ?? []) }} filas
                @endif
            </span>
        </div>

        <div class="table-responsive">
            <table class="table table-sm table-hover mb-0 align-middle">
                <thead class="table-light">
                <tr>
                    <th>Ref<br><span class="fw-normal small">ancla</span></th>
                    <th>Placa</th>
                    <th>Ancla<br><span class="fw-normal small">hito real</span></th>
                    <th>Horizonte</th>
                    <th>Banda</th>
                    <th class="text-success">Real</th>
                    @foreach($escenarios as $clave => $etiqueta)
                        <th class="{{ $clave === $b->escenario ? 'table-primary' : '' }}">
                            {{ $etiqueta }}
                            @if($clave === $b->escenario)
                                <div class="fw-normal small">elegido</div>
                            @endif
                        </th>
                    @endforeach
                    <th>Ruta / planta</th>
                    <th>Conductor</th>
                    <th></th>
                </tr>
                </thead>
                <tbody>
                @forelse($filas_tabla as $fila)
                    @php
                        $errorElegido = $fila->escenarios[$b->escenario]->error_min ?? null;
                        $fueraKpi = $errorElegido !== null && abs($errorElegido) > $b->tope_kpi_min;
                    @endphp
                    <tr class="{{ $fueraKpi ? 'table-secondary' : '' }}">
                        <td>
                            <code>{{ $fila->ref }}</code>
                            <div class="text-muted" style="font-size:.7rem">&larr; {{ $fila->ancla_ref }}</div>
                            @if($fueraKpi)
                                <span class="badge bg-secondary" title="Fuera del KPI del escenario elegido">
                                    fuera del KPI
                                </span>
                            @endif
                        </td>
                        <td class="small">{{ $fila->placa }}</td>
                        <td class="small text-nowrap">
                            {{ $fila->ancla->format('d/m H:i') }}
                            <div class="text-muted" style="font-size:.7rem">{{ $fila->hito }}</div>
                        </td>
                        <td class="small text-nowrap">{{ $fmtMin($fila->horizonte_min) }}</td>
                        <td>
                            <span class="badge bg-{{ $coloresBanda[$fila->banda] ?? 'secondary' }}">{{ $fila->banda }}</span>
                            @if($fila->banda_auto !== $fila->banda)
                                <div class="text-muted" style="font-size:.65rem">auto: {{ $fila->banda_auto }}</div>
                            @endif
                        </td>
                        <td class="small text-success fw-bold text-nowrap">{{ $fila->real->format('d/m/Y H:i') }}</td>
                        @foreach($escenarios as $clave => $etiqueta)
                            @php
                                $escenarioFila = $fila->escenarios[$clave] ?? null;
                                $error = $escenarioFila->error_min ?? null;
                            @endphp
                            <td class="small text-nowrap {{ $clave === $b->escenario ? 'table-primary' : '' }}">
                                <div>{{ $escenarioFila?->presenta->format('d/m H:i') ?? '—' }}</div>
                                <span class="badge bg-{{ $colorError($error) }}">{{ $signo($error) }}</span>
                            </td>
                        @endforeach
                        <td class="small">
                            <code>{{ $fila->ruta_elegida ?? 'global' }}</code>
                            <div class="text-muted" style="font-size:.7rem">
                                ruta {{ $fila->ruta ?? '—' }} · planta {{ $fila->planta ?? '—' }}
                            </div>
                        </td>
                        <td class="small">{{ $fila->conductor ?? '—' }}</td>
                        <td class="small text-nowrap">
                            <a class="btn btn-sm btn-outline-primary py-0 px-1"
                               href="{{ route('lupita.prediccion.modelo', ['ancla' => $fila->ancla_ref, 'ref' => $fila->ref, 'banda' => $filtros['banda'], 'escenario' => $b->escenario]) }}"
                               title="Abrir el detalle de esta predicción">
                                <i class="bi bi-search"></i>
                            </a>
                        </td>
                    </tr>
                @empty
                    <tr>
                        <td colspan="{{ 9 + count($escenarios) }}" class="text-center text-muted py-3">
                            Sin referencias evaluables con estos filtros (prob&aacute; otro rango, m&aacute;s filas o sin placa).
                        </td>
                    </tr>
                @endforelse
                </tbody>
            </table>
        </div>
    </div>
@endsection
