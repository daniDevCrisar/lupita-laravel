# Clasificar las llamadas que no cambian de estado

> **Estado: ✅ APLICADO (2026-11-30).** Se implementó **sólo en código**
> (`app/ElevenLabs/TraductorElevenLabs.php`). **No se tocó la base de datos**: ninguna migración, ningún
> `UPDATE`, ningún `DELETE`. Las reglas de la base quedaron como estaban (ver la nota de la regla
> `no_contestada_bandera`, que ahora es redundante).
>
> **Cómo se ve en los datos:** aplica a las importaciones nuevas. Los lotes ya procesados conservan lo
> que se guardó; para rehacerlos se usa **Eliminar lote** + reimportar (lo hace el usuario).
>
> **Verificación hecha:** los 4 cruces de `initiated` (no_answer / busy / failed / vacío), las 3
> variantes del texto del resumen (con apóstrofo recto, tipográfico y en mayúsculas), el caso
> resumen + razón de conexión, una llamada normal sin tocar, y **3 llamadas reales** con el resumen no
> generado (`conv_3801m8rg…`, `conv_8301m8qy…`, `conv_4401m8q0…`), todas con duración y costo.
> Resultado: **0 fallos**.

---

## 1. La decisión del usuario

Para `status = initiated` (llamadas que nunca se cerraron):

| `call_result` | clasificación pedida | `error_origen` | `razon_finalizacion` | ¿error de sistema? |
|---|---|---|---|---|
| `no_answer` | error del conductor | **`0`** | `CUSTOMER-DID-NOT-ANSWER` (id 3) | NO |
| `busy` | ocupado (conductor) | **`0`** | **`CUSTOMER-BUSY` (id 5) = «ocupado»** | NO |
| `failed` | problema de conexión | **`2`** (red) o `3` → ver P2 | `TWILIO-FAILED-TO-CONNECT-CALL` (id 4) | NO |
| cualquier otro (vacío, desconocido) | error de sistema | `3` | `motivo_vencida` (hoy id 9) | SÍ |

> **Sobre el «campo de ocupado» (dato del usuario):** no existe una columna `conductor_ocupado` en
> `llamadas` — lo comprobé en el volcado del esquema: la única columna parecida es `conductor_id`.
> **Todo lo que el sistema llama «ocupado» se calcula como `razon_finalizacion_id = 5`**:
> `razon_5_ocupado` y `ocupado_f` (`DBLlamadas` 361 y 450), `conductor_ocupado`
> (`DBLlamadaEtiquetar:83`, `DBConductores:177`, `DBTrts:87` y `:135`), y el KPI «no contestadas» del
> reporte (`razon_5_ocupado + razon_3_no_contesta`).
> Así que **«ocupado = true» se consigue dejando la razón en 5 (`CUSTOMER-BUSY`)**; la regla que ya
> existe hace eso, el problema es que el bloque de vencidas la sobrescribe con el motivo id 9.

> **Corrección del usuario (2026-11-30, fin del día):** donde dijo «error 1» quería decir
> **`error_origen = 0`**, que es el código de **conductor**. En este sistema el `1` es «error IA» y el
> `3` es «error de sistema»; el 0 es «sin error de plataforma», donde cuentan las banderas y los
> motivos del conductor. Queda confirmado: **conductor = 0**.

Esto **reemplaza** la decisión anterior («todas las `initiated` → `conductor_no_contesta = 0`»): ahora
sólo quedan sin bandera las que no traen un resultado reconocible.

## 2. Lo que hay que confirmar antes de tocar código (bloqueante)

En el sistema `error_origen` **no** significa lo que parece en la tabla de arriba. Los códigos que ya
usan los reportes (`DBLlamadas`, `DBReportes`, `DBConductores`, `DBTrts`) son:

| `error_origen` | nombre en los reportes |
|---|---|
| `-1` | error **desconocido** |
| `0` | sin error (aquí cuentan las banderas del conductor) |
| **`1`** | **error IA** (`error_ia`) — *no* «error del conductor» |
| **`2`** | error de red (`error_red`) |
| **`3`** | error de sistema (`error_sistema`) |

Y el pipeline **impone** algunos códigos según la razón de finalización
(`app/Database/Tmp/DBTmpLlamadas.php`):

```
línea 112:  razon 4        -> error_origen = 2   (error de red)
línea 114:  razon 7, 9, 10 -> error_origen = 3   (error de sistema)
línea 117:  razon 0        -> error_origen = -1  (desconocido)
```

