# cr-mdh-portaweb-drupal

Backend Drupal headless del Portal Gobierno Nacional. Lo construye y despliega su propio pipeline
(`portalweb-<entorno>-drupal`) con `FROM` de la imagen base `base-php-drupal` de `cr-mdh-container-images`.
El frontend Next.js vive en `cr-mdh-portaweb-nextjs`, con su propio pipeline.

> **Estado actual: placeholder.** Aplicación mínima para validar el pipeline, el ALB interno y la conectividad con
> RDS for PostgreSQL y OpenSearch en dev. Se reemplaza por el código real conservando el contrato de abajo.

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
- Sin secretos en el repositorio: todo llega desde Secrets Manager.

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
```
