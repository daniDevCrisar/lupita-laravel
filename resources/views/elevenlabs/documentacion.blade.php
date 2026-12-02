@extends('layouts.app')

@section('title', 'Eleven Labs · Documentación')

@section('heads')
    <style>
        .doc-envoltura {
            max-height: 70vh;
            overflow: auto;
        }

        .doc-envoltura table,
        .doc-markdown table {
            font-size: 12.5px;
        }

        .doc-codigo {
            font-family: monospace;
            font-size: 11.5px;
            word-break: break-word;
        }

        .doc-marca {
            font-size: 11px;
            color: var(--bs-secondary-color);
        }

        .doc-markdown h1,
        .doc-markdown h2,
        .doc-markdown h3 {
            margin-top: 1.5rem;
        }

        .doc-markdown h1 {
            font-size: 1.5rem;
        }

        .doc-markdown h2 {
            font-size: 1.2rem;
        }

        .doc-markdown h3 {
            font-size: 1.05rem;
        }

        .doc-markdown table {
            width: 100%;
            margin-bottom: 1rem;
        }

        .doc-markdown th,
        .doc-markdown td {
            border: 1px solid var(--bs-border-color);
            padding: .35rem .5rem;
            vertical-align: top;
        }

        .doc-markdown th {
            background: var(--bs-tertiary-bg);
        }

        .doc-markdown blockquote {
            border-left: 4px solid var(--bs-border-color);
            padding-left: .9rem;
            color: var(--bs-secondary-color);
        }

        .doc-markdown pre {
            background: var(--bs-tertiary-bg);
            padding: .75rem;
            border-radius: .375rem;
            overflow: auto;
        }

        .doc-markdown code {
            font-size: 12px;
        }

        .doc-lista a {
            text-decoration: none;
        }
    </style>
@endsection

@section('content')
    <div class="container-fluid px-3 py-3">
        <div class="d-flex flex-wrap align-items-center gap-2 mb-3">
            <h1 class="h4 mb-0"><i class="bi bi-book"></i> Eleven Labs · Documentación</h1>
            <span class="doc-marca">el contrato sale del código y de la pestaña Campos</span>
            <a href="{{ route('elevenlabs.main') }}" class="btn btn-sm btn-outline-secondary ms-auto">
                <i class="bi bi-arrow-left"></i> Llamadas
            </a>
        </div>

        {{-- ------------------------------------------------------- el flujo --}}
        <div class="card mb-3">
            <div class="card-header py-2">
                <strong>El flujo</strong>
                <span class="doc-marca ms-2">asistentes → campos → políticas → tu función</span>
            </div>
            <div class="card-body">
                <ol class="mb-3 small">
                    <li><strong>Asistentes</strong>: de qué agente es la llamada y a qué «tipo de llamada» va
                        (<code>llamada_tipo</code>). También decide si el asistente entra al lote.</li>
                    <li><strong>Campos</strong> (equivalencias): cada columna del lote se lee del JSON, de una
                        constante o la calcula la app. Aquí también corre el <strong>análisis de la
                        transcripción</strong>, así que recibes <code>analisis_transcripcion</code>
                        (<code>BUZON</code>, <code>NO HABLA</code>, <code>CUELGA</code>, fragmentos de carga) y
                        <code>conductor_contesta_pero_no_habla</code> ya calculados.</li>
                    <li><strong>Políticas</strong>: qué estados entran al lote y desde cuándo una llamada que no
                        cierra se da por vencida. Filtran <em>antes</em> de llamar a tu función.</li>
                    <li><strong>Tu función</strong>: recibe todo lo anterior y devuelve la fila final.</li>
                </ol>

                <pre class="mb-2" style="background:var(--bs-tertiary-bg);padding:.75rem;border-radius:.375rem;"><code>// app/ElevenLabs/ProcesarLlamadaDani.php
