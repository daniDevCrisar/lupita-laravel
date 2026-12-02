# Plan aplicado: `ProcesarLlamadaDani` corregido

**APLICADO.** Cambios hechos el 2026-12-02 con las instrucciones del usuario:

- **5 variables claves**: `$result_call`, `$error_type`, `$motivo_terminacion`,
  `$status`, `$transcripcion_ia` (todas con `?? ''`).
- **`$motivo_plano` eliminado**: los motivos se comparan **tal cual vienen del JSON**
  (`str_contains($motivo_terminacion, 'end_call tool was called')`).
- **Sin funciones auxiliares**: `habloElConductor()` y `estaVencida()` se fueron; el
  transcript se recorre inline y la vencida la resuelven las **políticas** antes.
- **Sin `dd()`**: la función devuelve la fila.
- Un `if` por caso, en orden, todos con el guardia `razon_finalizacion === ''`.
- `no-answer` → `no_answer` (el JSON usa guion bajo) y se quitó el `if` muerto de
  `$result_call === 'answered'` dentro de la rama de `failed`.

Pruebas: `probar_dani.php` (18 casos) y `probar_ejemplo.php` (18/18) · clase 264 líneas.
Ejemplo sincronizado: `z-eleven-labs/ejemplo_procesar_llamada.php`.

---

**Para el 2026-12-03.** Tarea asignada: **el agente corrige la clase** con todo lo aprendido
(mediciones, casos, ejemplo). Hoy no se tocó el código del usuario; mañana sí, con este plan.

Base: `z-eleven-labs/ejemplo_procesar_llamada.php` (18/18 en `probar_ejemplo.php`).

Al corregir se respeta:
- la firma `procesarLlamada(array $json, array $llamadaConCampos): array`;
- los nombres de columnas y de razones (los del pipeline);
- los comentarios útiles del usuario y su estilo (`if` cortos, numerados);
- **sin `dd()`**, sin lecturas sin `??`, sin condiciones muertas.

Criterios de aceptación (todos tienen que pasar):

1. `php -l app/ElevenLabs/ProcesarLlamadaDani.php` sin errores.
2. `php z-eleven-labs/tools/probar_ejemplo.php` → 18/18 (el mismo resultado que el ejemplo).
3. `php z-eleven-labs/tools/probar_dani.php "…"` → cada caso da la razón/origen esperados
   (ya sin `dd`, así que se lee la fila devuelta, no el volcado).
4. Un lote con llamadas sin `metadata.phone_call` (SIP 484) **no revienta**.
5. `node z-eleven-labs/tools/verificar_render_modal.mjs` sigue en verde.

## Estado de hoy

- La clase compila y el flujo funciona (Campos → Políticas → `procesarLlamada()`), pero:
  - **`dd($llamadaConCampos, $json)` sigue en la función** → mientras esté, «Probar» e
    «Importar» se cortan ahí (la importación ya reporta *qué* llamada falló y sigue con las demás).
  - **`Trying to access array offset on null`** al importar un lote: un `if` lee
    `$json['metadata']['phone_call']['direction']` sin `??`, y hay llamadas que llegan sin
    `metadata.phone_call` (las que nunca se marcaron: SIP 484/1011).
  - En la rama de `failed` hay un `if ($result_call === 'answered')` que **nunca** se cumple:
    la rama solo entra si `$result_call === 'failed'`.
  - Quedó un `elseif (... && $result_call === 'failed'){}` **vacío**.
- Lo demás ya está medido y documentado (ver §Datos).

## Qué hacer mañana, en orden

1. **Quitar el `dd()`** (o dejarlo detrás de `if (false)` mientras se depura).
2. **Poner `?? ''` en TODAS las lecturas del JSON.** Regla: `??` protege toda la cadena, así
   que basta con ponerlo al final; el problema son las lecturas que van sin él.
   ```php
   $direction   = $json['metadata']['phone_call']['direction'] ?? '';
   $result_call = $json['metadata']['phone_call']['call_result'] ?? '';
   $error_type  = $json['metadata']['error']['error_type'] ?? '';
   $motivo      = mb_strtoupper(trim((string) ($json['metadata']['termination_reason'] ?? '')));
   $resumen     = mb_strtoupper((string) ($json['analysis']['transcript_summary'] ?? ''));
   ```
