# API v1 — niños, contactos y asistencias

Base `/api/v1`, JSON. Token en `Authorization: Bearer` o `X-API-Key` (login y tokens
personales: `docs/API-V1-AUTH.md`). Sin token → 401; sin el permiso de la ruta → 403
`{"error": "Token lacks required ability: <permiso>"}`. Datos inválidos → 422 de
validación estándar de Laravel. Un id que no existe (o borrado) → 404.

Las reglas son las del panel: los mutators de `Kid`/`Contact` normalizan nombres y
limpian el teléfono al guardar, sin importar quién escriba.

## Niños

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET /kids` | `kids:read` | 200 `{kids: [<niño>], total}` (filtros `age_min`, `age_max`, `gender`) |
| `GET /kids/{id}` | `kids:read` | 200 `<niño>` |
| `POST /kids` | `kids:write` | 201 `<niño>` · 200 `<niño>` (client_id repetido) · 409 · 422 |
| `PATCH /kids/{id}` | `kids:write` | 200 `{success: true, ...<niño>}` |
| `PUT /kids/{kid}/contacts/{contact}` | `kids:write` | 200 `{kid_id, contact_id, relationship_type}` |
| `GET /allergies` | `kids:read` | 200 `{allergies: [{id, name}], total}` |

`<niño>` = `{id, first_name, last_name, full_name, age, gender, birth_date (Y-m-d), allergies: [nombre], contacts: [<contacto del niño>]}`.

`<contacto del niño>` = `{id, first_name, last_name, name, international_code, phone, relationship}`:
`id` es el id del contacto (el de `/contacts`), `name` el nombre completo, `phone` el
teléfono completo con lada (`+526641234567`) y `relationship` el parentesco.

**GET /allergies** — el catálogo, ordenado por nombre: los ids que aceptan `allergies` en
POST y PATCH /kids.

**POST /kids** — `first_name`, `last_name` (requeridos, máx. 255), `birth_date` (fecha,
requerida), `gender` (`male`|`female`, requerido), `medical_notes` (máx. 255),
`is_active` (bool, default true), `allergies` (ids de alergias existentes),
`contacts` (`[{contact_id, relationship_type}]`), `client_id` (opcional, ver abajo). No
bloquea nombres repetidos.

**PATCH /kids/{id}** — los mismos campos (menos `client_id`, que se ignora), todos
opcionales: cambia solo lo que se manda.
`allergies` y `contacts`, si se mandan, **reemplazan** la lista completa (`[]` la vacía).

**PUT /kids/{kid}/contacts/{contact}** — `{relationship_type}`. Vincula o cambia el
parentesco; idempotente y no toca los demás contactos del niño.

Parentescos (`relationship_type`): `parent`, `family`, `friend of parent`, `guardian`, `other`.

### Idempotencia con `client_id` (POST /kids y POST /contacts)

`client_id` es opcional: un UUID (con guiones) que genera el cliente al crear, p. ej. la
app de escritorio sin conexión. Si no es UUID → 422 en `client_id`.
- Si ya existe una fila con ese `client_id` → **200** con esa fila, tal como está: no se
  valida el resto del cuerpo ni se cambia nada. Reintentar un POST es seguro.
- Dos POST simultáneos con el mismo `client_id`: uno crea (201) y el otro recibe 200 con
  la misma fila (choca con el índice único y devuelve la del otro).
- Niño borrado con ese `client_id` → 409
  `{"message": "Ese client_id es de un niño que fue borrado.", "kid_id": id}`.
- Sin `client_id` (o `null`) todo sigue igual: cada POST crea una fila.
- `client_id` no se devuelve en las respuestas y PATCH no lo cambia.

## Contactos

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET /contacts?q=` | `kids:read` | 200 `{contacts: [<contacto>], total}` |
| `GET /contacts/{id}` | `kids:read` | 200 `{...<contacto>, kids: [{id, full_name, relationship}]}` |
| `POST /contacts` | `kids:write` | 201 `<contacto>` · 200 `<contacto>` (client_id repetido) · 422 |
| `PATCH /contacts/{id}` | `kids:write` | 200 `<contacto>` |

`<contacto>` = `{id, first_name, last_name, full_name, phone, international_code, full_phone, email}`.

`q` busca en nombre, apellidos o teléfono. POST valida con `Contact::rules()`
(`first_name`, `last_name` máx. 255; `phone` máx. 20; `international_code` máx. 5;
`email` opcional) más `client_id` opcional (ver "Idempotencia con `client_id`"); PATCH,
las mismas reglas solo para lo que se manda (sin `client_id`). No bloquea teléfonos
repetidos.

