#!/bin/sh
# Upgrade test for issue #14: simulate the armhf sentinel left in
# cake_migrations by 14-digit migration versions, restart init on the same
# volume, then prove the stack serves and signup still works.
set -eu

docker compose stop web db

# Keep the migrated schema, collapse the log to the sentinel row an
# armhf device was left with.
docker compose run --rm --no-deps --entrypoint php init-web -r '
    $pdo = new PDO("sqlite:/data/budget.sqlite");
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec("DELETE FROM cake_migrations WHERE version <> (SELECT MIN(version) FROM cake_migrations)");
    $pdo->exec("UPDATE cake_migrations SET version = 2147483647");
'

# Init must repair the log (with backup) and migrate cleanly.
docker compose run --rm --no-deps init-web

docker compose run --rm --no-deps --entrypoint php init-web -r '
    $pdo = new PDO("sqlite:/data/budget.sqlite");
    $versions = $pdo->query("SELECT version FROM cake_migrations WHERE plugin IS NULL ORDER BY version")
        ->fetchAll(PDO::FETCH_COLUMN);
    $versions = array_map("strval", $versions);
    if ($versions !== ["20261101", "20261102"]) {
        fwrite(STDERR, "unexpected cake_migrations versions: " . implode(",", $versions) . PHP_EOL);
        exit(1);
    }
    $backups = glob("/data/backups/budget-before-migration-repair-*.sqlite");
    if (!$backups) {
        fwrite(STDERR, "migration repair backup missing" . PHP_EOL);
        exit(1);
    }
    echo "migration upgrade log repaired: " . implode(",", $versions) . PHP_EOL;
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
