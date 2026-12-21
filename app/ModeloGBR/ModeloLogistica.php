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
        $this->d = require $ruta;
    }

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

    public function featuresPlanta(string $rutaId): array
    {
        $s = self::normalizarClave($rutaId);
        $origen = str_contains($s, '-') ? trim(explode('-', $s, 2)[0]) : $s;
        return $this->d['indice_planta'][$origen] ?? [];
    }

    public function tieneRuta(string $banda, string $ruta): bool
    {
        return isset($this->d['bandas'][$banda]['modelos_por_ruta'][$ruta]);
    }

    public function estadisticas(string $banda, ?string $ruta = null): array
    {
        $b = $this->d['bandas'][$banda] ?? [];
        if ($ruta !== null && isset($b['percentiles_por_ruta'][$ruta])) {
            return $b['percentiles_por_ruta'][$ruta];
        }
        return $b['percentiles_global'] ?? ['p10' => 0.0, 'p25' => 0.0, 'p50' => 0.0, 'p85' => 0.0, 'mean' => 0.0];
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
     * Predice los minutos que faltan hasta el `presenta_para_carga` del VIAJE SIGUIENTE
     * del mismo camión (placa), medidos desde el ancla (última etapa conocida del viaje actual).
     *
     * @param string      $banda     '0_12h' | '12_24h' | '24_48h' | '48h_mas'
     * @param array       $f         features calculadas sobre el VIAJE ACTUAL (el ancla):
     *                               placa, etapa_base, planta_clave,
     *                               hora_evento, dia_semana_evento, ruta_tiempo_final,
     *                               es_mismo_ubigeo, planta_*
     * @param string|null $ruta      ruta_id del viaje actual (ancla)
     * @param string|null $escenario 'perfecto'|'rapido'|'normal'|'tardado'|null (solo fallback)
     * @return float minutos desde el ancla hasta el presenta_para_carga del viaje siguiente
     */
    public function predecir(string $banda, array $f, ?string $ruta = null, ?string $escenario = null): float
    {
        // 1. Validar que la banda exista
        $b = $this->d['bandas'][$banda] ?? throw new InvalidArgumentException("Banda inválida: $banda");

        // 2. Buscar si la ruta tiene un modelo específico entrenado
        if ($ruta !== null && isset($b['modelos_por_ruta'][$ruta])) {
            $id = $b['modelos_por_ruta'][$ruta];
        } else {
            // Si no hay modelo por ruta, usar el modelo global de la banda
            $id = $b['modelo_global'] ?? null;
        }

        // 3. Si no hay ningún modelo entrenado (ej. banda con muy pocos datos)
        // usamos el fallback de percentiles históricos
        if ($id === null) {
            $p = ($ruta !== null ? ($b['percentiles_por_ruta'][$ruta] ?? null) : null) ?? $b['percentiles_global'] ?? [];
            $clave = ['perfecto' => 'p10', 'rapido' => 'p25', 'normal' => 'p50', 'tardado' => 'p85'][$escenario ?? ''] ?? 'p50';
            return (float)($p[$clave] ?? 0.0);
        }

        // 4. Si hay modelo, predecir usando los árboles
        return $this->predecirModelo($id, $f);
    }

    /**
     * Predice el timestamp (Unix o DateTime) en que el camión se presentará a cargar
     * en el VIAJE SIGUIENTE, dado el timestamp del ancla (última etapa conocida del viaje actual).
     *
     * @param string            $banda          '0_12h' | '12_24h' | '24_48h' | '48h_mas'
     * @param array             $f              features del viaje actual (ancla)
     * @param int|DateTimeInterface $tsAncla    timestamp del ancla (última etapa conocida del viaje actual)
     * @param string|null       $ruta           ruta_id del viaje actual (ancla)
     * @param string|null       $escenario      'perfecto'|'rapido'|'normal'|'tardado'|null
     * @return int timestamp Unix estimado del presenta_para_carga del viaje siguiente
     */
    public function predecirHoraPresenta(
        string $banda,
        array $f,
        int|DateTimeInterface $tsAncla,
        ?string $ruta = null,
        ?string $escenario = null
    ): int {
        $minutos = $this->predecir($banda, $f, $ruta, $escenario);
        $ts = $tsAncla instanceof DateTimeInterface ? $tsAncla->getTimestamp() : $tsAncla;
        return $ts + (int)round($minutos * 60);
    }

    public function getRutaPromedio(string $ruta): ?float
    {
        $r = $this->d['indice_rutas'][$ruta] ?? null;
        if ($r === null) return null;
        $v = $r['prom_min'] ?? null;
        return ($v === null || (is_float($v) && is_nan($v))) ? null : (float) $v;
    }

    public function getHorarioPromedio(string $ruta, int $dia, int $hora): ?float
    {
        $v = $this->d['indice_horario'][$ruta]["{$dia}_{$hora}"] ?? null;
        return ($v === null || (is_float($v) && is_nan($v))) ? null : (float) $v;
    }
}
