@extends('layouts.app')

@section('title', 'Comparación motor actual vs GBR')

@section('content')
    @php
        $c = $comparacion;
        $r = $c->resumen;
        $fmtMin = function ($min) {
            if ($min === null) return '—';
            $abs = (int) round(abs($min));
            $texto = $abs >= 60
                ? intdiv($abs, 60) . ' h ' . str_pad((string) ($abs % 60), 2, '0', STR_PAD_LEFT) . ' min'
                : $abs . ' min';
            return ($min < 0 ? '-' : '') . $texto;
        };
        $signo = function ($min) use ($fmtMin) {
            if ($min === null) return '—';
            return ($min > 0 ? '+' : ($min < 0 ? '-' : '')) . $fmtMin(abs($min));
        };
        $colorError = function ($min) {
            if ($min === null) return 'secondary';
            $abs = abs($min);
            return $abs <= 60 ? 'success' : ($abs <= 180 ? 'warning text-dark' : ($abs <= 720 ? 'info text-dark' : 'danger'));
        };
        $num = fn ($valor) => $valor === null ? '—' : number_format((float) $valor, 2, ',', '.');
        $pct = fn ($valor) => $valor === null ? '—' : number_format((float) $valor, 1, ',', '.') . '%';

        $coloresBanda = [
            '0_12h' => 'success',
            '12_24h' => 'info text-dark',
            '24_48h' => 'warning text-dark',
            '48h_mas' => 'danger'
        ];

        $escenariosList = ['perfecta', 'rapido', 'normal', 'consenso', 'base_ajustada', 'tardado'];
        $etiquetasEscenario = [
            'perfecta' => 'Perfecta',
            'rapido' => 'Rápido',
            'normal' => 'Normal',
            'consenso' => 'Consenso',
            'base_ajustada' => 'Base Ajustada',
            'tardado' => 'Tardado'
        ];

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
                Se evalúan <strong>las mismas referencias</strong> contra la misma
                <code>presenta_para_carga</code> real. El motor actual usa el <code>fin_descargue</code> del viaje
                anterior como ancla; el GBR usa el primer hito disponible del mismo viaje.
            </p>
            <p class="text-muted small mb-0">
                El error es <code>predicho − real</code>. Las métricas usan sólo filas donde ambos tienen
                error y el error absoluto es &le; <strong>{{ $c->tope_kpi_min }} min (7 días)</strong>.
                <a href="{{ route('lupita.prediccion.aciertos') }}">&larr; Aciertos del motor actual</a>
                &middot;
                <a href="{{ route('lupita.prediccion.modelo.aciertos') }}">Aciertos del GBR &rarr;</a>
            </p>
        </div>
    </div>

    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ url('/lupita/prediccion/modelo/comparacion') }}" class="row g-2 align-items-end">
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
                <div class="col-md-3">
                    <label class="form-label" title="Refs del motor actual que se evalúan (las más recientes)">Refs a evaluar</label>
                    <select name="limite" class="form-select">
                        <option value="0" @selected((int) $filtros['limite'] === 0)>Todas (hasta 10,000)</option>
                        @foreach([100, 500, 1000, 2000, 5000, 10000] as $opcion)
                            <option value="{{ $opcion }}" @selected((int) $filtros['limite'] === $opcion)>
                                {{ number_format($opcion) }}
                            </option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <label class="form-label" title="Forzar un hito específico para ambos motores">Hito del Ancla</label>
                    <select name="hito" class="form-select">
                        <option value="">Automático (por motor)</option>
                        <option value="inicio_descargue" @selected(($filtros['hito'] ?? '') === 'inicio_descargue')>Inicio Descargue</option>
                        <option value="fin_descargue" @selected(($filtros['hito'] ?? '') === 'fin_descargue')>Fin Descargue</option>
                        <option value="inicio_ruta" @selected(($filtros['hito'] ?? '') === 'inicio_ruta')>Inicio Ruta</option>
                        <option value="fin_de_carga" @selected(($filtros['hito'] ?? '') === 'fin_de_carga')>Fin de Carga</option>
                        <option value="presenta_para_carga" @selected(($filtros['hito'] ?? '') === 'presenta_para_carga')>Presenta para Carga</option>
                    </select>
                </div>
                <div class="col-md-2">
                    <div class="form-check mt-4">
                        <input class="form-check-input" type="checkbox" name="solo_mismo_ubigeo" value="1"
                               id="solo_mismo_ubigeo" @checked($filtros['solo_mismo_ubigeo'] ?? false)>
                        <label class="form-check-label small" for="solo_mismo_ubigeo">
                            Solo mismo ubigeo (Ancla -> Origen)
                        </label>
                    </div>
                </div>
                <div class="col-md-3">
                    <button class="btn btn-primary w-100"><i class="bi bi-arrow-repeat"></i> Comparar</button>
                    <div class="text-muted" style="font-size:.7rem">
                        @if(($calculo_ms ?? 0) > 250)
                            calculada ahora en {{ number_format(($calculo_ms ?? 0) / 1000, 1, ',', '.') }} s ·
                        @else
                            servida de caché (menos de 10 min) ·
                        @endif
                        <a href="{{ url('/lupita/prediccion/modelo/comparacion?' . http_build_query(array_merge(request()->query(), ['refrescar' => 1]))) }}">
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
            No hay referencias comparables con estos filtros. Probá otro rango, más filas o sin placa.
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
                        <strong>GBR (Normal)</strong>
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
            <div class="card-header"><strong>Comparación por banda y escenario</strong></div>
            <div class="table-responsive">
                <table class="table table-sm table-bordered align-middle mb-0">
                    <thead class="table-light">
                    <tr>
                        <th rowspan="2" class="align-middle">Banda</th>
                        <th rowspan="2" class="align-middle">Escenario</th>
                        <th rowspan="2" class="text-end align-middle">n</th>
                        <th colspan="2" class="text-center border-bottom">MAE</th>
                        <th class="text-end align-middle" rowspan="2">Diferencia</th>
                        <th colspan="2" class="text-center border-bottom">&plusmn;3h</th>
                    </tr>
                    <tr>
                        <th class="text-end">Actual</th>
                        <th class="text-end">GBR</th>
                        <th class="text-end">Actual</th>
                        <th class="text-end">GBR</th>
                    </tr>
                    </thead>
                    <tbody>
                    @foreach(\App\Prediccion\ModeloGbr::BANDAS as $banda)
                        @foreach($escenariosList as $index => $esc)
                            @php
                                // El motor actual ahora tiene KPIs por escenario (igual que el GBR)
                                $ka = $c->kpis_banda[$banda]->actual->{$esc} ?? ($c->kpis_banda[$banda]->actual ?? null);
                                $kg = $c->kpis_banda[$banda]->gbr->{$esc} ?? null;

                                $delta = ($ka?->mae_min !== null && $kg?->mae_min !== null)
                                    ? (int) $ka->mae_min - (int) $kg->mae_min
                                    : null;
                            @endphp
                            <tr class="{{ $esc === 'normal' ? 'table-primary' : '' }}">
                                @if($index === 0)
                                    <td rowspan="{{ count($escenariosList) }}" class="align-middle">
                                        <span class="badge bg-{{ $coloresBanda[$banda] ?? 'secondary' }}">{{ $banda }}</span>
                                    </td>
                                @endif
                                <td>{{ $etiquetasEscenario[$esc] }}</td>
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
                                <td class="text-end">{{ $pct($ka->pct_180 ?? null) }}</td>
                                <td class="text-end">{{ $pct($kg->pct_180 ?? null) }}</td>
                            </tr>
                        @endforeach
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
                        <th class="text-success">Real</th>
                        <th class="text-primary">Motor actual</th>
                        @foreach($escenariosList as $esc)
                            <th class="text-center {{ $esc === 'normal' ? 'table-primary' : '' }}">
                                GBR {{ $etiquetasEscenario[$esc] }}
                            </th>
                        @endforeach
                        <th>Banda</th>
                    </tr>
                    </thead>
                    <tbody>
                    @forelse($filas_tabla as $fila)
                        @php
                            $errorActual = $fila->actual->error_min;
                        @endphp
                        <tr>
                            <td>
                                <code>{{ $fila->ref }}</code>
                                <div class="text-muted" style="font-size:.7rem">&larr; {{ $fila->ancla_ref }}</div>
                            </td>
                            <td class="small">{{ $fila->placa }}</td>
                            <td class="small text-success fw-bold text-nowrap">{{ $fila->real->format('d/m/Y H:i') }}</td>
                            <td class="small text-center text-nowrap">
                                <div>{{ $fila->actual->presenta ? $fila->actual->presenta->format('d/m H:i') : '—' }}</div>
                                <span class="badge bg-{{ $colorError($errorActual) }}">{{ $signo($errorActual) }}</span>
                            </td>
                            @foreach($escenariosList as $esc)
                                @php
                                    $escData = $fila->gbr->escenarios[$esc] ?? null;
                                    $err = $escData ? $escData->error_min : null;
                                @endphp
                                <td class="small text-center text-nowrap {{ $esc === 'normal' ? 'table-primary' : '' }}">
                                    <div>{{ $escData && $escData->presenta ? $escData->presenta->format('d/m H:i') : '—' }}</div>
                                    <span class="badge bg-{{ $colorError($err) }}">{{ $signo($err) }}</span>
                                </td>
                            @endforeach
                            <td>
                                <span class="badge bg-{{ $coloresBanda[$fila->banda] ?? 'secondary' }}">{{ $fila->banda }}</span>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="{{ 5 + count($escenariosList) }}" class="text-center text-muted py-3">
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
