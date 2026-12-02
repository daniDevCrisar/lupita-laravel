<?php

/**
 * REFERENCIA — no la usa la aplicación.
 *
 * Esta es la lógica que calculaba el MOTIVO DE FIN y el ERROR_ORIGEN antes del
 * 2026-12-02. Vivía dentro de `App\ElevenLabs\TraductorElevenLabs` como
 * `razonFinalizacion()`, con una tabla de 17 condiciones. Se sacó del módulo
 * cuando la decisión pasó a `ProcesarLlamadaDani::procesarLlamada()`, y este
 * archivo queda como copia para portarla (o consultarla).
 *
 * CONVENCIÓN DE LA TABLA
 *
 *   Todo lo que va **entre comillas dobles** es el string EXACTO que devuelve el
 *   JSON (`"no_answer"`, `"end_call tool was called."`). Lo que dice «contiene» es
 *   una subcadena: el campo trae más texto y se busca esa parte (`"MAX DURATION"`).
 *
 * Tiene dos partes:
 *
 *   CAMPOS       de dónde sale cada dato y QUÉ VALORES puede traer (su equivalencia)
 *   CONDICIONES  las 17 reglas, en orden, con el valor que espera cada una y
 *                QUÉ SE SOSPECHA que pasó con la llamada
 *
 * Devuelve SIEMPRE la razón con su origen, para que no puedan contradecirse:
 *
 *     0 = conductor · 1 = IA · 2 = red · 3 = sistema
 *
 * OJO con el pipeline (`DBTmpLlamadas`): reescribe el origen de la razón 4
 * (`error_origen = 2`) y el de la 0 (`-1` si no hay análisis), así que los fallos
 * de sistema usaban el motivo configurado (id 9) y no la razón 4.
 *
 * Cómo se usa (ejemplo):
 *
 *     $ref = new RazonFinalizacionReferencia(
 *         vencida: null,                                  // si la política la dio por vencida
 *         motivoSistema: 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE'
 *     );
 *     $decision = $ref->procesar($json);                  // ['razon' => …, 'error_origen' => …]
 */
