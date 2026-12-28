// Agento (panel + API). Jenkins reemplaza los despliegues de GitHub Actions.
//   main -> /var/www/System-Agento      (producción, admin.agento.com.pe)
//   dev  -> /var/www/System-Agento-dev  (staging, dev.agento.com.pe)
// El despliegue lo hace agento-backend/deploy/scripts/deploy.sh en el servidor: modo mantenimiento,
// respaldo verificado de la base, código, composer, migrate, cachés, cola, frontend y levantar.
// Ver docs/runbooks/despliegue.md.
pipeline {
    agent { label 'build' }

    options {
        disableConcurrentBuilds()
        timestamps()
        buildDiscarder(logRotator(numToKeepStr: '10'))
    }

    stages {
        stage('Validar agente') {
            steps {
                sh '''
                    set -Eeuo pipefail
                    export PATH=/opt/php/8.3/bin:/opt/node/22:$PATH
                    php --version && composer --version && node --version && npm --version
                    # Las pruebas usan SQLite en memoria (agento-backend/phpunit.xml).
                    php -m | grep -qi '^pdo_sqlite$' || { echo "El PHP del agente no tiene pdo_sqlite." >&2; exit 1; }
                '''
            }
        }

        stage('Backend') {
            steps {
                dir('agento-backend') {
                    sh '''
                        set -Eeuo pipefail
                        export PATH=/opt/php/8.3/bin:$PATH
                        cp .env.example .env
                        composer install -q --no-ansi --no-interaction --no-scripts --no-progress --prefer-dist
                        php artisan key:generate
                        php artisan jwt:secret --force
                        chmod -R 777 storage bootstrap/cache
                        php artisan test
                    '''
                }
            }
        }

        // El servidor vuelve a compilar el frontend DESPUÉS de migrar: si fallara allí, el sitio quedaría
        // en mantenimiento. Se compila aquí antes para no llegar a ese punto con un build roto.
        stage('Frontend') {
            steps {
                dir('agento-frontend') {
                    sh '''
                        set -Eeuo pipefail
                        export PATH=/opt/node/22:$PATH
                        npm ci --no-audit --no-fund
                        npm run build
                        test -f dist/index.html
                    '''
                }
            }
        }

        stage('Desplegar') {
            when { anyOf { branch 'main'; branch 'dev' } }
            environment {
                APP_DIR = "${env.BRANCH_NAME == 'main' ? '/var/www/System-Agento' : '/var/www/System-Agento-dev'}"
                ENTORNO = "${env.BRANCH_NAME == 'main' ? 'production' : 'staging'}"
                HEALTHCHECK_URL = "${env.BRANCH_NAME == 'main' ? 'https://admin.agento.com.pe/api/me' : 'https://dev.agento.com.pe/api/me'}"
            }
            steps {
                withCredentials([
                    sshUserPrivateKey(credentialsId: 'agento-prod-ssh', keyFileVariable: 'SSH_KEY', usernameVariable: 'SSH_USER'),
                    string(credentialsId: 'agento-prod-host', variable: 'SSH_HOST'),
                    string(credentialsId: 'agento-prod-port', variable: 'SSH_PORT'),
                    string(credentialsId: 'agento-prod-known-hosts', variable: 'KNOWN_HOSTS')
                ]) {
                    sh '''
                        set -Eeuo pipefail
                        install -m 700 -d "$HOME/.ssh"
                        KNOWN_HOSTS_FILE="$(mktemp)"
                        trap 'rm -f "$KNOWN_HOSTS_FILE"' EXIT
                        printf '%s\\n' "$KNOWN_HOSTS" > "$KNOWN_HOSTS_FILE"
                        chmod 600 "$KNOWN_HOSTS_FILE"

                        ssh -i "$SSH_KEY" -p "$SSH_PORT" \
                          -o BatchMode=yes -o StrictHostKeyChecking=yes \
                          -o UserKnownHostsFile="$KNOWN_HOSTS_FILE" \
                          "$SSH_USER@$SSH_HOST" \
                          "bash -s -- '$APP_DIR' '$BRANCH_NAME' '$ENTORNO' '$GIT_COMMIT'" <<'REMOTE'
set -Eeuo pipefail
APP_DIR="$1"; DEPLOY_BRANCH="$2"; ENTORNO="$3"; DEPLOY_SHA="$4"
cd "$APP_DIR"
# System-Agento-dev tuvo como origin a Plataforma-Agento.git: no desplegar desde otro repositorio.
origen="$(git remote get-url origin)"
case "$origen" in
  *[Ss]ystem_[Aa]gento*) ;;
  *) echo "El origin de $APP_DIR es '$origen', no System_Agento.git. Corrígelo con git remote set-url." >&2; exit 1 ;;
esac
git fetch --prune origin "$DEPLOY_BRANCH"
script="$(mktemp /tmp/agento-deploy.XXXXXX.sh)"
trap 'rm -f "$script"' EXIT
git show "$DEPLOY_SHA:agento-backend/deploy/scripts/deploy.sh" > "$script"
APP_DIR="$APP_DIR" DEPLOY_BRANCH="$DEPLOY_BRANCH" ENTORNO="$ENTORNO" DEPLOY_SHA="$DEPLOY_SHA" bash "$script"
REMOTE
                    '''
                }
                // /up lo atiende el SPA, no Laravel. /api/me sin token responde 401 en JSON solo si la API
                // está arriba (en mantenimiento da 503).
                sh '''
                    set -Eeuo pipefail
                    for intento in $(seq 1 12); do
                      codigo="$(curl -s -o /dev/null -w '%{http_code}' --max-time 20 -H 'Accept: application/json' "$HEALTHCHECK_URL" || true)"
                      if [ "$codigo" = "401" ]; then echo "API arriba ($HEALTHCHECK_URL -> 401)"; exit 0; fi
                      echo "Intento $intento: $HEALTHCHECK_URL -> $codigo"
                      sleep 5
                    done
                    echo "La API no respondió tras el despliegue" >&2
                    exit 1
                '''
            }
        }
    }

    post {
        cleanup {
            // El agente comparte disco con otros proyectos: no dejar vendor ni node_modules.
            deleteDir()
        }
    }
}
