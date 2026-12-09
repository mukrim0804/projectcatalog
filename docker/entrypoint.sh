#!/bin/sh
set -eu

cd /var/www/html

# Ensure writable Laravel runtime directories exist (safe for non-root UID 1000)
mkdir -p \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/logs \
    bootstrap/cache

chmod -R ug+rwX storage bootstrap/cache 2>/dev/null || true

# Prepare SQLite database file if SQLite connection is explicitly configured
if [ "${DB_CONNECTION:-pgsql}" = "sqlite" ]; then
    DB_FILE="${DB_DATABASE:-/var/www/html/database/database.sqlite}"
    if [ "$DB_FILE" != ":memory:" ] && [ ! -f "$DB_FILE" ]; then
        mkdir -p "$(dirname "$DB_FILE")"
        touch "$DB_FILE"
    fi
fi

# Wait briefly for the database and run migrations when reachable
if [ "${RUN_MIGRATIONS:-true}" = "true" ]; then
    DB_READY=0
    ATTEMPTS=0
    MAX_ATTEMPTS="${DB_WAIT_ATTEMPTS:-15}"

    while [ "$ATTEMPTS" -lt "$MAX_ATTEMPTS" ]; do
        if php -r '
            $conn = getenv("DB_CONNECTION") ?: "pgsql";
            if ($conn === "sqlite") {
                exit(0);
            }
            $host = getenv("DB_HOST") ?: "127.0.0.1";
            $port = getenv("DB_PORT") ?: ($conn === "pgsql" ? "5432" : "3306");
            $db   = getenv("DB_DATABASE") ?: "laravel";
            $user = getenv("DB_USERNAME") ?: "root";
            $pass = getenv("DB_PASSWORD") ?: "";
            $driver = ($conn === "mariadb") ? "mysql" : $conn;
            $dsn = $driver === "pgsql"
                ? "pgsql:host={$host};port={$port};dbname={$db}"
                : "mysql:host={$host};port={$port};dbname={$db}";
            try {
                new PDO($dsn, $user, $pass, [PDO::ATTR_TIMEOUT => 2]);
                exit(0);
            } catch (Throwable $e) {
                exit(1);
            }
        ' 2>/dev/null; then
            DB_READY=1
            break
        fi

        ATTEMPTS=$((ATTEMPTS + 1))
        echo "[entrypoint] Waiting for database (${ATTEMPTS}/${MAX_ATTEMPTS})..."
        sleep 2
    done

    if [ "$DB_READY" -eq 1 ]; then
        echo "[entrypoint] Database reachable — running migrations..."
        php artisan migrate --force --no-interaction
    else
        echo "[entrypoint] Warning: database not reachable after ${MAX_ATTEMPTS} attempts; skipping auto-migrate." >&2
    fi
fi

exec "$@"
