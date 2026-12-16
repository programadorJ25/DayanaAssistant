# Confiabilidad v0.2.0 — incidente del 1 y 2 de diciembre

Principio: **Dayana nunca confirma una acción que no realizó.** Una solicitud
fallida no detiene las siguientes, y el usuario sabe qué pasó, qué se conservó
y qué hacer.

## Problemas confirmados

| # | Hallazgo | Causa |
|---|----------|-------|
| 1 | "Límite de operaciones por mensaje" al actualizar 6 pendientes + crear 1 | `processMessage` permite 6 rondas, una herramienta por ronda y las herramientas eran de un solo pendiente: 7 operaciones > 6 rondas, con resultados parciales sin reportar. |
| 2 | La tarea extra fue la #15 | No es un bug: era el siguiente id. |
| 3 | No existía seguimiento diario | Solo había un `follow_up_at` único, entregado una vez. |
| 4 | Seguimientos a las 08:00 y 09:00 | Cambiar de zona solo actualiza al usuario; los instantes UTC no se tocaban (09:00 Panamá = 08:00 CDMX). |
| 5 | `create_tasks` dos veces en un mensaje no creaba la segunda | El índice de ítem se reiniciaba en 0 y la clave única lo trataba como ya procesado. |
| 6 | Errores genéricos sin código ni estado real | Sin mecanismo centralizado. |
| 7 | 2 dic: sin respuestas con avisos activos | **Causa raíz distinta** (cola/worker/MySQL, ver incidente del 13 dic). No se asume la misma causa; este parche solo añade alertas y avisos al usuario cuando un mensaje se agota. |

## Soluciones

- `update_tasks` (hasta 25 IDs, mismos cambios, resultado por pendiente) y `create_tasks` con deduplicación por ítem e índice incremental. Rondas siguen en 6.
- Reporte parcial estructurado (completado / fallido / pendiente + código `DAY-*` + ref) cuando se agotan rondas, falla OpenAI o se agota el presupuesto. Se guarda como respuesta del mensaje: un reintento no re-ejecuta.
- Seguimiento diario real: columnas `follow_up_every` (`daily`) y `follow_up_time` (HH:MM local). `follow_up_at` es el próximo instante; se avanza tras entregar (compare-and-set, sin avisos atrasados en cascada) y termina al pasar `due_at`.
- Zona horaria: `changeTimezone($user,$tz,'instants'|'local_times')`. Los seguimientos diarios siempre conservan su hora local; el resto conserva el instante (por defecto) o la hora de reloj si el usuario lo indica. Queda historial.
- `ErrorCatalog` + `ErrorReporter`: códigos estables, mensaje corto al usuario, detalle sanitizado solo en logs (sin tokens, SQL, credenciales ni stacktraces por Telegram). `ProcessTelegramUpdate::failed()` avisa al usuario.
- `assistant:health`: nuevas comprobaciones `openai`, `presupuesto_ia`, `google_drive` (avisos con dedupe, cooldown, recuperación y respeto al mantenimiento; no apagan el ping al monitor externo).

## Limitaciones

- Si todo el VPS o Telegram están caídos, Dayana no puede avisar: sigue pendiente el monitor externo (`ASSISTANT_HEALTH_PING_URL`).
- Tras 10 intentos fallidos de una notificación, un seguimiento diario queda detenido hasta intervención (visible en `failed`/salud).
- Seguimiento solo `daily`; otras frecuencias quedan fuera.
- La migración nueva (`2026_12_20_100000_*`) es aditiva y debe aplicarse en dev antes de probar; **no se aplicó en el VPS**.

## Validación real (bot de prueba independiente)

1. `.env.dayanatest` con token de un bot de BotFather distinto de `dayan2501bot` (verificar con `getMe`). Respaldar la BD de desarrollo (`mysqldump`) y `php artisan migrate --env=dayanatest --pretend` antes de migrar.
2. Crear 6 pendientes "Iberostar (prueba)" y pedir: "pon fecha límite 04/12/2026 y seguimiento diario a las 09:00 a los seis, y agrega cotizar kit de válvula". Esperado: una respuesta con los 7 resultados; `/pendientes` muestra 09:00 local y recurrencia diaria.
3. "Cambia mi zona a America/Mexico_City": el seguimiento diario sigue a las 09:00 locales; los vencimientos conservan el instante salvo que se pida lo contrario.
4. Desactivar red de OpenAI (clave inválida en `.env.dayanatest`) y escribir un mensaje: respuesta con `DAY-AI-001`; luego `/ping` y `/help` responden.
5. `php artisan assistant:health` muestra `openai`, `presupuesto_ia`, `google_drive`.
