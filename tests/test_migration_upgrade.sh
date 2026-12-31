#!/bin/sh
# Upgrade test for issue #14: simulate the armhf sentinel left in
# cake_migrations by the app's former 14-digit migration versions,
# restart init on the same volume, then prove the stack serves and
# signup still works.
#
# The log holds more rows than the two app migrations renamed by this
# PR (20261101/20261102): every row present before the simulated
# corruption must be present, unchanged, after repair + migrate.
# Capturing the full expected set keeps the assertion exact for all
# migrations instead of hard-coding a subset.
set -eu

docker compose stop web db

# Capture the complete app migration log (version + name) as migrated.
docker compose run --rm --no-deps --entrypoint php init-web -r '
    $pdo = new PDO("sqlite:/data/budget.sqlite");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $rows = $pdo->query(
        "SELECT version, migration_name FROM cake_migrations"
        . " WHERE plugin IS NULL ORDER BY version"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row["version"] = (string) $row["version"];
    }
    unset($row);
    $byVersion = array_column($rows, "migration_name", "version");
    if (($byVersion["20261101"] ?? null) !== "InitialSchema"
        || ($byVersion["20261102"] ?? null) !== "StatementScopedTransactionDedupe"
    ) {
        fwrite(STDERR, "app migrations missing before upgrade test: "
            . json_encode($rows) . PHP_EOL);
        exit(1);
    }
    foreach ($rows as $row) {
        if ((int) $row["version"] >= 2147483647) {
            fwrite(STDERR, "sentinel already present before upgrade test" . PHP_EOL);
            exit(1);
        }
    }
    file_put_contents("/data/.migration-upgrade-expected.json", json_encode($rows));
    fwrite(STDERR, "migration log before simulated corruption: "
        . json_encode($rows) . PHP_EOL);
'

# Keep the migrated schema and every other log row; collapse only the
# two renamed app migrations to the single sentinel row an armhf
# device was left with when their 14-digit versions saturated.
docker compose run --rm --no-deps --entrypoint php init-web -r '
    $pdo = new PDO("sqlite:/data/budget.sqlite");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec(
        "DELETE FROM cake_migrations WHERE plugin IS NULL"
        . " AND version IN (20261101, 20261102) AND version <> 20261101"
    );
    $pdo->exec(
        "UPDATE cake_migrations SET version = 2147483647"
        . " WHERE plugin IS NULL AND version = 20261101"
    );
    $sentinels = (int) $pdo->query(
        "SELECT COUNT(*) FROM cake_migrations"
        . " WHERE plugin IS NULL AND version = 2147483647"
    )->fetchColumn();
    if ($sentinels !== 1) {
        fwrite(STDERR, "expected exactly one sentinel row, got $sentinels" . PHP_EOL);
        exit(1);
    }
'

# Init must repair the log (with backup) and migrate cleanly.
docker compose run --rm --no-deps init-web

docker compose run --rm --no-deps --entrypoint php init-web -r '
    $pdo = new PDO("sqlite:/data/budget.sqlite");
    $rows = $pdo->query(
        "SELECT version, migration_name FROM cake_migrations"
        . " WHERE plugin IS NULL ORDER BY version"
    )->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$row) {
        $row["version"] = (string) $row["version"];
    }
    unset($row);
    $expected = json_decode((string) file_get_contents(
        "/data/.migration-upgrade-expected.json"
    ), true);
    unlink("/data/.migration-upgrade-expected.json");
    if ($rows !== $expected) {
        fwrite(STDERR, "unexpected cake_migrations rows: " . json_encode($rows)
            . " expected: " . json_encode($expected) . PHP_EOL);
        exit(1);
    }
    $backups = glob("/data/backups/budget-before-migration-repair-*.sqlite");
    if (!$backups) {
        fwrite(STDERR, "migration repair backup missing" . PHP_EOL);
        exit(1);
    }
    echo "migration upgrade log repaired: "
        . implode(",", array_column($rows, "version")) . PHP_EOL;
'

docker compose up -d web db
for i in $(seq 1 30); do
    if curl -fsS http://localhost/health >/dev/null; then
        break
    fi
    sleep 2
done
curl -fsS http://localhost/health | grep -q '"ok"'
python3 tests/functional_signup.py http://localhost
echo "migration upgrade + signup OK"
