<?php
declare(strict_types=1);

final class ModeloLogistica
{
    private array $d;

    private const FALLBACKS = [
        'trt_id'       => 'SIN_TRT',
        'conductor_id' => 'SIN_CONDUCTOR',
        'placa'        => 'SIN_PLACA',
        'etapa_base'   => 'SIN_EVENTO',
        'planta_clave' => 'SIN_PLANTA',
    ];

    public function __construct(string $ruta = __DIR__ . '/modelo_data.php')
    {
        $this->d = require $ruta; // con OPcache queda en memoria compartida
    }

    /** sklearn convierte X a float32 antes de recorrer los árboles. */
    private static function f32(float $x): float
    {
        return unpack('f', pack('f', $x))[1];
    }

    public static function normalizarClave(?string $t): string
    {
        if ($t === null || $t === '') return '';
        $s = mb_strtoupper(trim($t), 'UTF-8');
        $s = preg_replace('/^(RUT_|LOC_)/', '', $s);
        return trim($s);
    }

    /** Métricas de planta (equivale a indice_planta + extraer_origen_desde_ruta). */
    public function featuresPlanta(string $rutaId): array
    {
        $s = self::normalizarClave($rutaId);
        $origen = str_contains($s, '-') ? trim(explode('-', $s, 2)[0]) : $s;
        return $this->d['indice_planta'][$origen] ?? [];
    }

    /** Si la banda tiene un modelo entrenado para esa ruta. */
    public function tieneRuta(string $banda, string $ruta): bool
    {
        return isset($this->d['bandas'][$banda]['modelos_por_ruta'][$ruta]);
    }

    /**
     * Percentiles de fallback (p10, p25, p50, p85, mean) de la ruta o global.
     * Es el `stats_fb` del script de evaluación con el que se entrenó.
     */
    public function estadisticas(string $banda, ?string $ruta = null): array
    {
        $b = $this->d['bandas'][$banda] ?? [];
        if ($ruta !== null && isset($b['percentiles_por_ruta'][$ruta])) {
            return $b['percentiles_por_ruta'][$ruta];
        }

        return $b['percentiles_global'] ?? ['p10' => 0.0, 'p25' => 0.0, 'p50' => 0.0, 'p85' => 0.0, 'mean' => 0.0];
    }

    /**
     * Predice varios cuantiles de una vez. Cuando el artefacto apunta varios
     * cuantiles al mismo modelo (como en este entrenamiento), cada modelo se
     * recorre una sola vez.
     *
     * @param string[] $cuantiles 'perfecto'|'rapido'|'normal'|'tardado'
     * @return array<string,float>
     */
    public function predecirCuantiles(string $banda, array $f, ?string $ruta, array $cuantiles): array
    {
        $b = $this->d['bandas'][$banda] ?? throw new InvalidArgumentException("Banda inválida: $banda");

        if ($ruta !== null) {
            $stats = $b['percentiles_por_ruta'][$ruta] ?? ($b['percentiles_global'] ?? []);
        } else {
            $stats = $b['percentiles_global'] ?? [];
        }

        $salida = [];
        $cache = [];
        foreach ($cuantiles as $cuantil) {
            $id = $ruta !== null
                ? ($b['cuantiles_por_ruta'][$ruta][$cuantil] ?? null)
                : ($b['cuantiles_global'][$cuantil] ?? null);

            if ($id !== null) {
                $cache[$id] ??= $this->predecirModelo($id, $f);
                $salida[$cuantil] = $cache[$id];
                continue;
            }

            $clave = ['perfecto' => 'p10', 'rapido' => 'p25', 'normal' => 'p50', 'tardado' => 'p85'][$cuantil] ?? 'p50';
            $salida[$cuantil] = (float) ($stats[$clave] ?? 0.0);
        }

        return $salida;
    }

