<?php

namespace App\Prediccion;

use Carbon\Carbon;

final class Frescura
{
    public const DIAS = 14;

    public static function medir($valor): object
    {
        if ($valor === null || $valor === '') {
            return (object) ['dias' => null, 'stale' => true];
        }

        try {
            $fecha = Carbon::parse((string) $valor);
        } catch (\Throwable $e) {
            return (object) ['dias' => null, 'stale' => true];
        }

        $dias = (int) $fecha->diffInDays(Carbon::now());

        return (object) ['dias' => $dias, 'stale' => $dias > self::DIAS];
    }
}
