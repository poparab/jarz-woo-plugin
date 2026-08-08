<?php
/**
 * E3 (WordPress half) -- display the ERPNext tracking link.
 *
 * WHAT THIS DOES AND, MORE IMPORTANTLY, WHAT IT DOES NOT
 * -----------------------------------------------------
 * ERPNext mints an opaque token per invoice, serves the public tracking page, and
 * pushes two order meta keys here on its ordinary outbound order sync:
 *
 *   _jarz_tracking_url    the full customer-shareable URL
 *   _jarz_tracking_token  the token on its own
 *
 * WordPress **stores and renders a URL**. It does not poll ERPNext, does not hold
 * courier positions, does not cache state and has no scheduled task. Every live
 * update happens in the customer's browser against the ERPNext page. That is the
 * whole reason this file is short: there is no Woo <-> ERPNext live channel to
 * build, so there is none to debug at 2am either.
 *
 * The token is stored alongside the URL so the link can be rebuilt locally if the
 * public host ever changes, without re-syncing every historical order --
 * `jarz_woo_tracking_url_from_token` is that seam.
 *
 * WHERE THE LINK APPEARS
 * ----------------------
 *   - My Account -> Orders: a "Track" action button on the row.
 *   - The order-detail page, under the order table.
 *   - The thank-you page, right after checkout.
 *   - Every WooCommerce order email, via `woocommerce_email_order_details`.
 *   - A WhatsApp deeplink (see class-jarz-woo-whatsapp.php), which is how these
 *     messages actually reach customers in Egypt.
 *
 * In all of them the rule is the same: render only when `_jarz_tracking_url` is
 * actually present. An empty tracking button is worse than none -- it generates
 * the support call it was meant to prevent.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Tracking link display.
 */
class Jarz_Woo_Tracking {

	/**
	 * Singleton.
	 *
	 * @var Jarz_Woo_Tracking|null
	 */
	private static $instance = null;

	/**
	 * @return Jarz_Woo_Tracking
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
		// My Account -> Orders list.
		add_filter( 'woocommerce_my_account_my_orders_actions', array( $this, 'add_orders_list_action' ), 10, 2 );

		// Order detail page.
		add_action( 'woocommerce_order_details_after_order_table', array( $this, 'render_on_order_page' ), 10 );

		// Thank-you page. Priority 5 puts it above the order summary, which is
		// where a customer who just paid is actually looking.
		add_action( 'woocommerce_thankyou', array( $this, 'render_on_thankyou' ), 5 );

		/*
		 * Emails. Priority 9 -- ahead of WC_Emails::order_details (10), so the
		 * link sits above the item table rather than being buried under the
		 * totals. This one hook covers every order email WooCommerce sends,
		 * including the two custom ones this plugin registers.
		 */
		add_action( 'woocommerce_email_order_details', array( $this, 'render_in_email' ), 9, 4 );

