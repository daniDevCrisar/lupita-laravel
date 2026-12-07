<?php

namespace App\Http\Controllers\Api;

use App\Database\DBRefsActualizar;
use App\Http\Controllers\Controller;
use App\Prediccion\ModeloGbr;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use stdClass;

class PrediccionApiControllerGBR extends Controller
{
    public function presenta_por_get(Request $request)
    {
        try {
            $request->validate([
                'ref' => 'required|string|min:3|max:10',
                'ahora' => 'nullable|date',
                'ancla' => 'nullable|string|max:10',
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'error' => 'Parametros invalidos',
                'detalle' => $e->errors(),
            ], 422);
        }

        $ref = mb_strtoupper(trim((string) $request->query('ref', '')));
        $ancla = mb_strtoupper(trim((string) $request->query('ancla', '')));

        try {
            $resultado = ModeloGbr::predecir($ancla, $ref, 'auto');
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => 'Error del modelo: ' . $e->getMessage()], 500);
        }

        if (!$resultado->ok) {
            return response()->json(['success' => false, 'error' => $resultado->error], 404);
        }

        if (class_exists('\App\Database\DBPrediccionResultados')) {
            \App\Database\DBPrediccionResultados::guardar($resultado, 'api_gbr');
        }

        return response()->json($this->respuesta_json_completa($resultado));
    }

    private function respuesta_json_completa(stdClass $r): array
    {
        // 1. Obtener los percentiles (márgenes) desde el modelo PHP
        // Necesitamos acceso a la clase ModeloLogistica que tiene los percentiles_global
        $modeloLogistica = new \ModeloLogistica(app_path('ModeloGBR/modelo_data.php'));
        $stats = $modeloLogistica->estadisticas($r->banda, $r->ruta_elegida);

        // 2. Calcular las 6 fechas con los márgenes
        $minNormal = $r->minutos;

        $minPerfecta = $stats['p10'] ?? $minNormal;
        $minRapido = $stats['p25'] ?? $minNormal;
        $minTardado = $stats['p85'] ?? $minNormal;

        // Base ajustada y consenso (con la misma fórmula que usaba el motor viejo)
        $sesgo = ($stats['mean'] ?? 0) - ($stats['p50'] ?? 0);
        $minBaseAjustada = $minNormal + $sesgo;
        $minConsenso = ($minRapido + $minNormal + $minBaseAjustada) / 3.0;

        // Función helper para sumar minutos al evento ancla
        $sumar = fn($min) => $r->evento->copy()->addSeconds((int) round($min * 60));

        $fechaPerfecta = $sumar($minPerfecta);
        $fechaRapido = $sumar($minRapido);
        $fechaNormal = $sumar($minNormal);
        $fechaBaseAjustada = $sumar($minBaseAjustada);
        $fechaConsenso = $sumar($minConsenso);
        $fechaTardado = $sumar($minTardado);

        // 3. Construir el array de "presentaciones" (el que espera el frontend)
        $presentaciones = [
            [
                'clave' => 'rapido',
                'etiqueta' => 'Rápido',
                'descripcion' => 'si vuelve como sus mejores viajes',
                'fecha' => $fechaRapido->format('Y-m-d H:i:s'),
                'desde_ahora' => $this->formatDuracion($minRapido),
                'delta_normal_min' => $minRapido - $minNormal,
                'construccion' => 'p25 histórico de la ruta'
            ],
            [
                'clave' => 'consenso',
                'etiqueta' => 'Consenso',
                'descripcion' => 'el promedio de la rápida, la normal y la base ajustada',
                'fecha' => $fechaConsenso->format('Y-m-d H:i:s'),
                'desde_ahora' => $this->formatDuracion($minConsenso),
                'delta_normal_min' => $minConsenso - $minNormal,
                'construccion' => 'promedio de las 3 fechas'
            ],
            [
                'clave' => 'normal',
                'etiqueta' => 'Normal',
                'descripcion' => 'la estimación central del modelo GBR',
                'fecha' => $fechaNormal->format('Y-m-d H:i:s'),
                'desde_ahora' => $this->formatDuracion($minNormal),
                'delta_normal_min' => 0,
                'construccion' => 'modelo entrenado'
            ],
            [
                'clave' => 'probable',
                'etiqueta' => 'Base ajustada',
                'descripcion' => 'la hora publicada corregida con el sesgo',
                'fecha' => $fechaBaseAjustada->format('Y-m-d H:i:s'),
                'desde_ahora' => $this->formatDuracion($minBaseAjustada),
                'delta_normal_min' => $sesgo,
                'construccion' => 'normal + sesgo'
            ],
            [
                'clave' => 'tardado',
                'etiqueta' => 'Tardado',
                'descripcion' => 'si se le cruza un descanso largo o una cola',
                'fecha' => $fechaTardado->format('Y-m-d H:i:s'),
                'desde_ahora' => $this->formatDuracion($minTardado),
                'delta_normal_min' => $minTardado - $minNormal,
                'construccion' => 'p85 histórico de la ruta'
            ],
            [
                'clave' => 'perfecta',
                'etiqueta' => 'Perfecta',
                'descripcion' => 'si el viaje sale perfecto',
                'fecha' => $fechaPerfecta->format('Y-m-d H:i:s'),
                'desde_ahora' => $this->formatDuracion($minPerfecta),
                'delta_normal_min' => $minPerfecta - $minNormal,
                'construccion' => 'p10 histórico de la ruta'
            ]
        ];

        // 4. Construir la línea de tiempo (pasos)
        $pasos = [];

        $pasos[] = [
            'concepto' => 'ancla',
            'titulo' => 'Punto de partida',
            'detalle' => 'Viaje ' . $r->ancla->ref . ' · ' . str_replace('_', ' ', $r->hito),
            'fecha' => $r->evento->format('Y-m-d H:i:s'),
            'min' => 0,
            'duracion' => '0:00',
            'acumulado_min' => 0
        ];

        // Agregamos el tiempo de traslado (usando el total del modelo)
        $pasos[] = [
            'concepto' => 'traslado',
            'titulo' => 'Tiempo de viaje estimado',
            'detalle' => 'Calculado por el modelo GBR basado en la ruta ' . $r->ruta,
            'fecha' => $fechaNormal->format('Y-m-d H:i:s'),
            'min' => $minNormal,
            'duracion' => $this->formatDuracion($minNormal),
            'acumulado_min' => $minNormal
        ];

        $pasos[] = [
            'concepto' => 'presenta',
            'titulo' => 'Se presenta en destino',
            'detalle' => 'Llegada estimada',
            'fecha' => $fechaNormal->format('Y-m-d H:i:s'),
            'min' => $minNormal,
            'duracion' => $this->formatDuracion($minNormal),
            'acumulado_min' => $minNormal
        ];

        // 5. Armar el JSON final
        return [
            'success' => true,
            'ref' => $r->objetivo->ref ?? '',
            'ahora' => Carbon::now()->format('Y-m-d H:i:s'),
            'placa' => $r->ancla->placa ?? null,
            'ruta' => $r->ruta,
            'ruta_nombre' => $r->ruta,
            'planta_carga' => $r->planta_clave,
            'planta_carga_nombre' => $r->planta_clave,

            'presenta' => $fechaNormal->format('Y-m-d H:i:s'),
            'presenta_rapido' => $fechaRapido->format('Y-m-d H:i:s'),
            'presenta_tardado' => $fechaTardado->format('Y-m-d H:i:s'),
            'presenta_perfecta' => $fechaPerfecta->format('Y-m-d H:i:s'),
            'presenta_probable' => $fechaBaseAjustada->format('Y-m-d H:i:s'),
            'presenta_consenso' => $fechaConsenso->format('Y-m-d H:i:s'),

            'presentaciones' => $presentaciones,

            'inicio_carga' => $fechaNormal->format('Y-m-d H:i:s'), // o sumarle espera si la tienes
            'espera_min' => 0,
            'espera_hhmm' => '0:00',
            'duracion_total_hhmm' => $this->formatDuracion($minNormal),

            'ventana' => [
                'desde' => $fechaRapido->format('Y-m-d H:i:s'),
                'hasta' => $fechaTardado->format('Y-m-d H:i:s'),
            ],

            'evidencia' => 'medido',
            'confianza' => 85,
            'confianza_motivo' => 'Modelo GBR',
            'ya_presento' => $r->real !== null,
            'atrasado' => false,

            'estado' => [
                'clave' => 'en_ruta',
                'etiqueta' => 'En Ruta',
                'motivo' => 'Modelo GBR'
            ],

            'ancla' => [
                'ref' => $r->ancla->ref ?? '',
                'hito' => $r->hito,
                'fecha' => $r->evento->format('Y-m-d H:i:s'),
                'edad_min' => $r->edad_min,
                'cerrada' => false,
            ],

            'pasos' => $pasos,

            'desglose' => [
                ['concepto' => 'traslado', 'min' => $minNormal, 'fuente' => 'modelo_gbr']
            ],

            'supuestos' => ['Modelo entrenado con datos de rutas y plantas.'],
            'advertencias' => [],
            'historia' => null,
            'candidatos' => []
        ];
    }

    private function formatDuracion($minutos)
    {
        if ($minutos === null) return '0:00';
        $abs = abs((int) $minutos);
        $h = intdiv($abs, 60);
        $m = $abs % 60;
        return ($minutos < 0 ? '-' : '') . "$h:" . str_pad((string)$m, 2, '0', STR_PAD_LEFT);
    }
}
