# Empresas de administradores gestionadas desde Hermes

Hermes administra el rol y, para `admin`, las empresas autorizadas de cada persona en
HexBadge. HexBadge mantiene el catálogo de empresas y aplica las asignaciones del ID token
validado al iniciar sesión. `superadmin` es global, incluidas las empresas creadas después
del login. `issuer` conserva la asignación local existente.

## Contrato de catálogo

`GET https://badge.securehex.cl/api/v1/companies`

- `Authorization: Bearer <credencial de máquina dedicada>`. HexBadge guarda solo su SHA-256
  en `HERMES_COMPANIES_TOKEN_SHA256`; Hermes guarda el valor en su backend protegido.
  Esta credencial permite exclusivamente leer este catálogo y no depende de cuentas humanas.
- Las API keys ordinarias siguen necesitando `companies:read` y un dueño superadmin activo
  global (`company_id IS NULL`). Una key de un administrador de empresa no concede acceso
  global al catálogo. La integración de máquina usa su propia credencial, sin crear usuarios.
- Solo se publican empresas activas y solo sus UUID y nombres. No se publican datos SMTP,
  emails, credenciales ni los ids numéricos de la base de datos.
- Autenticación, rate limit y auditoría son los de la API v1 existente.

```json
{
  "success": true,
  "data": [
    {"id": "a352b137-3dc0-4f47-91b5-794abc816537", "name": "Empresa A"}
  ],
  "meta": {"timestamp": "2026-12-29T12:00:00-03:00", "version": "1.0"}
}
```

Un catálogo sin empresas activas responde `200` con `data: []`. Una credencial no válida
responde `401`; una API key ordinaria sin scope suficiente o dueño global responde `403`.

Hermes vincula esta integración al `client_id` de HexBadge, nunca al nombre o slug de una
aplicación. La credencial del catálogo es independiente del secreto OIDC y queda en el
backend de Hermes, fuera del navegador.

## Contrato de permisos

Para el cliente vinculado y el scope `roles`, Hermes emite en el ID token y `/userinfo`:

```json
{
  "roles": ["admin"],
  "company_ids": ["a352b137-3dc0-4f47-91b5-794abc816537"]
}
```

- `admin`: requiere de 1 a 1000 UUID no nulos de empresas activas, sin duplicados y con formato
  canónico `8-4-4-4-12` (normalizado a minúsculas). Se admiten versiones heredadas, como v1,
  además de v4: los identificadores existentes no se cambian. Hermes muestra
  el catálogo y la selección actual al editar un acceso. La primera empresa de la lista
  es la primaria de HexBadge, también utilizada por sus API keys.
- `superadmin`: acceso global; no necesita una lista y HexBadge la ignora.
- `issuer`: no se altera su comportamiento con esta integración.
- Si hay varios roles, sigue aplicándose la jerarquía existente
  `superadmin > admin > issuer`.

HexBadge usa exclusivamente los claims del ID token cuya firma, emisor, audiencia, nonce y
MFA ya validó. No acepta asignaciones del navegador ni utiliza `/userinfo` para el login.
Con la integración activada, una lista ausente, vacía, mal formada, duplicada o con una
empresa desconocida/inactiva impide el login de un `admin`. No se acepta parcialmente.

La vinculación/JIT, los cambios de perfil/rol y el reemplazo de `user_companies` y la empresa
primaria ocurren en la misma transacción. Si falla la validación, se revierte todo. Los
cambios se auditan como `user.hermes.companies_changed` con UUID anteriores y nuevos.
El rol de Hermes es autoritativo aunque cambie al último superadmin local a `admin`:
HexBadge no conserva privilegios globales para evitar quedarse sin un superadmin local.

Las empresas de administradores ya vinculados a Hermes se muestran en modo consulta dentro
de HexBadge; su endpoint de edición local rechaza cambios. Las asignaciones se aplican en
el próximo login. La revalidación de sesiones existentes es un trabajo separado.

## Activación coordinada

1. Desplegar HexBadge con `HERMES_COMPANY_ACCESS=false` (valor por defecto). El catálogo
   queda disponible; el login conserva el comportamiento previo.
2. Generar una credencial de máquina aleatoria e independiente del secreto OIDC y de las
   API keys humanas. Guardarla en un archivo protegido del servidor y configurar solo su
   SHA-256 en `HERMES_COMPANIES_TOKEN_SHA256` de HexBadge. No cambiar permisos de usuarios
   para mantener disponible el catálogo.
3. Configurar en Hermes el `client_id` exacto, la URL de catálogo y la credencial backend.
   Aplicar su migración y desplegar su selector, persistencia y claims.
   Variables del backend de Hermes: `HEXBADGE_APPLICATION_CLIENT_ID`,
   `HEXBADGE_COMPANIES_URL=https://badge.securehex.cl/api/v1/companies` y
   `HEXBADGE_COMPANIES_TOKEN`. La credencial se transfiere mediante un archivo protegido
   del servidor, no por mensajes ni registros. Su migración es
   `0014_hexbadge_company_access` (`AppAccess.company_ids`).
4. Asignar empresas a todos los accesos `admin` existentes en Hermes, incluyendo los que
   se editen desde usuarios, matriz de aplicaciones y aprobación de solicitudes.
5. Confirmar que un login de prueba recibe `company_ids` válidos. Entonces activar
   `HERMES_COMPANY_ACCESS=true` en HexBadge. No activar antes de preparar Hermes.
6. Comprobar con sesiones nuevas: admin accede a las empresas elegidas y no a otras;
   superadmin accede también a empresas nuevas; issuer mantiene su flujo anterior.

HexBadge no necesita una migración nueva: utiliza `users.hermes_sub`, `users.company_id` y
`user_companies`, ya presentes en el esquema y las migraciones existentes. Cambiar el flag
a `false` devuelve la gestión local anterior y deja de sincronizar claims de empresas.

## Verificación

Ejecutar en una base de pruebas desechable con `APP_ENV=testing`:

```bash
php tests/oidc_test.php
php tests/auth_db_test.php
php tests/auth_db_test.php company-access
php tests/companies_api_test.php
php tests/companies_api_test.php machine
php tests/mcp_test.php
```

Las pruebas de autenticación usan tokens de un Hermes simulado, firmados con una clave de
prueba, y verifican el callback real, sesiones, aislamiento de empresas, reversión y auditoría.
La prueba de catálogo recorre el router y la autenticación de API reales. La activación
contra Hermes real requiere su configuración y una comprobación de ambos extremos.
