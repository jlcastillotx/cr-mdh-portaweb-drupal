# cr-mdh-portaweb-drupal

Backend Drupal headless del Portal Gobierno Nacional. Lo construye y despliega su propio pipeline
(`portalweb-<entorno>-drupal`) con `FROM` de la imagen base `base-php-drupal` de `cr-mdh-container-images`.
El frontend Next.js vive en `cr-mdh-portaweb-nextjs`, con su propio pipeline.

Drupal **11.4** (`drupal/recommended-project`) con Drush 13, JSON:API y s3fs. Dependencias fijadas en
`composer.lock` (plataforma PHP 8.3, igual que la imagen base). `vendor/`, `web/core` y los módulos contrib no se
versionan: los instala `composer install` dentro de la imagen.

| Imagen ECR | Servicio ECS | Puerto | Salud (target group) |
|---|---|---|---|
| `drupal-app` | `drupal` | 80 | `GET /health` → 200 |

## Contrato con la infraestructura (no romper)

- La raíz del repositorio es el contexto de construcción (`drupal_context = "."` en el IaC).
- El `Dockerfile` empieza con `ARG BASE_IMAGE` y `FROM ${BASE_IMAGE}`.
- El escaneo de ECR bloquea imágenes con hallazgos `CRITICAL`.
- Base de datos: RDS for PostgreSQL 18 con TLS obligatorio (driver `pgsql` de Drupal).
- Variables: `DB_DRIVER` (`pgsql`), `DB_HOST`, `DB_PORT` (5432), `DB_NAME`, `DB_USER`, `DB_PASSWORD`, `MEDIA_BUCKET`,
  `AWS_REGION`, `OPENSEARCH_ENDPOINT`, `OPENSEARCH_USER`, `OPENSEARCH_PASSWORD`, `AKAMAI_PURGE_CREDENTIALS`.
- `DRUPAL_HASH_SALT` (Secrets Manager `<prefijo>/drupal-hash-salt`), `DRUPAL_TRUSTED_HOSTS` (DNS del ALB interno) y
  `PGSSLMODE=require`.
- Sin secretos en el repositorio: todo llega desde Secrets Manager. `web/sites/default/settings.php` solo lee variables
  de entorno.

## Estructura

| Ruta | Qué es |
|---|---|
| `composer.json`, `composer.lock` | Drupal core, Drush, s3fs. Agregar módulos con `composer require drupal/<modulo>` |
| `web/sites/default/settings.php` | Base de datos, hash_salt, hosts confiables y s3fs desde variables de entorno |
| `web/modules/custom/`, `web/themes/custom/` | Código propio |
| `config/sync/` | Configuración exportada (`drush config:export`) |
| `web/health.php` + `apache/portal-health.conf` | `GET /health` sin cargar Drupal (salud del target group) |
| `scripts/instalar-drupal.sh` | Instalación inicial idempotente y enlace de acceso de un solo uso |
| `scripts/contenido-inicial.php` | Contenido de ejemplo de la portada (Inicio, trámites, noticias, menús). `drush php:script scripts/contenido-inicial.php` |
| `scripts/crear-admin.sh <usuario> <correo>` | Usuario con rol administrator y enlace de acceso de un solo uso |
| `scripts/configurar-editorial.php` | Flujo Borrador → En revisión → Publicado, rol y cuenta de servicio `portal.editor` (contraseña `DRUPAL_WRITE_TOKEN`), portada de Drupal → `/user/login` |
| `web/modules/custom/portal_editorial` | API de escritura para el portal de editores (`/api/editorial/...`, autenticación básica de la cuenta de servicio) |

## Instalación inicial en un entorno (una sola vez)

Se ejecuta como tarea única de ECS con la definición de tarea del servicio `drupal` (mismas variables y secretos):
crea la extensión `pg_trgm`, instala el perfil `standard`, aplica las recipes de Página y Artículo (Drupal 11.4 ya no
las crea con el perfil), habilita `jsonapi`, `jsonapi_menu_items` y `s3fs`, y muestra en el log un
**enlace de acceso de un solo uso** (vence en 24 h). La contraseña del administrador se genera y no se muestra:
después de entrar con el enlace, cambiarla en *Mi cuenta → Editar*. Si Drupal ya está instalado, solo emite un
enlace nuevo (sirve para recuperar el acceso).

```bash
aws ecs run-task --cluster portalweb-dev-cluster --task-definition portalweb-dev-drupal --launch-type FARGATE \
  --network-configuration "awsvpcConfiguration={subnets=[<subred-privada>],securityGroups=[<sg-drupal>],assignPublicIp=DISABLED}" \
  --overrides '{"containerOverrides":[{"name":"drupal","command":["/var/www/html/scripts/instalar-drupal.sh"]}]}'
# El enlace aparece en CloudWatch Logs: /ecs/portalweb-dev/drupal
```

Abrir el enlace desde la instancia de pruebas (puerto **8081** del ALB interno: el 8080 solo admite GET).

## Pendientes conocidos

- **Cron**: `automated_cron` está desactivado (corría dentro de las peticiones y colgaba el sitio al consultar
  drupal.org sin salida a Internet). Falta programar `drush cron` (tarea de ECS con EventBridge Scheduler).
- **Archivos**: s3fs guarda public:// y private:// en el bucket de media (`s3fs-public/`, `s3fs-private/`). Las URL
  públicas usan `MEDIA_PUBLIC_DOMAIN` (CloudFront www en dev). Desde la instancia de pruebas esas imágenes no cargan
  mientras el firewall de Networking bloquee `*.cloudfront.net`; para los visitantes sí.
- Idioma español: requiere descargar traducciones de localize.drupal.org (salida a Internet por el firewall de
  Networking) o incluirlas en la imagen.

## Origen del código

El repositorio de trabajo es CodeCommit (cuenta externa); `origin` apunta allí. Un mirror
(`cr-mdh-codecommit-github-mirror`) replica en GitHub, rama a rama, `Development`, `Staging` y `Main`, y todas las
etiquetas. Los pipelines de AWS leen de GitHub. No hacer push directo a GitHub: el mirror lo sobrescribe.

## Disparo del pipeline

Cada push a la rama configurada (`Development` en dev, `Staging` en qa; prod por etiqueta `v*`) inicia `portalweb-<entorno>-drupal`: construye `drupal-app` y
despliega el servicio `drupal`. No toca Next.js.

## Probar en local

```bash
# Requiere la imagen base construida en local (ver cr-mdh-container-images)
docker build --build-arg BASE_IMAGE=base-php-drupal:local -t drupal-app:local .
docker run --rm -p 8080:80 drupal-app:local                            # curl localhost:8080/health
# Instalación contra un PostgreSQL local: pasar DB_*, DRUPAL_HASH_SALT, DRUPAL_TRUSTED_HOSTS y PGSSLMODE=disable
# y ejecutar /var/www/html/scripts/instalar-drupal.sh
```
