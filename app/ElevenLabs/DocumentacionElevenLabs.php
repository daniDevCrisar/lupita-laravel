<?php

namespace App\ElevenLabs;

use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\Table\TableExtension;
use League\CommonMark\MarkdownConverter;

/**
 * Lee y pinta la documentación del módulo, que vive en `z-eleven-labs/*.md`.
 *
 * El módulo tiene los documentos fuera de la base (decisiones, evidencia, planes).
 * Aquí se listan y se convierten a HTML para que se puedan leer desde la propia
 * aplicación («Eleven Labs → Documentación») sin salir a mirar el repositorio.
 *
 * SOLO LEE DEL DISCO. No escribe ni cachea nada.
 */
class DocumentacionElevenLabs
{
    /** Las extensiones que se leen: solo `.md`, y solo de esta carpeta. */
    private const EXTENSION = '.md';

    /**
     * Orden en que se muestran (los más útiles primero). Lo que no esté en la lista
     * va después, en orden alfabético.
     */
    private const ORDEN = [
        'plan_2026-12-03_corregir_procesar_llamada.md',
        'plan_2026-12-02_procesar_llamada_dani.md',
        'plan_modulo_eleven_labs.md',
        'especificacion_mapeo_traduccion.md',
        'api_eleven_que_usare.md',
        'plan_2026-12-02_no_contestadas.md',
    ];

    /** Carpeta de la documentación, fuera de `public/`. */
    public function carpeta(): string
    {
        return base_path('z-eleven-labs');
    }

    /** ¿La documentación está desplegada en este servidor? */
    public function disponible(): bool
    {
        return is_dir($this->carpeta());
    }

    /**
     * Los documentos disponibles, ya ordenados.
     *
     * @return array<int, array{archivo: string, titulo: string, bytes: int, modificado: string}>
     */
    public function paginas(): array
    {
        if (! $this->disponible()) {
            return [];
        }

        $paginas = [];

        foreach (scandir($this->carpeta()) ?: [] as $archivo) {
            if (! str_ends_with($archivo, self::EXTENSION)) {
                continue;
            }

            $ruta = $this->carpeta().DIRECTORY_SEPARATOR.$archivo;

            if (! is_file($ruta)) {
                continue;
            }

            $paginas[] = [
                'archivo' => $archivo,
                'titulo' => $this->titulo($ruta, $archivo),
                'bytes' => (int) filesize($ruta),
                'modificado' => date('Y-m-d H:i', (int) filemtime($ruta)),
            ];
        }

        usort($paginas, function (array $a, array $b): int {
            $ia = array_search($a['archivo'], self::ORDEN, true);
            $ib = array_search($b['archivo'], self::ORDEN, true);
            $ia = $ia === false ? PHP_INT_MAX : $ia;
            $ib = $ib === false ? PHP_INT_MAX : $ib;

            return $ia === $ib ? strcmp($a['archivo'], $b['archivo']) : $ia <=> $ib;
        });

        return $paginas;
    }