class RazonFinalizacionReferencia
{
    /**
     * LOS DATOS DE ENTRADA, con todos sus valores posibles (la equivalencia).
     *
     * Cada clave va **entre comillas dobles**: es el string exacto que devuelve el
     * JSON. La clave `''` (vacío) significa que el campo no vino.
     */
    public const CAMPOS = [
        'error_type' => [
            'ruta' => "\$json['metadata']['error']['error_type']",
            'de_quien' => 'ElevenLabs: la causa técnica cuando la llamada falla',
            'descriptivos' => [],
            'valores' => [
                'call_initialization_error' => 'No se pudo ni marcar (SIP 484 «Address Incomplete», 1011).',
                'llm_error' => 'El modelo se cayó / no respondió (código 1002).',
                'client_disconnected' => 'El otro lado se desconectó («No user message received…»).',
                'agent_configuration_error' => 'El agente está mal configurado.',
                '' => 'Sin error técnico: la llamada no falló por esto.',
            ],
        ],
        'termination_reason' => [
            'ruta' => "\$json['metadata']['termination_reason']",
            'de_quien' => 'ElevenLabs: quién cerró la llamada y por qué',
            'descriptivos' => [],
            'valores' => [
                'end_call tool was called.' => 'La IA ejecutó su herramienta de colgar: cerró la IA.',
                'voicemail_detection tool was called.' => 'La IA detectó buzón y colgó.',
                'Call ended by remote party' => 'Cortó el otro lado: el conductor.',
                'All LLMs have failed' => 'Ningún modelo respondió y ElevenLabs cerró la llamada.',
                'No user message received for a long period of time - probably a network error occurred.' => 'El otro lado no habló nunca; se cayó la conexión.',
                'Missing required dynamic variables: …' => 'Faltó una variable de la plantilla y el agente no arrancó.',
                'Call exceeded max duration' => 'Se alcanzó el tope de duración configurado.',
                'Worker not available' => 'El proceso que atiende la llamada no estaba disponible.',
                'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE' => 'El mismo «worker no disponible», escrito como código de la plataforma.',
                '' => 'Vacío: la llamada se quedó en «initiated» o nunca se cerró.',
            ],
        ],
        'call_result' => [
            'ruta' => "\$json['metadata']['phone_call']['call_result']",
            'de_quien' => 'Twilio: qué pasó con el marcado',
            'descriptivos' => [],
            'valores' => [
                'answered' => 'Contestaron.',
                'voicemail' => 'Cayó el buzón de voz.',
                'busy' => 'La línea estaba ocupada.',
                'no_answer' => 'Timbró y nadie contestó (con guion bajo: "no_answer", NO "no-answer").',
                'failed' => 'No se pudo conectar el marcado (telefonía).',
                '' => 'Sin dato: la llamada sigue en curso o se quedó sin cerrar.',
            ],
        ],
        'vencida' => [
            'ruta' => "\$json['status'] + \$json['metadata']['start_time_unix_secs']",
            'de_quien' => 'La política (minutos para vencer + estados que vencen)',
            'descriptivos' => ['initiated|in-progress|processing + inicio viejo', 'done|failed, o menos minutos'],
            'valores' => [
                'initiated|in-progress|processing + inicio viejo' => 'Nunca cerró y pasó el límite: la conversación quedó colgada en la plataforma.',
                'done|failed, o menos minutos' => 'No está vencida.',
            ],
        ],
        'transcript' => [
            'ruta' => "\$json['transcript'] (turnos con \"role\": \"user\")",
            'de_quien' => 'La transcripción: ¿el conductor alcanzó a hablar?',
            'descriptivos' => ['con turnos "role": "user"', 'sin turnos, o con "message" vacío'],
            'valores' => [
                'con turnos "role": "user"' => 'El conductor habló.',
                'sin turnos, o con "message" vacío' => 'El conductor no habló. OJO: NO se usa "has_user_audio", que viene en true con el audio en ruido.',
            ],
        ],
        'transcript_summary' => [
            'ruta' => "\$json['analysis']['transcript_summary']",
            'de_quien' => 'El resumen de la IA: ¿trabajó o no?',
            'descriptivos' => ['un resumen real'],
            'valores' => [
                "Summary couldn't be generated for this call." => 'Hubo duración y costo pero ninguna conversación que analizar.',
                'un resumen real' => 'La IA sí trabajó.',
                '' => 'Sin resumen (también cuenta como «no trabajó» si además no hay análisis).',
            ],
        ],
    ];

