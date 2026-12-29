# Changelog

## [1.9.2] - 2026-12-29
### Correcciones
- honor Hermes demotions for the last superadmin (f2139f2)

## [1.9.1] - 2026-12-29
### Correcciones
- accept legacy company UUIDs from Hermes (cb40337)

## [1.9.0] - 2026-12-29
### Nuevas funcionalidades
- manage administrator company access through Hermes (701abc6)

## [1.8.1] - 2026-11-25
### Correcciones
- fall back to PNG/JPEG when GD lacks WebP support (7dea124)

## [1.8.0] - 2026-11-25
### Nuevas funcionalidades
- let global keys choose the company in create_template (6e27ff0)

## [1.7.0] - 2026-11-25
### Nuevas funcionalidades
- add create_template and archive_template tools (c9a2f5c)

## [1.6.0] - 2026-11-25
### Nuevas funcionalidades
- add remote MCP endpoint over API v1 (8cf1aae)
### Correcciones
- extract ApiOperations; send issuance email, isolate earners by company, survive bulk failures (45850c8)
### Otros
- pasar los secretos de producción al deploy llamado desde el release (afb05b3)

## [1.5.0] - 2026-11-12
### Nuevas funcionalidades
- inicio de sesión del panel admin con Hermes (OIDC) (a696fbe)
- logo propio de HexBadge como favicon y en el login (f579d44)
### Otros
- despliegue automático a la VPS al publicar una versión (4f40e88)

## [1.4.0] - 2026-07-28
### Nuevas funcionalidades
- PNG gemelo para el correo y las vistas previas de redes (4b82cf4)

## [1.3.0] - 2026-07-28
### Nuevas funcionalidades
- relieve, materia, placa de fondo y fusión de capas (cfacd70)
- cinta movible, ornamento ajustable y más opciones de imagen (3965089)
- acabados metálicos reales, degradado orientable y tramas (bc3696c)
- textos arrastrables y arreglo del embebido de SVG (da0f15f)
- editor de insignias en pantalla propia (88a10ae)
- motor SVG con ornamentos, texto en arco y capas de imagen (66e3e3f)
- diseñar la imagen de la acreditación dentro de la app (6ba037c)
- optimizar imágenes desde el panel, sin consola (d12c514)
### Correcciones
- el saneador de SVG destruía los diseños al guardarlos (e312e72)
- la cinta plegada dibujaba los dobleces hacia arriba (4bb3b99)
- el logo del emisor se veía demasiado chico (0d2aa30)
### Rendimiento
- las imágenes se guardaban en su tamaño original (de8c497)
### Refactor
- un solo diseñador, en su pantalla (f5013fb)

## [1.2.0] - 2026-07-28
### Nuevas funcionalidades
- la credencial se presenta como pieza catalogada (afbbcf9)
- la pantalla de decisión explica qué implica aceptar (5b4d762)
- jerarquía profesional en el perfil y la vitrina de credenciales (97bd742)
- el veredicto encabeza la página pública (107637e)
- revisar el lote antes de emitirlo (42b4455)
### Correcciones
- las tarjetas de credencial se solapaban entre sí (bfc6dcd)
- /buscar devolvía un fragmento sin layout (6f2fc12)
- páginas de error, analytics honesto y consistencia de idioma (fc69136)
- navegación, landmarks y propósito de los campos (a355ba9)
- restaurar las confirmaciones de acciones destructivas (d225d77)
### Otros
- estilos de las piezas nuevas y limpieza del shell muerto (96fdf39)

## [1.1.1] - 2026-07-27
### Correcciones
- regenerar el PDF cuando el earner cambia su nombre (b008c2a)
### Otros
- versión de la app desde archivo VERSION (fuente única en runtime) (c89c555)

## [1.1.0] - 2026-07-10
### Nuevas funcionalidades
- exigir contraseña + 2FA de la cuenta origen al fusionar (785560c)
- avisos a ambos correos, deshacer y soft-merge visible (0769c0e)
- fusión de wallets con verificación por email (6f63996)
- base multi-correo del receptor (8e22b3f)
- auto-guardado de fotos + truncado de nombre largo (3797110)
- botón de eliminar foto de perfil/portada (borrado inmediato) (8597fd4)
- botones de subida de foto estilizados (dropzone) (4b13d30)
- rediseño del perfil del earner en tarjetas (54ba72b)
- botón "Acerca de" con la marca SecureHex en ambos portales (1d39f3a)
- handler global de errores + cache-busting de assets (6df7f02)
- previsualización instantánea de foto de perfil y portada (486bd40)
- convertir imágenes subidas a WebP (048df59)
- más opciones de compartir en la página de verificación (4bca9a8)
- diploma templates, multi-company y formatos de fecha configurables (dbe9526)
- add earner profiles and password reset (534f605)
### Correcciones
- control de acceso por empresa en jobs de emisión masiva (ad438fe)
- sanitizador SVG por DOM y neutralización de CSV injection (38fd94d)
### Documentación
- update bulk flow and profile screenshots (68dfe91)
### Otros
- versionado automático en push a main (5eaa293)
