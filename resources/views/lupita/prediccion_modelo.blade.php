@extends('layouts.app')

@section('title', 'Modelo GBR de predicci&oacute;n de carga')

@section('content')
    @php
        $r = $resultado;
        $fmtMin = function ($min) {
            if ($min === null) {
                return '—';
            }
            $neg = $min < 0;
            $abs = (int) round(abs($min));
            $texto = $abs >= 60
                ? intdiv($abs, 60) . ' h ' . str_pad((string) ($abs % 60), 2, '0', STR_PAD_LEFT) . ' min'
                : $abs . ' min';
            return ($neg ? '-' : '') . $texto;
        };
        $signo = function ($min) use ($fmtMin) {
            if ($min === null) {
                return '—';
            }
            return ($min > 0 ? '+' : ($min < 0 ? '-' : '')) . $fmtMin(abs($min));
        };
        $colores = ['0_24h' => 'success', '24_72h' => 'info text-dark', '72h_mas' => 'warning text-dark'];
        $colorError = function ($min) {
            if ($min === null) {
                return 'secondary';
            }
            $abs = abs($min);
            return $abs <= 60 ? 'success' : ($abs <= 180 ? 'warning text-dark' : ($abs <= 720 ? 'info text-dark' : 'danger'));
        };
        $etiquetasFeatures = [
            'trt_id' => 'TRT del viaje ancla',
            'conductor_id' => 'Conductor del viaje ancla',
            'placa' => 'Placa del viaje ancla',
            'etapa_base' => 'Etapa base (primer hito disponible del ancla)',
            'planta_clave' => 'Planta clave (origen de la ruta a predecir)',
            'hora_evento' => 'Hora del evento del ancla (entera 0-23)',
            'dia_semana_evento' => 'Dia de la semana del ancla (lunes = 0)',
            'planta_prom_fuera_carga_min' => 'Planta: promedio fuera de carga (min)',
            'planta_prom_dentro_carga_min' => 'Planta: promedio dentro de carga (min)',
            'planta_prom_espera_min' => 'Planta: promedio de espera (min)',
            'planta_p82_fuera_min' => 'Planta: p82 fuera (min)',
            'planta_p82_dentro_min' => 'Planta: p82 dentro (min)',
            'planta_tope_fuera_min' => 'Planta: tope fuera (min)',
            'planta_tope_dentro_min' => 'Planta: tope dentro (min)',
        ];
    @endphp

    <div class="row mb-2">
        <div class="col-12">
            <h1><i class="bi bi-cpu"></i> Modelo GBR de predicci&oacute;n de carga</h1>
            <p class="text-muted small mb-1">
                Se usa el modelo entrenado de tres bandas (<code>0_24h</code>, <code>24_72h</code>,
                <code>72h_mas</code>) que vive en <code>app/ModeloGBR</code>. Para predecir se elige una
                <strong>referencia ancla</strong> (el viaje previo del cami&oacute;n) y una
                <strong>referencia a predecir</strong>. Del ancla se toma el primer hito disponible en el orden
                del entrenamiento; la ruta, la planta de carga y la hora real salen de la ref a predecir.
            </p>
            <p class="text-muted small mb-0">
                El modelo devuelve <strong>minutos desde el hito del ancla</strong>; sumados a ese hito dan la
                <code>presenta_para_carga</code> estimada. La banda se calcula con el hueco hasta la fecha de
                referencia de la ref a predecir y se puede forzar a mano.
                <a href="{{ route('lupita.prediccion.modelo.aciertos') }}">&larr; Ver los aciertos del modelo GBR</a>
                &middot;
                <a href="{{ route('lupita.prediccion.aciertos') }}">Aciertos del motor viejo</a>
                &middot;
                <a href="{{ route('lupita.prediccion.comparacion') }}">Comparar actual vs GBR &rarr;</a>
                &middot;
                <a href="{{ route('lupita.prediccion.presenta') }}">Calculadora vieja &rarr;</a>
            </p>
        </div>
    </div>

    @if(($errors ?? null)?->any())
        <div class="alert alert-danger py-2">
            <strong>Revisa los datos:</strong>
            <ul class="mb-0 small">
                @foreach($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        </div>
    @endif

    <div class="card mb-3">
        <div class="card-body">
            <form method="GET" action="{{ route('lupita.prediccion.modelo') }}" class="row g-2 align-items-end">
                <div class="col-md-2">
                    <label class="form-label">Ref. ancla</label>
                    <input type="text" name="ancla" class="form-control" value="{{ $ancla }}"
                           maxlength="20" placeholder="ej. 999887" autocomplete="off">
                </div>
                <div class="col-md-2">
                    <label class="form-label">Ref. a predecir</label>
                    <input type="text" name="ref" class="form-control" value="{{ $ref }}"
                           maxlength="20" placeholder="ej. 999891" autocomplete="off">
                </div>
                <div class="col-md-2">
                    <label class="form-label" title="Se puede forzar la banda; en automatico se calcula con el hueco hasta la fecha de referencia">Banda</label>
                    <select name="banda" class="form-select">
                        <option value="auto" @selected($banda === 'auto')>Autom&aacute;tica</option>
                        @foreach($bandas as $clave => $etiqueta)
                            <option value="{{ $clave }}" @selected($banda === $clave)>{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-3">
                    <label class="form-label" title="Escenario calculado con los cuantiles del entrenamiento">Escenario</label>
                    <select name="escenario" class="form-select">
                        @foreach($escenarios as $clave => $etiqueta)
                            <option value="{{ $clave }}" @selected($escenario === $clave)>{{ $etiqueta }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="col-md-2">
                    <button class="btn btn-primary w-100"><i class="bi bi-cpu"></i> Predecir</button>
                </div>
            </form>
        </div>
    </div>

    @if($r !== null)
        @if(!$r->ok)
            <div class="alert alert-warning py-2">
                <strong>No se pudo predecir:</strong> {{ $r->error }}
            </div>
        @else
            <div class="row g-3 mb-3">
                <div class="col-lg-5">
                    <div class="card border-primary h-100">
                        <div class="card-header bg-primary text-white">
                            <strong>{{ $escenarios[$r->escenario] ?? $r->escenario }}</strong>
                        </div>
                        <div class="card-body py-2">
                            <div class="display-6">{{ $r->presenta->format('d/m/Y H:i') }}</div>
                            <div class="fs-5">
                                <span class="badge bg-{{ $colores[$r->banda] ?? 'secondary' }}">{{ $r->banda }}</span>
                                <span class="fw-semibold">+{{ $fmtMin($r->minutos) }}</span>
                                <span class="text-muted small">desde el hito del ancla</span>
                            </div>
                            <div class="small text-muted mt-2">
                                Minutos: <strong>{{ number_format((float) $r->minutos, 2, ',', '.') }}</strong>
                                @if($r->banda_auto !== $r->banda)
                                    &middot; banda forzada (autom&aacute;tica: <code>{{ $r->banda_auto }}</code>)
                                @else
                                    &middot; banda autom&aacute;tica
                                @endif
                            </div>
                            <div class="small text-muted">
                                Fecha de referencia usada para la banda:
                                {{ $r->fecha_objetivo_referencia?->format('d/m/Y H:i') ?? '—' }}
                            </div>
                        </div>
                    </div>
                </div>

                <div class="col-lg-7">
                    @if($r->real !== null)
                        <div class="alert alert-{{ $colorError($r->error_min) }}">
                            <div class="d-flex flex-wrap justify-content-between gap-2">
                                <div>
                                    <div class="small text-uppercase">Hora real registrada</div>
                                    <div class="fs-4 fw-bold">{{ $r->real->format('d/m/Y H:i') }}</div>
                                </div>
                                <div class="text-end">
                                    <div class="small text-uppercase">Error del escenario (predicho - real)</div>
                                    <div class="fs-4 fw-bold">{{ $signo($r->error_min) }}</div>
                                </div>
                            </div>
                            <div class="small mt-1">
                                Positivo = el modelo predijo m&aacute;s tarde que la realidad. Negativo = predijo m&aacute;s temprano.
                            </div>
                        </div>
                    @else
                        <div class="alert alert-secondary">
                            La referencia a predecir todav&iacute;a no tiene <code>presenta_para_carga</code>:
                            no hay hora real contra la cual comparar.
                        </div>
                    @endif

                    <div class="row g-2">
                        <div class="col-md-6">
                            <div class="card h-100">
                                <div class="card-header py-1"><strong>Ancla</strong> <span class="text-muted small">{{ $ancla }}</span></div>
                                <div class="card-body py-2 small">
                                    <div>Placa: <strong>{{ $r->ancla->placa ?? '—' }}</strong></div>
                                    <div>Hito usado: <strong>{{ $r->hito }}</strong></div>
                                    <div>Hora del hito: <strong>{{ $r->evento->format('d/m/Y H:i') }}</strong></div>
                                    <div>Edad del ancla: {{ $fmtMin($r->edad_min) }}</div>
                                </div>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="card h-100">
                                <div class="card-header py-1"><strong>A predecir</strong> <span class="text-muted small">{{ $ref }}</span></div>
                                <div class="card-body py-2 small">
                                    <div>Placa: <strong>{{ $r->objetivo->placa ?? '—' }}</strong></div>
                                    <div>Ruta: <code>{{ $r->ruta ?? 'sin ruta' }}</code></div>
                                    <div>Ruta usada por el modelo: <code>{{ $r->ruta_elegida ?? 'global (sin ruta)' }}</code></div>
                                    <div>Planta clave: <strong>{{ $r->planta_clave ?? '—' }}</strong></div>
                                    <div>Origen: {{ $r->objetivo->origen_nombre ?? '—' }}</div>
                                    <div>Destino: {{ $r->objetivo->destino_nombre ?? '—' }}</div>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header"><strong>Los seis escenarios calculados</strong></div>
                <div class="card-body py-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-striped mb-0 align-middle">
                            <thead class="table-light">
                                <tr>
                                    <th>Escenario</th>
                                    <th class="text-end">Minutos</th>
                                    <th>Presenta estimada</th>
                                    <th>Real</th>
                                    <th class="text-end">Error</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($r->escenarios as $clave => $escenarioCalculado)
                                    <tr class="{{ $clave === $r->escenario ? 'table-primary' : '' }}">
                                        <td>
                                            <strong>{{ $escenarios[$clave] ?? $clave }}</strong>
                                            @if($clave === $r->escenario)
                                                <span class="badge bg-primary">elegido</span>
                                            @endif
                                        </td>
                                        <td class="text-end">{{ number_format((float) $escenarioCalculado->minutos, 2, ',', '.') }}</td>
                                        <td>{{ $escenarioCalculado->presenta->format('d/m/Y H:i') }}</td>
                                        <td>{{ $r->real?->format('d/m/Y H:i') ?? '—' }}</td>
                                        <td class="text-end">
                                            <span class="badge bg-{{ $colorError($escenarioCalculado->error_min) }}">
                                                {{ $signo($escenarioCalculado->error_min) }}
                                            </span>
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header"><strong>Rutas candidatas</strong></div>
                <div class="card-body py-2 small">
                    <ol class="mb-1">
                        @foreach($r->candidatos as $candidato)
                            <li><code>{{ $candidato }}</code></li>
                        @endforeach
                    </ol>
                    <div class="text-muted">
                        Se usa la primera ruta candidata que exista en los modelos por ruta de la banda.
                        Si ninguna existe, se usa el modelo global y la planta sigue saliendo del origen de la ruta actual.
                    </div>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header"><strong>Features que recibi&oacute; el modelo</strong></div>
                <div class="card-body py-0">
                    <div class="table-responsive">
                        <table class="table table-sm table-striped mb-0 align-middle">
                            <thead>
                                <tr>
                                    <th>Feature</th>
                                    <th>Valor</th>
                                </tr>
                            </thead>
                            <tbody>
                                @foreach($r->features as $clave => $valor)
                                    <tr>
                                        <td>
                                            <code>{{ $clave }}</code>
                                            <div class="text-muted small">{{ $etiquetasFeatures[$clave] ?? '' }}</div>
                                        </td>
                                        <td>
                                            @if($valor === null)
                                                <span class="text-muted">&mdash; (se imputa la mediana)</span>
                                            @elseif(is_float($valor) || is_int($valor))
                                                {{ rtrim(rtrim(number_format((float) $valor, 4, '.', ''), '0'), '.') }}
                                            @else
                                                <code>{{ $valor }}</code>
                                            @endif
                                        </td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>

            <div class="card mb-3">
                <div class="card-header"><strong>C&oacute;mo se arman los datos y los escenarios</strong></div>
                <div class="card-body small text-muted">
                    <ul class="mb-0">
                        <li>El ancla usa el primer hito disponible en este orden:
                            <code>fin_descargue</code>, <code>inicio_descargue</code>, <code>qr_llegada_destino</code>,
                            <code>inicio_ruta</code>, <code>fin_de_carga</code>, <code>inicio_de_carga</code>,
                            <code>presenta_para_carga</code>. No se usa <code>compromiso_carga</code>.</li>
                        <li><code>etapa_base</code> es ese hito; <code>hora_evento</code> es su hora entera y
                            <code>dia_semana_evento</code> es el d&iacute;a de la semana con lunes = 0.</li>
                        <li>TRT, conductor y placa salen del <strong>viaje ancla</strong>. La
                            <code>planta_clave</code> y sus m&eacute;tricas salen de la ruta de la referencia a predecir.</li>
                        <li>Si la banda no tiene modelo para la ruta, se usa el modelo global. Si falta una categor&iacute;a,
                            se usa <code>-1</code>; si falta un num&eacute;rico, la mediana del entrenamiento.</li>
                        <li>Escenarios: <code>rapido</code>, <code>normal</code> y <code>tardado</code> son p25, p50 y p85
                            ordenados; <code>perfecta = min(p10, rapido)</code>;
                            <code>base_ajustada = normal + (media - p50)</code>; y
                            <code>consenso = promedio(rapido, normal, base_ajustada)</code>.</li>
                        <li>En los aciertos, las m&eacute;tricas descartan errores absolutos mayores a 7 d&iacute;as
                            (10080 minutos), igual que el entrenamiento.</li>
                    </ul>
                </div>
            </div>
        @endif
    @endif
@endsection
