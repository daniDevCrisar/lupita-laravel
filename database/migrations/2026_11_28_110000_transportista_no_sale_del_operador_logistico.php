<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * `transportista` deja de salir de `operador_logistico` y queda vacio.
 *
 * QUE ESTABA MAL (medido el 2026-11-28 sobre llamadas reales)
 * La cadena configurada era:
 *
 *     transportista <- dynamic_variables.empresa_transporte      (NO EXISTE)
 *                   <- dynamic_variables.operador_logistico      ("LOGISTICA MASTERS")
 *
 * `operador_logistico` NO es el transportista: es el **operador logistico**, o
 * sea el cliente que contrata el viaje (viene igual en
 * `empresas[0].nombre` y en `empresa_id`). El transportista es la empresa de
 * transporte que lleva la carga, y **ElevenLabs no la envia en ninguna variable**:
 * en la llamada real solo hay
 *
 *     carrier_name              -> nombre del CONDUCTOR (DUVAN GONZALO ABRIL CUERVO)
 *     transportista_identificado-> una bandera true/false, no un nombre
 *     tipo_vehiculo             -> "TRACTOMULA"
 *     info_empresa              -> direccion de la planta
 *
 * Consecuencia: al procesar el lote, `ImportController` creaba (o reutilizaba)
 * una fila en `trts` llamada "LOGISTICA MASTERS" y **colgaba TODAS las llamadas
 * de ElevenLabs de ese TRT falso**. En los reportes por transportista todo
 * aparecia bajo el cliente.
 *
 * QUE HACE ESTA MIGRACION
 * Deja la columna como constante vacia (decision D10 del plan: "dejarlo vacio; el
 * TRT real lo resuelve el pipeline del lote"). Con el nombre vacio,
 * `ImportController` pone `id_trt = null` y el reporte muestra "SIN TRT", que es
 * honesto: el transportista real tiene que venir del Excel TRT
 * (`tmp_lotes_ref`, Etapa 5b) o de mirar la `ref` del viaje.
 *
 * No borra filas de `trts`: si "LOGISTICA MASTERS" ya esta creado, ahi queda (lo
 * usan las llamadas historicas) pero deja de asignarse a las nuevas.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('elevenlabs_mapeos_campo')
            ->where('campo_destino', 'transportista')
            ->update([
                'tipo_origen' => 'constante',
                'ruta_origen' => null,
                'valor_constante' => '',
                'valor_por_defecto' => '',
                'descripcion' => 'Va vacio a proposito: ElevenLabs NO envia el transportista. operador_logistico es el cliente (LOGISTICA MASTERS), no la empresa de transporte. El TRT real sale del Excel TRT (Etapa 5b).',
                'updated_at' => now(),
            ]);
    }

    public function down(): void
    {
        DB::table('elevenlabs_mapeos_campo')
            ->where('campo_destino', 'transportista')
            ->update([
                'tipo_origen' => 'campo',
                'ruta_origen' => "conversation_initiation_client_data.dynamic_variables.empresa_transporte\nconversation_initiation_client_data.dynamic_variables.operador_logistico",
                'valor_constante' => null,
                'valor_por_defecto' => '',
                'descripcion' => 'Candidatas en orden: empresa_transporte, operador_logistico (ojo: operador_logistico es el cliente, no el transportista)',
                'updated_at' => now(),
            ]);
    }
};
