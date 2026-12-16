<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Prediccion\ModeloGbr;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use stdClass;
use App\Database\DBPrediccion; // Asegúrate de tener este use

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

        // --- EVALUACIÓN DE REGLAS DE NEGOCIO ---
        if ($this->debeUsarMotorViejo($ref, $ancla)) {
            return $this->predecirConMotorViejo($ref, $ancla, $request->query('ahora'));
        }

        // --- SI PASA EL FILTRO, USAMOS EL GBR ---
        try {
            $resultado = ModeloGbr::predecir($ancla, $ref, 'auto', true);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'error' => 'Error del modelo: ' . $e->getMessage()], 500);
        }

        if (!$resultado->ok) {
            return response()->json([
                'success' => false,
                'error' => $resultado->error,
                'ref' => $ref,
                'ruta_requerida' => $resultado->ruta ?? null,
                'ruta_objetivo' => $resultado->ruta_objetivo ?? null,
            ], 404);
        }

        if (class_exists('\App\Database\DBPrediccionResultados')) {
            \App\Database\DBPrediccionResultados::guardar($resultado, 'api_gbr');
        }

        $json = json_encode($this->respuesta_json_completa($resultado), JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);
        return response($json, 200)->header('Content-Type', 'application/json');
    }

    /**
     * Evalúa si la petición debe ser derivada al motor antiguo.
     * Actualmente: si el ancla es 'inicio_descargue' y el destino del ancla es el mismo
     * que el origen de la nueva ruta.
     */
    private function debeUsarMotorViejo(string $ref, string $anclaRef): bool
    {
        if ($anclaRef === '') {
            return false;
        }

        try {
            $anclaData = \App\Database\DBPrediccion::ref($anclaRef);
            $actualData = \App\Database\DBPrediccion::ref($ref);

            if (!$anclaData || !$actualData) {
                return false;
            }

            // 1. Verificamos el hito del ancla
            $hitoAncla = \App\Database\DBPrediccion::hito_mas_reciente($anclaData);

            // 2. Extraemos las rutas
            $rutaAncla = $anclaData->ruta_id ?? '';
            $rutaActual = $actualData->ruta_id ?? '';

            // 3. Extraemos las plantas (asumiendo formato RUT_X-Y, o usando el origen/destino del objeto si existe)
            $partesAncla = explode('-', str_replace('RUT_', '', $rutaAncla));
            $destinoAncla = $partesAncla[1] ?? $anclaData->destino_id ?? '';

            $partesActual = explode('-', str_replace('RUT_', '', $rutaActual));
            $origenActual = $partesActual[0] ?? $actualData->origen_id ?? '';

            // 4. Buscamos los ubigeos en la tabla locales (agregando LOC_ si hace falta)
            $ubiDestinoAncla = $this->obtenerUbigeoLocal($destinoAncla);
            $ubiOrigenActual = $this->obtenerUbigeoLocal($origenActual);

            $mismoUbigeo = ($ubiDestinoAncla && $ubiOrigenActual && $ubiDestinoAncla === $ubiOrigenActual);

            // 5. LOG DE AUDITORÍA: Esto te dirá en el laravel.log por qué falla o pasa
            \Log::info("Híbrido Check: Ref {$ref} | Hito Ancla: {$hitoAncla} | Ubigeo Destino Ancla: {$ubiDestinoAncla} | Ubigeo Origen Actual: {$ubiOrigenActual} | Mismo: " . ($mismoUbigeo ? 'SÍ' : 'NO'));

            // 6. Condición final: si el hito es inicio_descargue Y es el mismo ubigeo
            if ($hitoAncla === 'inicio_descargue' && $mismoUbigeo) {
                return true;
            }

        } catch (\Throwable $e) {
            \Log::error("Error en debeUsarMotorViejo: " . $e->getMessage());
        }

        return false;
    }

    private function respuesta_json_completa(stdClass $r): array
    {
        // 1. Obtener los percentiles (márgenes) desde el modelo PHP
        $modeloLogistica = new \ModeloLogistica(app_path('ModeloGBR/modelo_data.php'));
        $stats = $modeloLogistica->estadisticas($r->banda, $r->ruta_elegida);

        // 2. Calcular las 6 fechas base (lo que dicta el modelo)
        $minNormal = $this->num($r->minutos);
        $minPerfecta = $this->num($stats['p10'] ?? $minNormal);
        $minRapido = $this->num($stats['p25'] ?? $minNormal);
        $minTardado = $this->num($stats['p85'] ?? $minNormal);

        $sesgo = $this->num(($stats['mean'] ?? 0) - ($stats['p50'] ?? 0));
        $minBaseAjustada = $this->num($minNormal + $sesgo);
        $minConsenso = $this->num(($minRapido + $minNormal + $minBaseAjustada) / 3.0);

        $minPerfecta = min($minPerfecta, $minRapido);

        $sumar = fn($min) => $r->evento->copy()->addSeconds((int) round($min * 60));

        $fechaPerfecta = $sumar($minPerfecta);
        $fechaRapido = $sumar($minRapido);
        $fechaNormal = $sumar($minNormal);
        $fechaBaseAjustada = $sumar($minBaseAjustada);
        $fechaConsenso = $sumar($minConsenso);
        $fechaTardado = $sumar($minTardado);

        // 3. Construir "presentaciones"
        $presentaciones = [
            [
                'clave' => 'perfecta', 'etiqueta' => 'Perfecta', 'descripcion' => 'si el viaje sale perfecto',
                'fecha' => $fechaPerfecta->format('Y-m-d H:i:s'), 'desde_ahora' => $this->formatDuracion($minPerfecta),
                'delta_normal_min' => $this->num($minPerfecta - $minNormal), 'construccion' => 'p10 histórico de la ruta'
            ],
            [
                'clave' => 'rapido', 'etiqueta' => 'Rápido', 'descripcion' => 'si vuelve como sus mejores viajes',
                'fecha' => $fechaRapido->format('Y-m-d H:i:s'), 'desde_ahora' => $this->formatDuracion($minRapido),
                'delta_normal_min' => $this->num($minRapido - $minNormal), 'construccion' => 'p25 histórico de la ruta'
            ],
            [
                'clave' => 'normal', 'etiqueta' => 'Normal', 'descripcion' => 'la estimación central del modelo GBR',
                'fecha' => $fechaNormal->format('Y-m-d H:i:s'), 'desde_ahora' => $this->formatDuracion($minNormal),
                'delta_normal_min' => 0, 'construccion' => 'modelo entrenado'
            ],
            [
                'clave' => 'probable', 'etiqueta' => 'Base ajustada', 'descripcion' => 'la hora publicada corregida con el sesgo',
                'fecha' => $fechaBaseAjustada->format('Y-m-d H:i:s'), 'desde_ahora' => $this->formatDuracion($minBaseAjustada),
                'delta_normal_min' => $sesgo, 'construccion' => 'normal + sesgo'
            ],
            [
                'clave' => 'consenso', 'etiqueta' => 'Consenso', 'descripcion' => 'el promedio de la rápida, la normal y la base ajustada',
                'fecha' => $fechaConsenso->format('Y-m-d H:i:s'), 'desde_ahora' => $this->formatDuracion($minConsenso),
                'delta_normal_min' => $this->num($minConsenso - $minNormal), 'construccion' => 'promedio de las 3 fechas'
            ],
            [
                'clave' => 'tardado', 'etiqueta' => 'Tardado', 'descripcion' => 'si se le cruza un descanso largo o una cola',
                'fecha' => $fechaTardado->format('Y-m-d H:i:s'), 'desde_ahora' => $this->formatDuracion($minTardado),
                'delta_normal_min' => $this->num($minTardado - $minNormal), 'construccion' => 'p85 histórico de la ruta'
            ]
        ];

        // 4. Construir "pasos"
        $pasos = [];
        $pasos[] = [
            'concepto' => 'ancla', 'titulo' => 'Punto de partida',
            'detalle' => 'Viaje ' . $r->ancla->ref . ' · ' . str_replace('_', ' ', $r->hito),
            'fecha' => $r->evento->format('Y-m-d H:i:s'), 'min' => 0, 'duracion' => '0:00', 'acumulado_min' => 0
        ];
        $pasos[] = [
            'concepto' => 'traslado', 'titulo' => 'Tiempo de viaje estimado',
            'detalle' => 'Calculado por el modelo GBR basado en la ruta ' . $r->ruta,
            'fecha' => $fechaNormal->format('Y-m-d H:i:s'), 'min' => $minNormal,
            'duracion' => $this->formatDuracion($minNormal), 'acumulado_min' => $minNormal
        ];
        $pasos[] = [
            'concepto' => 'presenta', 'titulo' => 'Se presenta en destino',
            'detalle' => 'Llegada estimada',
            'fecha' => $fechaNormal->format('Y-m-d H:i:s'), 'min' => $minNormal,
            'duracion' => $this->formatDuracion($minNormal), 'acumulado_min' => $minNormal
        ];

        // 5. Armar el JSON final
        return [
            'success' => true,
            'ref' => $r->objetivo->ref ?? '',
            'ahora' => Carbon::now()->format('Y-m-d H:i:s'),
            'placa' => $r->ancla->placa ?? null,
            'ruta' => $r->ruta,
            'ruta_objetivo' => $r->ruta_objetivo ?? $r->ruta,
            'ruta_nombre' => $r->ruta,
            'planta_carga' => $r->planta_clave,
            'planta_carga_nombre' => $r->planta_clave,
            'presenta' => $fechaNormal->format('Y-m-d H:i:s'),
            'presenta_rapido' => $fechaRapido->format('Y-m-d H:i:s'),
            'presenta_tardado' => $fechaTardado->format('Y-m-d H:i:s'),
            'presenta_perfecta' => $fechaPerfecta->format('Y-m-d H:i:s'),
            'presenta_probable' => $fechaBaseAjustada->format('Y-m-d H:i:s'),
            'presenta_consenso' => $fechaConsenso->format('Y-m-d H:i:s'),
            'sesgo' => [
                'clase' => 'gbr',
                'min' => $sesgo,
                'aplicado' => $sesgo != 0,
            ],
            'presentaciones' => $presentaciones,
            'inicio_carga' => $fechaNormal->format('Y-m-d H:i:s'),
            'espera_min' => 0,
            'espera_hhmm' => '0:00',
            'duracion_total_hhmm' => $this->formatDuracion($minNormal),
            'ventana' => [
                'desde' => $fechaRapido->format('Y-m-d H:i:s'),
                'hasta' => $fechaTardado->format('Y-m-d H:i:s'),
                'fuente' => 'percentiles_gbr',
                'cobertura' => 70,
            ],
            'evidencia' => 'medido',
            'confianza' => 85,
            'confianza_motivo' => 'Modelo GBR',
            'ya_presento' => $r->real !== null,
            'atrasado' => false,
            'presenta_crudo' => null,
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
            'factor_dia' => null,
            'planta_cola' => null,
            'geoapify' => (object) ['usado' => false],
            'ubicacion' => null,
            'desglose' => [
                ['concepto' => 'traslado', 'min' => $minNormal, 'fuente' => 'modelo_gbr']
            ],
            'supuestos' => ['Modelo entrenado con datos de rutas y plantas.'],
            'advertencias' => [],
            'historia' => null,
            'candidatos' => []
        ];
    }

    /**
     * Helper para obtener el ubigeo de un local dado su ID.
     */
    private function obtenerUbigeoLocal(?string $plantaId): ?string
    {
        if (!$plantaId) return null;

        $plantaId = strtoupper(trim($plantaId));
        if (!str_starts_with($plantaId, 'LOC_')) {
            $plantaId = 'LOC_' . $plantaId;
        }

        $local = \Illuminate\Support\Facades\DB::table('locales')->where('id', $plantaId)->first();
        return $local ? $local->distrito_ubigeo : null;
    }

    /**
     * Ejecuta la predicción con el motor antiguo y devuelve la respuesta JSON.
     */
    private function predecirConMotorViejo(string $ref, string $anclaRef, ?string $ahora)
    {
        try {
            // Llamamos al motor viejo
            $opcionesViejas = [
                'ancla_ref' => $anclaRef,
                'ahora' => $ahora ?: Carbon::now()->format('Y-m-d H:i:s'),
            ];

            $resultadoViejo = \App\Prediccion\Servicio::predecir($ref, $opcionesViejas);

            if (!empty($resultadoViejo->error)) {
                throw new \Exception($resultadoViejo->error);
            }

            if (class_exists('\App\Database\DBPrediccionResultados')) {
                \App\Database\DBPrediccionResultados::guardar($resultadoViejo, 'api_motor_viejo_hibrido');
            }

            // 🚨 AQUÍ ESTÁ LA MAGIA: Devolvemos el JSON del motor viejo SIN TOCARLO
            // Usamos el mismo método estático que usa el motor viejo para formatear su JSON
            return response()->json(\App\Http\Controllers\Api\PrediccionApiController::respuesta_json($resultadoViejo));

        } catch (\Throwable $e) {
            \Log::warning("Fallo motor viejo en híbrido para ref {$ref}: " . $e->getMessage());

            // Fallback al GBR
            try {
                $resultadoGbr = ModeloGbr::predecir($anclaRef, $ref, 'auto', true);
                if ($resultadoGbr->ok) {
                    $json = json_encode($this->respuesta_json_completa($resultadoGbr), JSON_PRESERVE_ZERO_FRACTION | JSON_PARTIAL_OUTPUT_ON_ERROR);
                    return response($json, 200)->header('Content-Type', 'application/json');
                }
            } catch (\Throwable $e2) {
                \Log::error("Fallo también el fallback GBR: " . $e2->getMessage());
            }

            return response()->json(['success' => false, 'error' => 'Error en ambos motores: ' . $e->getMessage()], 500);
        }
    }

    private function formatDuracion($minutos)
    {
        if ($minutos === null) return '0:00';
        $abs = abs((int) $minutos);
        $h = intdiv($abs, 60);
        $m = $abs % 60;
        return ($minutos < 0 ? '-' : '') . "$h:" . str_pad((string)$m, 2, '0', STR_PAD_LEFT);
    }
    private function num($valor) {
        if ($valor === null) return null;
        // Redondea al entero más cercano y lo devuelve como entero
        return (int) round((float)$valor);
    }
}
