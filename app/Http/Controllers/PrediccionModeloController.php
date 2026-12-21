<?php

namespace App\Http\Controllers;

use App\Prediccion\ComparacionModelos;
use App\Prediccion\ModeloGbr;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class PrediccionModeloController extends Controller
{
    public static function index(Request $request)
    {
        $request->validate([
            'ancla' => 'nullable|string|max:20',
            'ref' => 'nullable|string|max:20',
            'banda' => 'nullable|in:auto,0_12h,12_24h,24_48h,48h_mas',
        ]);

        $ancla = mb_strtoupper(trim((string) $request->input('ancla', '')), 'UTF-8');
        $ref = mb_strtoupper(trim((string) $request->input('ref', '')), 'UTF-8');
        $banda = (string) $request->input('banda', 'auto');

        $resultado = null;
        if ($ancla !== '' || $ref !== '') {
            $resultado = ModeloGbr::predecir($ancla, $ref, $banda);
        }

        return view('lupita.prediccion_modelo', [
            'ancla' => $ancla,
            'ref' => $ref,
            'banda' => $banda,
            'resultado' => $resultado,
            'bandas' => [
                'auto' => 'Automático',
                '0_12h' => '0 a 12 h',
                '12_24h' => '12 a 24 h',
                '24_48h' => '24 a 48 h',
                '48h_mas' => '48 h a más',
            ],
            'features_planta' => ModeloGbr::FEATURES_PLANTA,
        ]);
    }

    public static function aciertos(Request $request)
    {
        $request->validate([
            'fecha_inicio' => 'nullable|date',
            'fecha_fin' => 'nullable|date',
            'placa' => 'nullable|string|max:20',
            'limite' => 'nullable|in:50,100,200,500,1000,2000,5000,10000',
            'banda' => 'nullable|in:auto,0_12h,12_24h,24_48h,48h_mas',
            'escenario' => 'nullable|in:ninguno,perfecta,rapido,normal,consenso,base_ajustada,tardado',
            'hito' => 'nullable|string|in:inicio_descargue,fin_descargue,inicio_ruta,fin_de_carga,presenta_para_carga,qr_llegada_destino',
        ]);

        $limite = (int) $request->input('limite', 0);
        if (!in_array($limite, [50, 100, 200, 500, 1000, 2000, 5000, 10000], true)) {
            $limite = 0;
        }

        $banda = (string) $request->input('banda', 'auto');
        if ($banda !== 'auto' && !in_array($banda, ['0_12h', '12_24h', '24_48h', '48h_mas'], true)) {
            $banda = 'auto';
        }

        $soloValidos = $request->boolean('solo_validos');

        $filtros = [
            'desde' => $request->input('fecha_inicio'),
            'hasta' => $request->input('fecha_fin'),
            'placa' => trim((string) $request->input('placa', '')),
            'limite' => $limite,
            'banda' => $banda,
            'solo_validos' => $soloValidos,
            'hito' => $request->input('hito'),
        ];

        $llave = 'prediccion:gbr:aciertos:v5:' . md5(json_encode($filtros));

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
            'bandas' => [
                'auto' => 'Automático',
                '0_12h' => '0 a 12 h',
                '12_24h' => '12 a 24 h',
                '24_48h' => '24 a 48 h',
                '48h_mas' => '48 h a más',
            ],
        ]);
    }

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
            'limite' => 'nullable|in:0,50,100,200,500,1000,2000,5000,10000',
            'solo_mismo_ubigeo' => 'nullable|boolean',
            'hito' => 'nullable|string|in:inicio_descargue,fin_descargue,inicio_ruta,fin_de_carga,presenta_para_carga,qr_llegada_destino',
        ]);

        $limite = (int) $request->input('limite', 0);

        $filtros = [
            'desde' => $request->input('fecha_inicio'),
            'hasta' => $request->input('fecha_fin'),
            'placa' => trim((string) $request->input('placa', '')),
            'limite' => $limite,
            'hito' => $request->input('hito'),
            'solo_mismo_ubigeo' => $request->boolean('solo_mismo_ubigeo'),
        ];

        $llave = 'prediccion:comparacion:v3:' . md5(json_encode($filtros));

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
            'bandas' => [
                'auto' => 'Automático',
                '0_12h' => '0 a 12 h',
                '12_24h' => '12 a 24 h',
                '24_48h' => '24 a 48 h',
                '48h_mas' => '48 h a más',
            ],
        ]);
    }
}
