# Runbook: despliegue, restauración y rollback

Entornos: **staging** (rama `dev`) y **producción** (rama `main`). Ver [staging.md](staging.md) para preparar staging.

## 1. Cómo se despliega

Despliega **Jenkins** (`Jenkinsfile` en la raíz; carpeta de organización `Sistemas-Zurzam`). GitHub Actions ya no despliega: `ci.yml` solo ejecuta las pruebas.

| Entorno | Disparador | Carpeta en el servidor | Chequeo de salud |
|---|---|---|---|
| Staging (dev.agento.com.pe) | push a `dev` | `/var/www/System-Agento-dev` | `https://dev.agento.com.pe/api/me` → 401 |
| Producción (admin.agento.com.pe) | push a `main` | `/var/www/System-Agento` | `https://admin.agento.com.pe/api/me` → 401 |

Pasos del pipeline:

1. **Pruebas.** Jenkins corre la suite del backend sobre SQLite (PHP 8.3) y compila el frontend. Si algo falla, no se despliega. En GitHub, `ci.yml` corre además la suite y las migraciones sobre **MySQL** en cada push y PR (up, down de las nuevas y up otra vez); ese resultado no detiene a Jenkins: revísalo antes de integrar en `main`. La versión de MySQL del CI sale de la variable `MYSQL_VERSION` del repositorio (por defecto `8.0`): **debe ser la de producción** (`SELECT VERSION();` en el servidor).
2. **Despliegue** (solo `main` y `dev`). Por SSH comprueba que el `origin` de la carpeta sea `System_Agento.git` y ejecuta `agento-backend/deploy/scripts/deploy.sh` con `DEPLOY_SHA` = el commit que se probó (no la punta de la rama, por si llegó otro push). El script:
   1. `php artisan down --secret=…` (modo mantenimiento con bypass).
   2. **Respaldo de la base** con `backup-db.sh` (`mysqldump --single-transaction`, comprimido, verificado: no vacío, `gzip -t` y marca `Dump completed`). **Si falla, se aborta sin tocar código ni base** y se levanta el sitio.
   3. `git reset --hard <commit>`, `composer install --no-dev`.
   4. `php artisan migrate --force`.
   5. `optimize:clear` + `config:cache`, `route:cache`, `view:cache`, `event:cache`.
   6. `queue:restart`.
   7. `npm ci` + `npm run build` + recarga de Apache.
   8. `php artisan up`.
3. **Chequeo de salud:** `curl` a `/api/me` sin token hasta recibir **401** (la API responde). `/up` no sirve: lo atiende el SPA del panel. Si no llega el 401, el build queda en rojo.

### Qué pasa si algo falla

| Fase | Resultado |
|---|---|
| Mantenimiento / respaldo | No se modificó nada. Se levanta el sitio. |
| Cambio de código / composer | Se restaura el código anterior y se levanta el sitio. La base no se migró. |
| `migrate` o posterior | **El sitio queda en mantenimiento** (el esquema puede no coincidir con el código anterior). Decide una persona: ver §3 y §4. |
| Chequeo de salud | El sitio ya está arriba pero el build queda en rojo. Revisar logs; si es grave, rollback (§4). |

### Credenciales de Jenkins
*Manage Jenkins → Credentials → System → Global credentials*. Las comparte el `Jenkinsfile` de Plataforma-Agento (mismo servidor).

| ID | Tipo | Valor |
|---|---|---|
| `agento-prod-ssh` | SSH Username with private key | Usuario de despliegue y su llave privada |
| `agento-prod-host` | Secret text | IP o nombre del servidor |
| `agento-prod-port` | Secret text | Puerto SSH (normalmente `22`) |
| `agento-prod-known-hosts` | Secret text | Línea verificada de `ssh-keyscan` del servidor |

`deploy.sh` admite además `MAINTENANCE_SECRET`, `BACKUP_DIR` (default `/var/backups/agento`) y `BACKUP_RETENTION_DAYS` (default `14`); hoy Jenkins usa los valores por defecto (secreto de mantenimiento aleatorio por despliegue).

