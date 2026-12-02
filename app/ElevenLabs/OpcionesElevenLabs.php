<?php

namespace App\ElevenLabs;

use Illuminate\Support\Facades\DB;

/**
 * Opciones del modulo Eleven Labs que se editan desde la pantalla (Etapa 6).
 *
 * Viven en `elevenlabs_opciones` (clave -> valor) para no volver a tocar codigo
 * cada vez que cambia una politica. Hay tres formas de opcion:
 *
 *   lista     varias casillas; en la base, valores separados por coma
 *   numero    un entero (ejm los minutos para dar por vencida una llamada)
 *   seleccion un valor elegido de una lista que sale de otra tabla
 *             (ya no se usa: el motivo lo decide `ProcesarLlamadaDani`)
 *
 * El valor se guarda siempre como texto; esta clase lo parte, lo valida contra
 * las opciones conocidas y lo devuelve tipado. Lo que se lea de la base pero no
 * este en la lista permitida se descarta (en las listas), para que una fila
 * editada a mano en MySQL no rompa la importacion.
 */
class OpcionesElevenLabs
{
    /**
     * Opciones conocidas: que se puede elegir y como se dibuja.
     *
     * `opciones` son los valores permitidos (clave => etiqueta) y `por_defecto`
     * lo que se usa si la fila no existe. Lo que no este aqui no se guarda.
     */
    public const DEFINICIONES = [
        'estados_a_importar' => [
            'tipo' => 'lista',
            'opciones' => [
                'done' => 'Terminada (done)',
                'failed' => 'Fallida (failed)',
                'initiated' => 'Iniciada (initiated)',
                'in-progress' => 'En curso (in-progress)',
                'processing' => 'Procesando (processing)',
            ],
            // Con `initiated` adentro entran llamadas que aun no tienen
            // transcripcion ni analisis: la conversacion no ha terminado.
            'por_defecto' => ['done', 'failed'],
        ],

        'minutos_para_vencer' => [
            'tipo' => 'numero',
            'min' => 0,
            'max' => 10080, // una semana
            'por_defecto' => 60,
        ],

        'estados_que_vencen' => [
            'tipo' => 'lista',
            'opciones' => [
                'initiated' => 'Iniciada (initiated)',
                'in-progress' => 'En curso (in-progress)',
                'processing' => 'Procesando (processing)',
            ],
            'por_defecto' => ['initiated'],
        ],

    ];

    // Ya NO existe «motivo de fin para una llamada vencida» (2026-12-02): el motivo
    // lo decide `ProcesarLlamadaDani::procesarLlamada()`. La política sólo dice si la
    // llamada vencida entra o no al lote.

    /** @var array<string, array<int, string>>|null cache por peticion */
    private static ?array $valores = null;

    // --------------------------------------------------------------- lectura

    /**
     * Estados que entran al lote, en el orden en que se configuraron.
     *
     * @return array<int, string>
     */
    public function estadosAImportar(): array
    {
        return $this->valores()['estados_a_importar']
            ?? self::DEFINICIONES['estados_a_importar']['por_defecto'];
    }

    /**
     * Estados a los que se les aplica la regla de vencimiento.
     *
     * @return array<int, string>
     */
    public function estadosQueVencen(): array
    {
        return $this->valores()['estados_que_vencen']
            ?? self::DEFINICIONES['estados_que_vencen']['por_defecto'];
    }

    /**
     * Minutos a partir de los cuales una llamada se da por vencida.
     * 0 (o menos) = regla desactivada.
     */
    public function minutosParaVencer(): int
    {
        $valor = $this->valores()['minutos_para_vencer'][0] ?? null;

        return max(0, (int) ($valor ?? self::DEFINICIONES['minutos_para_vencer']['por_defecto']));
    }


    /**
     * ¿Este `status` de ElevenLabs entra al lote por si solo?
     *
     * Un `status` vacio entra: preferimos importar y que se vea en el lote antes
     * que descartar una llamada en silencio por un campo que no vino.
     *
     * Ojo: esto NO mira la regla de vencidas; de eso se encarga
     * `TraductorElevenLabs::evaluar()`.
     */
    public function estadoEsImportable(?string $estado): bool
    {
        $estado = trim((string) $estado);

        if ($estado === '') {
            return true;
        }

        return in_array($estado, $this->estadosAImportar(), true);
    }

    // ---------------------------------------------------------------- pantalla

    /**
     * Todas las opciones con lo necesario para dibujarlas.
     *
     * @return array<int, array{clave: string, etiqueta: string, ayuda: ?string, tipo: string, opciones: array<string, string>, valores: array<int, string>, valor_texto: string, min: ?int, max: ?int}>
     */
    public function paraPantalla(): array
    {
        $filas = DB::table('elevenlabs_opciones')->orderBy('clave')->get();
        $valores = $this->valores();
        $salida = [];

        foreach ($filas as $fila) {
            $clave = (string) $fila->clave;
            $definicion = self::DEFINICIONES[$clave] ?? null;
            if ($definicion === null) {
                continue; // opcion que la pantalla no sabe dibujar
            }

            $salida[] = [
                'clave' => $clave,
                'etiqueta' => (string) $fila->etiqueta,
                'ayuda' => $fila->ayuda !== null ? (string) $fila->ayuda : null,
                'tipo' => $definicion['tipo'],
                'opciones' => $this->opcionesDe($clave),
                'valores' => $valores[$clave] ?? [],
                'valor_texto' => (string) $fila->valor,
                'min' => $definicion['min'] ?? null,
                'max' => $definicion['max'] ?? null,
            ];
        }

        return $salida;
    }

