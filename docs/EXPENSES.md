# Dayana Expenses (etapa 3B)

Envías la foto o el PDF de un ticket por Telegram; Dayana conserva el original
en Google Drive, lee los datos con IA y registra el gasto **cuando tú lo
confirmas**.

## Flujo

```
foto/PDF ──► descarga (Telegram) ──► Drive (original) ──► lectura IA ──► confirmación ──► comprobación
 recibido     pendiente de procesamiento                   pendiente de      gasto confirmado    comprobado
                                                           confirmación      (pendiente de comprobar)
```

| Estado visible | `status` | `proof_status` |
|---|---|---|
| Comprobante recibido | `receipt_received` | — |
| Pendiente de procesamiento | `pending_processing` | — |
| Pendiente de confirmación | `pending_confirmation` | — |
| Gasto confirmado · pendiente de comprobar | `confirmed` | `pending` |
| Comprobado | `confirmed` | `verified` |
| Descartado | `discarded` | — |

Un gasto confirmado queda *pendiente de comprobar* hasta que lo marcas con
`/comprobado N` (por ejemplo, cuando ya lo entregaste a administración).

## Comandos

| Comando | Qué hace |
|---|---|
| (enviar foto o PDF) | Registra el comprobante y propone los datos |
| `/gasto 350 gasolina` | Gasto manual sin comprobante (queda confirmado) |
| `/gasto 25.5 USD taxi viaje:"Houston" fecha:2026-03-10 area:jh` | Manual con moneda, viaje, fecha y área |
| `/gasto ver 12` | Detalle de un gasto |
| `/gasto reintentar [12]` | Reintenta descarga, Drive o lectura de lo que quedó a medias |
| `/confirmar 12`, `/descartar 12`, `/comprobado 12` | Cambian el estado (también con botones) |
| `/corregir 12 total 350.50 moneda USD fecha 2026-03-14 comercio Pemex` | Corrige campos |
| `/gastos [hoy\|ayer\|semana\|mes\|AAAA-MM\|AAAA-MM-DD\|A..B]` | Consulta por periodo |
| `/gastos viaje Houston` | Gastos de un viaje |
| `/gastos pendientes` / `/gastos porcomprobar` | Por confirmar o procesar / por comprobar |
| `/viaje Nombre`, `/viaje ninguno` | Viaje activo para los próximos gastos |
| `/gastoarea jh\|termsa\|personal` | Área para los próximos gastos |

Campos de `/corregir`: total, subtotal, impuesto, moneda, fecha, hora, comercio,
concepto, categoria, folio, pago, tarjeta (solo últimos 4), viaje, area, proyecto.

Los botones en línea (✅ Confirmar, ✏️ Corregir, 🗑 Descartar, ☑️ Comprobado)
llegan como `callback_query` y se aceptan solo del usuario autorizado en chat
privado.

## Datos y reglas

- **Dinero:** columnas `DECIMAL(12,2)`; se manejan como texto o centavos enteros,
  nunca como `float`. Se conserva la moneda original (`MXN`, `USD`, `EUR`, `CAD`,
  `GBP`) y los totales **no mezclan monedas**. Si el comprobante no indica
  moneda se propone `MXN`, marcada como *supuesta* (`currency_source=assumed`).
- **Fecha:** la del comprobante, tal cual (`expense_date`, sin conversión de zona).
  Si no aparece se usa la fecha de hoy en `America/Mexico_City`, marcada como
  *supuesta*. "Hoy", "ayer" y "semana" se calculan en la zona del usuario.
- **No se inventa nada:** lo ilegible llega como `null` y se muestra
  «no identificado». Sin importe no se puede confirmar.
- **Seguridad de datos:** no se guardan números de tarjeta completos, CVV ni NIP
  (se enmascaran con validación Luhn); solo los últimos 4 dígitos. No se guarda
  el texto crudo de la IA, solo el resultado ya validado (`extraction`).
- **Archivos:** el original va a Drive con `DriveStorageService`; MySQL solo guarda
  metadatos (`drive_files`) y la referencia. Ruta:
  `Dayana Assistant / <Área> / Gastos / <Año> / <NN - Mes> / <Viaje|Sin viaje> / Comprobantes`.
  Si la fecha, el viaje o el área se corrigen, el archivo se mueve (mismo `file_id`).
- **Formatos:** JPG, PNG, WEBP y PDF se leen con IA. HEIC se guarda pero no se lee
  (se captura con `/corregir`). Máximo `ASSISTANT_DRIVE_MAX_MB`.

## Evidencia ante fallas

El comprobante se guarda **antes** de leerlo. Si falla OpenAI, se agota el
presupuesto de IA, la lectura está desactivada o el formato no se puede leer, el
gasto queda en *pendiente de procesamiento* con el motivo en `ocr_error`
(`api_error`, `budget`, `ocr_disabled`, `unsupported`, `too_large`…). Se resuelve con
`/gasto reintentar N` o capturando los datos con `/corregir`. Si Drive no está
conectado o la descarga de Telegram falla, el gasto queda en *comprobante
recibido* con la referencia del archivo de Telegram para reintentar; si Drive
falla tras crear el temporal, la subida se reintenta sola (`drive:retry-pending`).

## Duplicados

1. `update_id` (único por usuario): un mismo mensaje procesado dos veces no crea
   dos gastos ni vuelve a llamar a la IA.
2. `file_unique_id` de Telegram (único por usuario): el mismo archivo reenviado
   responde con el gasto existente. Un gasto descartado se reabre.
3. SHA-256 del contenido: los mismos bytes con otro identificador son la misma evidencia.
4. Gastos legítimos con importes iguales **no se fusionan**: solo se muestra un
   aviso cuando coinciden importe, fecha y comercio o folio.

## IA y presupuesto

La lectura usa `OpenAIService` → `AiUsageService` (reserva, tope diario/mensual).
La petición lleva la imagen (`input_image`) o el PDF (`input_file`) y fuerza la
función estructurada `record_receipt` (`strict`, campos que aceptan `null`).
El contenido del comprobante se trata como dato: se ignoran instrucciones
escritas en la imagen. Cuando OpenAI no puede contar los tokens, la estimación de
respaldo **no usa el tamaño base64**: usa una cifra fija
(`ASSISTANT_EXPENSES_IMAGE_TOKENS`, `ASSISTANT_EXPENSES_PDF_TOKENS`).

## Tablas (migración aditiva `2026_12_19_100000`)

- `expenses`: gasto, estados, montos `DECIMAL`, moneda, fecha/hora del comprobante,
  `drive_file_id`, `source_update_id`, `telegram_file_unique_id`, `receipt_sha256`,
  `extraction` (JSON saneado).
- `expense_preferences`: área y viaje activos por usuario.

## Pruebas

`composer test` (`ExpensesTest`, `ReceiptExtractionTest`): Telegram, Drive y OpenAI
simulados; sin credenciales ni red.

## Pendiente (fuera de esta etapa)

Conciliación bancaria, correos a administración, reportes PDF/Excel, dashboard web,
integración con Servicios de Golf.
