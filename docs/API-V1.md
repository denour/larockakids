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
| `POST /kids` | `kids:write` | 201 `<niño>` |
| `PATCH /kids/{id}` | `kids:write` | 200 `{success: true, ...<niño>}` |
| `PUT /kids/{kid}/contacts/{contact}` | `kids:write` | 200 `{kid_id, contact_id, relationship_type}` |

`<niño>` = `{id, full_name, age, gender, birth_date (Y-m-d), allergies: [nombre], contacts: [{name, phone, relationship}]}`.

**POST /kids** — `first_name`, `last_name` (requeridos, máx. 255), `birth_date` (fecha,
requerida), `gender` (`male`|`female`, requerido), `medical_notes` (máx. 255),
`is_active` (bool, default true), `allergies` (ids de alergias existentes),
`contacts` (`[{contact_id, relationship_type}]`). No bloquea nombres repetidos.

**PATCH /kids/{id}** — los mismos campos, todos opcionales: cambia solo lo que se manda.
`allergies` y `contacts`, si se mandan, **reemplazan** la lista completa (`[]` la vacía).

**PUT /kids/{kid}/contacts/{contact}** — `{relationship_type}`. Vincula o cambia el
parentesco; idempotente y no toca los demás contactos del niño.

Parentescos (`relationship_type`): `parent`, `family`, `friend of parent`, `guardian`, `other`.

## Contactos

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET /contacts?q=` | `kids:read` | 200 `{contacts: [<contacto>], total}` |
| `GET /contacts/{id}` | `kids:read` | 200 `{...<contacto>, kids: [{id, full_name, relationship}]}` |
| `POST /contacts` | `kids:write` | 201 `<contacto>` |
| `PATCH /contacts/{id}` | `kids:write` | 200 `<contacto>` |

`<contacto>` = `{id, first_name, last_name, full_name, phone, international_code, full_phone, email}`.

`q` busca en nombre, apellidos o teléfono. POST valida con `Contact::rules()`
(`first_name`, `last_name` máx. 255; `phone` máx. 20; `international_code` máx. 5;
`email` opcional); PATCH, las mismas reglas solo para lo que se manda. No bloquea
teléfonos repetidos.

## Asistencias

| Método y ruta | Permiso | Respuesta |
|---|---|---|
| `GET /attendance` | `attendance:read` | 200 `{attendance: [{id, kid, check_in, check_out, status, contact}], total}` |
| `POST /attendance` | `attendance:write` | 201 `<asistencia>` · 409 · 422 |
| `PATCH /attendance/{id}` | `attendance:write` | 200 `<asistencia>` · 409 · 422 |

`<asistencia>` = `{id, kid_id, contact_id, check_in, check_out (Y-m-d H:i), status, service, observations}`.

**POST /attendance** — `{kid_id, contact_id, observations?}` (observaciones máx. 65535 **bytes**
UTF-8, no caracteres: una `é` cuenta 2; más → 422 en `observations`).
- Como el panel: entrada = ahora, `service` según la hora (antes de las 13:00 → `first`),
  `status` `en_clase`. Lo demás que mande el cliente se ignora.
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
  al contacto de la asistencia, como "Registrar Salida".
- Sin `check_out` (solo `status` u `observations`): actualiza y no manda nada.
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
- Un 409 o 422 no escribe nada ni manda WhatsApp.
