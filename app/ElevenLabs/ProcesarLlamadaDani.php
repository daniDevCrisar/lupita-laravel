<?php

namespace App\ElevenLabs;

/**
 * LA COSTURA (2026-12-02). Aquí va tu lógica y el módulo no decide nada por ti.
 *
 * El módulo hace dos cosas y te pasa el control:
 *
 *   1. resuelve la pestaña **Campos** de equivalencias (rutas del JSON, constantes
 *      y lo que calcula la app: `vapi_id`, `audio`, `mensajes_conten`,
 *      `analisis_transcripcion`, `llamada_tipo`, `lote_id`);
 *   2. te entrega el **JSON completo** de la llamada.
 *
 * TODO lo demás lo decides tú en `procesarLlamada()`: motivo de fin, `error_origen`,
 * `error_tecnico_llamada`, `conductor_no_contesta`, `conductor_mala_senal`,
 * `buzon_de_voz`, `type`, `entro_llamada`, `conductor_cuelga`… No hay reglas.
 *
 * CONTRATO
 *
 *     procesarLlamada(array $json, array $llamadaConCampos): array
 *
 *     $json              el detalle tal cual lo devuelve ElevenLabs
 *     $llamadaConCampos  las 51 columnas de `tmp_lotes_det` con lo que ya se procesó
 *                        (Campos + asistentes + analizador)
 *     devuelve           la fila que se inserta en el lote: `columna => valor`.
 *                        Las columnas que no devuelvas se guardan como ''.
 *
 * DÓNDE SE LLAMA
 *
 *   - **Probar** (`POST /eleven-labs/mapeo/probar`): se muestra lo que devuelves.
 *     No se guarda nada.
 *   - **Previsualizar** (`POST /eleven-labs/previsualizar`): igual, por cada llamada.
 *   - **Importar** (`POST /eleven-labs/importar`): primero las políticas filtran,
 *     después se llama una vez por llamada, se juntan las filas y al final se
 *     guardan en el lote (por bloques de 25, eso lo maneja la app).
 *
 * Si quieres leer la base de datos aquí dentro, puedes (`DB::`); la clase se resuelve
 * con el contenedor de Laravel.
 */
