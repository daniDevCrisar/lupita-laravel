<?php

/**
 * EJEMPLO — no la usa la aplicación.
 *
 * Es exactamente el cuerpo de `ProcesarLlamadaDani::procesarLlamada()` ya corregido:
 * cinco variables, motivos tal cual vienen del JSON y un `if` por caso, en orden.
 * Sirve de referencia y de varita: `php z-eleven-labs/tools/probar_ejemplo.php`.
 *
 * Reglas del código:
 *   1. Todo dato del JSON se lee con `?? ''` (el JSON puede no traerlo).
 *   2. Los motivos se comparan TAL CUAL (`str_contains`), sin normalizar.
 *   3. Una condición solo escribe si `razon_finalizacion` sigue vacía: gana la primera.
 *   4. Sin funciones auxiliares y sin `estaVencida`: las políticas ya se aplicaron
 *      antes de llegar aquí.
 */
class EjemploProcesarLlamada
{
    public function procesarLlamada(array $json, array $llamadaConCampos): array
    {
        // ------------------------------------------------ las 5 variables claves
        // (siempre con ?? '' : el JSON puede no traer el campo, o traerlo en null)
        $result_call = $json['metadata']['phone_call']['call_result'] ?? '';
        $error_type = $json['metadata']['error']['error_type'] ?? '';
        $motivo_terminacion = $json['metadata']['termination_reason'] ?? '';
        $status = $json['status'] ?? '';
        $transcripcion_ia = $json['analysis']['transcript_summary'] ?? '';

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
        } else $llamadaConCampos['conductor_no_contesta'] = 0;

        // EN TODOS LOS CASOS DONDE NO SE ESPECIFICA Q NO COLGO
        $llamadaConCampos['conductor_cuelga'] = 0;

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

        // 4 que dijo twilio del marcado (para las llamadas que se quedaron sin cerrar)
        if ($llamadaConCampos['razon_finalizacion'] === '' && $result_call === 'no_answer') {
            $llamadaConCampos['razon_finalizacion'] = 'CUSTOMER-DID-NOT-ANSWER';
            $llamadaConCampos['error_origen'] = 0; // conductor
            $llamadaConCampos['conductor_no_contesta'] = 1;
            $llamadaConCampos['conductor_cuelga'] = 0;
        }

        if ($llamadaConCampos['razon_finalizacion'] === '' && $result_call === 'busy') {
            $llamadaConCampos['razon_finalizacion'] = 'CUSTOMER-BUSY';
            $llamadaConCampos['error_origen'] = 0; // conductor
            $llamadaConCampos['conductor_no_contesta'] = 1;
            $llamadaConCampos['conductor_cuelga'] = 0;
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
        if ($llamadaConCampos['razon_finalizacion'] === ''
            && (str_contains($transcripcion_ia, "Summary couldn't be generated")
                || str_contains($transcripcion_ia, 'Summary couldn’t be generated'))) {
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
        if ($llamadaConCampos['analisis_transcripcion'] === 'BUZON') {
            $llamadaConCampos['buzon_de_voz'] = 1;
        }

        //---------obtener la transcripcion

        return $llamadaConCampos;
    }
}
