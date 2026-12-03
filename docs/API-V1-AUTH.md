# API v1 — login de usuarios y tokens personales

Contrato para la app de escritorio (la construye Nestor por aparte). Esta entrega
cubre solo autenticación y permisos; los endpoints de cada recurso van en la siguiente.

## Lo que ya existe y NO cambia
- Tokens de app creados en el panel (`ApiToken` sin usuario): siguen funcionando igual,
  con sus `abilities`, vencimiento y `last_used_at`.
- Rutas actuales de `routes/api.php` y el servidor MCP: mismo comportamiento.

## Cambios

### 1. El token ya no se acepta en la URL
`ApiKeyAuth` acepta el token solo en `X-API-Key` o `Authorization: Bearer`.
`?api_key=` deja de funcionar (queda en logs de servidor y proxies) → 401 "No API token provided".

### 2. Tokens personales
- `api_tokens.user_id` (nullable, FK a `users`, se borra en cascada con el usuario).
- `ApiToken::user()` belongsTo.
- Un token personal se crea al hacer login; nombre = `device_name` que manda la app;
  vence a los **30 días**; abilities = `['*']`.
  (Hoy todo usuario del panel es administrador — `canAccessPanel()` devuelve true —
  así que un usuario no tiene permisos más finos que dar. Si se agregan roles, aquí se recortan.)
- Los tokens personales vencidos se borran una vez al día (`model:prune`); los de app
  nunca se borran solos.
- En una petición con token personal, `ApiKeyAuth` además autentica al usuario
  (`auth()->user()` devuelve al dueño). Si el token es personal y su usuario ya no existe → 401.

### 3. Endpoints (`/api/v1/auth`, JSON)

| Método y ruta | Auth | Límite |
|---|---|---|
| `POST /login` | no | 5 por minuto por IP+email |
| `POST /two-factor` | no | 5 por minuto por IP |
| `POST /logout` | token personal | — |
| `GET /me` | token personal | — |

**POST /login** — body: `email`, `password`, `device_name` (requerido, máx. 100).
- Datos inválidos de formato → 422 de validación estándar de Laravel.
- Credenciales incorrectas → 422 `{ "message": "Credenciales incorrectas." }`
  (mismo mensaje si el correo no existe: no revelar qué cuentas hay).
- Usuario **sin** 2FA confirmado → 201:
  `{ "token": "<plano, se muestra una sola vez>", "token_type": "Bearer", "expires_at": "<ISO8601>", "user": { "id", "name", "email" } }`
- Usuario **con** 2FA confirmado → 200, **sin token todavía**:
  `{ "two_factor": true, "method": "authenticator" | "email", "challenge": "<cadena opaca>" }`
  - El reto vive 5 minutos (en caché, guardado por su hash) y guarda user_id, device_name y método.
  - Método `email`: se envía al usuario el código por correo, igual que lo hace el panel
    (reusar el mecanismo de `vormkracht10/filament-2fa` v2.1.7, no reinventarlo).
  - Solo `two_factor_type = email` es método `email`. Sin tipo (NULL) o con cualquier otro
    (`phone` está deshabilitado y SendOTP no manda nada) → `authenticator`, sin correo.

**POST /two-factor** — body: `challenge` + (`code` | `recovery_code`).
- Correcto → 201 con la misma forma que el login sin 2FA. El reto se consume (un solo uso).
- `code` se valida según el método: authenticator (TOTP, igual que Fortify) o email (el código enviado).
- `recovery_code` válido → se consume (no se puede reutilizar), como en Fortify.
- Código incorrecto → 422 `{ "message": "Código incorrecto." }`; tras 5 intentos fallidos el reto se invalida.
- Reto inexistente, vencido o ya usado → 422 `{ "message": "El reto expiró. Vuelve a iniciar sesión." }`.

**POST /logout** → 204; revoca (borra) el token con que se hizo la petición.
Con un token de app (sin usuario) → 403.

**GET /me** → 200 `{ "user": { "id", "name", "email" }, "token": { "name", "abilities", "expires_at" } }`.
Con un token de app (sin usuario) → 403.

## Fuera de esta entrega
Endpoints de niños, contactos, alergias, asistencias, QR, mensajes, importar/exportar; roles por usuario.
