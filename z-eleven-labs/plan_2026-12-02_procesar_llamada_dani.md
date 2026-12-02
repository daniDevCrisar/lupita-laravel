# La costura: `ProcesarLlamadaDani::procesarLlamada()`

**2026-12-02.** El módulo dejó de decidir por su cuenta. Ya no hay reglas: el motivo de fin,
`error_origen`, `error_tecnico_llamada`, `conductor_no_contesta`, `conductor_mala_senal`, `buzon_de_voz`,
`type`, `entro_llamada` y `conductor_cuelga` los pone **tu función**.

## El contrato

```php
// app/ElevenLabs/ProcesarLlamadaDani.php
public function procesarLlamada(array $json, array $llamadaConCampos): array
```

| parámetro | qué es |
|---|---|
| `$json` | el detalle completo de la llamada, tal cual lo devuelve ElevenLabs |
| `$llamadaConCampos` | las 51 columnas de `tmp_lotes_det` con lo que ya se procesó (Campos + asistentes + analizador) |
| **devuelve** | la fila que se inserta en el lote: `columna => valor`. Lo que no devuelvas se guarda como `''` |

## Los dos flujos

### Probar (`POST /eleven-labs/previsualizar`, `POST /eleven-labs/mapeo/probar`)

1. **Asistentes** → `llamada_tipo` y si el asistente entra al lote.
2. **Campos** (`ResolvedorMapeo`) → las 51 columnas con las rutas del JSON, las constantes y lo que
   calcula la app (`vapi_id`, `audio`, `mensajes_conten`, `analisis_transcripcion`,
   `conductor_contesta_pero_no_habla`, `llamada_tipo`, `lote_id`).
   **Aquí corre también el análisis de la transcripción**, siempre, antes de tu función
   (`AnalizadorTranscripcion::procesar()`): deja `analisis_transcripcion` en
   `BUZON` / `NO HABLA` / `CUELGA` / fragmentos de carga (`CARGA`, `ESPERANDO`, …) y enciende
   `conductor_contesta_pero_no_habla`. Para `NO HABLA` y `CUELGA` el analizador necesita saber
   quién cerró: eso lo saca de `termination_reason`
   (`end_call tool` / `voicemail_detection` → la IA; `Call ended by remote party` → el conductor),
   sin reglas y sin depender de lo que devuelva tu función.
3. Se te pasan las dos cosas → `procesarLlamada($json, $llamadaConCampos)`.
4. Se muestra lo que devuelves. **No se guarda nada.**

La pestaña «Probar» muestra dos columnas: *Campos (ya procesado)* y *Tu función (lo que se guarda)*;
en amarillo lo que cambió tu función.

### Importar (`POST /eleven-labs/importar`)

1. **Asistentes** → se resuelve el asistente de la llamada.
2. **Campos** → se arma `$llamadaConCampos`.
3. **Políticas** (`TraductorElevenLabs::evaluar()`) → filtran: estado fuera de la política (salvo
   vencida), sin conductor, sin tipo, ya importada. Vencidas: `minutos_para_vencer` +
   `estados_que_vencen`.
4. Solo las que pasan llegan a `procesarLlamada($json, $llamadaConCampos)`; el resultado se acumula.
5. Al terminar el bloque (25 llamadas) se guardan las filas en `tmp_lotes_det`.

## Lo que se eliminó

- `elevenlabs_mapeos_regla`: **0 filas** (20 borradas; respaldo en
  `z-eleven-labs/sql/reglas_eliminadas_<fecha>.sql`).
- La opción `motivo_vencida` (3 opciones quedan: estados, estados que vencen, minutos).
- La pestaña **Reglas** del modal de equivalencias, `MapeoTraduccion::reglas()` y
  `guardarReglas()`, y la aplicación de reglas en `ResolvedorMapeo`.
- `TraductorElevenLabs::razonFinalizacion()` y toda su tabla de condiciones.

## Lo que se quedó

- **Asistentes** (pestaña Asistentes): `llamada_tipo`, incluir en lote.
- **Campos** (pestaña Campos): rutas candidatas, constantes, transformaciones, valor por defecto.
- **Políticas** (pestaña Política): estados que entran, estados que vencen, minutos.
- El **analizador de transcripción** (`analisis_transcripcion`: `BUZON` y frases de carga) y
  `mensajes_conten`, que llegan ya calculados en `$llamadaConCampos`.

## La tabla que calculaba el motivo de fin y el error de origen

Antes del 2026-12-02 eso lo hacía `TraductorElevenLabs::razonFinalizacion()` con una tabla de **17
condiciones**. Se conserva como referencia ejecutable —con la **ruta del JSON** de cada dato— en:

- `z-eleven-labs/referencia_razon_finalizacion.php` (clase `RazonFinalizacionReferencia`; **no la usa la
  aplicación**)
- `php z-eleven-labs/tools/ver_tabla_condiciones.php` → la tabla en consola · `--md` → markdown
- `php z-eleven-labs/tools/probar_referencia_razon.php` → 17 casos, 0 fallos
- y se ve dentro de la aplicación en **Eleven Labs → Documentación**.

Para portarla a `procesarLlamada()`:

```php
$d = (new RazonFinalizacionReferencia())->procesar($json);

$fila['razon_finalizacion']    = $d['razon'];
$fila['error_origen']          = $d['error_origen'];
$fila['error_tecnico_llamada'] = $d['error_tecnico'];
$fila['conductor_mala_senal']  = $d['mala_senal'];
```

## Campos del JSON más útiles

En **Eleven Labs → Documentación** hay una chuleta con las rutas (duración, costo, marcado, transcripción…).
Las que más se usan en `procesarLlamada()`:

| Ruta | Ejemplo | Para qué |
|---|---|---|
| `$json['status']` | `"done"` / `"failed"` / `"initiated"` | si la llamada terminó o se quedó a medias |
| `$json['metadata']['call_duration_secs']` | `41` | duración en segundos |
| `$json['metadata']['cost_fiat']` | `0.0775` | costo en USD (créditos en `metadata.cost`) |
| `$json['metadata']['start_time_unix_secs']` | `1796138152` | para las vencidas (`now() - inicio`) |
| `$json['metadata']['phone_call']['direction']` | `"outbound"` | `type` = OUTBOUNDPHONECALL / INBOUNDPHONECALL |
| `$json['metadata']['phone_call']['call_result']` | `"answered"` | entró / contestó / ocupado / buzón / no contestó |
| `$json['metadata']['phone_call']['external_number']` | `"51927839562"` | el teléfono del conductor |
| `$json['metadata']['termination_reason']` | `"end_call tool was called."` | quién cerró (base del motivo de fin) |
| `$json['metadata']['error']['error_type']` · `code` | `"llm_error"` · `1002` | la causa técnica |
| `$json['agent_name']` · `agent_id` | `"Efletexia - …"` | qué asistente atendió |
| `$json['analysis']['call_successful']` | `"success"` | el veredicto de ElevenLabs |
| `$json['analysis']['transcript_summary']` | `"LA AGENTE SE PRESENTO…"` | el resumen (y el «no se generó») |
| `$json['transcript']` | `[{role, message, time_in_call_secs}]` | los turnos |
| `$json['has_audio']` · `has_user_audio` | `true` | hay grabación / hay audio suyo |
| `$json['metadata']['features_usage']['voicemail_detection']['used']` | `true` | la plataforma detectó buzón |
| `$json['conversation_initiation_client_data']['dynamic_variables']` | `{reference, placa, …}` | lo que mandamos al llamar |

## Combinaciones medidas (2026-12-02)

`z-eleven-labs/tools/ver_combinaciones.php 2026-11-30 2026-12-01` — 281 conversaciones,
153 sin cerrar, 0 errores:

| `status` \ `call_result` | answered | busy | failed | no_answer | voicemail |
|---|---|---|---|---|---|
| `initiated` | · | 32 | 97 | 21 | **·** |
| `failed` | 1 | · | **2** | · | · |
| `in-progress` / `processing` | · | · | · | · | · |

- **`initiated` + `voicemail` NO existe** (ni `initiated` + `answered`).
- **`failed` (estado) + `failed` (marcado) SÍ existe** (2 casos, SIP 484; normalmente los
  atrapa antes `error_type = call_initialization_error`).
- Por eso la rama de `failed` en `procesarLlamada()` incluye el estado `failed` junto a
  `initiated` / `in-progress` / `processing`.

## Notas

- `analisis_transcripcion` **sí** distingue `BUZON`, `NO HABLA` y `CUELGA`: el analizador recibe de
  `termination_reason` únicamente quién cerró la llamada, que es lo que necesita para esas dos
  etiquetas. Comprobado con `z-eleven-labs/tools/ver_analisis.php` (4 casos armados).
- `type` (entrada/salida), `entro_llamada` y `conductor_cuelga` también son tuyos: antes los ponían
  reglas y hoy llegan vacíos.
- Si quieres usar la base dentro de `procesarLlamada()`, puedes (`DB::…`): la clase se resuelve con el
  contenedor de Laravel.
- La documentación viva está en **Eleven Labs → Documentación**, que pinta la tabla de las 51 columnas
  desde la pestaña Campos.
