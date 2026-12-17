<?php

namespace UPGeoSEO\Square;

use UPGeoSEO\Square\Admin\OrderActions;
use UPGeoSEO\Square\Admin\SettingsPage;
use UPGeoSEO\Square\Cli\Command;
use UPGeoSEO\Square\Cli\WpCliOutput;
use UPGeoSEO\Square\Import\Import;
use UPGeoSEO\Square\Log\CallLog;
use UPGeoSEO\Square\Log\Health;
use UPGeoSEO\Square\Rest\ConnectionController;
use UPGeoSEO\Square\Rest\HealthController;
use UPGeoSEO\Square\Rest\ImportController;
use UPGeoSEO\Square\Rest\SignalController;
use UPGeoSEO\Square\Rest\SyncController;
use UPGeoSEO\Square\Sync\Scheduler;
use UPGeoSEO\Square\Sync\WebSales;

use Automattic\WooCommerce\Utilities\FeaturesUtil;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	/**
	 * @var bool
	 */
	private static $booted = false;

	public static function boot(): void {
		if ( self::$booted || ! self::woocommerce_active() ) {
			return;
		}
		self::$booted = true;
		SettingsPage::hook();
		ConnectionController::register();
		SignalController::register();
		SyncController::register();
		Scheduler::hook();
		WebSales::hook();
		CallLog::hook();
		Health::hook();
		HealthController::register();
		OrderActions::hook();
		Import::hook();
		ImportController::register();
		if ( defined( 'WP_CLI' ) && constant( 'WP_CLI' ) && class_exists( 'WP_CLI' ) ) {
			\WP_CLI::add_command( 'upgeoseo-sq', new Command( new WpCliOutput() ) );
		}
	}

	public static function woocommerce_active(): bool {
		return class_exists( 'WooCommerce', false );
	}

	public static function is_booted(): bool {
		return self::$booted;
	}

	public static function declare_compatibility(): void {
		if ( ! class_exists( FeaturesUtil::class ) ) {
			return;
		}
		FeaturesUtil::declare_compatibility( 'custom_order_tables', UPGEOSEO_SQ_FILE, true );
		FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', UPGEOSEO_SQ_FILE, true );
	}
}
