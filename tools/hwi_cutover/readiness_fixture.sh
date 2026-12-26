#!/usr/bin/env bash
# Fail closed unless on the isolated GitHub Actions job explicitly calling this.
set -euo pipefail
[[ ${GITHUB_ACTIONS:-} == true && ${HWI_DISPOSABLE_READINESS:-} == 1 ]]
root=$PWD
report=$root/docs/releases/HWI-R16-transport-readiness.log
scratch=$(mktemp -d)
trap 'rm -rf "$scratch"' EXIT
exec > >(tee "$report") 2>&1
printf '%s\n' '$ Expand official fresh R25 and overlay the built R16 payload in a disposable directory'
python3 -m zipfile -e "$root/downloads/ticket-full-1.63.12-r25-fresh-install-20261206.zip" "$scratch/r25"
python3 -m zipfile -e "$root/downloads/ticket-update-1.63.13-complete-hwi-r16.zip" "$scratch/r16"
cp -a "$scratch/r16/files/." "$scratch/r25/ticket/"
cd "$scratch/r25/ticket"
printf '%s\n' '$ sudo systemctl start mysql (disposable runner only)'
sudo systemctl start mysql
printf '%s\n' '$ Provision disposable database and load resulting schema.sql (not migration replay)'
password=$(php -r 'echo bin2hex(random_bytes(24));')
export HWI_FIXTURE_DB_PASSWORD="$password"
sudo mysql --protocol=socket --execute="CREATE DATABASE hwi_readiness_fixture CHARACTER SET utf8mb4; CREATE USER 'hwi_fixture'@'127.0.0.1' IDENTIFIED BY '$password'; GRANT ALL ON hwi_readiness_fixture.* TO 'hwi_fixture'@'127.0.0.1';"
sudo mysql --protocol=socket hwi_readiness_fixture < schema.sql
cat > "$scratch/fixture-settings.php" <<'PHP'
<?php
return ['app' => ['base_url' => '', 'key' => bin2hex(random_bytes(32))],
    'database' => ['host' => '127.0.0.1', 'port' => 3306, 'name' => 'hwi_readiness_fixture',
        'user' => 'hwi_fixture', 'password' => getenv('HWI_FIXTURE_DB_PASSWORD'), 'charset' => 'utf8mb4'],
    'ldap' => ['enabled' => false]];
PHP
chmod 600 "$scratch/fixture-settings.php"
export ITSM_CONFIG_PATH="$scratch/fixture-settings.php"
printf '%s\n' '$ php tools/hardware-inventory/Test-InventoryReadiness.php (unconfigured Agent transport)'
code=0; php tools/hardware-inventory/Test-InventoryReadiness.php > "$scratch/blank.txt" 2>&1 || code=$?
cat "$scratch/blank.txt"; printf 'exit=%s\n' "$code"
printf '%s\n' '$ Seed dummy Agent settings in the disposable DB; no request to the example host'
sudo mysql --protocol=socket hwi_readiness_fixture <<'SQL'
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
