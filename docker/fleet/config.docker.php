<?php
declare(strict_types=1);

// Ephemeral Docker development/staging configuration (mounted read-only into /var/www/html/config.php).
// Replace secrets via environment variables before any non-local deployment.

$envBool = static function (string $name, bool $default = false): bool {
    $val = getenv($name);
    if ($val === false) return $default;
    return in_array(strtolower(trim($val)), ['1', 'true', 'yes', 'on'], true);
};

return [
    'app' => [
        'name' => 'سامانه تیکتینگ و مدیریت ناوگان',
        'timezone' => 'Asia/Tehran',
        'debug' => false,
    ],
    'db' => [
        'host' => getenv('DB_HOST') ?: 'mariadb',
        'port' => (int) (getenv('DB_PORT') ?: 3306),
        'name' => getenv('DB_NAME') ?: 'persian_ticketing',
        'user' => getenv('DB_USER') ?: 'ticket',
        'pass' => getenv('DB_PASS') ?: 'change-me-in-env',
        'charset' => 'utf8mb4',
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
