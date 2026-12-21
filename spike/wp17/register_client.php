<?php
// Registers the public OAuth client of a proxied instance in the throwaway Exponential on nas,
// through the bundle's ClientRegistration step (what kernel:add --identity=oauth runs).
require '/srv/mkb/bundle/vendor/autoload.php';
use Exponential\MultiKernel\Add\StepRunner;
use Exponential\MultiKernel\Identity\OAuth\ClientRegistration;
use Exponential\MultiKernel\System\ProcessCommandRunner;
$reg = new ClientRegistration(new ProcessCommandRunner(), '/opt/plesk/php/8.4/bin/php');
$id = ClientRegistration::clientId('nas', 'shop');
$step = $reg->step('/srv/mkb/exp6015', $id, 'shop (laravel, Exponential Multi-Kernel)', ['http://127.0.0.1/oauth/callback'], $result);
$run = (new StepRunner())->run([$step]);
echo $id, ' ', $run->ok ? 'ok' : 'failed: ' . $run->error, ' ', $result, "\n";
