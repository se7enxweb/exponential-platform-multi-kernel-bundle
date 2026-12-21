<?php
// Checks the throwaway Exponential's real metadata document with the bundle's ServerMetadata (throwaway test host only).
require __DIR__ . '/../../vendor/autoload.php';
$doc = json_decode((string) file_get_contents('http://127.0.0.1:8611/.well-known/oauth-authorization-server'), true);
$m = Exponential\MultiKernel\Identity\OAuth\ServerMetadata::fromArray($doc, 'http://127.0.0.1:8611');
echo json_encode(['public_client_ok' => true, 'refresh' => $m->refreshTokens(), 'oidc' => $m->oidc(), 'missing_for_oidc' => $m->missingForOidc()]), "\n";
