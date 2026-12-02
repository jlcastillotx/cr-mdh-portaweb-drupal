<?php
// Placeholder de Drupal: diagnóstico de conectividad para validar la infraestructura de dev.
// Solo informa si hay conexión; nunca devuelve credenciales ni valores de secretos.
// Se reemplaza por el proyecto Drupal real.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');

function tcp_ok(string $host, int $port): bool {
    if ($host === '') {
        return false;
    }
    $fp = @fsockopen($host, $port, $errno, $errstr, 3);
    if ($fp) {
        fclose($fp);
        return true;
    }
    return false;
}

// RDS for PostgreSQL con TLS obligatorio (rds.force_ssl = 1): sslmode=require.
$db = [
    'configurado' => getenv('DB_HOST') !== false && getenv('DB_HOST') !== '',
    'driver'      => getenv('DB_DRIVER') ?: 'pgsql',
];
if ($db['configurado']) {
    try {
        $pdo = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s;sslmode=require', getenv('DB_HOST'), getenv('DB_PORT') ?: '5432', getenv('DB_NAME') ?: ''),
            getenv('DB_USER') ?: '',
            getenv('DB_PASSWORD') ?: '',
            [PDO::ATTR_TIMEOUT => 3, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]
        );
        $db['conexion'] = (bool) $pdo->query('SELECT 1')->fetchColumn();
        $db['version']  = (string) $pdo->query('SHOW server_version')->fetchColumn();
        $db['tls']      = (bool) $pdo->query('SELECT ssl FROM pg_stat_ssl WHERE pid = pg_backend_pid()')->fetchColumn();
    } catch (Throwable $e) {
        $db['conexion'] = false;
    }
}

$os = (string) getenv('OPENSEARCH_ENDPOINT');
$osHost = preg_replace('#^https?://#', '', $os);

echo json_encode([
    'servicio'   => 'drupal-placeholder',
    'metodo'     => $_SERVER['REQUEST_METHOD'] ?? '',
    'puerto_alb' => $_SERVER['HTTP_X_FORWARDED_PORT'] ?? null,
    'base_datos' => $db,
    'opensearch' => ['configurado' => $osHost !== '', 'tcp_443' => tcp_ok($osHost, 443)],
    'bucket_media_configurado' => (string) getenv('MEDIA_BUCKET') !== '',
    'hora'       => gmdate('c'),
], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