3. **Pasar el cuerpo a la forma del ejemplo** (`z-eleven-labs/ejemplo_procesar_llamada.php`):
   una función interna `$decidir()` que escribe una sola vez, y los casos en el orden de la
   tabla de 17 condiciones. Beneficio: cada caso es un `if` corto, gana siempre el primero y
   no hay que repetir el guardia `razon_finalizacion === ''` en cada uno.
4. **Revisar los dos puntos abiertos** (abajo) y decidir.
5. **Probar**: `php z-eleven-labs/tools/probar_ejemplo.php` (el ejemplo, 18/18) y
   `php z-eleven-labs/tools/probar_dani.php "motivo|marcado|error_type|dur|hablo|status"`
   para tu clase (mientras tenga `dd`, el resultado se lee en el volcado).

## El ejemplo, resumido

```php
$decidir = static function (string $razon, $origen = '', $tecnico = '') use (&$llamadaConCampos): bool {
    if (($llamadaConCampos['razon_finalizacion'] ?? '') !== '') {
        return false;                      // ya hay razón: no se toca
    }
    $llamadaConCampos['razon_finalizacion']    = $razon;
    $llamadaConCampos['error_origen']          = $origen;   // 0 conductor · 1 IA · 2 red · 3 sistema
    $llamadaConCampos['error_tecnico_llamada'] = $tecnico;
    return true;
};

// 3.1 … 3.11, un if por condición, del más específico al más general
if ($error_type === 'call_initialization_error') { $decidir('TWILIO-FAILED-TO-CONNECT-CALL', 2); }
…
$decidir('UNKNOWN');   // si nada se cumplió
```

Archivo completo (108 líneas, comentado): **`z-eleven-labs/ejemplo_procesar_llamada.php`**
(clase `EjemploProcesarLlamada`; no la usa la aplicación).

## Datos medidos (para no volver a suponer)

2 días (2026-11-30 → 12-01), 155 llamadas sin `done`:

| `status` | `call_result` | `error_type` | n | qué pasó |
|---|---|---|---|---|
| `initiated` | `failed` | `call_initialization_error` (484/404/500) | 98 | **nunca se marcó** |
| `initiated` | `busy` | *(sin error_type)* | 32 | Twilio marcó: ocupado |
| `initiated` | `no_answer` | *(sin error_type)* | 21 | Twilio marcó: no contestó |
| `failed` | `failed` | `call_initialization_error` (1011) | 2 | no se pudo inicializar |
| `failed` | `answered` | `client_disconnected` (1002) | 1 | colgó el otro lado |
| `in-progress` | `answered` | *(sin error_type)* | 1 | sigue en curso |

- **`initiated` + `voicemail` NO existe** (ni `initiated` + `answered`).
- El `error_type` distingue exactamente las dos familias de «no cambió de estado»: con error
  → no se marcó; sin error → se marcó y no contestaron / ocupado.
- Repetible con `php z-eleven-labs/tools/ver_error_types.php YYYY-MM-DD YYYY-MM-DD`.

## Dos puntos para decidir

1. **`done` + `failed`** (marcado `failed` en una llamada cerrada): hoy cae en `UNKNOWN`.
   ¿Se deja así, o se marca error técnico (`error_tecnico_llamada = 1`, origen 3)?
2. **`no_answer` / `busy` / `voicemail` sin guardia de estado**: hoy se aplican a cualquier
   estado (medido: solo aparecen en `initiated`). ¿Se les pone el mismo `in_array(status)`?

## Reglas de la casa

- El usuario escribe `ProcesarLlamadaDani`; el resto del módulo (Campos, Políticas, importación,
  documentación) es del módulo. La clase se toca **solo cuando el usuario lo pide**, y ese es el
  caso de mañana: la corrige el agente siguiendo este plan.
- Nada de escrituras en base ni migraciones sin pedirlo. No se borra nada.
- Verificación: `php z-eleven-labs/tools/probar_ejemplo.php`, `probar_dani.php`,
  `php artisan view:cache` y `node z-eleven-labs/tools/verificar_render_modal.mjs`.
