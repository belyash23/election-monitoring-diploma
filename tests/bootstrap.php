<?php

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

if (method_exists(Dotenv::class, 'bootEnv')) {
    (new Dotenv())->bootEnv(dirname(__DIR__).'/.env');
}

// Override all three PHP environment sources, including inherited Docker variables.
$_SERVER['VK_ACCESS_TOKEN'] = $_ENV['VK_ACCESS_TOKEN'] = '';
putenv('VK_ACCESS_TOKEN=');
$_SERVER['TELEGRAM_BOT_TOKEN'] = $_ENV['TELEGRAM_BOT_TOKEN'] = '';
putenv('TELEGRAM_BOT_TOKEN=');
$_SERVER['TELEGRAM_DEMO'] = $_ENV['TELEGRAM_DEMO'] = '0';
putenv('TELEGRAM_DEMO=0');

if ($_SERVER['APP_DEBUG'] ?? false) {
    umask(0000);
}