    /**
     * Valores posibles de una opcion: los fijos de la definicion o los que
     * salen de otra tabla (hoy solo `razones_finalizacion`).
     *
     * @return array<string, string>
     */
    public function opcionesDe(string $clave): array
    {
        $definicion = self::DEFINICIONES[$clave] ?? null;
        if ($definicion === null) {
            return [];
        }

        if (($definicion['fuente'] ?? '') === 'razones') {
            $opciones = [];
            foreach (DB::table('razones_finalizacion')->orderBy('id')->get(['name', 'nombre']) as $razon) {
                $opciones[(string) $razon->name] = $razon->name . ' — ' . $razon->nombre;
            }

            return $opciones;
        }

        return $definicion['opciones'] ?? [];
    }

    // ---------------------------------------------------------------- guardado

    /**
     * Guarda las opciones recibidas de la pantalla.
     *
     * Ignora claves desconocidas y valores fuera de rango o de la lista
     * permitida: el formulario puede venir manipulado y esto termina en la
     * importacion.
     *
     * @param  array<string, mixed>  $entrada
     * @return array<int, string> claves realmente guardadas
     */
    public function guardar(array $entrada): array
    {
        $guardadas = [];

        foreach (self::DEFINICIONES as $clave => $definicion) {
            if (! array_key_exists($clave, $entrada)) {
                continue;
            }

            $valor = $this->valorValido($clave, $definicion, $entrada[$clave]);

            if ($valor === null) {
                continue; // no se guarda nada: se conserva lo que ya estaba
            }

            DB::table('elevenlabs_opciones')
                ->where('clave', $clave)
                ->update([
                    'valor' => mb_substr($valor, 0, 255),
                    'updated_at' => now(),
                ]);

            $guardadas[] = $clave;
        }

        self::$valores = null;

        return $guardadas;
    }

    /**
     * Valida un valor recibido y lo devuelve listo para guardar.
     * null = no se guarda (invalido o vacio).
     */
    private function valorValido(string $clave, array $definicion, mixed $recibido): ?string
    {
        $texto = is_array($recibido) ? (string) reset($recibido) : (string) $recibido;

        if (($definicion['tipo'] ?? '') === 'numero') {
            $texto = trim($texto);

            if (! is_numeric($texto)) {
                return null;
            }

            $minimo = (int) ($definicion['min'] ?? 0);
            $maximo = (int) ($definicion['max'] ?? PHP_INT_MAX);

            return (string) max($minimo, min($maximo, (int) $texto));
        }

        // YA NO SE USA (2026-12-02): la única opción de tipo `seleccion` era
        // `motivo_vencida` (elegir el motivo de fin de una llamada vencida) y se
        // eliminó: el motivo lo decide `ProcesarLlamadaDani`. Queda la rama por si
        // alguna política vuelve a necesitar un valor de otra tabla.
        if (($definicion['tipo'] ?? '') === 'seleccion') {
            $texto = trim($texto);

            if ($texto === '' || ! array_key_exists($texto, $this->opcionesDe($clave))) {
                return null;
            }

            return $texto;
        }

        // lista
        $permitidos = array_keys($definicion['opciones'] ?? []);
        $recibidos = is_array($recibido) ? $recibido : [$recibido];

        $limpios = [];
        foreach ($recibidos as $valor) {
            $valor = trim((string) $valor);
            if ($valor !== '' && in_array($valor, $permitidos, true) && ! in_array($valor, $limpios, true)) {
                $limpios[] = $valor;
            }
        }

        // Una lista vacia dejaria el modulo sin importar nada: se mantiene lo
        // que ya estaba en vez de aceptar un guardado que no trae nada.
        if ($limpios === []) {
            return null;
        }

        return implode(',', $limpios);
    }

    // ----------------------------------------------------------------- interno

    /**
     * Lee todas las opciones de una vez y las cachea para la peticion.
     *
     * @return array<string, array<int, string>>
     */
    public function valores(): array
    {
        if (self::$valores !== null) {
            return self::$valores;
        }

        $valores = [];

        foreach (DB::table('elevenlabs_opciones')->get(['clave', 'valor']) as $fila) {
            $clave = (string) $fila->clave;
            $partes = array_values(array_filter(
                array_map('trim', explode(',', (string) $fila->valor)),
                fn ($v) => $v !== ''
            ));

            // Solo las listas se filtran contra el dominio: un numero o un motivo
            // de fin se respetan tal cual (si el motivo ya no existe, el pipeline
            // lo deja en DESCONOCIDO y se ve en el lote).
            $definicion = self::DEFINICIONES[$clave] ?? null;
            if ($definicion !== null && $definicion['tipo'] === 'lista' && ! empty($definicion['opciones'])) {
                $partes = array_values(array_intersect($partes, array_keys($definicion['opciones'])));
            }

            $valores[$clave] = $partes;
        }

        self::$valores = $valores;

        return self::$valores;
    }

    /** Limpia el cache (pruebas y despues de guardar). */
    public static function olvidar(): void
    {
        self::$valores = null;
    }
}