    /**
     * El documento en HTML, o null si el archivo no es de esta carpeta.
     *
     * Se compara la ruta resuelta con la carpeta de la documentación: así un
     * `?doc=../../.env` no puede leer nada de fuera.
     */
    public function html(string $archivo): ?string
    {
        $ruta = $this->rutaSegura($archivo);

        if ($ruta === null) {
            return null;
        }

        $texto = (string) file_get_contents($ruta);

        $entorno = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
        ]);
        $entorno->addExtension(new CommonMarkCoreExtension());
        $entorno->addExtension(new TableExtension());

        return (new MarkdownConverter($entorno))->convert($texto)->getContent();
    }

    /**
     * Campos del JSON que más se usan al procesar la llamada, con un ejemplo real.
     *
     * Es la chuleta de rutas para escribir `procesarLlamada()`: de dónde sacar la
     * duración, el costo, quién contestó, qué dijo el conductor, etc.
     *
     * @var array<int, array{campo: string, ejemplo: string, para: string}>
     */
    public const CAMPOS_JSON = [
        [
            'campo' => "\$json['status']",
            'ejemplo' => '"done" / "failed" / "initiated" / "in-progress" / "processing"',
            'para' => 'Si la llamada terminó o se quedó a medias.',
        ],
        [
            'campo' => "\$json['metadata']['call_duration_secs']",
            'ejemplo' => '41',
            'para' => 'Duración en segundos (la columna `audio_duracion` ya viene con esto).',
        ],
        [
            'campo' => "\$json['metadata']['cost_fiat']",
            'ejemplo' => '0.077539794528012',
            'para' => 'Costo en USD (la columna `costo`). Los créditos están en `metadata.cost`.',
        ],
        [
            'campo' => "\$json['metadata']['start_time_unix_secs']",
            'ejemplo' => '1796138152',
            'para' => 'Cuándo empezó (epoch UTC). Sirve para las vencidas: `now() - inicio`.',
        ],
        [
            'campo' => "\$json['metadata']['phone_call']['direction']",
            'ejemplo' => '"outbound"',
            'para' => 'Si llamó la IA o el conductor. → `type` = OUTBOUNDPHONECALL / INBOUNDPHONECALL.',
        ],
        [
            'campo' => "\$json['metadata']['phone_call']['call_result']",
            'ejemplo' => '"answered"',
            'para' => 'Si entró la llamada y si contestaron, ocupado, buzón, no contestó…',
        ],
        [
            'campo' => "\$json['metadata']['phone_call']['external_number']",
            'ejemplo' => '"51927839562"',
            'para' => 'El teléfono del conductor (la columna `telefono`).',
        ],
        [
            'campo' => "\$json['metadata']['phone_call']['call_sid']",
            'ejemplo' => '"CAxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"',
            'para' => 'El id de Twilio, para reclamar una llamada caída.',
        ],
        [
            'campo' => "\$json['metadata']['termination_reason']",
            'ejemplo' => '"end_call tool was called."',
            'para' => 'Quién cerró la llamada y por qué (la base del motivo de fin).',
        ],
        [
            'campo' => "\$json['metadata']['error']['error_type']",
            'ejemplo' => '"llm_error"',
            'para' => 'La causa técnica: red, IA, cliente, configuración…',
        ],
        [
            'campo' => "\$json['metadata']['error']['code']",
            'ejemplo' => '1002',
            'para' => 'El código del error, para distinguir dos fallos del mismo tipo.',
        ],
        [
            'campo' => "\$json['agent_name']  ·  \$json['agent_id']",
            'ejemplo' => '"Efletexia - Time in Download (ElevenLabs)"',
            'para' => 'Qué asistente atendió (el `agent_id` resuelve `llamada_tipo`).',
        ],
        [
            'campo' => "\$json['analysis']['call_successful']",
            'ejemplo' => '"success" / "failure"',
            'para' => 'El veredicto de ElevenLabs (`exitosa_segun_ia` ya lo traduce a TRUE/FALSE).',
        ],
        [
            'campo' => "\$json['analysis']['transcript_summary']",
            'ejemplo' => '"LA AGENTE SE PRESENTO COMO MARIA…"',
            'para' => 'El resumen de la IA (`ia_result_comments_text`). Si dice "Summary couldn\'t be generated…" la IA no trabajó.',
        ],
        [
            'campo' => "\$json['analysis']['call_summary_title']",
            'ejemplo' => '"LLAMADA SIN RESPUESTA"',
            'para' => 'El título corto (`ia_result_delay_reason_desc`).',
        ],
        [
            'campo' => "\$json['transcript']",
            'ejemplo' => '[{"role": "agent", …}, {"role": "user", …}]',
            'para' => 'Los turnos. `role`, `message` (a veces truncado), `original_message` (completo), `time_in_call_secs`.',
        ],
        [
            'campo' => "\$json['has_audio']  ·  \$json['has_user_audio']",
            'ejemplo' => 'true',
            'para' => 'Si hay grabación y si hay audio del conductor. OJO: `has_user_audio` viene true aunque no hable; para eso se mira el `transcript`.',
        ],
        [
            'campo' => "\$json['metadata']['features_usage']['voicemail_detection']['used']",
            'ejemplo' => 'true',
            'para' => 'Si la plataforma detectó buzón (la columna `buzon_de_voz` ya viene con esto).',
        ],
        [
            'campo' => "\$json['conversation_initiation_client_data']['dynamic_variables']",
            'ejemplo' => '{"reference": "1199416", "placa": "CFN715", …}',
            'para' => 'Las variables que mandamos al llamar: ref, placa, fechas, nombre del conductor…',
        ],
    ];

    /**
     * Campos del JSON que más se usan al procesar la llamada.
     *
     * @return array<int, array{campo: string, ejemplo: string, para: string}>
     */
    public function camposJson(): array
    {
        return self::CAMPOS_JSON;
    }

    /**
     * La tabla de referencia de `razonFinalizacion()`: las 17 condiciones con la
     * RUTA DEL JSON de cada dato (`$json['metadata']…`).
     *
     * Vive en `z-eleven-labs/referencia_razon_finalizacion.php`, que NO está en el
     * autoload porque no la usa la aplicación: es documentación ejecutable. Se carga
     * aquí a mano.
     *
     * @return array<int, array<string, mixed>>
     */
    public function referenciaRazon(): array
    {
        $archivo = $this->carpeta().DIRECTORY_SEPARATOR.'referencia_razon_finalizacion.php';

        if (! is_file($archivo)) {
            return [];
        }

        require_once $archivo;

        if (! class_exists('RazonFinalizacionReferencia', false)) {
            return [];
        }

        return \RazonFinalizacionReferencia::tabla();
    }

    /**
     * Los datos de entrada de esa referencia, con TODOS sus valores posibles (la
     * equivalencia de cada ruta del JSON).
     *
     * @return array<string, array<string, mixed>>
     */
    public function referenciaCampos(): array
    {
        $this->referenciaRazon(); // carga el archivo si hace falta

        return class_exists('RazonFinalizacionReferencia', false)
            ? \RazonFinalizacionReferencia::campos()
            : [];
    }

    /** Ruta absoluta de un documento, o null si el nombre no es válido. */    public function rutaSegura(string $archivo): ?string
    {
        $archivo = basename(trim($archivo));

        if ($archivo === '' || ! str_ends_with($archivo, self::EXTENSION)) {
            return null;
        }

        $ruta = realpath($this->carpeta().DIRECTORY_SEPARATOR.$archivo);

        if ($ruta === false || ! is_file($ruta)) {
            return null;
        }

        $carpeta = realpath($this->carpeta());

        if ($carpeta === false || ! str_starts_with($ruta, $carpeta)) {
            return null;
        }

        return $ruta;
    }

    /** Título del documento: su primer `# `, o el nombre del archivo. */
    private function titulo(string $ruta, string $archivo): string
    {
        $mensaje = @fopen($ruta, 'r');

        if ($mensaje === false) {
            return $archivo;
        }

        $titulo = '';

        while (($linea = fgets($mensaje)) !== false) {
            if (preg_match('/^#\s+(.+)$/', trim($linea), $coincidencia)) {
                $titulo = trim($coincidencia[1]);

                break;
            }
        }

        fclose($mensaje);

        return $titulo !== '' ? $titulo : $archivo;
    }
}
