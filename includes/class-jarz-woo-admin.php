<?php
/**
 * wp-admin order panel: the pin, the tracking link, and one-tap WhatsApp.
 *
 * All three of `_jarz_lat`, `_jarz_lng` and `_jarz_tracking_url` are protected
 * meta (leading underscore), so WordPress deliberately keeps them out of the
 * editable custom-fields box. That is the right default for machine data -- but it
 * also means that without this panel a support agent has literally no way to see
 * whether a customer dropped a pin or whether ERPNext has minted a tracking link.
 * The two most common questions on a delivery day ("do we know where they are?"
 * and "can you send them the link?") would both be unanswerable from wp-admin.
 *
 * Read-only by design. The pin belongs to the customer and the tracking link
 * belongs to ERPNext; an editable field here would create a fourth writer of data
 * whose ownership is already settled (COURIER_CONTRACTS.md section 3 names exactly
 * two authorised writers of the geo fields, and neither of them is wp-admin).
 *
 * Registered for both the legacy post-based order screen and the HPOS orders
 * screen, because a store can be on either and the meta box screen ID differs.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Admin order panel.
 */
class Jarz_Woo_Admin {

	/**
	 * Singleton.
	 *
	 * @var Jarz_Woo_Admin|null
	 */
	private static $instance = null;

	/**
	 * @return Jarz_Woo_Admin
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Wire up.
	 *
	 * @return void
	 */
	public function hooks() {
		add_action( 'add_meta_boxes', array( $this, 'add_meta_box' ), 40 );
	}

	/**
	 * Register the side panel on whichever order screen this store uses.
	 *
	 * @return void
	 */
	public function add_meta_box() {
		$screens = array( 'shop_order', 'woocommerce_page_wc-orders' );

		foreach ( $screens as $screen ) {
			add_meta_box(
				'jarz_woo_delivery_panel',
				__( 'Jarz delivery', 'jarz-woo' ),
				array( $this, 'render' ),
				$screen,
				'side',
				'default'
			);
		}
	}

	/**
	 * Render the panel.
	 *
	 * @param WP_Post|WC_Order $post_or_order Whatever the screen hands us.
	 * @return void
	 */
	public function render( $post_or_order ) {
		$order = $post_or_order instanceof WC_Order
			? $post_or_order
			: ( isset( $post_or_order->ID ) ? wc_get_order( $post_or_order->ID ) : null );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$this->render_pin( $order );
		echo '<hr style="margin:12px 0;border:0;border-top:1px solid #e2e4e7;" />';
		$this->render_tracking( $order );
	}

	/**
	 * The customer's map pin, with an external map link for the courier desk.
	 *
	 * The link goes to openstreetmap.org rather than to a Google Maps URL: no API
	 * key, no billing, and it opens in whatever the agent's default map app is on
	 * mobile.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_pin( $order ) {
		$pin = Jarz_Woo_Geo::get_order_pin( $order );

		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Customer pin', 'jarz-woo' ) . '</strong></p>';

		if ( null === $pin['lat'] || null === $pin['lng'] ) {
			echo '<p style="margin:0;color:#777;">' . esc_html__( 'No pin on this order.', 'jarz-woo' ) . '</p>';
			return;
		}

		$coords = $pin['lat'] . ', ' . $pin['lng'];
		$map    = sprintf(
			'https://www.openstreetmap.org/?mlat=%1$s&mlon=%2$s#map=17/%1$s/%2$s',
			rawurlencode( (string) $pin['lat'] ),
			rawurlencode( (string) $pin['lng'] )
		);

		echo '<p style="margin:0 0 4px;"><code>' . esc_html( $coords ) . '</code></p>';

		if ( null !== $pin['accuracy'] && $pin['accuracy'] > 0 ) {
			printf(
				'<p style="margin:0 0 6px;color:#777;font-size:12px;">%s</p>',
				esc_html(
					sprintf(
						/* translators: %s: accuracy in metres. */
						__( 'Reported accuracy: about %s m', 'jarz-woo' ),
						round( $pin['accuracy'] )
					)
				)
			);
		}

		printf(
			'<p style="margin:0;"><a href="%1$s" target="_blank" rel="noopener noreferrer">%2$s</a></p>',
			esc_url( $map ),
			esc_html__( 'Open in map', 'jarz-woo' )
		);
	}

	/**
	 * The ERPNext tracking link, plus the WhatsApp send button staff actually use.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_tracking( $order ) {
		$url = Jarz_Woo_Tracking::get_tracking_url( $order );

		echo '<p style="margin:0 0 6px;"><strong>' . esc_html__( 'Tracking link', 'jarz-woo' ) . '</strong></p>';

		if ( '' === $url ) {
			/*
			 * Spell out the two ordinary reasons, because "no link" otherwise reads
			 * as a bug and generates a ticket. Both are normal: a brand-new order
			 * has not been synced yet, and the push is behind a kill-switch on the
			 * ERPNext side (WooCommerce Settings -> enable_outbound_tracking_url).
			 */
			echo '<p style="margin:0;color:#777;">'
				. esc_html__( 'ERPNext has not sent one yet. Normal for a new order, or the tracking push is switched off in WooCommerce Settings on the ERPNext side.', 'jarz-woo' )
				. '</p>';
			return;
		}

		printf(
			'<p style="margin:0 0 8px;word-break:break-all;"><a href="%1$s" target="_blank" rel="noopener noreferrer">%1$s</a></p>',
			esc_url( $url )
		);

		$whatsapp = Jarz_Woo_WhatsApp::staff_url( $order );
		if ( '' === $whatsapp ) {
			echo '<p style="margin:0;color:#777;font-size:12px;">'
				. esc_html__( 'No usable phone number on this order, so there is no WhatsApp button.', 'jarz-woo' )
				. '</p>';
			return;
		}

		printf(
			'<p style="margin:0;"><a href="%1$s" class="button button-primary" target="_blank" rel="noopener noreferrer" style="width:100%%;text-align:center;">%2$s</a></p>',
			esc_url( $whatsapp ),
			esc_html( Jarz_Woo_I18n::t( 'track_whatsapp_send' ) )
		);
	}
}