## Asistencias

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET /attendance` | `attendance:read` | 200 `{attendance: [<fila>], total}` (filtros `date`, `from`+`to`, `kid_id`) |
| `POST /attendance` | `attendance:write` | 201 `{...<asistencia>, notified}` · 409 · 422 |
| `PATCH /attendance/{id}` | `attendance:write` | 200 `{...<asistencia>, notified}` · 409 · 422 |
| `POST /attendance/{id}/assistance` | `attendance:write` | 200 `{...<asistencia>, contact}` · 409 · 429 |

`<asistencia>` = `{id, kid_id, contact_id, check_in, check_out (Y-m-d H:i), status, service, observations, assistance_requests}`
(`assistance_requests`: cuántas veces se le pidió asistencia al tutor en esta reunión).

`<fila>` = `{id, kid_id, kid, contact_id, contact, check_in, check_out, status, service, observations}`
(`kid` y `contact` son los nombres completos).

`notified` (bool): `true` solo si esta petición mandó (o intentó mandar) WhatsApp.

**Avisos tardíos.** Una entrada (POST) o salida (PATCH) de hace **más de 10 minutos**
(`AttendanceNotificationService::LATE_EVENT_MINUTES`) se registra igual pero **no** manda
WhatsApp (ni bienvenida, ni entrada, ni cumpleaños, ni salida) y responde
`notified: false`. Justo 10 minutos antes todavía avisa.

**POST /attendance** — `{kid_id, contact_id, observations?, check_in?}` (observaciones máx.
65535 **bytes** UTF-8, no caracteres: una `é` cuenta 2; más → 422 en `observations`).
- Como el panel: entrada = ahora, `service` según la hora (antes de las 13:00 → `first`),
  `status` `en_clase`. Lo demás que mande el cliente (`service`, `status`, `check_out`…)
  se ignora.
- `check_in` (opcional, para entradas capturadas sin conexión): mismos formatos que
  `check_out` del PATCH (hora local de la app `Y-m-d H:i[:s]` o ISO 8601 con zona, que se
  convierte a la hora de la app; relativo → 422). `null` o ausente = ahora. Tiene que ser
  ≤ ahora y del mismo día que ahora en la hora de la app (de medianoche a ahora, bordes
  incluidos); si no → 422 en `check_in`: `"La entrada no puede ser posterior a ahora."` o
  `"La entrada tiene que ser de hoy."` (formato inválido: `"El formato de check in no es
  válido."` o `"El campo check in no es una fecha válida."`). Con `check_in`, `service`
  sale de su hora, y el candado y el 409 usan esa reunión: reintentar la misma entrada da
  409 con el `attendance_id` de la primera.
- `contact_id` debe ser contacto del niño → si no, 422 en `contact_id`.
- Si el niño ya tiene asistencia en esta reunión hoy (dentro o ya salió) → 409
  `{message, attendance_id}` con el mensaje del kiosco.
- Dos POST simultáneos del mismo niño en la misma reunión: uno crea (201) y el otro recibe
  409 `{message, attendance_id}`; `attendance_id` es `null` si la otra entrada aún no se
  había guardado. Una sola fila y un solo juego de avisos.
- WhatsApp al contacto de la asistencia, igual que el panel: bienvenida si el niño y el
  contacto se registraron hoy, si no entrada; luego la felicitación de cumpleaños si toca.
  Un 409 o 422 no manda nada.

**PATCH /attendance/{id}** — `{check_out?, status?, observations?}` (observaciones máx. 65535 bytes).
- Con `check_out`: registra la salida (`status` `retirado`) y manda el mensaje de salida
  al contacto de la asistencia, como "Registrar Salida", salvo que la salida sea de hace
  más de 10 minutos (ver "Avisos tardíos").
- Sin `check_out` (solo `status` u `observations`): actualiza y no manda nada
  (`notified: false`).
- `check_out` acepta hora local de la app (America/Tijuana) sin zona, `Y-m-d H:i:s` o
  `Y-m-d H:i`, o ISO 8601 con zona (`Z` o `±HH:MM`, con o sin milisegundos, p. ej. el
  `toISOString()` de JS). Con zona se convierte a la hora de la app antes de comparar y
  guardar. Lo relativo (`tomorrow`, `now`, `10:50`) → 422 en `check_out`.
- `check_out` tiene que cumplir entrada ≤ `check_out` ≤ ahora (bordes incluidos); si no → 422
  en `check_out`.
- Si la asistencia ya tiene salida, mandar `check_out` → 409
  `{"message": "La salida ya estaba registrada.", "attendance_id": id}`, sin cambiar nada ni
  avisar. Solo `observations` sí se puede cambiar en una cerrada.
- `status`: `retirado` sin `check_out` en una abierta → 422 en `check_out` (la salida se
  registra con `check_out`); `en_clase`/`notificado` en una cerrada, o junto con
  `check_out` → 422 en `status`. Ninguna asistencia queda `retirado` sin salida.
- Un 409 o 422 no escribe nada ni manda WhatsApp (y no trae `notified`).

**POST /attendance/{id}/assistance** — sin cuerpo. El botón "Avisar" de la app: lo mismo
que "Notificar" del panel. Manda el mensaje de asistencia (plantilla `assistance` de
Mensajes al Tutor) al contacto de la asistencia y suma 1 a `assistance_requests`.
- 200 `{...<asistencia>, contact}`: `assistance_requests` ya incluye este aviso y
  `contact` es el nombre completo de a quien se avisó.
- Si el niño ya salió (la asistencia tiene `check_out`) → 409
  `{"message": "Sofía Castro ya salió; no se puede avisar."}`.
- Si no hay mensaje de asistencia activo → 409
  `{"message": "No hay mensaje de asistencia activo. Actívalo en Mensajes al Tutor."}`.
- Un aviso por asistencia cada **30 segundos** (contra el doble toque): antes de eso → 429
  `{"message": "Ya se avisó al tutor hace un momento; espera antes de volver a avisar.", "retry_after": segundos}`
  con el encabezado `Retry-After`. Es por asistencia: avisar por otro niño no espera.
- Un 404, 409 o 429 no manda WhatsApp ni cuenta; un 409 tampoco gasta la espera.
