# Runbook: preparar el entorno de staging

Esto **no se puede crear desde el código**: lo prepara el administrador del servidor. Hoy staging es **dev.agento.com.pe**, en `/var/www/System-Agento-dev` del mismo servidor que producción, y lo despliega Jenkins con cada push a `dev` (ver [despliegue.md](despliegue.md)).

## 1. Servidor o vhost
- Un servidor distinto de producción, o un vhost separado en el mismo servidor (preferible lo primero: aísla carga y datos).
- Mismo stack que producción: PHP 8.3, Composer, Node, MySQL, Apache (ver `agento-frontend/apache.conf` como base) y Supervisor para el worker de cola (`agento-backend/deploy/supervisor/agento-worker.conf`, con otro nombre de programa).
- Dominio propio, p. ej. `staging.agento.com.pe`, con HTTPS (certbot).
- Clonar el repositorio en `/var/www/System-Agento-dev` (la carpeta que usa el `Jenkinsfile`) y hacer `git checkout dev`. El `origin` debe ser `System_Agento.git`: Jenkins no despliega si apunta a otro repositorio.
- Usuario de despliegue con permisos descritos en [despliegue.md](despliegue.md#requisitos-en-el-servidor).

## 2. Base de datos separada
- Esquema y usuario **propios** de staging (nunca la base de producción).
- Si se cargan datos de producción para pruebas: **anonimizarlos** (candidatos, colaboradores, nóminas) antes de importarlos. Son datos personales (Ley 29733).

## 3. `.env` de staging (en el servidor; no se versiona)
Copiar `agento-backend/.env.example` y definir como mínimo:

| Clave | Valor para staging |
|---|---|
| `APP_ENV` | `staging` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://staging.<dominio>` |
| `APP_KEY`, `JWT_SECRET` | **distintos** de producción (`php artisan key:generate`, `php artisan jwt:secret`) |
| `DB_*` | credenciales de la base de staging |
| `MAIL_MAILER` | `log` (o un buzón de pruebas): **nunca** enviar correo real a candidatos desde staging. Nota: con `log` el OTP del portal no se envía fuera de `local`; usa un mailer de pruebas (p. ej. Mailpit/Resend en sandbox) si necesitas probar el flujo de candidato |
| `QUEUE_CONNECTION` | `database` + worker activo |
| `RECLUTAMIENTO_URL_PORTAL` | URL del portal de staging |
| `RECLUTAMIENTO_RETENCION_ELIMINAR` | `false` |

El frontend compila con `VITE_API_URL` (ver `agento-frontend/.env.example`).

## 4. Jenkins
1. El `Jenkinsfile` despliega `dev` en `/var/www/System-Agento-dev` con las mismas credenciales que producción (`agento-prod-*`, ver [despliegue.md](despliegue.md#credenciales-de-jenkins)).
2. (Recomendado) proteger las ramas `main` y `dev` en GitHub: PR obligatorio y checks `laravel-tests` y `laravel-tests-mysql` requeridos.

## 5. Flujo de trabajo propuesto
`feature/*` → PR a `dev` (corre `ci.yml`) → merge → Jenkins despliega staging → validar → PR de `dev` a `main` → merge → Jenkins despliega producción.

## 6. Comprobación inicial
1. Merge a `dev` de un cambio trivial.
2. En Jenkins, el build de la rama `dev` debe terminar en verde, incluido el chequeo de salud.
3. `curl -s -o /dev/null -w '%{http_code}' -H 'Accept: application/json' https://dev.agento.com.pe/api/me` responde 401.
4. En el servidor: `ls -l /var/backups/agento/` muestra un respaldo `staging-<db>-…sql.gz`.
