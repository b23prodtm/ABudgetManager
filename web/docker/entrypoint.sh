#!/bin/sh
# Shared entrypoint for the `init-web` (one-shot) and `web` services.
set -e

mkdir -p /data/backups
# A fresh balena volume is root-owned (unlike a Docker named volume, which
# inherits the image ownership). Migrations run as www-data, so hand the
# volume over BEFORE migrating; otherwise init-web cannot create the SQLite
# database, web later creates an empty file, and signup fails with
# "Cannot describe users. It has 0 columns." (issue #5).
chown -R www-data:www-data /data
# The CakePHP security salt is generated once and persisted on the data volume.
if [ -z "${SECURITY_SALT:-}" ]; then
    if [ ! -s /data/.salt ]; then
        lock_dir=/data/.salt.lock
        locked=0
        while [ ! -s /data/.salt ]; do
            if mkdir "$lock_dir" 2>/dev/null; then
                locked=1
                break
            fi
            sleep 0.1
        done
        if [ "$locked" -eq 1 ]; then
            salt_tmp=$(mktemp /data/.salt.XXXXXX)
            trap 'rm -f "${salt_tmp:-}"; rmdir "$lock_dir" 2>/dev/null || true' EXIT
            trap 'exit 1' HUP INT TERM
            if [ ! -s /data/.salt ]; then
                if ! head -c 48 /dev/urandom | od -An -tx1 | tr -d ' \n' > "$salt_tmp" \
                    || [ "$(wc -c < "$salt_tmp")" -ne 96 ]; then
                    exit 1
                fi
                chmod 600 "$salt_tmp"
                mv -f "$salt_tmp" /data/.salt
            fi
            rmdir "$lock_dir"
            trap - EXIT HUP INT TERM
        fi
    fi
    SECURITY_SALT="$(cat /data/.salt)"
    [ -n "$SECURITY_SALT" ] || exit 1
    export SECURITY_SALT
fi

# Succeeds only when the migrated schema signup needs is really present.
schema_ready() {
    php -r '
        $db = getenv("DB_PATH") ?: "/data/budget.sqlite";
        if (!is_file($db)) { exit(1); }
        try {
            $pdo = new PDO("sqlite:" . $db);
            foreach (["users", "categories", "rules", "settings"] as $table) {
                $cols = $pdo->query("PRAGMA table_info(" . $table . ")")->fetchAll(PDO::FETCH_COLUMN, 1);
                if (!$cols) { exit(1); }
                if ($table === "users" && (count(array_intersect(["email", "password"], $cols)) !== 2)) { exit(1); }
            }
        } catch (Throwable $e) { exit(1); }
    '
}

if [ "$1" = "init" ]; then
    echo "Applying database migrations..."
    su -s /bin/sh www-data -c "cd /var/www/html && php bin/cake.php migrations migrate"
    chown -R www-data:www-data /data
    schema_ready || { echo "ERROR: migrated schema not found in ${DB_PATH:-/data/budget.sqlite}" >&2; exit 1; }
    echo "Initialisation done"
    exit 0
fi

chown -R www-data:www-data /data /var/www/html/tmp /var/www/html/logs
# Never serve with a model-metadata cache captured before migrations ran
# (balena does not order services like Compose depends_on): drop it and
# wait for the migrated schema instead of failing signup at runtime.
rm -rf /var/www/html/tmp/cache/models/* /var/www/html/tmp/cache/persistent/*
attempt=0
until schema_ready; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 60 ]; then
        echo "ERROR: database schema not ready after 120s; init-web migrations missing or failed" >&2
        exit 1
    fi
    sleep 2
done
exec docker-php-entrypoint "$@"
