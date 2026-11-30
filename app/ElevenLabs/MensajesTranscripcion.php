<?php

namespace App\ElevenLabs;

/**
 * Arma `tmp_lotes_det.mensajes_conten` a partir del `transcript[]` de ElevenLabs.
 *
 * EL FORMATO NO ES LIBRE
 * El pipeline existente parte esa cadena en `DBTmpLlamadas::guardar_mensajes()`
 * (`explode('//')`, `explode(':')`) y en `procesarTranscripcion` del JS viejo.
 * Tiene que quedar exactamente como `//BOT: texto //USER: texto`:
 *   - separador de turno: `//`
 *   - separador rol/texto: `:`
 *   - roles: BOT (la IA) y USER (el conductor)
 *
 * DIFERENCIAS DELIBERADAS CON EL FLUJO DE VAPI
 * 1. VAPI mapeaba el rol `agent` de ElevenLabs a BOT. Aqui se hace igual, pero
 *    cualquier rol desconocido se descarta en vez de escribirse crudo (el
 *    pipeline espera un enum BOT/USER).
 * 2. El JS viejo se saltaba el PRIMER turno (`if (index > 0)`), o sea perdia el
 *    saludo. Aqui se conservan todos: el analizador solo mira el texto del
 *    conductor, asi que el saludo no altera el analisis y se gana informacion.
 * 3. El JS viejo cortaba el texto en el segundo `:` (`split(':')` + `[1]`), y
 *    `guardar_mensajes` descartaba el turno entero si habia mas de uno. Aqui el
 *    texto se conserva completo y se sanea el separador `//`.
 */
class MensajesTranscripcion
{
    /** Mapa de roles de ElevenLabs al enum que espera el pipeline. */
    private const ROLES = [
        'agent' => 'BOT',
        'assistant' => 'BOT',
        'bot' => 'BOT',
        'user' => 'USER',
        'human' => 'USER',
        'customer' => 'USER',
    ];

    /**
     * @param  array<int, array<string, mixed>>  $transcript
     * @return array<int, array{rol: string, texto: string}>  solo turnos válidos
     */
    public function turnos(array $transcript): array
    {
        $turnos = [];

        foreach ($transcript as $turno) {
            $rolCrudo = mb_strtolower(trim((string) ($turno['role'] ?? '')));
            $rol = self::ROLES[$rolCrudo] ?? null;

            if ($rol === null) {
                continue;
            }

            // `message` viene truncado con "..." en las respuestas del agente;
            // `original_message` trae el completo cuando existe (en esta cuenta
            // suele venir null incluso en los turnos del agente).
            $texto = (string) (($turno['original_message'] ?? null) ?: ($turno['message'] ?? ''));
            $texto = $this->limpiarTexto($texto);

            // Un turno que solo ejecuta herramientas no aporta texto, pero se
            // conserva si trae algo que decir. Los vacios se omiten.
            if ($texto === '') {
                continue;
            }

            $turnos[] = ['rol' => $rol, 'texto' => $texto];
        }

        return $turnos;
    }

    /**
     * @param  array<int, array<string, mixed>>  $transcript
     */
    public function construir(array $transcript): string
    {
        $partes = [];

        foreach ($this->turnos($transcript) as $turno) {
            $partes[] = '//' . $turno['rol'] . ': ' . $turno['texto'];
        }

        // Sin turnos se devuelve cadena vacia: `guardar_mensajes` la recorre y no
        // inserta nada, que es lo correcto para una llamada sin transcripcion.
        return implode('', $partes);
    }

    /**
     * Deja el texto apto para el formato y para el análisis: una sola línea, en
     * MAYÚSCULAS, SIN TILDES y sin signos.
     *
     * REGLA DEL SISTEMA (2026-11-30, la definió el usuario dos veces)
     * Todo va en **MAYÚSCULAS y SIN TILDES**: `COMO ESTAS`, no `CÓMO ESTÁS`. No es
     * sólo estético: `conductores.nombres` no tiene ni una tilde en 2.609 filas y
     * el pipeline empareja nombres y frases por texto, así que la transcripción
     * tiene que hablar el mismo idioma.
     *
     * POR QUÉ SE QUITAN LOS SIGNOS
     * Los puntos, comas, `¿?`, `¡!`, `;` y comillas sólo estorban: cortan frases y
     * ensucian la comparación del analizador.
     *
     * Se conservan **letras (ya sin tildes), números y espacios**. Eso se lleva
     * también `//` y `:` del texto, que son los separadores del formato, así que
     * queda imposible que un mensaje parta un turno.
     *
     * OJO: el `:` de "3:53" desaparece ("353"). En esta cuenta las fechas vienen
     * en `dynamic_variables.fecha_carga_texto`, no de la transcripción, así que no
     * afecta la fecha prometida.
     */
    private function limpiarTexto(string $texto): string
    {
        return Texto::turnoLimpio($texto);
    }
}
