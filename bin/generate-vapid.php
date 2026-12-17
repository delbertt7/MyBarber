<?php

declare(strict_types=1);

use Minishlink\WebPush\VAPID;

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$keys = VAPID::createVapidKeys();

fwrite(STDOUT, "Copy these values into protected environment configuration. Do not commit the private key.\n");
fwrite(STDOUT, 'VAPID_PUBLIC_KEY=' . $keys['publicKey'] . PHP_EOL);
fwrite(STDOUT, 'VAPID_PRIVATE_KEY=' . $keys['privateKey'] . PHP_EOL);
