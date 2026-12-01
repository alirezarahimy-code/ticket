<?php
declare(strict_types=1);
require dirname(__DIR__) . '/modules/hardware-inventory/DeploymentQueue.php';
putenv('APP_ENV=testing');
$key = random_bytes(32);
putenv('HWI_DEPLOYMENT_ENCRYPTION_KEY=' . base64_encode($key));
$payload = ['username'=>'DOMAIN\\svc_inventory','password'=>'secret-value','token'=>str_repeat('T',64),'agent_uuid'=>'11111111-2222-4333-8444-555555555555'];
$encrypted = hwi_deployment_encrypt($payload);
if ($encrypted === '' || base64_decode($encrypted, true) === false) throw new RuntimeException('Deployment secret was not encrypted.');
$roundTrip = hwi_deployment_decrypt($encrypted);
if ($roundTrip !== $payload) throw new RuntimeException('Deployment secret encryption round-trip failed.');
$raw = base64_decode($encrypted, true);
$raw[strlen($raw)-1] = chr(ord($raw[strlen($raw)-1]) ^ 1);
try {
    hwi_deployment_decrypt(base64_encode($raw));
    throw new RuntimeException('Tampered deployment secret was accepted.');
} catch (RuntimeException $expected) {
    if ($expected->getMessage() === 'Tampered deployment secret was accepted.') throw $expected;
}
putenv('HWI_DEPLOYMENT_ENCRYPTION_KEY');
$keyPath = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hwi-deployment-key-' . bin2hex(random_bytes(6));
file_put_contents($keyPath, base64_encode($key));
putenv('HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE=' . $keyPath);
$fileEncrypted = hwi_deployment_encrypt($payload);
if (hwi_deployment_decrypt($fileEncrypted) !== $payload) throw new RuntimeException('ACL key-file encryption round-trip failed.');
unlink($keyPath);
putenv('HWI_DEPLOYMENT_ENCRYPTION_KEY_FILE');
putenv('APP_ENV');
echo "Hardware Inventory deployment queue encryption checks passed.\n";