    /**
     * LAS 17 CONDICIONES, en orden. Gana la primera que se cumple.
     *
     *   id          número para citarla
     *   ruta        de dónde sale el dato
     *   valores     la equivalencia: el string exacto que espera (entre comillas)
     *   sospecha    qué se sospecha que pasó con la llamada
     *   cuando      la comparación que se evalúa
     *   razon       name de `razones_finalizacion`; `null` = el motivo de sistema
     *   origen      error_origen: 0 conductor · 1 IA · 2 red · 3 sistema
     *   tecnico     error_tecnico_llamada
     *   mala_senal  conductor_mala_senal
     */
    private const CONDICIONES = [
        [
            'id' => 1,
            'ruta' => "\$json['metadata']['error']['error_type']",
            'valores' => '"call_initialization_error"',
            'sospecha' => 'La llamada nunca existió: la plataforma no pudo marcarla (SIP 484 «Address Incomplete», 1011). No sonó, no hay audio ni costo.',
            'cuando' => ['error_type' => 'call_initialization_error'],
            'razon' => 'TWILIO-FAILED-TO-CONNECT-CALL', 'origen' => '2', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 2,
            'ruta' => "\$json['metadata']['error']['error_type']"
                . " || \$json['metadata']['termination_reason']",
            'valores' => '"llm_error" (código 1002)  o  "All LLMs have failed"',
            'sospecha' => 'La llamada SÍ se contestó (duración y costo) pero el modelo se cayó y ElevenLabs colgó: la cerró la IA. Falla de la IA, no del conductor.',
            'cuando' => ['cualquiera' => [
                ['error_type' => 'llm_error'],
                ['motivo_contiene' => 'LLMS HAVE FAILED'],
            ]],
            'razon' => 'ASSISTANT-ENDED-CALL', 'origen' => '1', 'tecnico' => '1', 'mala_senal' => '0',
        ],
        [
            'id' => 3,
            'ruta' => "\$json['metadata']['error']['error_type']"
                . " || \$json['metadata']['termination_reason']"
                . " + \$json['transcript'] (sin \"role\": \"user\")",
            'valores' => '"client_disconnected"  o  motivo que CONTIENE "NO USER MESSAGE"'
                . '  +  transcript sin "role": "user"',
            'sospecha' => 'El otro lado no mandó ni una palabra y se cortó: se cayó la red antes de que el conductor hablara. Error de red, no del conductor.',
            'cuando' => [
                'cualquiera' => [
                    ['error_type' => 'client_disconnected'],
                    ['motivo_contiene' => 'NO USER MESSAGE'],
                ],
                'voz_conductor' => false,
            ],
            'razon' => 'TWILIO-FAILED-TO-CONNECT-CALL', 'origen' => '2', 'tecnico' => '1', 'mala_senal' => '0',
        ],
        [
            'id' => 4,
            'ruta' => "\$json['metadata']['error']['error_type']"
                . " || \$json['metadata']['termination_reason']"
                . " + \$json['transcript'] (con \"role\": \"user\")",
            'valores' => '"client_disconnected"  o  motivo que CONTIENE "NO USER MESSAGE"'
                . '  +  transcript con "role": "user"',
            'sospecha' => 'El conductor alcanzó a hablar y la llamada se cortó: mala señal de su lado. Se le atribuye al conductor y se enciende `conductor_mala_senal`.',
            'cuando' => [
                'cualquiera' => [
                    ['error_type' => 'client_disconnected'],
                    ['motivo_contiene' => 'NO USER MESSAGE'],
                ],
                'voz_conductor' => true,
            ],
            'razon' => 'CUSTOMER-ENDED-CALL', 'origen' => '0', 'tecnico' => '', 'mala_senal' => '1',
        ],
        [
            'id' => 5,
            'ruta' => "\$json['metadata']['termination_reason']",
            'valores' => 'motivo que CONTIENE "MISSING REQUIRED DYNAMIC VARIABLES"'
                . '  (el JSON trae "Missing required dynamic variables: <campo>")',
            'sospecha' => 'Al agente le faltó una variable de la plantilla (ref, placa, fecha…) y no arrancó. Es configuración nuestra, no del conductor.',
            'cuando' => ['motivo_contiene' => 'MISSING REQUIRED DYNAMIC VARIABLES'],
            'razon' => null, 'origen' => '3', 'tecnico' => '1', 'mala_senal' => '0',
        ],
        [
            'id' => 6,
            'ruta' => "\$json['metadata']['termination_reason']",
            'valores' => 'contiene "END CALL TOOL"  (el JSON trae "end_call tool was called.")',
            'sospecha' => 'La IA terminó su guion y colgó ella: conversación completada. No es un fallo.',
            'cuando' => ['motivo_contiene' => 'END CALL TOOL'],
            'razon' => 'ASSISTANT-ENDED-CALL', 'origen' => '', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 7,
            'ruta' => "\$json['metadata']['termination_reason']",
            'valores' => 'contiene "VOICEMAIL DETECTION"  (el JSON trae "voicemail_detection tool was called.")',
            'sospecha' => 'La IA detectó el buzón y colgó: el conductor no atendió (el teléfono sí contestó, pero era la locución).',
            'cuando' => ['motivo_contiene' => 'VOICEMAIL DETECTION'],
            'razon' => 'ASSISTANT-ENDED-CALL', 'origen' => '', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 8,
            'ruta' => "\$json['metadata']['termination_reason']",
            'valores' => 'contiene "ENDED BY REMOTE PARTY"  (el JSON trae "Call ended by remote party")',
            'sospecha' => 'El conductor cortó la llamada (colgó él).',
            'cuando' => ['motivo_contiene' => 'ENDED BY REMOTE PARTY'],
            'razon' => 'CUSTOMER-ENDED-CALL', 'origen' => '', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 9,
            'ruta' => "\$json['metadata']['phone_call']['call_result']",
            'valores' => '"no_answer"',
            'sospecha' => 'Timbró y nadie contestó. Se enciende `conductor_no_contesta`.',
            'cuando' => ['marcado' => 'no_answer'],
            'razon' => 'CUSTOMER-DID-NOT-ANSWER', 'origen' => '0', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 10,
            'ruta' => "\$json['metadata']['phone_call']['call_result']",
            'valores' => '"busy"',
            'sospecha' => 'La línea estaba ocupada: el conductor estaba en otra llamada. En este sistema «ocupado» ES la razón 5.',
            'cuando' => ['marcado' => 'busy'],
            'razon' => 'CUSTOMER-BUSY', 'origen' => '0', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 11,
            'ruta' => "\$json['metadata']['phone_call']['call_result']",
            'valores' => '"failed"',
            'sospecha' => 'Twilio no logró conectar el marcado: número malo, sin cobertura o caída de la telefonía.',
            'cuando' => ['marcado' => 'failed'],
            'razon' => 'TWILIO-FAILED-TO-CONNECT-CALL', 'origen' => '2', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 12,
            'ruta' => "\$json['metadata']['phone_call']['call_result']",
            'valores' => '"voicemail"',
            'sospecha' => 'Cayó el buzón de voz: el conductor no atendió el teléfono.',
            'cuando' => ['marcado' => 'voicemail'],
            'razon' => 'CUSTOMER-DID-NOT-ANSWER', 'origen' => '0', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 13,
            'ruta' => "\$json['status'] + \$json['metadata']['start_time_unix_secs']",
            'valores' => '"initiated" | "in-progress" | "processing"  y pasó el límite de minutos',
            'sospecha' => 'La conversación nunca cerró: se quedó colgada en la plataforma. ElevenLabs no la pasa a "failed", así que sin esta fila se perdía en silencio.',
            'cuando' => ['vencida' => true],
            'razon' => null, 'origen' => '3', 'tecnico' => '1', 'mala_senal' => '0',
        ],
        [
            'id' => 14,
            'ruta' => "\$json['metadata']['termination_reason']",
            'valores' => 'contiene "MAX DURATION" o "TIMEOUT"  (el JSON trae "Call exceeded max duration")',
            'sospecha' => 'La llamada llegó al tope de duración y la cortó la plataforma.',
            'cuando' => ['cualquiera' => [
                ['motivo_contiene' => 'MAX DURATION'],
                ['motivo_contiene' => 'TIMEOUT'],
            ]],
            'razon' => 'EXCEEDED-MAX-DURATION', 'origen' => '', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 15,
            'ruta' => "\$json['metadata']['termination_reason']",
            'valores' => 'contiene "WORKER NOT AVAILABLE"  (el JSON trae "Worker not available"'
                . ' o "CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE")',
            'sospecha' => 'El proceso que atiende la llamada no estaba disponible: la plataforma no pudo atenderla.',
            'cuando' => ['motivo_contiene' => 'WORKER NOT AVAILABLE'],
            'razon' => 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE',
            'origen' => '', 'tecnico' => '', 'mala_senal' => '0',
        ],
        [
            'id' => 16,
            'ruta' => "\$json['analysis']['transcript_summary']",
            'valores' => "contiene \"COULDN'T BE GENERATED\"  (el JSON trae \"Summary couldn't be generated for this call.\")",
            'sospecha' => 'Hubo duración y costo pero ninguna conversación que analizar: la IA no trabajó. Lo que parece «buzón» es solo el saludo del bot.',
            'cuando' => ['resumen_no_generado' => true],
            'razon' => null, 'origen' => '3', 'tecnico' => '1', 'mala_senal' => '0',
        ],
        [
            'id' => 17,
            'ruta' => '(ninguna de las anteriores)',
            'valores' => '—',
            'sospecha' => 'Ningún dato reconocible: se deja como desconocido (el pipeline lo pasa a -1 si además no hay análisis).',
            'cuando' => [],
            'razon' => 'UNKNOWN', 'origen' => '', 'tecnico' => '', 'mala_senal' => '0',
        ],
    ];

