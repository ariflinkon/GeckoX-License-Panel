<?php
declare(strict_types=1);

if (PHP_VERSION_ID < 80200) {
    http_response_code(500);
    exit('PHP 8.2 or newer is required (select it in Hostinger hPanel → Advanced → PHP Configuration).');
}

define('GECKOX_APP_ROOT', dirname(__DIR__));

require GECKOX_APP_ROOT . '/app/Core.php';
require GECKOX_APP_ROOT . '/app/LicenseService.php';
require GECKOX_APP_ROOT . '/app/Api.php';
require GECKOX_APP_ROOT . '/app/Auth.php';
require GECKOX_APP_ROOT . '/app/View.php';
require GECKOX_APP_ROOT . '/app/Admin.php';
require GECKOX_APP_ROOT . '/app/Backup.php';
require GECKOX_APP_ROOT . '/app/Migrator.php';
require GECKOX_APP_ROOT . '/app/Subscriptions.php';
require GECKOX_APP_ROOT . '/app/LicenseV2.php';
require GECKOX_APP_ROOT . '/app/Portal.php';
require GECKOX_APP_ROOT . '/app/AdminV2.php';
require GECKOX_APP_ROOT . '/app/Catalog.php';
require GECKOX_APP_ROOT . '/app/Store.php';
require GECKOX_APP_ROOT . '/app/TwoFactor.php';
require GECKOX_APP_ROOT . '/app/AdminTools.php';
require GECKOX_APP_ROOT . '/app/Reports.php';
require GECKOX_APP_ROOT . '/app/GDriveBroker.php';

GeckoX\Config::load(getenv('GECKOX_CONFIG') ?: GECKOX_APP_ROOT . '/config/config.php');
date_default_timezone_set('UTC');
ini_set('display_errors', '0');
ini_set('log_errors', '1');
ini_set('error_log', GECKOX_APP_ROOT . '/storage/logs/php-error.log');