class ProcesarLlamadaDani
{
    /**
     * Tu lógica, con lo que ya está procesado en `$llamadaConCampos`.
     *
     * Ahora mismo devuelve la fila tal como salió de Campos. Las columnas que antes
     * llenaba el código llegan vacías, para que las pongas aquí.
     *
     * Ejemplo de lo que tienes a mano (bórralo cuando escribas tu lógica):
     *
     *     $marcado   = strtolower(trim((string) ($json['metadata']['phone_call']['call_result'] ?? '')));
     *     $motivo    = strtoupper(trim((string) ($json['metadata']['termination_reason'] ?? '')));
     *     $tipoError = strtolower(trim((string) ($json['metadata']['error']['error_type'] ?? '')));
     *
     *     $fila = $llamadaConCampos;
     *     $fila['razon_finalizacion'] = ...;
     *     $fila['buzon_de_voz']       = $fila['analisis_transcripcion'] === 'BUZON' ? '1' : '0';
     *     $fila['conductor_no_contesta'] = $marcado === 'no_answer' ? '1' : '0';
     *
     *     return $fila;
     *
     * @param  array<string, mixed>   $json              detalle de ElevenLabs
     * @param  array<string, string>  $llamadaConCampos  lo ya procesado (51 columnas)
     * @return array<string, string>  la fila para `tmp_lotes_det`
     */


//array:51 [ // app\ElevenLabs\ProcesarLlamadaDani.php:73
//"lote_id" => ""
//"vapi_id" => "CONV_3901M8S2T0EKFTNBXADPP34A8N1R"
//"type" => "OUTBOUNDPHONECALL"
//"created_at" => "1796138152000"
//"created_at_excel" => ""
//"llamada_tipo" => "2"
//"ref" => "1199416"
//"origen" => ""
//"destino" => ""
//"telefono" => "51927839562"
//"conductor" => "NILO OBREGON"
//"placa" => "CFN715"
//"fecha_prometida" => ""
//"mensajes_conten" => "//BOT: HOLA LE HABLA MARIA DE LA TORRE DE CONTROL DE EFLETEXIA//BOT: HABLO CON NILO OBREGON//BOT: ESTA AHI PODRIA CONFIRMAR SI HABLO CON NILO OBREGON//BOT: VEO QUE NO LOGRAMOS COMUNICARNOS BIEN EN ESTE MOMENTO VOY A FINALIZAR LA LLAMADA MUCHAS GRACIAS"
//"audio" => "http://lupita-laravel.test/eleven-labs/audio/CONV_3901M8S2T0EKFTNBXADPP34A8N1R"
//"audio_duracion" => "41"
//"costo" => "0.077539794528012"
//"exitosa_segun_ia" => "TRUE"
//"entro_llamada" => ""
//"razon_finalizacion" => ""
//"razon_finalizacion_espanol" => ""
//"transportista" => ""
//"ia_result_comments_text" => "LA AGENTE SE PRESENTO COMO MARIA DE LA TORRE DE CONTROL DE EFLETEXIA E INTENTO CONFIRMAR SI HABLABA CON NILO OBREGON. ANTE LA FALTA DE RESPUESTA DEL USUARIO, LA AGENTE INDICO QUE NO LOGRABAN COMUNICARSE Y PROCEDIO A FINALIZAR LA LLAMADA."
//"ia_result_delay_reason_desc" => "LLAMADA SIN RESPUESTA"
//"analisis_transcripcion" => "NO HABLA"
//"analisis_audio" => ""
//"conductor_confirma" => ""
//"buzon_de_voz" => "0"
//"conductor_contesta_pero_no_habla" => "1"
//"conductor_no_escucha" => ""
//"conductor_da_motivos" => ""
//"conductor_mala_senal" => ""
//"confusion_en_llamada" => ""
//"contesta_otra_persona" => ""
//"numero_equivocado" => ""
//"conversacion_fluida" => ""
//"llamada_interesante" => ""
//"ia_se_confunde" => ""
//"ia_no_escucha" => ""
//"ia_cambio_de_datos" => ""
//"ia_error_interpretacion" => ""
//"ia_dice_variable" => ""
//"ia_mala_pronunciacion" => ""
//"ia_cuelga_en_plena_llamada" => ""
//"conductor_cuelga" => ""
//"conductor_no_contesta" => ""
//"conductor_conducta_inapropiada" => ""
//"error_tecnico_llamada" => ""
//"error_audio" => ""
//"error_origen" => ""
//"llamada_exitosa" => ""
//]


    public function procesarLlamada(array $json, array $llamadaConCampos): array
    {
        // ------------------------------------------------ las 5 variables claves
        // (siempre con ?? '' : el JSON puede no traer el campo, o traerlo en null)
        $result_call = $json['metadata']['phone_call']['call_result'] ?? '';
        $error_type = $json['metadata']['error']['error_type'] ?? '';
        $motivo_terminacion = $json['metadata']['termination_reason'] ?? '';
        $status = $json['status'] ?? '';
        $transcripcion_ia = $json['analysis']['transcript_summary'] ?? '';

        // EN TODOS LOS CASOS DONDE NO SE ESPECIFICA Q NO COLGO
        $llamadaConCampos['conductor_cuelga'] = 0;
        // 1 primero calcular entrada o salida de llamada
        if (($json['metadata']['phone_call']['direction'] ?? '') === 'outbound')
            $llamadaConCampos['type'] = 'OUTBOUNDPHONECALL';
        else $llamadaConCampos['type'] = 'INBOUNDPHONECALL';

        // 2 calculamos si la llamada entro
        if (in_array($result_call, ['voicemail', 'answered'])) {
            $llamadaConCampos['entro_llamada'] = 1;
        } else $llamadaConCampos['entro_llamada'] = 0;

        if ($result_call === 'no_answer') {
            $llamadaConCampos['conductor_no_contesta'] = 1;
            $llamadaConCampos['error_origen'] = 0; // conductor
            $llamadaConCampos['razon_finalizacion'] = 'CUSTOMER-DID-NOT-ANSWER';
        } else $llamadaConCampos['conductor_no_contesta'] = 0;


        if ($result_call === 'busy') {
            $llamadaConCampos['razon_finalizacion'] = 'CUSTOMER-BUSY';
            $llamadaConCampos['error_origen'] = 0; // conductor
            $llamadaConCampos['conductor_no_contesta'] = 1;
        }

        // 3 el motivo de fin y el error_origen, EN ORDEN: gana el primero que se
        //   cumple. Cada if solo escribe si `razon_finalizacion` sigue vacia.
        //   Los motivos se comparan TAL CUAL vienen del JSON.

        // 3.1 la llamada nunca se pudo marcar (SIP 484, 404, 500, 1011)
        if ($llamadaConCampos['razon_finalizacion'] === '' && $error_type === 'call_initialization_error') {
            $llamadaConCampos['razon_finalizacion'] = 'TWILIO-FAILED-TO-CONNECT-CALL';
            $llamadaConCampos['error_origen'] = 2; // red
        }

        // 3.2 error telefonico de la plataforma
        if ($llamadaConCampos['razon_finalizacion'] === '' && $error_type === 'telephony_error') {
            $llamadaConCampos['razon_finalizacion'] = 'TWILIO-FAILED-TO-CONNECT-CALL';
            $llamadaConCampos['error_origen'] = 2; // red
        }

        // 3.3 se contesto pero la IA no logro responder: fallo de la IA
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && ($error_type === 'llm_error' || str_contains($motivo_terminacion, 'All LLMs have failed'))) {
            $llamadaConCampos['razon_finalizacion'] = 'ASSISTANT-ENDED-CALL';
            $llamadaConCampos['error_origen'] = 1; // ia
            $llamadaConCampos['entro_llamada'] = 1;

            if ($llamadaConCampos['audio_duracion'] !== '0') {
                $llamadaConCampos['ia_se_confunde'] = 1;
            }
        }

