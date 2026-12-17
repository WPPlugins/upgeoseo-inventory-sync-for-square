<?php

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

require_once __DIR__ . '/src/Settings.php';
require_once __DIR__ . '/src/Config.php';
require_once __DIR__ . '/src/Backend/Signature.php';
require_once __DIR__ . '/src/Backend/Response.php';
require_once __DIR__ . '/src/Backend/Client.php';
require_once __DIR__ . '/src/Connection/ConnectionStore.php';
require_once __DIR__ . '/src/Lifecycle.php';
require_once __DIR__ . '/src/Uninstaller.php';

UPGeoSEO\Square\Uninstaller::run();
