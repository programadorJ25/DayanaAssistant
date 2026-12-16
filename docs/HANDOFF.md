# Handoff del proyecto

**Rama de trabajo:** `feature/dayana-v0.2.0` (no se hace merge a `main` sin
autorización de Juan).

## Estado de v0.2.0

| Etapa | Alcance | Estado |
|---|---|---|
| 1 | Estabilización: wait-for-db, Supervisor, vigilante, salud, documentación, pruebas | implementada; pendiente de revisión y de validar pruebas PHPUnit en un entorno con dependencias |
| 2 | Memoria persistente | no iniciada |
| 3 | Lenguaje natural | no iniciada |

## Decisiones vigentes

- Laravel 12, MySQL, Telegram, OpenAI y la arquitectura existente se conservan.
- Tiempos de cola sin cambios: timeout 600 s, `retry_after` 660 s,
  `stopwaitsecs` 700 s.
- Migraciones solo aditivas y no destructivas.
- Sin reprocesar jobs antiguos ni desplegar a producción sin autorización.

## Reglas operativas

- Procesos detenidos a propósito (STOPPED) o en mantenimiento no se reactivan.
- Pruebas automatizadas sin credenciales reales (`Http::fake`).
