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

# Migration versions must fit signed 32-bit PHP integers on armhf
# (App\Migration\AppMigration accepts YYYYMMDD/YYYYMMDDNN only).
# Older 14-digit timestamp versions saturated to 2147483647 there and
# corrupted the log. Repair legacy/sentinel rows from the actual
# schema before migrating, preserving data and taking a backup first.
# cakephp/migrations 5.x tracks history in cake_migrations (plugin
# column, null for the app); older installs may still use phinxlog,
# which the plugin auto-detects. Repair whichever table is present.
repair_migration_log() {
    php <<'PHP'
<?php
$db = getenv("DB_PATH") ?: "/data/budget.sqlite";
if (!is_file($db)) {
    exit(0);
}
try {
    $pdo = new PDO("sqlite:" . $db);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type = \"table\"")
        ->fetchAll(PDO::FETCH_COLUMN);
    $logTables = array_values(array_intersect(
        ["cake_migrations", "phinxlog"],
        $tables
    ));
    if (!$logTables) {
        exit(0);
    }
    $logColumns = [];
    $logPrimaryKeys = [];
    $logRows = [];
    foreach ($logTables as $logTable) {
        $tableInfo = $pdo->query("PRAGMA table_info(" . $logTable . ")")
            ->fetchAll(PDO::FETCH_ASSOC);
        $columns = array_column($tableInfo, "name");
        if (!in_array("version", $columns, true)) {
            continue;
        }
        $logColumns[$logTable] = $columns;
        // cake_migrations is WITHOUT ROWID, so rowid cannot identify a
        // row there. Remember the declared primary key (in key order)
        // and delete by it below; phinxlog gets the same treatment.
        $primaryKey = array_filter(
            $tableInfo,
            static fn (array $column): bool => (int) $column["pk"] > 0
        );
        usort(
            $primaryKey,
            static fn (array $a, array $b): int => (int) $a["pk"] <=> (int) $b["pk"]
        );
        $logPrimaryKeys[$logTable] = array_column($primaryKey, "name");
        $logRows[$logTable] = $pdo->query(
            "SELECT * FROM " . $logTable
        )->fetchAll(PDO::FETCH_ASSOC);
    }
    if (!$logColumns) {
        exit(0);
    }

    $tableColumns = static function (string $table) use ($pdo, $tables): array {
        if (!in_array($table, $tables, true)) {
            return [];
        }
        return $pdo->query("PRAGMA table_info(" . $table . ")")
            ->fetchAll(PDO::FETCH_COLUMN, 1);
    };
    $initialApplied = count(array_intersect(
        ["email", "password"],
        $tableColumns("users")
    )) === 2
        && $tableColumns("categories")
        && $tableColumns("rules")
        && $tableColumns("settings")
        && $tableColumns("transactions");

    $dedupeApplied = false;
    if (in_array("transactions", $tables, true)) {
        foreach ($pdo->query("PRAGMA index_list(transactions)")->fetchAll(PDO::FETCH_ASSOC) as $index) {
            if (empty($index["unique"])) {
                continue;
            }
            $indexColumns = $pdo->query(
                "PRAGMA index_info(" . $pdo->quote($index["name"]) . ")"
            )->fetchAll(PDO::FETCH_COLUMN, 2);
            if ($indexColumns === ["user_id", "statement_id", "dedupe_key"]) {
                $dedupeApplied = true;
                break;
            }
        }
    }

    $desired = [];
    if ($initialApplied) {
        $desired[20261101] = "InitialSchema";
    }
    if ($dedupeApplied) {
        $desired[20261102] = "StatementScopedTransactionDedupe";
    }
    $legacyVersions = ["20261101000000", "20261101224500", "2147483647"];
    $legacyRows = [];
    foreach ($logRows as $logTable => $rows) {
        foreach ($rows as $row) {
            // App migrations only: plugin rows are not ours to repair.
            if (array_key_exists("plugin", $row) && $row["plugin"] !== null) {
                continue;
            }
            $version = (string) $row["version"];
            $name = (string) ($row["migration_name"] ?? "");
            if (in_array($version, $legacyVersions, true)
                || (isset($desired[(int) $version]) && $desired[(int) $version] !== $name && $name !== "")
            ) {
                $legacyRows[$logTable][] = $row;
            }
        }
    }
    if (!$legacyRows) {
        exit(0);
    }

    $backupDir = dirname($db) . "/backups";
    if (!is_dir($backupDir) && !mkdir($backupDir, 0775, true) && !is_dir($backupDir)) {
        throw new RuntimeException("cannot create backup directory");
    }
    $backup = $backupDir . "/budget-before-migration-repair-"
        . date("YmdHis") . "-" . getmypid() . ".sqlite";
    if (!copy($db, $backup)) {
        throw new RuntimeException("cannot back up database before migration repair");
    }

    $pdo->beginTransaction();
    foreach ($legacyRows as $logTable => $rows) {
        $columns = $logColumns[$logTable];
        $identityColumns = $logPrimaryKeys[$logTable] ?? [];
        if (!$identityColumns) {
            $identityColumns = array_values(array_intersect(
                ["version", "plugin", "migration_name"],
                $columns
            ));
        }
        $conditions = array_map(
            static fn (string $column): string =>
                '"' . str_replace('"', '""', $column) . '" IS ?',
            $identityColumns
        );
        $delete = $pdo->prepare(
            "DELETE FROM " . $logTable . " WHERE " . implode(" AND ", $conditions)
        );
        foreach ($rows as $row) {
            $delete->execute(array_map(
                static fn (string $column) => $row[$column] ?? null,
                $identityColumns
            ));
        }
        $existingQuery = "SELECT version FROM " . $logTable;
        if (in_array("plugin", $columns, true)) {
            $existingQuery .= " WHERE plugin IS NULL";
        }
        $existing = $pdo->query($existingQuery)->fetchAll(PDO::FETCH_COLUMN);
        $existing = array_map("strval", $existing);
        foreach ($desired as $version => $name) {
            if (in_array((string) $version, $existing, true)) {
                continue;
            }
            $values = ["version" => $version];
            if (in_array("migration_name", $columns, true)) {
                $values["migration_name"] = $name;
            }
            if (in_array("plugin", $columns, true)) {
                $values["plugin"] = null;
            }
            $now = date("Y-m-d H:i:s");
            foreach (["start_time", "end_time"] as $column) {
                if (in_array($column, $columns, true)) {
                    $values[$column] = $now;
                }
            }
            if (in_array("breakpoint", $columns, true)) {
                $values["breakpoint"] = 0;
            }
            $names = array_keys($values);
            $sql = "INSERT INTO " . $logTable
                . " (" . implode(", ", $names) . ") VALUES ("
                . implode(", ", array_fill(0, count($names), "?")) . ")";
            $pdo->prepare($sql)->execute(array_values($values));
        }
    }
    $pdo->commit();
    echo "Repaired legacy migration log; backup: " . $backup . PHP_EOL;
} catch (Throwable $e) {
    if (isset($pdo) && $pdo->inTransaction()) {
        $pdo->rollBack();
    }
    fwrite(STDERR, "ERROR: migration log repair failed: " . $e->getMessage() . PHP_EOL);
    exit(1);
}
PHP
}

if [ "$1" = "init" ]; then
    repair_migration_log
    chown -R www-data:www-data /data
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
