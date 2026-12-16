# Dayana Assistant

Asistente personal y profesional por Telegram para organizar pendientes,
recordatorios y la bitácora de servicios en campo (JH, TERMSA y personal).

- **Stack:** Laravel 12, PHP 8.3, MySQL, Telegram Bot API, OpenAI.
- **Interfaz:** bot privado de Telegram (un único usuario autorizado).
- **Versión:** ver `config/assistant.php` (`ASSISTANT_VERSION`).

## Capacidades actuales

- Pendientes con prioridad, vencimiento, recordatorio y seguimiento, por
  espacio de trabajo (`jh`, `termsa`, `personal`) y proyecto.
- Bitácora de visitas de campo: notas, mediciones, cierre y reporte.
- Lenguaje natural con herramientas estructuradas (OpenAI).
- Control de presupuesto de IA (diario y mensual) con reserva por llamada.
- Resúmenes de mañana y tarde, recordatorios y seguimientos.
- Comandos que funcionan sin IA: `/start /help /ping /hoy /pendientes
  /nuevo /detalle /completar /prioridad /urgentes /espacios /proyectos
  /visita /activa /nota /visitas /bitacora /cerrarvisita /consumo`.

## Arquitectura

```
Telegram -> (polling: telegram:listen | webhook: /api/telegram/webhook)
         -> telegram_updates (idempotente) -> cola `telegram` (database)
         -> ProcessTelegramUpdate -> TelegramMessageHandler
         -> comandos directos | AssistantService -> OpenAI -> servicios
         -> TelegramService -> Telegram
Cron -> schedule:run -> assistant:notify, WorkerHeartbeat
Cron -> assistant:health (independiente de MySQL; ver docs/DEPLOYMENT.md)
```

## Puesta en marcha local

```bash
composer install
cp .env.example .env
php artisan key:generate
# Completa DB_*, TELEGRAM_* y OPENAI_* en .env
php artisan migrate
TELEGRAM_ALLOWED_USER_ID=<tu id> php artisan db:seed --class=AssistantSeeder
php artisan telegram:listen      # en una terminal
php artisan queue:work database --queue=telegram,default   # en otra
```

## Pruebas

```bash
composer test                    # PHPUnit (SQLite en memoria, sin credenciales)
sh tests/Shell/watchdog_test.sh  # prueba del vigilante de Supervisor
```

Las pruebas no llaman a Telegram ni a OpenAI: usan `Http::fake`.

## Operación

Despliegue, Supervisor, arranque ordenado con MySQL, vigilante, salud,
mantenimiento y recuperación: ver [`docs/DEPLOYMENT.md`](docs/DEPLOYMENT.md).
Google Drive: [`docs/GOOGLE_DRIVE.md`](docs/GOOGLE_DRIVE.md).
Memoria persistente: [`docs/MEMORY.md`](docs/MEMORY.md).
Gastos y comprobantes: [`docs/EXPENSES.md`](docs/EXPENSES.md).
Estado y decisiones del proyecto: [`docs/HANDOFF.md`](docs/HANDOFF.md).