Consecuencias directas para lo que pediste:

1. **`failed`**: la razón de conexión es la 4 (`TWILIO-FAILED-TO-CONNECT-CALL`) y el pipeline la fuerza
   a `error_origen = 2` (error de red). Si se quiere `3` (sistema) hay que cambiar el pipeline.
2. **`no_answer` / `busy` con `error_origen = 0`** (ya confirmado por el usuario): encajan sin tocar el
   pipeline, porque para las razones 3 y 5 el pipeline **respeta** el valor que venga del lote.

**Preguntas que quedan abiertas para mañana:**

- **P1. ✅ RESUELTA** — conductor = **`error_origen = 0`** (el usuario corrigió su «error 1»).
- **P2.** Para `failed`: ¿se acepta **`error_origen = 2`** (error de red, que es lo que el pipeline ya
  asigna a «problema de conexión» y no requiere tocar nada), o se quiere **`3`** y hay que cambiar
  `DBTmpLlamadas` (1 línea de código legacy)?
- **P3. ✅ RESUELTA** — «ocupado» no es una bandera: es **`razon_finalizacion_id = 5`**
  (`CUSTOMER-BUSY`). Para `busy` hay que **dejar la razón en 5** (que la sobrescritura de vencidas no
  la pise) y `conductor_no_contesta` queda en **0** (el ocupado tiene su propio conteo).

## 3. Implementación propuesta (sólo código, sin migraciones)

Un solo punto: `app/ElevenLabs/TraductorElevenLabs.php`, en `fila()`, donde ya está el bloque de
vencidas. Se reemplaza la decisión por una función que mire `call_result`:

| caso | `razon_finalizacion` | `error_origen` | `conductor_no_contesta` | `error_tecnico_llamada` |
|---|---|---|---|---|
| `initiated` + `no_answer` | `CUSTOMER-DID-NOT-ANSWER` (id 3) | `0` | `1` | vacío |
| `initiated` + `busy` | **`CUSTOMER-BUSY` (id 5) = «ocupado»** | `0` | `0` | vacío |
| `initiated` + `failed` | `TWILIO-FAILED-TO-CONNECT-CALL` (id 4) | el pipeline deja `2` | `0` | vacío |
| `initiated` + otro/vacío | `motivo_vencida` (hoy id 9) | `3` (lo fuerza el pipeline) | `0` | `1` |

Notas técnicas:

- **`busy` no enciende `conductor_no_contesta`**: lo que lo identifica como «ocupado» en todo el
  sistema es la razón **5**. Si se pusiera además la bandera, el mismo intento se contaría dos veces
  («no contesta» y «ocupado»).
- El pipeline **respeta** el `error_origen` del lote para las razones **3 y 5** (sólo pisa las razones
  0, 4, 7, 9 y 10). Por eso conductor = `0` entra sin tocar código legacy.
- La bandera `conductor_no_contesta` quedó así: **1** sólo si `call_result = no_answer` **y** la
  llamada está cerrada **o** vencida. `busy`, `failed`, `answered` y `voicemail` → `0`.
- **P2 resuelto al aplicar**: para `failed` se acepta `error_origen = 2` (error de red), que es lo que
  el pipeline ya asigna a «problema de conexión». No se tocó `DBTmpLlamadas`.
- La regla `no_contestada_bandera` que se insertó en la base quedó **muerta**: el código manda. Sigue
  pendiente decidir si se borra (migración de 1 `DELETE`) o se deja.
- Los valores de las razones (`CUSTOMER-DID-NOT-ANSWER`, `CUSTOMER-BUSY`, `TWILIO-FAILED-TO-CONNECT-CALL`)
  ya existen en `razones_finalizacion` (ids 3, 5 y 4).

## 3.1 Resumen de la IA no generado (pedido del usuario al aplicar)

> «hay llamadas con el resumen de la ia "SUMMARY COULDN'T BE GENERATED FOR THIS CALL." son llamadas sin
> transcripcion ni audio pero si tienen duracion y costo, eso lo tenemos que marcar como error de
> sistema y con la etiqueta `error_tecnico_llamada = 1`»

Hay llamadas **cerradas** (`done`), con **duración y costo**, pero sin transcripción ni audio: la IA
devuelve ese texto como resumen porque no hubo conversación que analizar. No es culpa del conductor: es
la plataforma.

