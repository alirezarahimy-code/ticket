#!/usr/bin/env bash
# Fail closed unless on the isolated GitHub Actions job explicitly calling this.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${HWI_DISPOSABLE_READINESS:-} == 1 ]]
root=$PWD
report=$root/docs/releases/HWI-R16-transport-readiness.log
scratch=$(mktemp -d)
container=
trap 'if [[ -n $container ]]; then docker rm -f "$container" >/dev/null 2>&1 || true; fi; rm -rf "$scratch"' EXIT
exec > >(tee "$report") 2>&1
printf '%s\n' '$ Expand official fresh R25 and overlay the built R16 payload in a disposable directory'
python3 -m zipfile -e "$root/downloads/ticket-full-1.63.12-r25-fresh-install-20261206.zip" "$scratch/r25"
python3 -m zipfile -e "$root/downloads/ticket-update-1.63.13-complete-hwi-r16.zip" "$scratch/r16"
cp -a "$scratch/r16/files/." "$scratch/r25/ticket/"
cd "$scratch/r25/ticket"
printf '%s\n' '$ Start a fresh MySQL 8.0 container with loopback-only port and random fixture credentials'
export MYSQL_ROOT_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
export MYSQL_PASSWORD=$(php -r 'echo bin2hex(random_bytes(24));')
export HWI_FIXTURE_DB_PASSWORD="$MYSQL_PASSWORD"
container=$(docker run -d -p 127.0.0.1::3306 -e MYSQL_ROOT_PASSWORD -e MYSQL_PASSWORD \
    -e MYSQL_USER=hwi_fixture -e MYSQL_DATABASE=hwi_readiness_fixture mysql:8.0)
mysql_fixture() {
    docker exec -i -e MYSQL_PWD="$MYSQL_PASSWORD" "$container" mysql --protocol=TCP -h 127.0.0.1 -u hwi_fixture hwi_readiness_fixture "$@"
}
ready=0
for ((attempt=0; attempt<45; attempt++)); do
    if mysql_fixture --execute='SELECT 1' >/dev/null 2>&1; then ready=1; break; fi
    sleep 2
done
if [[ $ready != 1 ]]; then echo 'Disposable MySQL failed to become ready'; exit 1; fi
export HWI_FIXTURE_DB_PORT=$(docker port "$container" 3306/tcp | sed 's/.*://')
printf '%s\n' '$ Load resulting schema.sql in the disposable database (not migration replay)'
mysql_fixture < schema.sql
cat > "$scratch/fixture-settings.php" <<'PHP'
<?php
return ['app' => ['base_url' => '', 'key' => bin2hex(random_bytes(32))],
    'database' => ['host' => '127.0.0.1', 'port' => (int) getenv('HWI_FIXTURE_DB_PORT'), 'name' => 'hwi_readiness_fixture',
        'user' => 'hwi_fixture', 'password' => getenv('HWI_FIXTURE_DB_PASSWORD'), 'charset' => 'utf8mb4'],
    'ldap' => ['enabled' => false]];
PHP
chmod 600 "$scratch/fixture-settings.php"
export ITSM_CONFIG_PATH="$scratch/fixture-settings.php"
printf '%s\n' '$ php tools/hardware-inventory/Test-InventoryReadiness.php (unconfigured Agent transport)'
code=0; php tools/hardware-inventory/Test-InventoryReadiness.php > "$scratch/blank.txt" 2>&1 || code=$?
cat "$scratch/blank.txt"; printf 'exit=%s\n' "$code"
printf '%s\n' '$ Seed dummy Agent settings in the disposable DB; no request to the example host'
mysql_fixture <<'SQL'
INSERT INTO settings (`key`,`value`) VALUES
('hwi_agent_endpoint','https://inventory.example.invalid/ticket'),
('hwi_agent_host','192.0.2.30'),
('hwi_agent_root_ca','tests/fixtures/hwi-agent-transport-test-ca.pem')
ON DUPLICATE KEY UPDATE `value`=VALUES(`value`);
SQL
printf '%s\n' '$ php tools/hardware-inventory/Test-InventoryReadiness.php (fixture Agent settings)'
code=0; php tools/hardware-inventory/Test-InventoryReadiness.php > "$scratch/configured.txt" 2>&1 || code=$?
cat "$scratch/configured.txt"; printf 'exit=%s\n' "$code"
grep -F '[WARN] نشانی API:' "$scratch/blank.txt"
grep -F '[OK]   نشانی API: https://inventory.example.invalid/ticket/api/hardware-inventory.php' "$scratch/configured.txt"
grep -F '[OK]   نام میزبان: 192.0.2.30' "$scratch/configured.txt"
grep -F '[OK]   گواهی ریشه HTTPS:' "$scratch/configured.txt"
