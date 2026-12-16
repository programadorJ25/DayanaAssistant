# Memoria persistente (v0.2.0, etapa 2)

Solo MySQL + Laravel. Sin base vectorial ni servicios externos.

## Capas

1. **Ventana conversacional**: últimos `WINDOW_MESSAGES` mensajes dentro de
   `WINDOW_HOURS` horas (límites 2–40 y 1–168).
2. **Resumen persistente** (`conversation_summaries`): lo que sale de la ventana
   se resume en segundo plano (job `SummarizeConversation`, cola `default`,
   único, sin reintentos, nunca bloquea la respuesta). Un resumen que contenga
   datos sensibles se descarta.
3. **Memoria estructurada** (`memories`): recuerdos por usuario, área
   (jh/termsa/personal o general) y proyecto opcional, con categoría
   (preference, decision, fact, client, supplier, project, technical, other),
   procedencia (`source_update_id`, `source_excerpt`), fechas y versión.
   Historial de cambios en `memory_events`.
4. **Historial técnico**: la herramienta `search_technical_history` reutiliza
   visitas, notas y mediciones existentes (solo de áreas autorizadas y de las
   visitas del propio usuario). No se duplican datos.

## Seguridad y control

- `SensitiveDataGuard` rechaza contraseñas, tokens, API keys y números de
  tarjeta/cuenta, tanto en recuerdos como en resúmenes.
- La memoria se entrega al modelo como **datos, no instrucciones**.
- Aislamiento: toda consulta se filtra por usuario y áreas autorizadas
  (Laravel decide; el modelo solo propone).
- **Olvidar** borra el contenido (queda una fila vacía con estado
  `forgotten`) y limpia su historial.
- **Duplicados**: hash de contenido (índice único) + similitud Jaccard
  (`SIMILARITY`); `distinct=true` fuerza un recuerdo separado.
- **Idempotencia**: un mismo `update_id` reprocesado no crea ni cambia nada
  dos veces.
- **Tokens**: el contexto automático se limita a `CONTEXT_MAX_TOKENS`
  (estimado caracteres/3). Prioridad: recuerdos > resumen > historial técnico.
  Las herramientas de memoria solo se envían a OpenAI si el mensaje sugiere
  memoria (recuerda, qué decidimos, olvida, corrige…); un "Recuérdame…"
  sigue siendo un recordatorio.

## Comandos sin IA

- `/memoria [jh|termsa|personal] [texto]` lista o busca recuerdos.
- `/olvidar ID` olvida un recuerdo.

## Migraciones (aditivas)

`create_memories_table`, `create_memory_events_table`,
`create_conversation_summaries_table`. Solo crean tablas nuevas; no tocan las
existentes. Reversibles con `migrate:rollback --step=3` (borra solo la memoria).
No ejecutar en producción sin autorización.

## Variables

Ver `.env.example` (`ASSISTANT_MEMORY_*`). `ASSISTANT_MEMORY_ENABLED=false`
desactiva herramientas, contexto y resumen sin tocar el resto.

## Pruebas

`MemoryServiceTest`, `TextToolsTest`, `ConversationSummaryTest`,
`TechnicalHistoryTest`, `MemoryContextTest`, `AssistantMemoryTest`,
`MemoryCommandsTest`. La IA está simulada: no usan red ni credenciales.

## Olvidar también limpia las copias

Al olvidar un recuerdo: los mensajes de conversación que lo originaron se
anonimizan (`[eliminado por el usuario]`) y el resumen persistente se
descarta si pudo haberlo absorbido (se conserva el cursor, así no se vuelve a
resumir lo anterior). Límite conocido: si el dato se dijo en otros mensajes
que no originaron el recuerdo, esos mensajes no se tocan.

## Verificación en MySQL real (opcional, aislada)

`tests/Feature/MysqlMigrationsTest.php` se omite por defecto. Para correrla:
crea una base **vacía** cuyo nombre termine en `_verify` y, en tu terminal
(no en `.env`), define `MYSQL_VERIFY_DATABASE`, `MYSQL_VERIFY_USERNAME` y
`MYSQL_VERIFY_PASSWORD`. Corre las migraciones, ejercita la memoria, revierte
y deja la base vacía. Aborta si la base no está vacía.
