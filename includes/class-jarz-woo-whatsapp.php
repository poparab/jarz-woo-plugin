<?php
/**
 * WhatsApp share / deeplink helper for the tracking link.
 *
 * WHY THIS IS A FIRST-CLASS FEATURE AND NOT A NICE-TO-HAVE
 * -------------------------------------------------------
 * In Egypt, WhatsApp is where order communication actually happens. Transactional
 * email is frequently ignored, filtered or read days later; SMS costs money per
 * message and gets truncated. A WhatsApp deeplink carrying the tracking URL is how
 * the link genuinely reaches the customer -- either the customer shares it with
 * whoever will receive the order at the door, or a support agent sends it to the
 * customer from wp-admin in one tap.
 *
 * Two shapes come out of here, both from the same builder:
 *
 *   - `wa.me/<phone>?text=…`  a *send to this number* deeplink. Used by staff in
 *     wp-admin, where the number is the customer's.
 *   - `wa.me/?text=…`         a *share* deeplink with no recipient. Used on the
 *     customer's own screens, where WhatsApp asks them to pick a chat.
 *
 * Everything is filterable, because the message wording is a business decision
 * that will change more often than this code does.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

/**
 * WhatsApp deeplinks.
 */
class Jarz_Woo_WhatsApp {

	/**
	 * Normalise an Egyptian (or any) phone number for `wa.me`.
	 *
	 * `wa.me` needs digits only, in full international form, with no `+`, spaces,
	 * dashes or brackets -- and it silently fails on anything else, which is the
	 * worst possible failure mode for a support tool.
	 *
	 * The Egyptian local form `01xxxxxxxxx` is the number nearly every customer
	 * record holds, and it is not dialable internationally, so it is promoted to
	 * `201xxxxxxxxx`. `00` prefixes are stripped to nothing (international access
	 * code), which is the second-most-common shape in this data.
	 *
	 * @param string $phone Raw phone number.
	 * @return string Digits only, or '' when it cannot be trusted.
	 */
	public static function normalize_phone( $phone ) {
		$digits = preg_replace( '/\D+/', '', (string) $phone );
		if ( '' === $digits ) {
			return '';
		}

		/**
		 * Default country calling code, no plus.
		 *
		 * @param string $code Calling code.
		 */
		$country_code = (string) apply_filters( 'jarz_woo_whatsapp_country_code', '20' );

		// 00 20 100 ... -> 20 100 ...
		if ( 0 === strpos( $digits, '00' ) ) {
			$digits = substr( $digits, 2 );
		}

		// Local Egyptian mobile: 01xxxxxxxxx (11 digits) -> 201xxxxxxxxx.
		if ( '20' === $country_code && 0 === strpos( $digits, '0' ) ) {
			$digits = $country_code . substr( $digits, 1 );
		} elseif ( 0 === strpos( $digits, '0' ) ) {
			$digits = $country_code . ltrim( $digits, '0' );
		}

		// Anything shorter than this is a landline fragment or a typo, not a
		// WhatsApp account. Better no button than a button that opens an empty chat.
		if ( strlen( $digits ) < 10 || strlen( $digits ) > 15 ) {
			return '';
		}

		return $digits;
	}

	/**
	 * The message body carrying the tracking URL.
	 *
	 * @param WC_Order $order Order.
	 * @param string   $url   Tracking URL.
	 * @return string
	 */
	public static function message( $order, $url ) {
		$first_name = $order->get_shipping_first_name();
		if ( '' === $first_name ) {
			$first_name = $order->get_billing_first_name();
		}

		$message = sprintf(
			Jarz_Woo_I18n::t( 'whatsapp_message' ),
			$first_name,
			$order->get_order_number(),
			$url
		);

		// A stray double space from an empty first name reads as sloppy.
		$message = trim( preg_replace( '/\s{2,}/u', ' ', $message ) );

		/**
		 * The WhatsApp message body.
		 *
		 * @param string   $message Message.
		 * @param WC_Order $order   Order.
		 * @param string   $url     Tracking URL.
		 */
		return (string) apply_filters( 'jarz_woo_whatsapp_message', $message, $order, $url );
	}

	/**
	 * Build the deeplink.
	 *
	 * @param int|WC_Order $order   Order or order ID.
	 * @param string       $phone   Recipient. Empty means "let WhatsApp ask".
	 * @param string       $message Override body.
	 * @return string Empty when the order has no tracking URL yet.
	 */
	public static function url( $order, $phone = '', $message = '' ) {
		if ( is_numeric( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $order );
		}
		if ( ! $order instanceof WC_Order ) {
			return '';
		}

		$tracking_url = Jarz_Woo_Tracking::get_tracking_url( $order );
		if ( '' === $tracking_url ) {
			// No link, no message. A WhatsApp draft reading "follow your order
			// here:" with nothing after the colon is worse than silence.
			return '';
		}

		$body = '' !== $message ? $message : self::message( $order, $tracking_url );

		$digits = self::normalize_phone( $phone );
		$base   = $digits ? 'https://wa.me/' . $digits : 'https://wa.me/';

		/*
		 * Built by hand rather than with add_query_arg(): that helper runs its own
		 * encoding pass over an already-encoded value, so the Arabic text and any
		 * newline arrive in WhatsApp as literal "%2520" garbage.
		 */
		$url = $base . '?text=' . rawurlencode( $body );

		/**
		 * Final say over the WhatsApp deeplink.
		 *
		 * @param string   $url   Deeplink.
		 * @param WC_Order $order Order.
		 * @param string   $body  Message body.
		 */
		return (string) apply_filters( 'jarz_woo_whatsapp_url', $url, $order, $body );
	}

	/**
	 * The "send tracking link on WhatsApp" deeplink for staff, aimed at the
	 * customer's own number.
	 *
	 * @param int|WC_Order $order Order or order ID.
	 * @return string
	 */
	public static function staff_url( $order ) {
		if ( is_numeric( $order ) && function_exists( 'wc_get_order' ) ) {
			$order = wc_get_order( (int) $order );
		}
		if ( ! $order instanceof WC_Order ) {
			return '';
		}

		$phone = $order->get_shipping_phone();
		if ( '' === $phone ) {
			$phone = $order->get_billing_phone();
		}

		return self::url( $order, $phone );
	}

	/**
	 * Customer-facing share button ("pick a chat").
	 *
	 * @param int|WC_Order $order Order or order ID.
	 * @return string
	 */
	public static function share_button_html( $order ) {
		$url = self::url( $order );
		if ( '' === $url ) {
			return '';
		}

		/**
		 * Whether to show the customer-facing WhatsApp share button.
		 *
		 * @param bool $show Show it.
		 */
		if ( ! apply_filters( 'jarz_woo_show_whatsapp_share', true ) ) {
			return '';
		}

		return sprintf(
			'<a href="%1$s" class="jarz-whatsapp-button" target="_blank" rel="noopener noreferrer nofollow">%2$s</a>',
			esc_url( $url ),
			esc_html( Jarz_Woo_I18n::t( 'track_share' ) )
		);
	}
}