### Requisitos en el servidor
- Usuario de despliegue con `git`, `php`, `composer`, `node`/`npm`, `mysqldump`, `gzip`, `openssl` y `sudo systemctl reload apache2` sin contraseña.
- Escritura en `BACKUP_DIR` (el script lo crea con permisos 700).
- El `.env` del servidor con `DB_CONNECTION=mysql`, `DB_HOST`, `DB_PORT`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` (el script lo lee sin imprimirlo y pasa la clave por `MYSQL_PWD`).
- Recomendado: copiar los respaldos fuera del servidor (los de `BACKUP_DIR` están en el mismo disco).

## 2. Verificar un respaldo
```bash
ls -lh /var/backups/agento/                        # el más reciente: production-<db>-AAAAMMDD-HHMMSS.sql.gz
gzip -t /var/backups/agento/<archivo>.sql.gz && echo íntegro
zcat /var/backups/agento/<archivo>.sql.gz | tail -n 3   # debe terminar con "Dump completed"
```

## 3. Restaurar un respaldo (paso a paso)
Hazlo solo con el sitio en mantenimiento. **Destruye los cambios hechos en la base después del respaldo.**

1. Confirmar el modo mantenimiento: `cd /var/www/System-Agento/agento-backend && php artisan down --secret=<secreto>` (si ya está abajo, no pasa nada).
2. Detener la cola: `sudo supervisorctl stop all` (o el nombre del worker `agento-worker`).
3. **Respaldar el estado actual** (aunque esté dañado): `BACKUP_ETIQUETA=pre-restauracion bash deploy/scripts/backup-db.sh`.
4. Restaurar:
   ```bash
   cd /var/www/System-Agento/agento-backend
   DB_NAME=$(grep -E '^DB_DATABASE=' .env | cut -d= -f2-)
   DB_USER=$(grep -E '^DB_USERNAME=' .env | cut -d= -f2-)
   read -rs MYSQL_PWD && export MYSQL_PWD           # escribe la clave; no queda en el historial
   zcat /var/backups/agento/<archivo>.sql.gz | mysql --user="$DB_USER" "$DB_NAME"
   unset MYSQL_PWD
   ```
5. Poner el **código** en la versión que coincide con ese respaldo (§4).
6. `php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan event:cache`.
7. `sudo supervisorctl start all` y `php artisan queue:restart`.
8. `php artisan up`; comprobar `curl -fsS https://<dominio>/up` y un flujo real (login, listado).

## 4. Rollback del código
El log de Jenkins muestra `Código actual <sha> → nuevo <sha>`. Con ese `sha` previo:

```bash
cd /var/www/System-Agento
git fetch origin
git reset --hard <sha-previo>
cd agento-backend && composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader
php artisan optimize:clear && php artisan config:cache && php artisan route:cache && php artisan view:cache && php artisan event:cache
php artisan queue:restart
cd ../agento-frontend && npm ci && npm run build && sudo systemctl reload apache2
cd ../agento-backend && php artisan up
```

**Si el despliegue ya migró la base**, revertir solo el código puede fallar si las migraciones eran incompatibles. Opciones, de menor a mayor impacto:
1. `php artisan migrate:rollback --step=<n>` (solo si las migraciones nuevas tienen `down()` y no perdieron datos).
2. Restaurar el respaldo (§3) **y** el código previo.
3. Corregir hacia adelante (nuevo commit) y volver a desplegar.

Alternativa vía Git (sin acceso al servidor): `git revert <commit>` en `main` y volver a desplegar con aprobación; sigue el flujo normal y genera un respaldo nuevo.

## 5. Pasar la CSP de `report-only` a bloqueo (después de 1 semana)

La CSP se despliega en modo `report-only` (`CSP_MODO=report-only`): el navegador **avisa** de lo que bloquearía, pero no bloquea nada. Pasarla a bloqueo es un paso posterior, a decisión de una persona:

1. **Esperar 1 semana de uso real** en producción desde que se activó el reporte (cubre los flujos semanales: planilla, asistencia, portal de empleos, pruebas, descargas).
2. **Revisar los reportes**: en el servidor, `storage/logs/csp-AAAA-MM-DD.log` (una línea por violación, sin tokens ni consultas). Resumen rápido por directiva y recurso bloqueado:
   `grep -h "Violación de CSP" storage/logs/csp-*.log | grep -o '"violated-directive":"[^"]*","blocked-uri":"[^"]*"' | sort | uniq -c | sort -rn | head -30`
3. **Clasificar**. *No relevantes* (se ignoran): `blocked-uri` de extensiones del navegador (`chrome-extension`, `moz-extension`, `safari-extension`), `about`, `data` aislado de un solo usuario o recursos que ya no existen. *Relevantes* (hay que corregirlos antes de bloquear): cualquier violación repetida de `script-src`, `connect-src`, `img-src`, `font-src`, `frame-src` o `style-src` desde el propio sitio o desde un host que la aplicación usa de verdad.
4. **Corregir** lo relevante: añadir el host legítimo a la directiva en `config/cabeceras.php` (`CSP_POLITICA`) y en Apache (`docs/seguridad/cabeceras-y-cors.md` §3), y volver a esperar unos días si el cambio fue grande.
5. **Pasar a bloqueo** cuando no queden violaciones relevantes: `CSP_MODO=enforce` en el `.env` + `php artisan config:cache`, y en Apache cambiar `Content-Security-Policy-Report-Only` por `Content-Security-Policy` y `sudo systemctl reload apache2`.
6. **Vigilar las primeras 48 h**: si algo deja de funcionar, **reversa inmediata** con `CSP_MODO=report-only` (o `off`) y `config:cache`; no requiere despliegue de código.

Este paso es parte de la **opción B** del ADR de sesión (`docs/decisiones/ADR-sesion-tokens.md`).

## 6. Probar los scripts sin servidor
Los scripts se verificaron con `mysqldump`, `php`, `composer` y `npm` simulados (repositorio git temporal): éxito, respaldo que falla (no cambia código, levanta el sitio), `migrate` que falla (el sitio queda en mantenimiento), volcado vacío, truncado y con error. Para repetir la prueba del respaldo: poner un `mysqldump` falso en el `PATH`, un `.env` de prueba y `BACKEND_DIR`/`BACKUP_DIR` apuntando a una carpeta temporal.
