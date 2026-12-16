<?php

namespace App\Http\Controllers;

use App\Database\DBConductoresCasos;
use App\Tools\ExcelTool;
use Illuminate\Http\Request;

class LogConductoresController extends Controller
{
    public function nuevo(){
        return view('lupita.log_conductor_nuevo');
    }

    public function exportarAbiertos()
    {
        $cabeceras = [
            'ID', 'Conductor', 'ID conductor', 'Transportista', 'Tipo', 'Motivo',
            'Estado', 'Score', 'Fallidas', 'Exitosas', 'Ubicacion', 'Analisis',
            'Accion', 'Respuesta', 'Resultado', 'Comentario', 'Fecha reporte',
            'Compromiso', 'Fecha resultado', 'Actualizado', 'Eventos',
        ];

        $filas = [];
        foreach (DBConductoresCasos::abiertosParaExcel() as $caso) {
            $metricas = json_decode((string) ($caso->metricas ?? ''), true) ?: [];
            $evidencia = json_decode((string) ($caso->evidencia ?? ''), true) ?: [];
            $fallidas = $metricas['fallidas'] ?? $evidencia['metricas']['fallidas'] ?? null;
            $exitosas = $metricas['exitosas'] ?? $evidencia['metricas']['exitosas'] ?? null;

            $filas[] = [
                (int) $caso->id_log_conductor,
                (string) $caso->conductor,
                (int) $caso->id_conductor,
                (string) $caso->trt_nombres,
                (string) ($caso->tipo_caso ?? ''),
                (string) ($caso->motivo ?? ''),
                (string) ($caso->status ?? ''),
                (int) $caso->score,
                $fallidas === null ? '' : (int) $fallidas,
                $exitosas === null ? '' : (int) $exitosas,
                (string) ($caso->ubicacion ?? ''),
                (string) ($caso->analisis ?? ''),
                (string) ($caso->accion ?? ''),
                (string) ($caso->respuesta ?? ''),
                (string) ($caso->resultado ?? ''),
                (string) ($caso->acuerdo ?? ''),
                $caso->fecha_reporte ? \Carbon\Carbon::parse($caso->fecha_reporte)->toDateString() : '',
                $caso->fecha_compromiso ? \Carbon\Carbon::parse($caso->fecha_compromiso)->toDateString() : '',
                $caso->fecha_resultado ? \Carbon\Carbon::parse($caso->fecha_resultado)->toDateString() : '',
                $caso->updated_at ? \Carbon\Carbon::parse($caso->updated_at)->format('Y-m-d H:i:s') : '',
                (int) $caso->eventos,
            ];
        }

        $xlsx = ExcelTool::xlsx($cabeceras, $filas, 'Casos abiertos');

        return response($xlsx, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="casos_conductores_abiertos_' . date('Ymd_His') . '.xlsx"',
        ]);
    }
}