    /**
     * Predice un cuantil con la misma regla que el script de entrenamiento:
     *  - con ruta elegida: modelo de cuantil de la ruta; si falta, percentil de
     *    la ruta (o global si la ruta no tiene percentiles);
     *  - sin ruta: modelo de cuantil global; si falta, percentil global.
     *
     * @param string $cuantil 'perfecto'|'rapido'|'normal'|'tardado'
     */
    public function predecirCuantil(string $banda, array $f, ?string $ruta, string $cuantil): float
    {
        $b = $this->d['bandas'][$banda] ?? throw new InvalidArgumentException("Banda inválida: $banda");

        if ($ruta !== null) {
            $id = $b['cuantiles_por_ruta'][$ruta][$cuantil] ?? null;
            $stats = $b['percentiles_por_ruta'][$ruta] ?? ($b['percentiles_global'] ?? []);
        } else {
            $id = $b['cuantiles_global'][$cuantil] ?? null;
            $stats = $b['percentiles_global'] ?? [];
        }

        if ($id !== null) {
            return $this->predecirModelo($id, $f);
        }

        $clave = ['perfecto' => 'p10', 'rapido' => 'p25', 'normal' => 'p50', 'tardado' => 'p85'][$cuantil] ?? 'p50';

        return (float) ($stats[$clave] ?? 0.0);
    }

    private function predecirModelo(string $id, array $f): float
    {
        $m = $this->d['pool'][$id];
        $x = [];

        foreach ($m['cat'] as $i => $col) {
            $v = $f[$col] ?? null;
            $v = ($v === null || trim((string)$v) === '')
                ? (self::FALLBACKS[$col] ?? 'SIN_DATO')
                : trim((string)$v);
            $x[] = (float)($m['cat_maps'][$i][$v] ?? -1); // desconocido => -1
        }

        foreach ($m['num'] as $i => $col) {
            $v = $f[$col] ?? null;
            if ($v === null || $v === '' || (is_float($v) && is_nan($v))) {
                $v = $m['medians'][$i]; // imputación por mediana
            }
            $x[] = (float)$v;
        }

        $x = array_map([self::class, 'f32'], $x);

        $suma = 0.0;
        foreach ($m['trees'] as $t) {
            $n = 0;
            while ($t['l'][$n] !== -1) {
                $n = ($x[$t['f'][$n]] <= $t['t'][$n]) ? $t['l'][$n] : $t['r'][$n];
            }
            $suma += $t['v'][$n];
        }
        return $m['init'] + $m['lr'] * $suma;
    }

    /**
     * @param string      $banda     '0_24h' | '24_72h' | '72h_mas'
     * @param array       $f         features (trt_id, conductor_id, placa, etapa_base,
     *                               planta_clave, hora_evento, dia_semana_evento, planta_*)
     * @param string|null $ruta      ruta_id tal cual en entrenamiento
     * @param string|null $escenario 'perfecto'|'rapido'|'normal'|'tardado'|null
     * @return float minutos de diferencia predichos
     */
    public function predecir(string $banda, array $f, ?string $ruta = null, ?string $escenario = null): float
    {
        // 1. Validar que la banda exista
        $b = $this->d['bandas'][$banda] ?? throw new InvalidArgumentException("Banda inválida: $banda");

        // 2. Buscar si la ruta tiene un modelo específico entrenado
        if ($ruta !== null && isset($b['modelos_por_ruta'][$ruta])) {
            // En el nuevo modelo, $b['modelos_por_ruta'][$ruta] ES el ID del modelo en el pool
            $id = $b['modelos_por_ruta'][$ruta];
        } else {
            // Si no hay modelo por ruta, usar el modelo global de la banda
            $id = $b['modelo_global'] ?? null;
        }

        //2 modelos anteriores
//        if ($ruta !== null && isset($b['modelos_por_ruta'][$ruta])) {
//            $id = $escenario !== null ? ($b['cuantiles_por_ruta'][$ruta][$escenario] ?? null) : null;
//            $id ??= $b['modelos_por_ruta'][$ruta];
//        } else {
//            $id = $escenario !== null ? ($b['cuantiles_global'][$escenario] ?? null) : null;
//            $id ??= $b['modelo_global'];
//        }

        // 3. Si no hay ningún modelo entrenado (ej. banda con muy pocos datos)
        // usamos el fallback de percentiles históricos
        if ($id === null) {
            // Intentar obtener percentiles de la ruta, si no, los globales
            $p = ($ruta !== null ? ($b['percentiles_por_ruta'][$ruta] ?? null) : null) ?? $b['percentiles_global'] ?? [];

            // Mapear el escenario al percentil correspondiente
            $clave = ['perfecto' => 'p10', 'rapido' => 'p25', 'normal' => 'p50', 'tardado' => 'p85'][$escenario ?? ''] ?? 'p50';

            return (float)($p[$clave] ?? 0.0);
        }

        // 4. Si hay modelo, predecir usando los árboles
        return $this->predecirModelo($id, $f);
    }
}
