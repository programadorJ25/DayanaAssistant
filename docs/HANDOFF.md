# Handoff del proyecto

**Rama de trabajo:** `feature/dayana-v0.2.0` (no se hace merge a `main` sin
autorización de Juan).

## Estado de v0.2.0

| Etapa | Alcance | Estado |
|---|---|---|
| 1 | Estabilización: wait-for-db, Supervisor, vigilante, salud, documentación, pruebas | implementada y probada (PHPUnit local); observaciones de la revisión atendidas en un segundo commit; pendiente de revisión final |
| 2 | Memoria persistente | no iniciada |
| 3 | Lenguaje natural | no iniciada |

## Etapa 2: memoria persistente

Implementada en la rama `feature/dayana-v0.2.0` (commits independientes). Ver [`docs/MEMORY.md`](MEMORY.md). Pendiente de revisión; sin desplegar ni mergear.

## Etapa 3A: Google Drive

Capa de almacenamiento implementada (ver [`docs/GOOGLE_DRIVE.md`](GOOGLE_DRIVE.md)). Pendiente: redirect HTTPS en el VPS, migrar, y las verificaciones de despliegue de las etapas 1 y 2 (MySQL real, monitor externo, respaldos).

## Etapa 3B: gastos (Dayana Expenses)

Comprobantes por Telegram → Drive → lectura con IA → confirmación del usuario
(ver [`docs/EXPENSES.md`](EXPENSES.md)). Implementada en la rama, pendiente de revisión.
Fuera de alcance por ahora: conciliación bancaria, correos a administración,
reportes PDF/Excel, dashboard web, integración con Servicios de Golf.

## Decisiones vigentes

- Laravel 12, MySQL, Telegram, OpenAI y la arquitectura existente se conservan.
- Tiempos de cola sin cambios: timeout 600 s, `retry_after` 660 s,
  `stopwaitsecs` 700 s.
- Migraciones solo aditivas y no destructivas.
- Sin reprocesar jobs antiguos ni desplegar a producción sin autorización.
  No se asume que los jobs pendientes del incidente sigan existiendo.
- `assistant:health` corre por cron (no por el scheduler) y guarda su estado
  en archivos, para seguir funcionando con MySQL caído.
- Monitor externo y política de respaldos: pendientes (ver `docs/DEPLOYMENT.md`
  sección 10).

## Reglas operativas

- Procesos detenidos a propósito (STOPPED) o en mantenimiento no se reactivan.
- Pruebas automatizadas sin credenciales reales (`Http::fake`).