Regla aplicada (`TraductorElevenLabs::resumenNoGenerado()` + bloque en `fila()`):

| condición | qué escribe |
|---|---|
| `analysis.transcript_summary` contiene `COULDN'T BE GENERATED` (o `COULD NOT BE GENERATED`), en mayúsculas/minúsculas y con apóstrofo recto o tipográfico | `error_tecnico_llamada = 1` · `error_origen = 3` (error de sistema) |

Detalles:

- **No cambia la razón de finalización**, salvo que la razón resuelta sea la de conexión
  (`TWILIO-FAILED-TO-CONNECT-CALL`, id 4): en ese caso se cambia al `motivo_vencida` configurado, porque
  el pipeline fuerza `error_origen = 2` para la razón 4 y dejaría de ser «error de sistema».
- **No toca la bandera** `conductor_no_contesta` (sigue su propia regla).

Ejemplos reales comprobados (API, `done`, con duración y costo, sin transcripción):

| llamada | duración | costo | resultado |
|---|---|---|---|
| `conv_3801m8rgrgnrec1rpn3bb8wyqmwk` | 5 s | USD 0.0068 | `error_tecnico_llamada = 1`, `error_origen = 3` |
| `conv_8301m8qyqreve6mvkksxh718n5q8` | 60 s | USD 0.0797 | idem |
| `conv_4401m8q0qrb7f1e88xtesggh8eky` | 51 s | USD 0.0682 | idem |

> En el lote `202611301417442389` no hay ninguna con ese resumen (0 de 109): el caso aparece en otras
> llamadas de la cuenta.

## 3.2 Fallo de la IA (`llm_error` / «All LLMs have failed»)

> Reporte del usuario: *«hay llamadas marcadas con error-conexion-telefonica cuando en su call result
> son buzones de voz»*, con el id `CONV_1401M8C2J1C8FBRAAZ1ERAFEMDTW`.

**Lo que dice la API de esa llamada** (medido):

```
status             = failed
call_result        = answered      ← NO es un buzón
duración           = 28 s          ← la llamada se contestó
voicemail_detected = false
termination_reason = All LLMs have failed
error              = { code: 1002, reason: "Failed to generate a response", error_type: "llm_error" }
resumen            = "La conversación consiste únicamente en un saludo inicial de María…"
```

No es un buzón: es una llamada **contestada** en la que **la IA no pudo responder**. La
transcripción solo tiene el saludo del bot, y eso es lo que la hacía parecer un buzón.

**El bug real.** La regla `status = failed → TWILIO-FAILED-TO-CONNECT-CALL` (prioridad 5) atrapaba
cualquier conversación `failed`, incluida esta, y la razón 4 hace que el pipeline deje
`error_origen = 2` (**error de red**). Resultado: un fallo de la IA aparecía como «error de conexión
telefónica».

**La corrección (código).** Si `metadata.error.error_type = llm_error` o el motivo contiene
`LLMS HAVE FAILED`:

| columna | valor |
|---|---|
| `razon_finalizacion` | `ASSISTANT-ENDED-CALL` (id 1, «IA cortó»): **la IA colgó** porque ElevenLabs terminó la llamada. El pipeline no reescribe el origen de la razón 1 — la 4 forzaría `error_origen = 2` |
| `error_origen` | **`1`** (error de IA) |
| `error_tecnico_llamada` | `1` |

> Primero se puso `SILENCE-TIMED-OUT` (id 8) sólo porque el pipeline no la reescribe. El usuario
> corrigió el criterio: si ElevenLabs terminó la llamada, **colgó la IA**, y eso es
> `ASSISTANT-ENDED-CALL`. Ver §3.4.

**Escala en el rango del lote `202612010831542591`** (1262 llamadas, 10 días): 19 son `failed`:

| caso | n | clasificación |
|---|---|---|
| `call_initialization_error` (1011) | 7 | conexión telefónica (correcto, sin cambios) |
| `client_disconnected` «No user message received…» (1002) | 11 | hoy quedan como error de sistema por el resumen no generado |
| **`llm_error`** (1002) | **1** | **corregido: error de IA** |

> Los 11 `client_disconnected` («No user message received for a long period») significan que **el
> conductor nunca habló**. Hoy caen en «error de sistema» por la regla del resumen no generado; si se
> prefiere, se pueden clasificar como fallo del conductor (`conductor_no_contesta = 1`) o como
> `SILENCE-TIMED-OUT` → queda a decisión del usuario.