		// Shortcodes, for a theme or a landing page that wants the button inline.
		add_shortcode( 'jarz_track_button', array( $this, 'shortcode_track_button' ) );
		add_shortcode( 'jarz_whatsapp_share', array( $this, 'shortcode_whatsapp_share' ) );
	}

	/* -----------------------------------------------------------------------
	 * Reading
	 * -------------------------------------------------------------------- */

	/**
	 * Coerce whatever we were handed into an order object.
	 *
	 * @param int|WC_Order|mixed $order Order or order ID.
	 * @return WC_Order|null
	 */
	private static function resolve_order( $order ) {
		if ( $order instanceof WC_Order ) {
			return $order;
		}
		if ( is_numeric( $order ) && function_exists( 'wc_get_order' ) ) {
			$resolved = wc_get_order( (int) $order );
			return $resolved instanceof WC_Order ? $resolved : null;
		}
		return null;
	}

	/**
	 * The tracking URL for an order, or '' when ERPNext has not sent one.
	 *
	 * Validated before it is returned, not just read: this string ends up in an
	 * `href` in a customer email and in a WhatsApp message, so a junk or
	 * `javascript:` value must die here rather than downstream.
	 *
	 * @param int|WC_Order $order Order or order ID.
	 * @return string
	 */
	public static function get_tracking_url( $order ) {
		$order = self::resolve_order( $order );
		if ( ! $order ) {
			return '';
		}

		$url = (string) $order->get_meta( JARZ_WOO_META_TRACKING_URL, true );
		$url = trim( $url );

		if ( '' === $url ) {
			// No URL, but maybe a token: let a site rebuild it locally rather than
			// waiting for ERPNext to re-push tens of thousands of orders.
			$token = self::get_tracking_token( $order );
			if ( '' !== $token ) {
				/**
				 * Build a tracking URL from the token alone.
				 *
				 * @param string   $url   Empty by default -- opt in deliberately.
				 * @param string   $token Opaque token.
				 * @param WC_Order $order Order.
				 */
				$url = (string) apply_filters( 'jarz_woo_tracking_url_from_token', '', $token, $order );
			}
		}

		if ( '' === $url ) {
			return '';
		}

		$url = esc_url_raw( $url, array( 'http', 'https' ) );
		if ( '' === $url ) {
			return '';
		}

		/**
		 * Final say over the tracking URL.
		 *
		 * @param string   $url   Validated URL.
		 * @param WC_Order $order Order.
		 */
		return (string) apply_filters( 'jarz_woo_tracking_url', $url, $order );
	}

	/**
	 * The opaque token for an order, or ''.
	 *
	 * @param int|WC_Order $order Order or order ID.
	 * @return string
	 */
	public static function get_tracking_token( $order ) {
		$order = self::resolve_order( $order );
		if ( ! $order ) {
			return '';
		}

		$token = trim( (string) $order->get_meta( JARZ_WOO_META_TRACKING_TOKEN, true ) );
		if ( '' === $token ) {
			return '';
		}

		// Mirrors `tracking_link._TOKEN_RE` on the ERPNext side. A value that is
		// not token-shaped is the wrong field, not a token.
		if ( ! preg_match( '/^[A-Za-z0-9_.\-]{8,128}$/', $token ) ) {
			return '';
		}

		return $token;
	}

	/**
	 * Whether an order has something to track.
	 *
	 * @param int|WC_Order $order Order or order ID.
	 * @return bool
	 */
	public static function has_tracking( $order ) {
		return '' !== self::get_tracking_url( $order );
	}

	/* -----------------------------------------------------------------------
	 * Rendering
	 * -------------------------------------------------------------------- */

	/**
	 * The button markup, or '' when there is nothing to link to.
	 *
	 * @param WC_Order $order      Order.
	 * @param string   $extra_class Extra CSS class.
	 * @return string
	 */
	public static function button_html( $order, $extra_class = '' ) {
		$url = self::get_tracking_url( $order );
		if ( '' === $url ) {
			return '';
		}

		$classes = trim( 'button jarz-track-button ' . $extra_class );

		return sprintf(
			'<a href="%1$s" class="%2$s" target="_blank" rel="noopener noreferrer nofollow">%3$s</a>',
			esc_url( $url ),
			esc_attr( $classes ),
			esc_html( Jarz_Woo_I18n::t( 'track_button' ) )
		);
	}

	/**
	 * Add a "Track your order" action to the My Account orders table.
	 *
	 * @param array    $actions Existing row actions.
	 * @param WC_Order $order   Order.
	 * @return array
	 */
	public function add_orders_list_action( $actions, $order ) {
		$url = self::get_tracking_url( $order );
		if ( '' === $url ) {
			return $actions;
		}

		$actions['jarz_track'] = array(
			'url'  => $url,
			'name' => Jarz_Woo_I18n::t( 'track_button' ),
		);

		return $actions;
	}

	/**
	 * The tracking + WhatsApp block, used on the order page and thank-you page.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	private function render_actions_block( $order ) {
		$track = self::button_html( $order );
		if ( '' === $track ) {
			return;
		}

		$dir      = Jarz_Woo_I18n::is_rtl() ? 'rtl' : 'ltr';
		$whatsapp = Jarz_Woo_WhatsApp::share_button_html( $order );

		echo '<div class="jarz-track-actions" dir="' . esc_attr( $dir ) . '">';
		// Both fragments are built from escaped parts inside their own methods.
		echo wp_kses_post( $track );
		if ( '' !== $whatsapp ) {
			echo wp_kses_post( $whatsapp );
		}
		echo '</div>';
	}

	/**
	 * Order-detail page.
	 *
	 * @param WC_Order $order Order.
	 * @return void
	 */
	public function render_on_order_page( $order ) {
		if ( ! $order instanceof WC_Order ) {
			return;
		}
		$this->render_actions_block( $order );
	}

	/**
	 * Thank-you page.
	 *
	 * @param int $order_id Order ID.
	 * @return void
	 */
	public function render_on_thankyou( $order_id ) {
		$order = self::resolve_order( $order_id );
		if ( ! $order ) {
			return;
		}

		/*
		 * Almost always empty at this exact moment, and that is correct: ERPNext
		 * has not yet ingested the order, let alone minted a token. The button
		 * appears on the same page the moment the customer reloads it after the
		 * sync, and the emails carry it later. Rendering an empty or "coming
		 * soon" placeholder here would be a promise we cannot keep to the second.
		 */
		$this->render_actions_block( $order );
	}

	/**
	 * Inject the link into WooCommerce order emails.
	 *
	 * `woocommerce_email_order_details` is fired by every core order email
	 * template and by the two this plugin adds, so one hook covers the lot --
	 * "your order is out for delivery", the completed-order mail, the customer
	 * invoice a human sends by hand.
	 *
	 * Plain-text emails get a bare URL: an `<a>` tag in a text/plain part is
	 * rendered as literal markup, which looks broken and, worse, is unclickable.
	 *
	 * @param WC_Order      $order         Order.
	 * @param bool          $sent_to_admin Whether this is the admin copy.
	 * @param bool          $plain_text    Whether the plain-text part is being built.
	 * @param WC_Email|null $email         Email object.
	 * @return void
	 */
	public function render_in_email( $order, $sent_to_admin = false, $plain_text = false, $email = null ) {
		unset( $email );

		if ( ! $order instanceof WC_Order ) {
			return;
		}

		$url = self::get_tracking_url( $order );
		if ( '' === $url ) {
			return;
		}

		/**
		 * Whether to include the tracking link in this particular email.
		 *
		 * Admin copies get it too by default -- support staff need the same link
		 * the customer has, and it is the fastest way to answer "where is it?".
		 *
		 * @param bool     $include       Include the link.
		 * @param WC_Order $order         Order.
		 * @param bool     $sent_to_admin Admin copy.
		 */
		if ( ! apply_filters( 'jarz_woo_email_include_tracking', true, $order, $sent_to_admin ) ) {
			return;
		}

		$intro = Jarz_Woo_I18n::t( 'track_email_intro' );
		$label = Jarz_Woo_I18n::t( 'track_button' );

		if ( $plain_text ) {
			echo "\n" . esc_html( $intro ) . "\n" . esc_url_raw( $url ) . "\n\n";
			return;
		}

		$align = Jarz_Woo_I18n::is_rtl() ? 'right' : 'left';
		$dir   = Jarz_Woo_I18n::is_rtl() ? 'rtl' : 'ltr';

		/*
		 * Inline styles and a table-free block on purpose: email clients strip
		 * <style> blocks and Outlook ignores most of what survives. This renders
		 * acceptably in Gmail, Outlook and the Apple Mail stack, and degrades to a
		 * plain underlined link if the button styling is dropped entirely.
		 */
		printf(
			'<div dir="%1$s" style="margin:0 0 24px;text-align:%2$s;font-family:Helvetica,Arial,sans-serif;">'
				. '<p style="margin:0 0 10px;font-size:15px;">%3$s</p>'
				. '<p style="margin:0;"><a href="%4$s" style="display:inline-block;padding:12px 22px;background:#7f54b3;color:#ffffff;'
				. 'text-decoration:none;border-radius:4px;font-weight:bold;font-size:15px;">%5$s</a></p>'
				. '<p style="margin:8px 0 0;font-size:12px;color:#666666;word-break:break-all;">%6$s</p>'
				. '</div>',
			esc_attr( $dir ),
			esc_attr( $align ),
			esc_html( $intro ),
			esc_url( $url ),
			esc_html( $label ),
			// The raw URL as well: some clients (and every forwarded screenshot)
			// lose the button, and a copyable link is the fallback that still works.
			esc_html( $url )
		);
	}

	/* -----------------------------------------------------------------------
	 * Shortcodes
	 * -------------------------------------------------------------------- */

	/**
	 * `[jarz_track_button order_id="123"]`
	 *
	 * Without `order_id` it uses the order currently being viewed, so it can be
	 * dropped into a My Account template as-is.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_track_button( $atts ) {
		$atts  = shortcode_atts( array( 'order_id' => 0 ), $atts, 'jarz_track_button' );
		$order = $this->resolve_shortcode_order( $atts['order_id'] );
		if ( ! $order ) {
			return '';
		}
		return self::button_html( $order );
	}

	/**
	 * `[jarz_whatsapp_share order_id="123"]`
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function shortcode_whatsapp_share( $atts ) {
		$atts  = shortcode_atts( array( 'order_id' => 0 ), $atts, 'jarz_whatsapp_share' );
		$order = $this->resolve_shortcode_order( $atts['order_id'] );
		if ( ! $order ) {
			return '';
		}
		return Jarz_Woo_WhatsApp::share_button_html( $order );
	}

	/**
	 * Resolve the order for a shortcode, refusing to leak someone else's.
	 *
	 * A tracking URL is a bearer token in a query string; a shortcode that
	 * happily rendered `order_id=9999` for any logged-out visitor would be an
	 * enumeration hole. So an explicit ID must belong to the current user (or the
	 * viewer must be a shop manager).
	 *
	 * @param int $order_id Requested order ID, 0 for "the current one".
	 * @return WC_Order|null
	 */
	private function resolve_shortcode_order( $order_id ) {
		global $wp;

		$order_id      = (int) $order_id;
		$query_vars    = isset( $wp->query_vars ) && is_array( $wp->query_vars ) ? $wp->query_vars : array();
		$viewed_order  = isset( $query_vars['view-order'] ) ? (int) $query_vars['view-order'] : 0;
		$received_order = isset( $query_vars['order-received'] ) ? (int) $query_vars['order-received'] : 0;

		if ( ! $order_id ) {
			$order_id = $viewed_order ? $viewed_order : $received_order;
		}

		if ( ! $order_id ) {
			return null;
		}

		$order = self::resolve_order( $order_id );
		if ( ! $order ) {
			return null;
		}

		if ( current_user_can( 'manage_woocommerce' ) ) {
			return $order;
		}

		$user_id = get_current_user_id();
		if ( $user_id && (int) $order->get_customer_id() === $user_id ) {
			return $order;
		}

		// Guest checkout: WooCommerce's own order-received / view-order routing has
		// already authorised this page via the order key, so the query var is
		// trustworthy. An arbitrary shortcode attribute never is.
		if ( $received_order && $received_order === $order_id ) {
			return $order;
		}
		if ( $viewed_order && $viewed_order === $order_id ) {
			return $order;
		}

		return null;
	}
}