    /**
     * @param  array{estado: string, minutos: int, limite: int}|null  $vencida       si la política la dio por vencida
     * @param  string  $motivoSistema  la razón que se usaba para los fallos de sistema (id 9)
     */
    public function __construct(
        private readonly ?array $vencida = null,
        private readonly string $motivoSistema = 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE',
    ) {
    }

    /**
     * La tabla completa, para poder leerla (o imprimirla) con la ruta y la
     * equivalencia de cada dato.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function tabla(): array
    {
        return self::CONDICIONES;
    }

    /**
     * Los datos de entrada con todos sus valores posibles.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function campos(): array
    {
        return self::CAMPOS;
    }

    /**
     * La razón + el origen + el error técnico + la mala señal de una llamada.
     *
     * @return array{razon: string, error_origen: string, error_tecnico: string, mala_senal: string, nota: string}
     */
    public function procesar(array $detalle): array
    {
        $datos = $this->datos($detalle);
        $notaVencida = $this->vencida !== null
            ? sprintf('Vencida: %s desde hace %d min (límite %d)', $this->vencida['estado'], $this->vencida['minutos'], $this->vencida['limite'])
            : '';

        foreach (self::CONDICIONES as $condicion) {
            if (! $this->cumple($condicion['cuando'], $datos)) {
                continue;
            }

            $nota = trim($condicion['sospecha'] . ($notaVencida !== '' ? ' · ' . $notaVencida : ''), ' ·');

            return [
                'razon' => $condicion['razon'] ?? $this->motivoSistema,
                'error_origen' => $condicion['origen'],
                'error_tecnico' => $condicion['tecnico'],
                'mala_senal' => $condicion['mala_senal'],
                'nota' => $nota,
            ];
        }

        return ['razon' => 'UNKNOWN', 'error_origen' => '', 'error_tecnico' => '', 'mala_senal' => '0', 'nota' => ''];
    }