### 3.3 La razón la decide la causa real (`error_type`), no `status = failed`

El usuario **desactivó** la regla `status = failed → TWILIO-FAILED-TO-CONNECT-CALL` (prioridad 5)
porque un `failed` puede tener causas muy distintas. Consecuencia medida (19 llamadas `failed` del
rango del lote): **18 quedaban en `UNKNOWN` (id 0) con `error_origen = -1`** (desconocido), porque el
pipeline fuerza `-1` cuando la razón es 0 y no hay análisis. Se perdía incluso el dato de que eran
errores.

Ahora la causa se resuelve **en código** con `metadata.error.error_type`:

| `error_type` | qué pasó | razón | `error_origen` | técnico |
|---|---|---|---|---|
| `call_initialization_error` (SIP 484/1011…) | la llamada nunca se inicializó | `TWILIO-FAILED-TO-CONNECT-CALL` (4) | **2** (red) | — |
| `llm_error` / «All LLMs have failed» | la llamada se contestó (duración y costo) pero el modelo no respondió y **ElevenLabs la terminó** | `ASSISTANT-ENDED-CALL` (1) — «IA cortó» (antes era `SILENCE-TIMED-OUT`, ver §3.4) | **1** (IA) | 1 |
| `client_disconnected` «No user message received…» | el conductor no habló | `motivo_vencida` (9) por el resumen no generado | **3** (sistema) | 1 |
| `failed` sin `error_type` reconocido | — | según el recorrido de §3.4 (sistema si no hay resumen) | 3 | 1 |

Resultado sobre esas 19: **7 conexión (red 2) · 11 sistema (3) · 1 IA (1)**, ninguna en desconocido.

> **Resuelto el 2026-12-02 por decisión del usuario:** los `client_disconnected` se separan por la
> transcripción — «si no existe ninguna transcripción del usuario, márcalo como error de red; si
> existe transcripción, error 0 (conductor) y `mala_señal = 1`». Ver §3.4, paso 3.
> Un `failed` sin `error_type` reconocido (p. ej. `agent_configuration_error`) cae en el resumen no
> generado → error de sistema; si se quiere otra cosa, es una línea de la función.

### 3.4 La razón se decide en UNA función de código (2026-12-02)

Pedido del usuario: «la razón de finalización, como son múltiples condicionales, se debe procesar
mediante código: crea una función donde encuentres la razón de finalización».

La razón estaba repartida entre las **reglas de la base** (que ganan por prioridad y esconden las
demás) y tres bloques sueltos de `fila()`. Ahora hay **un solo recorrido**, en
`App\ElevenLabs\TraductorElevenLabs::razonFinalizacion(array $detalle)`, que devuelve la razón
**junto con el `error_origen`, el `error_tecnico_llamada` y `conductor_mala_senal` que le
corresponden** (0 conductor, 1 IA, 2 red, 3 sistema) y una nota para la previsualización. `fila()`
sólo copia ese resultado.

**Gana la primera condición que se cumple**, de la más específica a la más general, porque una misma
llamada trae varios datos a la vez (`failed` + `answered` + «All LLMs have failed»).

