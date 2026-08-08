<?php
/**
 * The two custom-status customer emails.
 *
 * A single abstract base does the work; the subclasses are just identity and
 * defaults. Both render through WooCommerce's own header/footer templates and fire
 * `woocommerce_email_order_details`, which is what pulls the tracking link in
 * (see class-jarz-woo-tracking.php) without either class knowing tracking exists.
 *
 * Loaded lazily from `woocommerce_email_classes`, because `WC_Email` does not
 * exist until WooCommerce has bootstrapped its mailer -- extending it at
 * plugins_loaded is a fatal error.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

if ( ! class_exists( 'WC_Email' ) ) {
	return;
}

/**
 * Shared behaviour for a customer status email.
 */
abstract class Jarz_Woo_Email_Status extends WC_Email {

	/**
	 * i18n key for the body paragraph.
	 *
	 * @var string
	 */
	protected $body_key = '';

	/**
	 * 'yes' or 'no' -- whether this email is on before anyone configures it.
	 *
	 * @var string
	 */
	protected $default_enabled = 'yes';

	/**
	 * Build.
	 */
	public function __construct() {
		$this->customer_email = true;
		$this->placeholders   = array(
			'{order_date}'   => '',
			'{order_number}' => '',
		);

		parent::__construct();
	}

	/**
	 * Take the store's own email form fields and only change the default state.
	 *
	 * Done by adjusting the inherited field rather than by overriding
	 * `is_enabled()` or hand-rolling the field list: WooCommerce has moved the
	 * default-value plumbing around between versions (`get_default_subject()` is
	 * not in every release's base class), and the one thing that has been stable
	 * for years is that `WC_Email::__construct()` calls `init_form_fields()` before
	 * `init_settings()`. The `isset` guard means a future reshuffle degrades to
	 * "uses core's default" rather than to a fatal error.
	 *
	 * @return void
	 */
	public function init_form_fields() {
		parent::init_form_fields();

		if ( isset( $this->form_fields['enabled'] ) ) {
			$this->form_fields['enabled']['default'] = $this->default_enabled;
		}
	}

	/**
	 * Additional content, on versions of WooCommerce that have the setting.
	 *
	 * @return string
	 */
	protected function additional_content() {
		if ( ! method_exists( $this, 'get_additional_content' ) ) {
			return '';
		}
		return (string) $this->get_additional_content();
	}

	/**
	 * Send when the order enters our status.
	 *
	 * Guarded three ways, because this method is reachable from a bulk action, a
	 * REST PUT from ERPNext, a manual admin change and a retried queue job -- and
	 * a customer receiving the same "out for delivery" mail four times is worse
	 * than not receiving it at all.
	 *
	 * @param int           $order_id Order ID.
	 * @param WC_Order|null $order    Order, when WooCommerce passes it.
	 * @return void
	 */
	public function trigger( $order_id, $order = null ) {
		$this->setup_locale();

		if ( $order_id && ! is_a( $order, 'WC_Order' ) ) {
			$order = wc_get_order( $order_id );
		}

		if ( ! is_a( $order, 'WC_Order' ) ) {
			$this->restore_locale();
			return;
		}

		$this->object                         = $order;
		$this->recipient                      = $order->get_billing_email();
		$this->placeholders['{order_date}']   = wc_format_datetime( $order->get_date_created() );
		$this->placeholders['{order_number}'] = $order->get_order_number();

		// Once per order per email id, ever. `_transient`-free: the flag has to
		// survive longer than any cache.
		$sent_flag = '_jarz_email_sent_' . $this->id;
		if ( $order->get_meta( $sent_flag, true ) ) {
			$this->restore_locale();
			return;
		}

		if ( ! $this->is_enabled() || ! $this->get_recipient() ) {
			$this->restore_locale();
			return;
		}

		$this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );

		$order->update_meta_data( $sent_flag, current_time( 'mysql' ) );
		$order->save();