        // 3.4 el cliente se desconecto: se corto la llamada
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && ($error_type === 'client_disconnected'
                || str_contains($motivo_terminacion, 'No user message received'))) {

            // miramos si el conductor alcanzo a hablar (turnos role=user con texto)
            $hablo_conductor = false;

            foreach (($json['transcript'] ?? []) as $turno) {
                if (($turno['role'] ?? '') === 'user'
                    && trim((string) ($turno['original_message'] ?? $turno['message'] ?? '')) !== '') {
                    $hablo_conductor = true;
                    break;
                }
            }

            // con voz -> se corto por el conductor (mala señal); sin voz -> error de red
            if ($hablo_conductor) {
                $llamadaConCampos['razon_finalizacion'] = 'CUSTOMER-ENDED-CALL';
                $llamadaConCampos['error_origen'] = 0; // conductor
                $llamadaConCampos['conductor_mala_senal'] = 1;
                $llamadaConCampos['conductor_cuelga'] = 1;
            } else {
                $llamadaConCampos['razon_finalizacion'] = 'TWILIO-FAILED-TO-CONNECT-CALL';
                $llamadaConCampos['error_origen'] = 2; // red
            }
        }

        // 3.5 la IA termino su guion y colgo ella
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && str_contains($motivo_terminacion, 'end_call tool was called')) {
            $llamadaConCampos['razon_finalizacion'] = 'ASSISTANT-ENDED-CALL';
            $llamadaConCampos['error_origen'] = 0;
        }

        // 3.6 la IA detecto buzon y colgo
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && str_contains($motivo_terminacion, 'voicemail_detection tool was called')) {
            $llamadaConCampos['razon_finalizacion'] = 'ASSISTANT-ENDED-CALL';
            $llamadaConCampos['error_origen'] = 0;
            $llamadaConCampos['buzon_de_voz'] = 1;
        }

        // 3.7 el conductor colgo
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && str_contains($motivo_terminacion, 'Call ended by remote party')) {
            $llamadaConCampos['razon_finalizacion'] = 'CUSTOMER-ENDED-CALL';
            $llamadaConCampos['error_origen'] = 0; // conductor
            $llamadaConCampos['conductor_cuelga'] = 1;
        }

        // 3.8 al agente le falto una variable de la plantilla: no arranco
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && str_contains($motivo_terminacion, 'Missing required dynamic variables')) {
            $llamadaConCampos['razon_finalizacion'] = 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE';
            $llamadaConCampos['error_origen'] = 3; // sistema
            $llamadaConCampos['error_tecnico_llamada'] = 1;
            $llamadaConCampos['analisis_transcripcion'] = "FALTA VARIABLES EN LA LLAMADA";
        }

        // 3.9 la plataforma no tenia quien atendiera la llamada
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && (str_contains($motivo_terminacion, 'Worker not available')
                || str_contains($motivo_terminacion, 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE'))) {
            $llamadaConCampos['razon_finalizacion'] = 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE';
            $llamadaConCampos['error_origen'] = 3;
            $llamadaConCampos['error_tecnico_llamada'] = 1;
            $llamadaConCampos['analisis_transcripcion'] = "NO SE ASIGNO EL PROCESO A NINGUN WORKER";
        }

        // 3.10 error de una herramienta o del sistema
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && ($error_type === 'tool_error' || $error_type === 'system_error')) {
            $llamadaConCampos['razon_finalizacion'] = 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE';
            $llamadaConCampos['error_origen'] = 3; // sistema
            $llamadaConCampos['error_tecnico_llamada'] = 1;
            $llamadaConCampos['analisis_transcripcion'] = "ERROR EN TOOL O EN EL SISTEMA";
        }

        // 3.11 se alcanzo el tope de duracion
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && (str_contains($motivo_terminacion, 'Call exceeded max duration')
                || str_contains($motivo_terminacion, 'timeout'))) {
            $llamadaConCampos['razon_finalizacion'] = 'EXCEEDED-MAX-DURATION';
            $llamadaConCampos['error_origen'] = '';
            $llamadaConCampos['error_tecnico_llamada'] = '';
        }

        // call_result = failed: Twilio no logro conectar el marcado.
        // OJO: solo aplica cuando la llamada no llego a cerrarse bien: se quedo en
        // initiated / in-progress / processing (las que vencen) o su estado es failed.
        // Medido el 2026-12-02 (2 dias, 153 llamadas sin cerrar):
        //     initiated -> busy 32 · failed 97 · no_answer 21   (nunca voicemail)
        //     failed    -> failed 2 · answered 1
        // Si ya cerro (done) esto NO es "no conecto": sigue bajando por las demas.
        if ($llamadaConCampos['razon_finalizacion'] === '' && $result_call === 'failed'
            && in_array($status, ['initiated', 'in-progress', 'processing', 'failed'], true)) {
            $llamadaConCampos['razon_finalizacion'] = 'TWILIO-FAILED-TO-CONNECT-CALL';
            $llamadaConCampos['error_origen'] = 2; // red
            $llamadaConCampos['conductor_no_contesta'] = 0;
            $llamadaConCampos['conductor_cuelga'] = 0;
        }

        // call_result = voicemail: el telefono contesto pero era el buzon
        if ($llamadaConCampos['razon_finalizacion'] === '' && $result_call === 'voicemail') {
            $llamadaConCampos['razon_finalizacion'] = 'CUSTOMER-DID-NOT-ANSWER';
            $llamadaConCampos['error_origen'] = 0; // conductor
            $llamadaConCampos['buzon_de_voz'] = 1;
        }

        // 5 la IA no pudo generar el resumen: hubo duracion y costo pero nada que analizar
        if (str_contains($transcripcion_ia, "Summary couldn't be generated")
                || str_contains($transcripcion_ia, 'Summary couldn’t be generated')) {
            $llamadaConCampos['razon_finalizacion'] = 'CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE';
            $llamadaConCampos['error_origen'] = 3; // sistema
            $llamadaConCampos['error_tecnico_llamada'] = 1;
            $llamadaConCampos['analisis_transcripcion'] = 'SIN RESULT';
        }

        // 6 si nada de lo anterior se cumplio, queda desconocido
        if ($llamadaConCampos['razon_finalizacion'] === '') {
            $llamadaConCampos['razon_finalizacion'] = 'UNKNOWN';
        }

        // 7 el analizador de la transcripcion ya corrio antes de esta funcion:
        // si dijo BUZON, la bandera se enciende
        if ($llamadaConCampos['analisis_transcripcion'] === 'BUZON' or $llamadaConCampos['analisis_transcripcion'] === 'BUZON IA') {
            $llamadaConCampos['buzon_de_voz'] = 1;
        }

        //---------obtener la transcripcion

        return $llamadaConCampos;
    }
}
