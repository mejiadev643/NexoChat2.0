#!/usr/bin/env bash
set -euo pipefail

# Si el volumen de vendor se montó vacío (primera ejecución), reinstala.
if [ ! -f vendor/autoload.php ]; then
    echo "Dependencias de Composer ausentes; instalando..."
    composer install --no-interaction --prefer-dist --no-progress
fi

# Limpia la caché de configuración antes de arrancar: si el host dejó un
# bootstrap/cache/config.php con otra base de datos, las migraciones fallarían.
if [ "${APP_ENV:-local}" != "production" ]; then
    php artisan config:clear >/dev/null 2>&1 || true
fi

# Espera a que PostgreSQL acepte conexiones antes de arrancar el proceso.
# El contenedor de base de datos puede tardar en inicializar la primera vez.
if [ "${DB_CONNECTION:-}" = "pgsql" ]; then
    echo "Esperando a PostgreSQL en ${DB_HOST:-db}:${DB_PORT:-5432}..."
    for intento in $(seq 1 60); do
        if pg_isready -h "${DB_HOST:-db}" -p "${DB_PORT:-5432}" -U "${DB_USERNAME:-nexochat}" >/dev/null 2>&1; then
            echo "PostgreSQL disponible."
            break
        fi
        if [ "$intento" -eq 60 ]; then
            echo "No se pudo conectar a PostgreSQL tras 60 intentos." >&2
            exit 1
        fi
        sleep 1
    done
fi

# Solo el servicio api ejecuta migraciones (RUN_MIGRATIONS=1).
# Reverb y el worker esperan a que api esté sano.
if [ "${RUN_MIGRATIONS:-0}" = "1" ]; then
    echo "Ejecutando migraciones..."
    php artisan migrate --force
    php artisan storage:link || true
    # Regenera la documentación para que /api/documentation sirva la versión
    # actual incluso con el volumen de storage vacío.
    php artisan l5-swagger:generate || true
fi

exec "$@"
