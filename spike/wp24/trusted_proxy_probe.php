<?php
// Throwaway probe (MKB R12 run): what the Exponential kernel believes about the request.
chdir((string) getenv('MKB_TARGET_ROOT'));
require getenv('MKB_TARGET_ROOT') . '/autoload.php';
eZSys::init('index.php', false);
header('Content-Type: application/json');
echo json_encode([
    'remote_addr' => $_SERVER['REMOTE_ADDR'] ?? null,
    'client_ip' => eZSys::clientIP(),
    'hostname' => eZSys::hostname(),
    'https' => eZSys::isSSLNow(),
    'server_port' => eZSys::serverPort(),
]);
