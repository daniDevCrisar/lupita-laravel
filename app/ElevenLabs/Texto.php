<?php

namespace App\ElevenLabs;

/**
 * Normalizacion de texto para todo lo que este modulo escribe.
 *
 * REGLA DEL SISTEMA (2026-11-30, la definio el usuario)
 * Todo va en **MAYUSCULAS y SIN TILDES**: `JOSE` y no `JOSÉ`. Los datos historicos
 * siguen la misma convencion: `conductores.nombres` no tiene ni una tilde en 2.609
 * filas, y los ids de VAPI tambien son mayusculas.
 *
 * POR QUE UN MAPA EXPLICITO Y NO iconv()
 * `iconv('UTF-8','ASCII//TRANSLIT')` esta roto en este entorno: convierte
 * "mañana" en "ma~nana" y "sábado" en "s'abado". Ya paso con el parser de fechas,
 * asi que aqui se usa una tabla de reemplazo explicita, igual que en
 * `AnalizadorTranscripcion::normalizar()` y `FechaTexto`.
 */
class Texto
{
    /** Vocales con tilde/dieresis y enie, en minuscula y mayuscula. */
    private const TILDES = [
        'á' => 'A', 'é' => 'E', 'í' => 'I', 'ó' => 'O', 'ú' => 'U',
        'à' => 'A', 'è' => 'E', 'ì' => 'I', 'ò' => 'O', 'ù' => 'U',
        'â' => 'A', 'ê' => 'E', 'î' => 'I', 'ô' => 'O', 'û' => 'U',
        'ä' => 'A', 'ë' => 'E', 'ï' => 'I', 'ö' => 'O', 'ü' => 'U',
        'ã' => 'A', 'õ' => 'O', 'ñ' => 'N',
        'Á' => 'A', 'É' => 'E', 'Í' => 'I', 'Ó' => 'O', 'Ú' => 'U',
        'À' => 'A', 'È' => 'E', 'Ì' => 'I', 'Ò' => 'O', 'Ù' => 'U',
        'Â' => 'A', 'Ê' => 'E', 'Î' => 'I', 'Ô' => 'O', 'Û' => 'U',
        'Ä' => 'A', 'Ë' => 'E', 'Ï' => 'I', 'Ö' => 'O', 'Ü' => 'U',
        'Ã' => 'A', 'Õ' => 'O', 'Ñ' => 'N',
    ];

    /** Quita las tildes (la caja de las letras queda como esta). */
    public static function sinTildes(string $texto): string
    {
        return strtr($texto, self::TILDES);
    }

    /** MAYUSCULAS y sin tildes: la forma en que se guarda todo. */
    public static function mayusculasSinTildes(string $texto): string
    {
        return self::sinTildes(mb_strtoupper($texto, 'UTF-8'));
    }

    /**
     * Texto de un turno de la transcripcion: una linea, MAYUSCULAS, sin tildes y
     * sin signos. Se conservan letras, numeros y espacios.
     */
    public static function turnoLimpio(string $texto): string
    {
        // Una sola linea: los saltos rompen el separador de turnos.
        $texto = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $texto);

        $texto = self::mayusculasSinTildes($texto);

        // Fuera todo lo que no sea letra, numero o espacio. Se lleva tambien `//`
        // y `:`, que son los separadores del formato, y los signos de puntuacion.
        $texto = preg_replace('/[^\p{L}\p{N} ]+/u', ' ', $texto) ?? '';

        // Letras que quedaron fuera del rango ASCII (cirilico, griego...) no
        // deberian existir en estas llamadas; si aparecen, se respetan.
        $texto = preg_replace('/ +/', ' ', $texto) ?? $texto;

        return trim($texto);
    }
}
