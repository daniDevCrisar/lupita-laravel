@extends('layouts.app')

@section('title', 'Comparación motor actual vs GBR')

@section('content')
    @php
        $c = $comparacion;
        $r = $c->resumen;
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
        $num = fn ($valor) => $valor === null ? '—' : number_format((float) $valor, 2, ',', '.');
        $pct = fn ($valor) => $valor === null ? '—' : number_format((float) $valor, 1, ',', '.') . '%';
        $coloresBanda = ['0_24h' => 'success', '24_72h' => 'info text-dark', '72h_mas' => 'warning text-dark'];
        $rango = 'toda la historia';
        if ($c->desde !== null && $c->hasta !== null) {
            $rango = $c->desde->format('d/m/Y') . ' – ' . $c->hasta->format('d/m/Y');
        } elseif ($c->desde !== null) {
            $rango = 'desde ' . $c->desde->format('d/m/Y');
        } elseif ($c->hasta !== null) {
            $rango = 'hasta ' . $c->hasta->format('d/m/Y');
        }
    @endphp

    <div class="row mb-2">
        <div class="col-12">
            <h1><i class="bi bi-columns-gap"></i> Comparación: motor actual vs GBR</h1>
            <p class="text-muted small mb-1">
                Se eval&uacute;an <strong>las mismas referencias</strong> contra la misma
                <code>presenta_para_carga</code> real. El motor actual usa el <code>fin_descargue</code> del viaje
                anterior como ancla; el GBR usa el primer hito disponible del mismo viaje, que en estas filas es
                el <code>fin_descargue</code>. La comparaci&oacute;n se hace por referencia objetivo.
            </p>
            <p class="text-muted small mb-0">
                El error es <code>predicho − real</code>. Las m&eacute;tricas usan s&oacute;lo filas donde ambos tienen
                error y el error absoluto es &le; <strong>{{ $c->tope_kpi_min }} min (7 d&iacute;as)</strong>, el mismo
                tope del entrenamiento GBR. Si el l&iacute;mite es menor que las refs del rango, se eval&uacute;an las
                m&aacute;s recientes del motor actual.
                <a href="{{ route('lupita.prediccion.aciertos') }}">&larr; Aciertos del motor actual</a>
                &middot;
                <a href="{{ route('lupita.prediccion.modelo.aciertos') }}">Aciertos del GBR &rarr;</a>
            </p>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route('lupita.prediccion.comparacion') }}" class="row g-2 align-items-end">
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
                    <label class="form-label" title="Refs del motor actual que se evalúan (las más recientes)">Refs a evaluar</label>
                    <select name="limite" class="form-select">
                        @foreach(\App\Http\Controllers\PrediccionController::FILAS_ACIERTOS as $opcion)
                            <option value="{{ $opcion }}" @selected((int) $filtros['limite'] === $opcion)>
                                {{ $opcion === 0 ? 'Todas (' . \App\Prediccion\Servicio::TOPE_EVALUACION . ')' : $opcion }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label">Escenario GBR</label>
                    <select name="escenario" class="form-select">
                        @foreach($escenarios as $clave => $etiqueta)
                            <option value="{{ $clave }}" @selected($c->escenario === $clave)>{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-primary w-100"><i class="bi bi-arrow-repeat"></i> Comparar</button>
                    <div class="text-muted" style="font-size:.7rem">
                        @if(($calculo_ms ?? 0) > 250)
                            calculada ahora en {{ number_format(($calculo_ms ?? 0) / 1000, 1, ',', '.') }} s ·
                        @else
                            servida de cach&eacute; (menos de 10 min) ·
                        @endif
                        <a href="{{ route('lupita.prediccion.comparacion', array_merge(request()->query(), ['refrescar' => 1])) }}">
                            recalcular
                        </a>
                    </div>
                </div>
            </form>
            <div class="small text-muted mt-2">
                Rango: <strong>{{ $rango }}</strong>
                &middot; motor actual: {{ $c->actual_evaluadas }} refs evaluadas
                &middot; GBR: {{ $c->gbr_evaluadas }} pares evaluados
                &middot; comparables: <strong>{{ $c->comparables }}</strong>
                @if($c->sin_gbr > 0)
                    &middot; <span class="badge bg-dark">{{ $c->sin_gbr }} del motor actual sin par GBR</span>
                @endif
                @if($c->gbr_sin_actual > 0)
                    &middot; <span class="badge bg-secondary">{{ $c->gbr_sin_actual }} del GBR sin par actual</span>
                @endif
            </div>
        </div>
    </div>

    @if($c->comparables === 0)
        <div class="alert alert-warning">
            No hay referencias comparables con estos filtros. Prob&aacute; otro rango, m&aacute;s filas o sin placa.
        </div>
    @else
        <div class="row g-3 mb-3">
            <div class="col-lg-4">
                <div class="card h-100 border-primary">
                    <div class="card-header bg-primary text-white"><strong>Motor actual</strong></div>
                    <div class="card-body py-2">
                        <div class="fs-4 fw-bold">
                            {{ $fmtMin($r->actual->mae_min) }}
                            <span class="fs-6 fw-normal text-muted">MAE</span>
                        </div>
                        <div class="small text-muted">
                            n={{ $r->actual->n }}
                            &middot; sesgo {{ $signo($r->actual->sesgo_min) }}
                            &middot; mediana {{ $signo($r->actual->mediana_error_min) }}
                        </div>
                        <div class="mt-2 d-flex flex-wrap gap-1">
                            <span class="badge bg-success">&plusmn;1h {{ $pct($r->actual->pct_60) }}</span>
                            <span class="badge bg-info text-dark">&plusmn;3h {{ $pct($r->actual->pct_180) }}</span>
                            <span class="badge bg-warning text-dark">&plusmn;12h {{ $pct($r->actual->pct_720) }}</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card h-100 border-dark">
                    <div class="card-header bg-dark text-white">
                        <strong>GBR</strong>
                        <span class="small">· {{ $escenarios[$c->escenario] ?? $c->escenario }}</span>
                    </div>
                    <div class="card-body py-2">
                        <div class="fs-4 fw-bold">
                            {{ $fmtMin($r->gbr->mae_min) }}
                            <span class="fs-6 fw-normal text-muted">MAE</span>
                        </div>
                        <div class="small text-muted">
                            n={{ $r->gbr->n }}
                            &middot; sesgo {{ $signo($r->gbr->sesgo_min) }}
                            &middot; mediana {{ $signo($r->gbr->mediana_error_min) }}
                        </div>
                        <div class="mt-2 d-flex flex-wrap gap-1">
                            <span class="badge bg-success">&plusmn;1h {{ $pct($r->gbr->pct_60) }}</span>
                            <span class="badge bg-info text-dark">&plusmn;3h {{ $pct($r->gbr->pct_180) }}</span>
                            <span class="badge bg-warning text-dark">&plusmn;12h {{ $pct($r->gbr->pct_720) }}</span>
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-lg-4">
                <div class="card h-100 border-secondary">
                    <div class="card-header bg-secondary text-white"><strong>Resultado</strong></div>
                    <div class="card-body py-2">
                        <div class="fs-4 fw-bold">
                            @if($r->delta_mae_min === null)
                                —
                            @elseif($r->delta_mae_min > 0)
                                GBR mejora {{ $fmtMin($r->delta_mae_min) }}
                            @elseif($r->delta_mae_min < 0)
                                actual mejora {{ $fmtMin(abs($r->delta_mae_min)) }}
                            @else
                                empate en MAE
                            @endif
                        </div>
                        <div class="small text-muted">
                            diferencia de MAE (actual − GBR)
                        </div>
                        <div class="mt-2 d-flex flex-wrap gap-1">
                            <span class="badge bg-success">gana actual {{ $r->gana_actual }}</span>
                            <span class="badge bg-dark">gana GBR {{ $r->gana_gbr }}</span>
                            <span class="badge bg-secondary">empates {{ $r->empates }}</span>
                            @if($r->fuera_kpi > 0)
                                <span class="badge bg-warning text-dark">{{ $r->fuera_kpi }} fuera del KPI</span>
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-3">
            <div class="card-header"><strong>Comparaci&oacute;n por banda</strong></div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0">
                    <thead class="table-light">
                    <tr>
                        <th>Banda</th>
                        <th class="text-end">n</th>
                        <th class="text-end">MAE actual</th>
                        <th class="text-end">MAE GBR</th>
                        <th class="text-end">Diferencia</th>
                        <th class="text-end">&plusmn;1h actual</th>
                        <th class="text-end">&plusmn;1h GBR</th>
                        <th class="text-end">&plusmn;3h actual</th>
                        <th class="text-end">&plusmn;3h GBR</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach(\App\Prediccion\ModeloGbr::BANDAS as $banda)
                        @php
                            $ka = $c->kpis_banda[$banda]->actual ?? null;
                            $kg = $c->kpis_banda[$banda]->gbr ?? null;
                            $delta = ($ka?->mae_min !== null && $kg?->mae_min !== null)
                                ? (int) $ka->mae_min - (int) $kg->mae_min
                                : null;
                        @endphp
                        <tr>
                            <td><span class="badge bg-{{ $coloresBanda[$banda] ?? 'secondary' }}">{{ $banda }}</span></td>
                            <td class="text-end">{{ $ka->n ?? 0 }}</td>
                            <td class="text-end text-nowrap">{{ $num($ka->mae_min ?? null) }}</td>
                            <td class="text-end text-nowrap">{{ $num($kg->mae_min ?? null) }}</td>
                            <td class="text-end text-nowrap">
                                @if($delta === null)
                                    —
                                @elseif($delta > 0)
                                    <span class="text-success">GBR mejor {{ $num($delta) }}</span>
                                @elseif($delta < 0)
                                    <span class="text-danger">actual mejor {{ $num(abs($delta)) }}</span>
                                @else
                                    empate
                                @endif
                            </td>
                            <td class="text-end">{{ $pct($ka->pct_60 ?? null) }}</td>
                            <td class="text-end">{{ $pct($kg->pct_60 ?? null) }}</td>
                            <td class="text-end">{{ $pct($ka->pct_180 ?? null) }}</td>
                            <td class="text-end">{{ $pct($kg->pct_180 ?? null) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
        </div>

        <div class="card">
            <div class="card-header d-flex flex-wrap justify-content-between gap-2">
                <div>
                    <strong>Detalle de referencias comparables</strong>
                    <div class="small text-muted">
                        Las dos predicciones se comparan contra la misma
                        <span class="text-success fw-bold">hora real</span>.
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
                        <th>Motor actual</th>
                        <th>GBR<br><span class="fw-normal small">{{ $escenarios[$c->escenario] ?? $c->escenario }}</span></th>
                        <th>Diferencia</th>
                        <th>Ruta / planta</th>
                        <th></th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($filas_tabla as $fila)
                        @php
                            $errorActual = $fila->actual->error_min;
                            $errorGbr = $fila->gbr->error_min;
                            $diferencia = ($errorActual !== null && $errorGbr !== null)
                                ? abs($errorActual) - abs($errorGbr)
                                : null;
                        @endphp
                        <tr>
                            <td>
                                <code>{{ $fila->ref }}</code>
                                <div class="text-muted" style="font-size:.7rem">&larr; {{ $fila->ancla_ref }}</div>
                            </td>
                            <td class="small">{{ $fila->placa }}</td>
                            <td class="small text-nowrap">
                                {{ $fila->ancla?->format('d/m H:i') ?? '—' }}
                                <div class="text-muted" style="font-size:.7rem">{{ $fila->hito ?? '—' }}</div>
                            </td>
                            <td class="small text-nowrap">{{ $fmtMin($fila->horizonte_min) }}</td>
                            <td>
                                <span class="badge bg-{{ $coloresBanda[$fila->banda] ?? 'secondary' }}">{{ $fila->banda }}</span>
                            </td>
                            <td class="small text-success fw-bold text-nowrap">{{ $fila->real->format('d/m/Y H:i') }}</td>
                            <td class="small text-nowrap">
                                <div>{{ $fila->actual->presenta?->format('d/m H:i') ?? '—' }}</div>
                                <span class="badge bg-{{ $colorError($errorActual) }}">{{ $signo($errorActual) }}</span>
                            </td>
                            <td class="small text-nowrap">
                                <div>{{ $fila->gbr->presenta?->format('d/m H:i') ?? '—' }}</div>
                                <span class="badge bg-{{ $colorError($errorGbr) }}">{{ $signo($errorGbr) }}</span>
                            </td>
                            <td class="small text-nowrap">
                                @if($diferencia === null)
                                    —
                                @elseif($diferencia > 0)
                                    <span class="badge bg-success">GBR mejor {{ $fmtMin($diferencia) }}</span>
                                @elseif($diferencia < 0)
                                    <span class="badge bg-danger">actual mejor {{ $fmtMin(abs($diferencia)) }}</span>
                                @else
                                    <span class="badge bg-secondary">empate</span>
                                @endif
                            </td>
                            <td class="small">
                                <code>{{ $fila->ruta_elegida ?? 'global' }}</code>
                                <div class="text-muted" style="font-size:.7rem">
                                    ruta {{ $fila->ruta ?? '—' }} · planta {{ $fila->planta ?? '—' }}
                                </div>
                            </td>
                            <td class="small text-nowrap">
                                <a class="btn btn-sm btn-outline-primary py-0 px-1"
                                   href="{{ route('lupita.prediccion.modelo', ['ancla' => $fila->ancla_ref, 'ref' => $fila->ref, 'banda' => 'auto', 'escenario' => $c->escenario]) }}"
                                   title="Abrir el detalle GBR de esta predicción">
                                    <i class="bi bi-search"></i>
                                </a>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="11" class="text-center text-muted py-3">
                                Sin referencias comparables con estos filtros.
                            </td>
                        </tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
@endsection