		$this->restore_locale();
	}

	/**
	 * HTML body.
	 *
	 * Rendered inline instead of through a template file, so the plugin ships no
	 * template a theme can silently override into blankness -- while still using
	 * the store's own header and footer, so branding, logo and colours are whatever
	 * WooCommerce → Settings → Emails says.
	 *
	 * @return string
	 */
	public function get_content_html() {
		ob_start();

		wc_get_template(
			'emails/email-header.php',
			array(
				'email_heading' => $this->get_heading(),
				'email'         => $this,
			)
		);

		$dir = Jarz_Woo_I18n::is_rtl() ? 'rtl' : 'ltr';
		printf(
			'<p dir="%1$s" style="margin:0 0 18px;">%2$s</p>',
			esc_attr( $dir ),
			esc_html( Jarz_Woo_I18n::t( $this->body_key ) )
		);

		// The tracking link injects itself here, at priority 9, ahead of the
		// order table that core adds at 10.
		do_action( 'woocommerce_email_order_details', $this->object, false, false, $this );
		do_action( 'woocommerce_email_order_meta', $this->object, false, false, $this );
		do_action( 'woocommerce_email_customer_details', $this->object, false, false, $this );

		$additional = $this->additional_content();
		if ( $additional ) {
			echo wp_kses_post( wpautop( wptexturize( $additional ) ) );
		}

		wc_get_template( 'emails/email-footer.php' );

		return ob_get_clean();
	}

	/**
	 * Plain-text body.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		ob_start();

		echo esc_html( wp_strip_all_tags( $this->get_heading() ) ) . "\n\n";
		echo esc_html( Jarz_Woo_I18n::t( $this->body_key ) ) . "\n\n";

		// $plain_text = true, so the tracking hook emits a bare URL rather than
		// an <a> tag that a text/plain part would show as literal markup.
		do_action( 'woocommerce_email_order_details', $this->object, false, true, $this );
		do_action( 'woocommerce_email_order_meta', $this->object, false, true, $this );
		do_action( 'woocommerce_email_customer_details', $this->object, false, true, $this );

		$additional = $this->additional_content();
		if ( $additional ) {
			echo "\n" . esc_html( wp_strip_all_tags( $additional ) ) . "\n";
		}

		return ob_get_clean();
	}
}

/**
 * "Your order is out for delivery".
 */
class Jarz_Woo_Email_Out_For_Delivery extends Jarz_Woo_Email_Status {

	/**
	 * Build.
	 */
	public function __construct() {
		$this->id          = 'jarz_out_for_delivery';
		$this->title       = __( 'Order out for delivery', 'jarz-woo' );
		$this->description = __( 'Sent to the customer when a courier picks the order up. Carries the live tracking link.', 'jarz-woo' );
		$this->body_key    = 'email_ofd_body';

		// On by default: this is the email the whole feature exists for.
		$this->default_enabled = 'yes';

		// Both `$this->subject` / `$this->heading` and the getters are set,
		// because WooCommerce has read the default from each of them in different
		// releases and a blank subject line is a silent, ugly failure.
		$this->subject = Jarz_Woo_I18n::t( 'email_ofd_subject' );
		$this->heading = Jarz_Woo_I18n::t( 'email_ofd_heading' );

		// No template_html/template_plain: the body is rendered inline (see the
		// base class) so there is no overridable template to be blanked out.
		$this->template_html  = '';
		$this->template_plain = '';

		/*
		 * Only the `_notification` variant. WooCommerce turns any action listed in
		 * `woocommerce_email_actions` into a queued `<action>_notification`, which
		 * is what keeps mail off the request that changed the status. Hooking the
		 * raw `woocommerce_order_status_out-for-delivery` as well -- tempting, and
		 * wrong -- would send it synchronously first and defeat that queue.
		 */
		add_action( 'woocommerce_order_status_' . JARZ_WOO_STATUS_OFD . '_notification', array( $this, 'trigger' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * @return string
	 */
	public function get_default_subject() {
		return Jarz_Woo_I18n::t( 'email_ofd_subject' );
	}

	/**
	 * @return string
	 */
	public function get_default_heading() {
		return Jarz_Woo_I18n::t( 'email_ofd_heading' );
	}
}

/**
 * "We could not deliver today".
 */
class Jarz_Woo_Email_Delivery_Failed extends Jarz_Woo_Email_Status {

	/**
	 * Build.
	 */
	public function __construct() {
		$this->id          = 'jarz_delivery_failed';
		$this->title       = __( 'Delivery attempt failed', 'jarz-woo' );
		$this->description = __( 'Sent when an order is moved to Delivery attempt failed. OFF by default: a failed attempt is not a final outcome, the courier tries again, and mailing the customer about it manufactures a support call.', 'jarz-woo' );
		$this->body_key    = 'email_failed_body';

		// Off until the store decides otherwise. See the file docblock: ERPNext
		// never moves an order into this status by itself, so reaching it is always
		// a human decision -- and the email should be too.
		$this->default_enabled = 'no';

		$this->subject = Jarz_Woo_I18n::t( 'email_failed_subject' );
		$this->heading = Jarz_Woo_I18n::t( 'email_failed_heading' );

		$this->template_html  = '';
		$this->template_plain = '';

		add_action( 'woocommerce_order_status_' . JARZ_WOO_STATUS_FAILED . '_notification', array( $this, 'trigger' ), 10, 2 );

		parent::__construct();
	}

	/**
	 * @return string
	 */
	public function get_default_subject() {
		return Jarz_Woo_I18n::t( 'email_failed_subject' );
	}

	/**
	 * @return string
	 */
	public function get_default_heading() {
		return Jarz_Woo_I18n::t( 'email_failed_heading' );
	}
}
