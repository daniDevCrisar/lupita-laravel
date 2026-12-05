<?php

namespace App\Http\Controllers;

use App\Prediccion\ComparacionModelos;
use App\Prediccion\ModeloGbr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Pantalla del modelo GBR entrenado (app/ModeloGBR/ModeloLogistica.php).
 *
 * A diferencia de la calculadora vieja, aca se eligen DOS referencias:
 *  - el ancla, de la que se toma el primer hito disponible segun la prioridad
 *    del entrenamiento (fin_descargue, ..., presenta_para_carga);
 *  - la referencia a predecir, de la que salen la ruta/planta y la hora real
 *    (si ya se registro) para comparar.
 *
 * El modelo devuelve minutos, que se suman al hito del ancla para obtener la
 * presenta_para_carga estimada de la referencia a predecir.
 */
class PrediccionModeloController extends Controller
{
    public static function index(Request $request)
    {
        $request->validate([
            'ancla' => 'nullable|string|max:20',
            'ref' => 'nullable|string|max:20',
            'banda' => 'nullable|in:auto,0_24h,24_72h,72h_mas',
            'escenario' => 'nullable|in:ninguno,' . implode(',', ModeloGbr::ESCENARIOS),
        ]);

        $ancla = mb_strtoupper(trim((string) $request->input('ancla', '')), 'UTF-8');
        $ref = mb_strtoupper(trim((string) $request->input('ref', '')), 'UTF-8');
        $banda = (string) $request->input('banda', 'auto');
        $escenario = (string) $request->input('escenario', 'normal');
        if ($escenario === 'ninguno' || !in_array($escenario, ModeloGbr::ESCENARIOS, true)) {
            $escenario = 'normal';
        }

        $resultado = null;
        if ($ancla !== '' || $ref !== '') {
            $resultado = ModeloGbr::predecir($ancla, $ref, $banda, $escenario);
        }

        return view('lupita.prediccion_modelo', [
            'ancla' => $ancla,
            'ref' => $ref,
            'banda' => $banda,
            'escenario' => $escenario,
            'resultado' => $resultado,
            'bandas' => ModeloGbr::ETIQUETAS_BANDA,
            'escenarios' => ModeloGbr::ETIQUETAS_ESCENARIO,
            'features_planta' => ModeloGbr::FEATURES_PLANTA,
        ]);
    }

    /**
     * Tabla de aciertos del modelo GBR: corre el modelo sobre las refs que ya
     * presentaron para carga y compara contra la hora real.
     */
    public static function aciertos(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date',
            'placa' => 'nullable|string|max:20',
            'limite' => 'nullable|in:' . implode(',', PrediccionController::FILAS_ACIERTOS),
            'banda' => 'nullable|in:auto,' . implode(',', ModeloGbr::BANDAS),
            'escenario' => 'nullable|in:ninguno,' . implode(',', ModeloGbr::ESCENARIOS),
        ]);

        $limite = (int) $request->input('limite', 0);
        if (!in_array($limite, PrediccionController::FILAS_ACIERTOS, true)) {
            $limite = 0;
        }

        $banda = (string) $request->input('banda', 'auto');
        if ($banda !== 'auto' && !in_array($banda, ModeloGbr::BANDAS, true)) {
            $banda = 'auto';
        }

        $escenario = (string) $request->input('escenario', 'normal');
        if ($escenario === 'ninguno' || !in_array($escenario, ModeloGbr::ESCENARIOS, true)) {
            $escenario = 'normal';
        }

        $soloValidos = $request->boolean('solo_validos');

        $filtros = [
            'desde' => $request->input('fecha_inicio'),
            'hasta' => $request->input('fecha_fin'),
            'placa' => trim((string) $request->input('placa', '')),
            'limite' => $limite,
            'banda' => $banda,
            'escenario' => $escenario,
            'solo_validos' => $soloValidos,
        ];

        $llave = 'prediccion:gbr:aciertos:v3:' . md5(json_encode($filtros));

        if ($request->boolean('refrescar')) {
            Cache::forget($llave);
        }

        $inicio = microtime(true);
        $aciertos = Cache::remember($llave, now()->addMinutes(10), fn () => ModeloGbr::backtest($filtros));
        $calculoMs = (int) round((microtime(true) - $inicio) * 1000);

        return view('lupita.prediccion_modelo_aciertos', [
            'filtros' => $filtros,
            'aciertos' => $aciertos,
            'calculo_ms' => $calculoMs,
            'solo_validos' => $soloValidos,
            'filas_tabla' => array_slice($aciertos->filas, 0, PrediccionController::FILAS_TABLA_ACIERTOS),
            'filas_candidatas' => count($aciertos->filas),
            'bandas' => ModeloGbr::ETIQUETAS_BANDA,
            'escenarios' => ModeloGbr::ETIQUETAS_ESCENARIO,
        ]);
    }

    /**
     * Compara el motor actual contra el GBR sobre las mismas referencias.
     */
    public static function comparacion(Request $request)
    {
        if (!$request->filled('fecha_inicio') && !$request->filled('fecha_fin')) {
            $request->merge([
                'fecha_inicio' => now()->toDateString(),
                'fecha_fin' => now()->toDateString(),
            ]);
        }

        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date',
            'placa' => 'nullable|string|max:20',
            'limite' => 'nullable|in:' . implode(',', PrediccionController::FILAS_ACIERTOS),
            'escenario' => 'nullable|in:ninguno,' . implode(',', ModeloGbr::ESCENARIOS),
        ]);

        $limite = (int) $request->input('limite', 40);
        if (!in_array($limite, PrediccionController::FILAS_ACIERTOS, true)) {
            $limite = 40;
        }

        $escenario = (string) $request->input('escenario', 'normal');
        if ($escenario === 'ninguno' || !in_array($escenario, ModeloGbr::ESCENARIOS, true)) {
            $escenario = 'normal';
        }

        $filtros = [
            'desde' => $request->input('fecha_inicio'),
            'hasta' => $request->input('fecha_fin'),
            'placa' => trim((string) $request->input('placa', '')),
            'limite' => $limite,
            'escenario' => $escenario,
        ];

        $llave = 'prediccion:comparacion:v1:' . md5(json_encode($filtros));

        if ($request->boolean('refrescar')) {
            Cache::forget($llave);
        }

        $inicio = microtime(true);
        $comparacion = Cache::remember(
            $llave,
            now()->addMinutes(10),
            fn () => ComparacionModelos::comparar($filtros)
        );
        $calculoMs = (int) round((microtime(true) - $inicio) * 1000);

        return view('lupita.prediccion_comparacion', [
            'filtros' => $filtros,
            'comparacion' => $comparacion,
            'calculo_ms' => $calculoMs,
            'filas_tabla' => array_slice($comparacion->filas, 0, PrediccionController::FILAS_TABLA_ACIERTOS),
            'filas_candidatas' => count($comparacion->filas),
            'bandas' => ModeloGbr::ETIQUETAS_BANDA,
            'escenarios' => ModeloGbr::ETIQUETAS_ESCENARIO,
        ]);
    }
}