| # | Condición | Qué significa | Razón | origen | técnico |
|---|---|---|---|---|---|
| 1 | `error.error_type = call_initialization_error` | nunca sonó (SIP 484 «Address Incomplete», 1011) | 4 `TWILIO-FAILED-TO-CONNECT-CALL` | 2 | — |
| 2 | `error_type = llm_error` o el motivo dice `LLMS HAVE FAILED` | **la IA colgó**: ElevenLabs terminó la llamada | 1 `ASSISTANT-ENDED-CALL` | 1 | 1 |
| 3 | `error_type = client_disconnected` (o el motivo dice `NO USER MESSAGE`) **sin ninguna voz del conductor** | se cortó sin que el conductor llegara a hablar → fallo de **red** | 4 `TWILIO-FAILED-TO-CONNECT-CALL` | **2** | 1 |
| 3b | lo mismo, **pero con voz del conductor** en la transcripción | se cortó hablando el conductor → **mala señal** | 2 `CUSTOMER-ENDED-CALL` | **0** | — + **`conductor_mala_senal = 1`** |
| 4 | el motivo dice `MISSING REQUIRED DYNAMIC VARIABLES` | a la plantilla le faltaban variables (antes: regla de la base) | 9 (motivo configurado) | 3 | 1 |
| 5 | el motivo dice `END CALL TOOL` | colgó la IA | 1 `ASSISTANT-ENDED-CALL` | — | — |
| 6 | el motivo dice `VOICEMAIL DETECTION` | la IA detectó buzón y cerró | 1 `ASSISTANT-ENDED-CALL` | — | — |
| 7 | el motivo dice `ENDED BY REMOTE PARTY` | colgó el conductor | 2 `CUSTOMER-ENDED-CALL` | — | — |
| 8 | `call_result = no_answer` | no contestó el conductor | 3 `CUSTOMER-DID-NOT-ANSWER` | **0** | — |
| 9 | `call_result = busy` | línea ocupada | 5 `CUSTOMER-BUSY` | **0** | — |
| 10 | `call_result = failed` | no se pudo conectar (telefonía) | 4 `TWILIO-FAILED-TO-CONNECT-CALL` | **2** | — |
| 11 | `call_result = voicemail` | cayó en el buzón | 3 `CUSTOMER-DID-NOT-ANSWER` | **0** | — |
| 12 | la llamada está **vencida** (no cerró) y no hubo dato del marcado | fallo de la plataforma | 9 (motivo configurado) | 3 | 1 |
| 13 | el motivo dice `MAX DURATION` / `TIMEOUT` | se excedió la duración | 6 `EXCEEDED-MAX-DURATION` | — | — |
| 14 | el motivo dice `WORKER NOT AVAILABLE` | el proceso no estaba disponible | 9 de la lista de razones | — | — |
| 15 | la IA no generó el resumen («Summary couldn't be generated») | hubo duración y costo pero ninguna conversación | 9 si no había razón | 3 | 1 |
| 16 | nada de lo anterior | — | 0 `UNKNOWN` | — | — |

Detalles que importan:

- **La razón 4 y la 2 se eligieron por lo que hace el pipeline con ellas**: la 4 fuerza
  `error_origen = 2` (red, justo lo que se busca en el caso sin voz) y la 2 no se reescribe, así que
  el `0` (conductor) del caso con voz llega intacto a `llamadas`. La razón 9 habría forzado un `3`.
- **`SILENCE-TIMED-OUT` ya no se usa para un fallo del modelo.** El usuario lo dijo así: «si
  `SILENCE-TIMED-OUT` entonces la IA cuelga, porque ElevenLabs terminó la llamada». Ese nombre
  describe un *silencio del conductor*, y aquí no hubo silencio: hubo un modelo que falló y una
  plataforma que cerró. La razón correcta es **`ASSISTANT-ENDED-CALL` («IA cortó»)**; el fallo se
  conserva en `error_origen = 1` (error de IA) y en `error_tecnico_llamada = 1`. El pipeline **no
  reescribe** el origen de la razón 1, así que el 1 llega intacto a `llamadas`.
- El motivo de fin se compara **también con guiones y guiones bajos vueltos espacios**
  (`CALL.IN-PROGRESS.ERROR-VAPIFAULT-WORKER-NOT-AVAILABLE` = `Worker not available`), porque
  ElevenLabs escribe el mismo motivo de las dos formas.
- **Para «¿habló el conductor?» se mira la transcripción, NO `has_user_audio`.** Medido el
  2026-12-02 en los 11 `client_disconnected` del rango: los 11 traen `has_user_audio = true` y
  `transcript = []`. Ese audio es ruido o silencio, no voz entendida; con `has_user_audio` los 11
  habrían salido «mala señal» cuando en realidad no hay ni una palabra del conductor. Resultado con
  la transcripción como criterio: **los 11 son error de red** (razón 4, origen 2, técnico 1).
- Las **reglas** de la base para `razon_finalizacion` quedaron redundantes: el código las pisa
  siempre. El usuario pidió **desactivarlas** (`activo = 0`, sin borrar nada):
  `z-eleven-labs/tools/desactivar_reglas_obsoletas.php`.
- Cambio de criterio a propósito: una llamada `no_answer` con el resumen no generado ahora queda
  como **conductor no contestó** (razón 3, origen 0) y no como error de sistema, porque el dato del
  marcado es más específico. El caso que originó todo esto (llamada *contestada* sin resumen) sigue
  siendo error de sistema.

**Medición con datos reales** (`z-eleven-labs/tools/medir_clasificacion.php`):

- Rango del lote (2026-11-21 → 2026-12-01, 1273 conversaciones; `done` 688, `initiated` 566,
  `failed` 19). Las **19 `failed`** quedan: **18 error de red** (11 con técnico 1, 7 sin causa
  técnica) y **1 error de IA** (`ASSISTANT-ENDED-CALL`, la del reporte). Antes, sin la razón 4, esas
  18 caían en `UNKNOWN` con `error_origen = -1`.
- Un día completo (2026-11-30, 188 conversaciones, 102 sin cerrar): **65 red** · 19 no contestó ·
  17 ocupado · 1 red con error técnico. Ninguna en desconocido.

### 3.5 El modal de equivalencias ya dice que lo calcula el código (2026-12-02)

Pedido del usuario al ver la fila de `conductor_no_contesta` («10 car. · Se resuelve por el motivo de
fin · **regla** · Lo resuelve la pestaña Reglas»): «ahora se resuelve por código? en el modal de
equivalencias agrega que lo calcula el código».

Las reglas de esas columnas están apagadas, así que la pestaña Reglas ya no manda: el valor lo escribe
`fila()`. Sin tocar la base, `MapeoTraduccion::campos()` superpone dos listas de
`TraductorElevenLabs`:

| lista | qué hace | columnas |
|---|---|---|
| `COLUMNAS_POR_CODIGO` | se muestran como **calculado** («Lo calcula el código», sin celdas editables) | `razon_finalizacion`, `error_origen`, `error_tecnico_llamada`, `conductor_no_contesta`, `conductor_mala_senal` |
| `NOTAS_POR_CODIGO` | conservan su origen y sólo se les añade la nota al final | `buzon_de_voz` (sigue leyendo `features_usage.voicemail_detection.used`) |

Así la fila de `conductor_no_contesta` (varchar 10) pasa de «regla · Lo resuelve la pestaña Reglas» a
**«calculado · Lo calcula el código: solo si el marcado dice «no contestó»»**, y el resumen de la
pestaña cuenta esas columnas como calculadas. La fila guardada en la base no se toca: si mañana se
quisiera volver a las reglas, basta con quitar la entrada de la lista.

### 3.6 La bandera de buzón también la enciende el analizador (2026-12-02)

Pedido del usuario: «las llamadas que con el `AnalizadorTranscripcion` (`if ($this->esBuzon($textoUsuario))`)
cumplieron con esa condicional tienen que marcarse como `buzon_de_voz = 1`».

Antes sólo la encendía la regla de `termination_reason` = `voicemail_detection`, así que una llamada en
la que la IA **habló con un buzón** sin que la plataforma lo detectara quedaba con
`analisis_transcripcion = BUZON` y `buzon_de_voz = 0`: el análisis decía una cosa y la bandera otra.

Ahora `fila()` la enciende cuando la columna sale **exactamente** `BUZON` (el analizador la escribe así
y sale antes de acumular fragmentos, ver `AnalizadorTranscripcion::procesar()`), y deja una nota en la
previsualización. No cambia nada más: la razón de finalización sigue su recorrido de §3.4.

### 3.7 `razon_finalizacion` salía VACÍA en el modal «Probar» (2026-12-02)

El usuario reportó que `CONV_1401M8C2J1C8FBRAAZ1ERAFEMDTW` seguía sin la razón «IA cortó» y que
`razon_finalizacion` quedaba vacía.

**Diagnóstico.** Eran dos cosas distintas:

1. **En la prueba de equivalencias (`POST /mapeo/probar`) sí salía vacía.** Ese endpoint resolvía con
   `ResolvedorMapeo::resolver()` a secas. Al apagar las reglas que escribían la razón, el resolvedor
   devolvía `''` para `razon_finalizacion`, `error_origen`, `error_tecnico_llamada`,
   `conductor_no_contesta` y `conductor_mala_senal`: la prueba decía vacío y el lote, en cambio, las
   escribía. **Corregido**: `probarMapeo()` ahora usa `TraductorElevenLabs::filaConEstado()`, que
   resuelve igual que el lote y marca como `calculado` (con su explicación) lo que cambió el código.
   Comprobado con la llamada real: `razon_finalizacion = ASSISTANT-ENDED-CALL` (calculado),
   `error_origen = 1`, `error_tecnico_llamada = 1`.
2. **En la base sigue la fila vieja.** Esa conversación se importó el 2026-12-01 08:31 en el lote
   `202612010831542591`, con la clasificación anterior: `tmp_lotes_det.razon_finalizacion =
   TWILIO-FAILED-TO-CONNECT-CALL` y `llamadas.razon_finalizacion_id = 4`. Como ya está en `llamadas`,
   la previsualización la marca **`ya_importada`** y no vuelve a entrar: sólo cambia si él elimina el
   lote y lo reimporta. El pipeline nuevo mapea bien (`obtener_id_razon('ASSISTANT-ENDED-CALL')` → 1,
   comprobado instanciando `DBTmpLlamadas`, que es quien carga la tabla de razones en su constructor).

Herramientas para verlo sin escribir nada: `z-eleven-labs/tools/ver_probar_mapeo.php`,
`ver_previsualizacion.php` y `ver_guardado.php`.

### 3.8 La tabla de condicionales, en la vista (2026-12-02)

Pedido del usuario: «créame una tabla de `$marcado`, `$motivo` y `$tipoError`, lístala; voy a modificar
`TraductorElevenLabs`, ya que tiene múltiples condicionales que no se ven en una vista. Crea un submenú
para Eleven Labs: Llamadas y Documentación».

**1. La tabla ES el código.** `razonFinalizacion()` ya no es una cadena de `if/else`: recorre
`TraductorElevenLabs::CONDICIONES`, una constante con las **17 condiciones en orden**. Cada fila dice
cuándo se cumple (`cuando`), la razón, el `error_origen`, el `error_tecnico_llamada`, la
`conductor_mala_senal` y el aviso de la previsualización. Como la vista pinta esa misma constante, **no
puede haber diferencia entre lo que se lee y lo que se ejecuta**. El intérprete es `cumple()` y admite
`error_type`, `marcado`, `motivo_contiene`, `vencida`, `voz_conductor`, `resumen_no_generado` y
`cualquiera` (para los «o»).

**2. La tabla de los tres campos.** `TraductorElevenLabs::CAMPOS_ENTRADA` lista, para
`metadata.phone_call.call_result` (`$marcado`), `metadata.termination_reason` (`$motivo`) y
`metadata.error.error_type` (`$tipoError`), **todos los valores conocidos** y qué significa cada uno,
con los valores medidos en las llamadas reales (`no_answer` con guion bajo, «All LLMs have failed»,
«No user message received…», `agent_configuration_error`, etc.).

**3. Submenú.** El menú «Eleven Labs» pasó a desplegable con dos entradas:

| Entrada | Ruta | Qué muestra |
|---|---|---|
| **Llamadas** | `GET /eleven-labs` | el módulo de siempre: asistentes, conversaciones, previsualización, equivalencias |
| **Documentación** | `GET /eleven-labs/documentacion` | la tabla de los 3 campos, la tabla de las 17 condiciones y los `.md` de `z-eleven-labs/` convertidos a HTML |

La página de documentación lee los documentos del disco (`App\ElevenLabs\DocumentacionElevenLabs`),
los convierte con CommonMark + extensión de tablas y solo sirve archivos de esa carpeta (`basename` +
`realpath` contra la carpeta: un `?doc=../../.env` no lee nada). Las dos rutas usan el permiso
`ver eleven labs`.

Con esto, para cambiar una clasificación se edita **una fila de la tabla** y la vista lo refleja sola.

## 4. Verificación (sin escribir datos)

1. **Cruces sintéticos**: los 4 casos de la tabla × estados `initiated`/`failed`/`done`/`in-progress`,
   comprobando las 4 columnas.
2. **Llamadas reales**: para 120 `initiated` con más de 30 min (medido hoy: `failed` 77,
   `no_answer` 30, `busy` 13, vacío 0), imprimir qué quedaría en cada columna y contar cuántas caen en
   cada grupo.
3. **Nada de escrituras**: la verificación usa la API y `fila()` en memoria. No se importa ni se
   procesa ningún lote.
4. **La función de la razón, probada aparte** (`z-eleven-labs/tools/probar_razon_finalizacion.php`):
   19 casos, uno por cada rama del recorrido de §3.4 → **19/19 OK** (`razón / origen / técnico / mala señal`).
5. **Los 5 fixtures reales** (`z-eleven-labs/tools/probar_fixtures.php`): cada uno cae donde debe
   (`end_call` → IA colgó, `remote party` → conductor, `voicemail_detection` → IA, `initiated` →
   vencida/sistema, `failed` sin causa reconocida → sistema por el resumen).
6. **Una conversación real concreta** (`z-eleven-labs/tools/clasificar_conversacion.php CONV_…`):
   `CONV_1401M8C2J1C8FBRAAZ1ERAFEMDTW` (28 s, `failed`, `answered`, `llm_error` 1002, «All LLMs have
   failed») ahora sale `ASSISTANT-ENDED-CALL / origen 1 / técnico 1` — antes salía `SILENCE-TIMED-OUT`
   o `UNKNOWN`.
7. **Reglas obsoletas apagadas** (`z-eleven-labs/tools/desactivar_reglas_obsoletas.php`): el usuario
   pidió «sólo desactívalas por ahora» → **11 reglas** con `activo = 0` (ids 22, 44, 23, 26, 25, 31,
   33, 35, 19, 30, 39; la 32 ya lo estaba). No se borró ninguna fila.
8. **Bandera de buzón** (`z-eleven-labs/tools/probar_buzon.php`): 3 casos → buzón detectado por el
   analizador **y** buzón detectado por la plataforma dan `buzon_de_voz = 1`; la llamada normal de
   control queda en `0`. **3/3 OK**.
9. **Modal de equivalencias** (`node z-eleven-labs/tools/verificar_render_modal.mjs`): nuevas
   comprobaciones de que las 5 columnas por código salen como `calculado` con la nota, de que
   `buzon_de_voz` conserva su `campo` y de que `fila()` enciende la bandera con `BUZON`.
   **395 verificaciones OK** (antes 370).
10. **Modal «Probar»** (`z-eleven-labs/tools/ver_probar_mapeo.php CONV_…`): con la llamada real,
    `razon_finalizacion = ASSISTANT-ENDED-CALL` marcada como `calculado` (antes vacía), `error_origen
    = 1`, `error_tecnico_llamada = 1`.
11. **Submenú y página de documentación** (`php z-eleven-labs/tools/render_documentacion.php` +
    `node z-eleven-labs/tools/verificar_render_modal.mjs`): el menú ofrece **Llamadas** y
    **Documentación**, la página pinta las **17 condiciones** (una fila por id, comprobado id por id),
    lista los 3 campos con sus valores y renderiza los `.md` con tablas.
    **424 verificaciones OK** (antes 395).
12. **La refactorización a tabla no cambió el comportamiento**: los 19 casos de
    `probar_razon_finalizacion.php` siguen en **19/19** y los 5 fixtures caen donde caían.
13. **Prueba final con el usuario**: él elimina el lote piloto y lo reimporta (esa función es suya).

## 5. Lo que NO se hace

- No se toca la base de datos (ni `UPDATE`, ni `DELETE`, ni índices) sin pedirlo antes. Lo único
  escrito fue el `activo = 0` de las 11 reglas obsoletas, que el usuario pidió expresamente.
- No se crean migraciones de datos.
- No se elimina ningún lote: eso lo hace el usuario.
- No se "corrigen" lotes ya procesados.

## 6. Evidencia recogida hoy (para las decisiones de mañana)

- **236 llamadas `initiated` con más de 30 min** en 3 días. Muestra de 120:
  `failed` 77 (64%) · `no_answer` 30 (25%) · `busy` 13 (11%) · **vacío 0**.
- Ninguna `initiated` vino sin `call_result`: **siempre** hay un resultado de marcado.
- Lote `202611301417442389` (109 llamadas, procesado a las 14:17):
  `conductor_no_contesta = 1` en **13** (las mismas 13 con `call_result = no_answer`);
  razones: id 9 × 61, id 1 × 30, id 2 × 15, id 4 × 3; **0** con razón 3 o 5, por eso el KPI de
  «no contestadas» del reporte da 0.
- Ese lote se importó en bloques **mientras** cambiaba el código, de ahí que `tmp_lotes_det` tenga
  `''`, `'0'` y `'1'` mezclados. Un lote importado de una vez sale uniforme.

## 7. Documentos de referencia

- `z-eleven-labs/plan_modulo_eleven_labs.md` — §11.2.0c (llamadas no contestadas) y §11.2.1 (reglas
  de trabajo sobre la base de datos: **no tocar datos ya procesados, no crear migraciones sin
  permiso**).
- `z-eleven-labs/especificacion_mapeo_traduccion.md` — §4.5 (dominio de valores por columna).
