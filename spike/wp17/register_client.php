<?php
// Registers the public OAuth client of a proxied instance in the throwaway Exponential on a throwaway test host,
// through the bundle's ClientRegistration step (what kernel:add --identity=oauth runs).
require __DIR__ . '/../../vendor/autoload.php';
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\Identity\OAuth\ClientRegistration;
use Exponential\MultiKernel\System\ProcessCommandRunner;
$reg = new ClientRegistration(new ProcessCommandRunner(), PHP_BINARY);
$id = ClientRegistration::clientId('test', 'shop');
$step = $reg->step((string) getenv('MKB_TARGET_ROOT'), $id, 'shop (laravel, Exponential Multi-Kernel)', ['http://127.0.0.1/oauth/callback'], $result);
$run = (new StepRunner())->run([$step]);
echo $id, ' ', $run->ok ? 'ok' : 'failed: ' . $run->error, ' ', $result, "\n";
