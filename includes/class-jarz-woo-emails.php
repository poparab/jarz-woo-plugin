<?php
/**
 * Customer emails for the two custom statuses.
 *
 * WHY THESE HAVE TO EXIST
 * -----------------------
 * "Register the status and Woo sends its status emails" is half true. WooCommerce
 * emails are wired to *specific* transitions (`woocommerce_order_status_pending_to_processing`
 * and friends); a status nobody in core knows about fires
 * `woocommerce_order_status_out-for-delivery` and nothing listens. So registering
 * `wc-out-for-delivery` alone gets the customer a new label in My Account and
 * complete silence in their inbox -- which is the half of the feature that
 * actually reduces "where is my order?" messages.
 *
 * These two `WC_Email` subclasses close that gap the supported way: they appear in
 * WooCommerce → Settings → Emails like any core email, with their own
 * enable/disable, subject, heading and recipient settings, and they render through
 * the core `emails/email-header.php` / `email-footer.php` templates so they inherit
 * whatever branding the store has configured. Because they fire
 * `woocommerce_email_order_details`, the tracking-link injection in
 * `class-jarz-woo-tracking.php` lands in them automatically -- one hook, every
 * email.
 *
 * The delivery-failed email is **off by default**. A failed attempt is not a
 * terminal state (ERPNext keeps the order at out-for-delivery and sends a courier
 * back), so mailing the customer "we could not deliver" on the first missed
 * doorbell manufactures alarm and a support call. The store turns it on
 * deliberately, if at all.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Email registration.
 */
class Jarz_Woo_Emails {

	/**
	 * Singleton.
	 *
	 * @var Jarz_Woo_Emails|null
	 */
	private static $instance = null;

	/**
	 * @return Jarz_Woo_Emails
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
		add_filter( 'woocommerce_email_classes', array( $this, 'register_email_classes' ) );

		/*
		 * WC_Emails only auto-attaches triggers for transitions it knows about, so
		 * the two custom ones are declared here. Without this the email class
		 * exists, is configurable, and never fires.
		 */
		add_filter( 'woocommerce_email_actions', array( $this, 'register_email_actions' ) );
	}

	/**
	 * Add our email classes.
	 *
	 * @param array<string, WC_Email> $emails Existing emails.
	 * @return array<string, WC_Email>
	 */
	public function register_email_classes( $emails ) {
		if ( ! class_exists( 'WC_Email' ) ) {
			return $emails;
		}

		require_once JARZ_WOO_PLUGIN_DIR . 'includes/emails/class-jarz-woo-email-status.php';

		// That file returns early if WC_Email was somehow still missing when it was
		// first required, and require_once would not run it a second time. Checking
		// rather than assuming turns a fatal error into a missing email.
		if ( ! class_exists( 'Jarz_Woo_Email_Out_For_Delivery' ) ) {
			return $emails;
		}

		$emails['jarz_out_for_delivery'] = new Jarz_Woo_Email_Out_For_Delivery();
		$emails['jarz_delivery_failed']  = new Jarz_Woo_Email_Delivery_Failed();

		return $emails;
	}

	/**
	 * Register the transitions WooCommerce should treat as email triggers.
	 *
	 * @param array<int, string> $actions Existing actions.
	 * @return array<int, string>
	 */
	public function register_email_actions( $actions ) {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}

		$actions[] = 'woocommerce_order_status_' . JARZ_WOO_STATUS_OFD;
		$actions[] = 'woocommerce_order_status_' . JARZ_WOO_STATUS_FAILED;

		return $actions;
	}
}