public function procesarLlamada(array $json, array $llamadaConCampos): array
{
    $fila = $llamadaConCampos;      // las 51 columnas ya procesadas
    $fila['razon_finalizacion'] = ...;   // aquí decides el motivo de fin
    $fila['buzon_de_voz'] = ...;
    return $fila;                    // la fila que se inserta en el lote
}</code></pre>

                <ul class="small mb-0">
                    <li><strong>Probar</strong> (<code>POST /eleven-labs/mapeo/probar</code>): muestra lo que
                        devuelve tu función y no guarda nada.</li>
                    <li><strong>Previsualizar</strong> (<code>POST /eleven-labs/previsualizar</code>): igual, por
                        cada llamada del rango, con las políticas aplicadas.</li>
                    <li><strong>Importar</strong> (<code>POST /eleven-labs/importar</code>): políticas → tu función
                        → se juntan las filas → se guardan en el lote (de 25 en 25).</li>
                </ul>
            </div>
        </div>

        {{-- --------------------------------- los campos del JSON más útiles --}}
        @if(! empty($camposJson))
            <div class="card mb-3">
                <div class="card-header py-2 d-flex flex-wrap align-items-center gap-2">
                    <strong>Campos del JSON que más se usan</strong>
                    <span class="doc-marca ms-2">
                        para escribir <code>procesarLlamada()</code>: duración, costo, marcado, transcripción…
                    </span>
                </div>
                <div class="card-body p-0">
                    <div class="doc-envoltura">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-dark" style="position:sticky; top:0; z-index:2;">
                            <tr>
                                <th style="width:36%;">Ruta del JSON</th>
                                <th style="width:24%;">Ejemplo</th>
                                <th>Para qué te sirve</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($camposJson as $campo)
                                <tr>
                                    <td><code class="doc-codigo">{{ $campo['campo'] }}</code></td>
                                    <td><code class="doc-codigo">{{ $campo['ejemplo'] }}</code></td>
                                    <td class="small">{{ $campo['para'] }}</td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
            </div>
        @endif

        {{-- ---------------------- la tabla que calculaba el motivo de fin --}}
        @if($condiciones !== [])
            <div class="card mb-3">
                <div class="card-header py-2 d-flex flex-wrap align-items-center gap-2">
                    <strong>Referencia: cómo se calculaba el motivo de fin y el error de origen</strong>
                    <span class="badge bg-secondary">{{ count($condiciones) }} condiciones</span>
                    <span class="doc-marca ms-auto">
                        histórica: hoy lo devuelve <code>ProcesarLlamadaDani</code>
                    </span>
                </div>
                <div class="card-body p-0">
                    <div class="alert alert-warning py-2 small rounded-0 mb-0">
                        <i class="bi bi-info-circle"></i>
                        Esto hacía <code>TraductorElevenLabs::razonFinalizacion()</code> antes del
                        2026-12-02. Gana la <strong>primera</strong> condición que se cumple. La razón y el
                        <code>error_origen</code> se decidían juntos para que no se contradigan
                        (0 conductor · 1 IA · 2 red · 3 sistema). El código está en
                        <code>z-eleven-labs/referencia_razon_finalizacion.php</code>.
                    </div>
                    <div class="doc-envoltura">
                        <table class="table table-sm align-middle mb-0">
                            <thead class="table-dark" style="position:sticky; top:0; z-index:2;">
                            <tr>
                                <th style="width:40px;">#</th>
                                <th style="width:22%;">Ruta del JSON</th>
                                <th style="width:16%;">Equivalencia (valor que espera)</th>
                                <th style="width:26%;">Qué se sospecha</th>
                                <th style="width:14%;">Razón de finalización</th>
                                <th class="text-center" style="width:58px;" title="error_origen">Origen</th>
                                <th class="text-center" style="width:56px;">Téc.</th>
                                <th class="text-center" style="width:70px;">Mala señal</th>
                            </tr>
                            </thead>
                            <tbody>
                            @foreach($condiciones as $condicion)
                                <tr>
                                    <td class="text-center doc-codigo">{{ $condicion['id'] }}</td>
                                    <td class="doc-codigo">{{ $condicion['ruta'] }}</td>
                                    <td><code class="doc-codigo">{{ $condicion['valores'] }}</code></td>
                                    <td class="small">{{ $condicion['sospecha'] }}</td>
                                    <td>
                                        @if($condicion['razon'] === null)
                                            <span class="badge bg-warning text-dark">motivo de sistema</span>
                                            <div class="doc-marca mt-1">
                                                era la opción <code>motivo_vencida</code>, hoy eliminada
                                            </div>
                                        @else
                                            <code class="doc-codigo">{{ $condicion['razon'] }}</code>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        @if($condicion['origen'] === '')
                                            <span class="text-muted">—</span>
                                        @else
                                            <span class="badge bg-secondary">{{ $condicion['origen'] }}</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        @if($condicion['tecnico'] === '')
                                            <span class="text-muted">—</span>
                                        @else
                                            <span class="badge bg-danger">{{ $condicion['tecnico'] }}</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        @if($condicion['mala_senal'] === '1')
                                            <span class="badge bg-warning text-dark">1</span>
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                </tr>
                            @endforeach
                            </tbody>
                        </table>
                    </div>
                </div>
                <div class="card-footer small text-muted py-2">
                    <strong>Comparaciones:</strong> el motivo de fin se pasa a MAYÚSCULAS y se le cambian
                    <code>-</code> y <code>_</code> por espacios (así «Worker not available» y
                    <code>CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE</code> caen en la misma fila).
                    <code>call_result</code> se lee en minúsculas y se compara exacto: es
                    <code>no_answer</code>, no <code>no-answer</code>.
                </div>
            </div>

            {{-- equivalencias de cada dato de entrada --}}
            <div class="card mb-3">
                <div class="card-header py-2">
                    <strong>De dónde sale cada dato (equivalencias)</strong>
                    <span class="doc-marca ms-2">
                        entre comillas = el string EXACTO del JSON · «contiene» = subcadena
                    </span>
                </div>
                <div class="card-body">
                    <div class="row g-3">
                        @foreach($camposEntrada as $campo)
                            <div class="col-lg-6">
                                <div class="fw-semibold small mb-1">
                                    <code class="doc-codigo">{{ $campo['ruta'] }}</code>
                                </div>
                                <div class="doc-marca mb-2">{{ $campo['de_quien'] }}</div>
                                <table class="table table-sm table-bordered mb-0">
                                    <tbody>
                                    @foreach($campo['valores'] as $valor => $significado)
                                        @php
                                            // Entre comillas = el string exacto que devuelve el JSON.
                                            $exacto = $valor !== ''
                                                && ! in_array($valor, $campo['descriptivos'] ?? [], true);
                                        @endphp
                                        <tr>
                                            <td style="width:44%;">
                                                @if($valor === '')
                                                    <span class="badge bg-secondary">vacío</span>
                                                @elseif($exacto)
                                                    <code class="doc-codigo">"{{ $valor }}"</code>
                                                @else
                                                    <span class="small">{{ $valor }}</span>
                                                @endif
                                            </td>
                                            <td class="small">{{ $significado }}</td>
                                        </tr>
                                    @endforeach
                                    </tbody>
                                </table>
                            </div>
                        @endforeach
                    </div>
                </div>
            </div>
        @endif

        {{-- ------------------------------------------------- las 51 columnas --}}
        <div class="card mb-3">
            <div class="card-header py-2 d-flex flex-wrap align-items-center gap-2">
                <strong>Las {{ count($campos) }} columnas del lote</strong>
                <span class="doc-marca">
                    «Campos» y «la app» ya vienen resueltos en <code>$llamadaConCampos</code>;
                    «tu función» es lo que queda por decidir
                </span>
            </div>
            <div class="card-body p-0">
                <div class="doc-envoltura">
                    <table class="table table-sm align-middle mb-0">
                        <thead class="table-dark" style="position:sticky; top:0; z-index:2;">
                        <tr>
                            <th style="width:260px;">Columna</th>
                            <th style="width:150px;">Quién la llena</th>
                            <th>Ruta del JSON / valor</th>
                        </tr>
                        </thead>
                        <tbody>
                        @foreach($campos as $campo)
                            @php
                                $origen = $campo['tipo_origen'];
                                $quien = match ($origen) {
                                    'campo' => 'Campos (JSON)',
                                    'constante' => 'Campos (fijo)',
                                    'calculado' => 'La app',
                                    default => 'Tu función',
                                };
                                $detalle = $campo['ruta_origen'] ?: ($campo['valor_constante'] ?? '');
                            @endphp
                            <tr>
                                <td class="doc-codigo">{{ $campo['campo_destino'] }}</td>
                                <td class="small">
                                    <span class="badge bg-{{ $origen === 'calculado' ? 'dark' : ($quien === 'Tu función' ? 'warning text-dark' : 'secondary') }}">
                                        {{ $quien }}
                                    </span>
                                </td>
                                <td class="doc-codigo">
                                    @if($detalle !== '')
                                        {{ $detalle }}
                                    @else
                                        <span class="text-muted">—</span>
                                    @endif
                                    @if($campo['descripcion'])
                                        <div class="doc-marca">{{ $campo['descripcion'] }}</div>
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        {{-- ------------------------------------------------------- documentos --}}
        <div class="row g-3">
            <div class="col-lg-3">
                <div class="card">
                    <div class="card-header py-2">
                        <strong>Documentos del módulo</strong>
                    </div>
                    <div class="list-group list-group-flush doc-lista">
                        @if(! $disponible)
                            <div class="list-group-item small text-muted">
                                La carpeta <code>z-eleven-labs</code> no está en este servidor.
                            </div>
                        @elseif($paginas === [])
                            <div class="list-group-item small text-muted">No hay documentos `.md`.</div>
                        @else
                            @foreach($paginas as $pagina)
                                <a href="{{ route('elevenlabs.documentacion', ['doc' => $pagina['archivo']]) }}"
                                   class="list-group-item list-group-item-action py-2
                                          {{ $pagina['archivo'] === $actual ? 'active' : '' }}">
                                    <div class="small">{{ $pagina['titulo'] }}</div>
                                    <div class="{{ $pagina['archivo'] === $actual ? 'text-white-50' : 'doc-marca' }}"
                                         style="font-size:10.5px;">
                                        {{ $pagina['archivo'] }} · {{ $pagina['modificado'] }}
                                    </div>
                                </a>
                            @endforeach
                        @endif
                    </div>
                </div>
                @if($disponible)
                    <div class="doc-marca mt-2">
                        <i class="bi bi-folder"></i> <code>{{ $carpeta }}</code>
                    </div>
                @endif
            </div>

            <div class="col-lg-9">
                <div class="card">
                    <div class="card-header py-2 d-flex align-items-center gap-2">
                        <strong>{{ $actual !== '' ? $actual : 'Sin documento' }}</strong>
                        @if($actual !== '')
                            <span class="doc-marca ms-auto">
                                se lee de <code>z-eleven-labs/{{ $actual }}</code>
                            </span>
                        @endif
                    </div>
                    <div class="card-body doc-markdown">
                        @if($contenido !== null)
                            {!! $contenido !!}
                        @else
                            <p class="text-muted mb-0">
                                No se pudo leer el documento. Si el módulo está desplegado en producción,
                                la carpeta <code>z-eleven-labs</code> se publica con el código.
                            </p>
                        @endif
                    </div>
                </div>
            </div>
        </div>
    </div>
@endsection