    /** Los datos que mira la tabla, ya normalizados. */
    private function datos(array $detalle): array
    {
        $motivo = mb_strtoupper(trim((string) ($detalle['metadata']['termination_reason'] ?? '')));

        return [
            'marcado' => mb_strtolower(trim((string) ($detalle['metadata']['phone_call']['call_result'] ?? ''))),
            'motivo_plano' => str_replace(['-', '_'], ' ', $motivo),
            'error_type' => mb_strtolower(trim((string) ($detalle['metadata']['error']['error_type'] ?? ''))),
            'vencida' => $this->vencida,
            'voz_conductor' => $this->hayVozDelConductor($detalle),
            'resumen_no_generado' => $this->resumenNoGenerado($detalle),
        ];
    }

    /** ¿Se cumple una condición? (todas sus claves) */
    private function cumple(array $cuando, array $datos): bool
    {
        foreach ($cuando as $clave => $esperado) {
            $ok = match ($clave) {
                'error_type' => $datos['error_type'] === $esperado,
                'marcado' => $datos['marcado'] === $esperado,
                'motivo_contiene' => str_contains($datos['motivo_plano'], $esperado),
                'vencida' => ($datos['vencida'] !== null) === $esperado,
                'voz_conductor' => $datos['voz_conductor'] === $esperado,
                'resumen_no_generado' => $datos['resumen_no_generado'] === $esperado,
                'cualquiera' => $this->alguna($esperado, $datos),
                default => false,
            };

            if (! $ok) {
                return false;
            }
        }

        return true;
    }

    /** Los «o» de la tabla. */
    private function alguna(array $condiciones, array $datos): bool
    {
        foreach ($condiciones as $cuando) {
            if ($this->cumple($cuando, $datos)) {
                return true;
            }
        }

        return false;
    }

    /** ¿El conductor alcanzó a hablar? (transcripción, NO `has_user_audio`) */
    private function hayVozDelConductor(array $detalle): bool
    {
        foreach ((array) ($detalle['transcript'] ?? []) as $turno) {
            if (mb_strtolower(trim((string) ($turno['role'] ?? ''))) !== 'user') {
                continue;
            }

            if (trim((string) ($turno['original_message'] ?? $turno['message'] ?? '')) !== '') {
                return true;
            }
        }

        return false;
    }

    /** ¿La IA devolvió "Summary couldn't be generated"? */
    private function resumenNoGenerado(array $detalle): bool
    {
        $resumen = mb_strtoupper(trim((string) ($detalle['analysis']['transcript_summary'] ?? '')));

        if ($resumen === '') {
            return false;
        }

        $resumen = str_replace(['’', '`', '´'], "'", $resumen);

        return str_contains($resumen, "COULDN'T BE GENERATED") || str_contains($resumen, 'COULD NOT BE GENERATED');
    }
}
