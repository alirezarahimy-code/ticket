<?php
declare(strict_types=1);

// Docker / staging configuration (mounted read-only into /var/www/html/config.php).
// Structure mirrors config.sample.php; inject real secrets via environment variables.

$envBool = static function (string $name, bool $default = false): bool {
    $val = getenv($name);
    if ($val === false) return $default;
    return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
};

$dbPassword = getenv('DB_PASSWORD');
if ($dbPassword === false) {
    $dbPassword = getenv('DB_PASS');
}

return [
    'app' => [
        'name' => getenv('APP_NAME') ?: 'سامانه درخواست پشتیبانی و مدیریت ناوگان',
        'logo' => '',
        'timezone' => getenv('APP_TIMEZONE') ?: 'Asia/Tehran',
        'base_url' => getenv('APP_BASE_URL') ?: '',
        'key' => getenv('APP_KEY') ?: '',
    ],
    'database' => [
        'host' => getenv('DB_HOST') ?: 'mariadb',
        'port' => (int) (getenv('DB_PORT') ?: 3306),
        'name' => getenv('DB_NAME') ?: 'persian_ticketing',
        'user' => getenv('DB_USER') ?: 'ticket',
        'password' => $dbPassword !== false ? $dbPassword : 'change-me-in-env',
        'charset' => 'utf8mb4',
    ],
    'ldap' => [
        'enabled' => false,
        'host' => '',
        'port' => 389,
        'ssl' => false,
        'base_dn' => '',
        'bind_dn' => '',
        'bind_password' => '',
        'domain_suffix' => '',
        'user_filter' => '(&(objectCategory=person)(objectClass=user)(sAMAccountName=%s))',
        'default_role' => 'user',
        'group_map' => [
            'agent' => [],
            'manager' => [],
            'supervisor' => [],
            'admin' => [],
        ],
    ],
    'security' => [
        'session_idle_days' => 30,
        'max_upload_mb' => 8,
        'allowed_uploads' => ['pdf', 'png', 'jpg', 'jpeg', 'doc', 'docx', 'xls', 'xlsx', 'txt', 'zip'],
        'inventory_token' => getenv('INVENTORY_TOKEN') ?: '',
        'hsts' => 'off',
    ],
    'fleet_geo' => [
        'enabled' => $envBool('FLEET_GEO_ENABLED', false),
        'strict_routing' => $envBool('FLEET_GEO_STRICT_ROUTING', false),
        'base_url' => getenv('FLEET_GEO_BASE_URL') ?: 'https://geo-proxy.internal',
        'hmac_secret' => getenv('FLEET_GEO_HMAC_SECRET') ?: '',
        'connect_timeout' => 2,
        'timeout' => 12,
    ],
];
