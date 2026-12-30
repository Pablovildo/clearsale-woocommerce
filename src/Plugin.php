<?php
/**
 * Arranque del plugin.
 *
 * @package CSFW
 */

namespace CSFW;

defined( 'ABSPATH' ) || exit;

final class Plugin {

	public static function boot() {
		add_filter(
			'woocommerce_integrations',
			static function ( $integrations ) {
				$integrations[] = Settings::class;
				return $integrations;
			}
		);
		add_filter(
			'plugin_action_links_' . plugin_basename( CSFW_FILE ),
			static function ( $links ) {
				$url = admin_url( 'admin.php?page=wc-settings&tab=integration&section=csfw' );
				array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Ajustes', 'clearsale-woocommerce' ) . '</a>' );
				return $links;
			}
		);

		OrderStatuses::init();
		Fingerprint::init();
		Analysis::init();
		Webhook::init();
		Gateways\Payway::init();
		Gateways\Fiserv::init();
		Gateways\Mobbex::init();
		OrderAdmin::init();

		add_action( 'csfw_daily', array( Analysis::class, 'recover' ) );
		add_action(
			'init',
			static function () {
				if ( ! wp_next_scheduled( 'csfw_daily' ) ) {
					wp_schedule_event( time() + MINUTE_IN_SECONDS, 'daily', 'csfw_daily' );
				}
			}
		);
	}
}
