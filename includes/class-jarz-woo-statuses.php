<?php
/**
 * E2 -- two real fulfilment order statuses.
 *
 * Without these, a Jarz order sits at "Processing" from the moment it is paid
 * until the moment it is marked complete. The customer opens My Account, sees
 * "Processing" for the third day running, and calls support. The whole point of
 * the courier pipeline is that its state is knowable; these statuses are how that
 * state reaches the customer through WooCommerce's own screens and emails.
 *
 *   wc-out-for-delivery  Pushed by ERPNext when the invoice reaches
 *                        `custom_sales_invoice_state = "Out for Delivery"`.
 *   wc-delivery-failed   Registered here, settable by a human in wp-admin, and
 *                        **never pushed by ERPNext** -- see below.
 *
 * WHY ERPNEXT NEVER PUSHES `delivery-failed`
 * ------------------------------------------
 * COURIER_CONTRACTS.md section 1 is explicit that no new invoice state was added
 * for a failed delivery: a failed stop leaves the invoice at `Out for Delivery`
 * and records `custom_delivery_failure_reason` + `custom_delivery_attempt_no`. A
 * failure is an *attempt*, not an outcome; in this market the second attempt is
 * usually the successful one. So `outbound_sync._determine_status()` keeps the
 * order at `out-for-delivery`, and this status exists for the case where a human
 * decides the customer genuinely needs to be told -- which is a judgement call,
 * not an automatic consequence of one missed doorbell.
 *
 * A NOTE ON THE REGISTRATION API
 * ------------------------------
 * The canonical way to add a WooCommerce order status is `register_post_status()`
 * plus the `wc_order_statuses` filter. There is no `wc_register_order_status()` in
 * WooCommerce core (the similarly named `wc_register_order_type()` registers order
 * *types*, not statuses). This class therefore does it the supported way, and
 * calls `wc_register_order_status()` only behind `function_exists()` so a store
 * that has it from elsewhere still gets it.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Custom order statuses.
 */
class Jarz_Woo_Statuses {

	/**
	 * Singleton.
	 *
	 * @var Jarz_Woo_Statuses|null
	 */
	private static $instance = null;

	/**
	 * @return Jarz_Woo_Statuses
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Both statuses, prefixed as WooCommerce stores them.
	 *
	 * @return array<string, string> slug => label.
	 */
	public static function statuses() {
		return array(
			'wc-' . JARZ_WOO_STATUS_OFD    => Jarz_Woo_I18n::t( 'status_ofd' ),
			'wc-' . JARZ_WOO_STATUS_FAILED => Jarz_Woo_I18n::t( 'status_failed' ),
		);
	}

	/**
	 * Register the underlying post statuses.
	 *
	 * Hooked on `init` priority 9 -- before WooCommerce and before anything that
	 * calls `wc_get_order_statuses()`. A status registered late exists in the
	 * database but not in the UI, which looks like data corruption from the admin
	 * side.
	 *
	 * `public => false` with `exclude_from_search => false`: an order status must
	 * never be a queryable public archive (that would expose orders on the front
	 * end), but it must be visible to admin search and to the order-list filters.
	 *
	 * @return void
	 */
	public static function register_post_statuses() {
		if ( ! function_exists( 'register_post_status' ) ) {
			return;
		}

		$definitions = array(
			'wc-' . JARZ_WOO_STATUS_OFD    => array(
				'label'    => Jarz_Woo_I18n::t( 'status_ofd' ),
				/* translators: %s: order count. */
				'singular' => _n_noop( 'Out for delivery <span class="count">(%s)</span>', 'Out for delivery <span class="count">(%s)</span>', 'jarz-woo' ),
			),
			'wc-' . JARZ_WOO_STATUS_FAILED => array(
				'label'    => Jarz_Woo_I18n::t( 'status_failed' ),
				/* translators: %s: order count. */
				'singular' => _n_noop( 'Delivery attempt failed <span class="count">(%s)</span>', 'Delivery attempts failed <span class="count">(%s)</span>', 'jarz-woo' ),
			),
		);

		foreach ( $definitions as $slug => $definition ) {
			register_post_status(
				$slug,
				array(
					'label'                     => $definition['label'],
					'public'                    => false,
					'exclude_from_search'       => false,
					'show_in_admin_all_list'    => true,
					'show_in_admin_status_list' => true,
					'label_count'               => $definition['singular'],
				)
			);

			/*
			 * Not a WooCommerce core function. Called only if some other plugin or
			 * a future WooCommerce provides it, so we are correct either way
			 * instead of fatal-erroring on a function that does not exist.
			 */
			if ( function_exists( 'wc_register_order_status' ) ) {
				wc_register_order_status( $slug, array( 'label' => $definition['label'] ) );
			}
		}
	}

	/**
	 * Wire the rest up.
	 *
	 * @return void
	 */
	public function hooks() {
		add_filter( 'wc_order_statuses', array( $this, 'add_to_status_list' ) );

		// Bulk actions: both the legacy posts table and the HPOS orders screen.
		add_filter( 'bulk_actions-edit-shop_order', array( $this, 'add_bulk_actions' ) );
		add_filter( 'bulk_actions-woocommerce_page_wc-orders', array( $this, 'add_bulk_actions' ) );

		// Reports.
		add_filter( 'woocommerce_reports_order_statuses', array( $this, 'add_to_reports' ) );

		// Keep the order in the customer's "active" bucket, not "past orders".
		add_filter( 'woocommerce_valid_order_statuses_for_payment_complete', array( $this, 'keep_out_of_payment_complete' ) );

		// A courier run is not a cancellable window for the customer.
		add_filter( 'woocommerce_valid_order_statuses_for_cancel', array( $this, 'not_customer_cancellable' ), 10, 2 );

		// Stock must not be restored just because one attempt missed the doorbell.
		add_filter( 'woocommerce_valid_order_statuses_for_order_again', array( $this, 'allow_order_again' ) );

		add_action( 'admin_head', array( $this, 'status_list_styles' ) );
	}

	/**
	 * Add both statuses to `wc_get_order_statuses()`.
	 *
	 * Inserted immediately after `wc-processing` rather than appended, because the
	 * admin status dropdown is rendered in array order and a fulfilment state that
	 * sorts below "Refunded" reads as an error state.
	 *
	 * @param array<string, string> $statuses Existing statuses.
	 * @return array<string, string>
	 */
	public function add_to_status_list( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}

		$ours     = self::statuses();
		$reordered = array();

		foreach ( $statuses as $slug => $label ) {
			$reordered[ $slug ] = $label;
			if ( 'wc-processing' === $slug ) {
				foreach ( $ours as $our_slug => $our_label ) {
					$reordered[ $our_slug ] = $our_label;
				}
			}
		}

		// No wc-processing on this store (heavily customised): append instead of
		// silently dropping ours.
		foreach ( $ours as $our_slug => $our_label ) {
			if ( ! isset( $reordered[ $our_slug ] ) ) {
				$reordered[ $our_slug ] = $our_label;
			}
		}

		return $reordered;
	}

	/**
	 * Add "Change status to …" bulk actions.
	 *
	 * Only the menu entries are added: WooCommerce's own handler processes any
	 * `mark_<status>` action generically, validating the target against
	 * `wc_get_order_statuses()`. Since `add_to_status_list()` has already put ours
	 * there, no handler of our own is needed -- and writing one would risk
	 * double-transitioning every selected order.
	 *
	 * @param array<string, string> $actions Existing bulk actions.
	 * @return array<string, string>
	 */
	public function add_bulk_actions( $actions ) {
		if ( ! is_array( $actions ) ) {
			return $actions;
		}

		/* translators: %s: order status label. */
		$format = __( 'Change status to %s', 'jarz-woo' );

		$actions[ 'mark_' . JARZ_WOO_STATUS_OFD ]    = sprintf( $format, Jarz_Woo_I18n::t( 'status_ofd' ) );
		$actions[ 'mark_' . JARZ_WOO_STATUS_FAILED ] = sprintf( $format, Jarz_Woo_I18n::t( 'status_failed' ) );

		return $actions;
	}

	/**
	 * Count these orders as sales in WooCommerce reports.
	 *
	 * An out-for-delivery order is a sale that has happened; excluding it makes
	 * today's revenue read low all afternoon and then jump at night when the
	 * couriers close out, which is exactly the shape of a reporting bug.
	 *
	 * `delivery-failed` is included too: the money is still owed and the order is
	 * still live. It is not a refund.
	 *
	 * Note this filter drives the *legacy* WooCommerce reports. WC Admin Analytics
	 * reads the `woocommerce_excluded_report_order_statuses` option instead, which
	 * is a stored setting rather than a filter -- a new status is not excluded by
	 * default there, so Analytics already counts these. Nothing to do, but worth
	 * knowing before someone hunts for a second filter that does not exist.
	 *
	 * @param array<int, string> $statuses Unprefixed status slugs.
	 * @return array<int, string>
	 */
	public function add_to_reports( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}

		foreach ( array( JARZ_WOO_STATUS_OFD, JARZ_WOO_STATUS_FAILED ) as $slug ) {
			if ( ! in_array( $slug, $statuses, true ) ) {
				$statuses[] = $slug;
			}
		}

		return $statuses;
	}

	/**
	 * Do not let `payment_complete()` move an order that is already on the road.
	 *
	 * A late gateway callback (Kashier retries, a delayed IPN) calling
	 * `payment_complete()` on an out-for-delivery order would drag it back to
	 * "processing" and undo the courier state. WooCommerce only applies that
	 * transition to the statuses in this list, so the fix is to keep ours out of it.
	 *
	 * @param array<int, string> $statuses Statuses eligible for payment_complete.
	 * @return array<int, string>
	 */
	public function keep_out_of_payment_complete( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		return array_values(
			array_diff( $statuses, array( JARZ_WOO_STATUS_OFD, JARZ_WOO_STATUS_FAILED ) )
		);
	}

	/**
	 * A customer cannot self-cancel an order a courier is already carrying.
	 *
	 * Defensive: WooCommerce's default list does not include our statuses anyway.
	 * It is asserted here so a theme or plugin widening that list cannot
	 * accidentally hand customers a cancel button while the goods are in a van --
	 * and, on the ERPNext side, cancellation of a submitted invoice is a guarded
	 * accounting operation, not a link.
	 *
	 * @param array<int, string> $statuses Cancellable statuses.
	 * @param WC_Order|null      $order    Order.
	 * @return array<int, string>
	 */
	public function not_customer_cancellable( $statuses, $order = null ) {
		unset( $order );
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		return array_values(
			array_diff( $statuses, array( JARZ_WOO_STATUS_OFD, JARZ_WOO_STATUS_FAILED ) )
		);
	}

	/**
	 * Let a customer re-order from a failed delivery.
	 *
	 * If a delivery genuinely failed for good, the customer's next move is usually
	 * to order again; making them retype the basket is a needless loss.
	 *
	 * @param array<int, string> $statuses Statuses allowing "Order again".
	 * @return array<int, string>
	 */
	public function allow_order_again( $statuses ) {
		if ( ! is_array( $statuses ) ) {
			return $statuses;
		}
		if ( ! in_array( JARZ_WOO_STATUS_FAILED, $statuses, true ) ) {
			$statuses[] = JARZ_WOO_STATUS_FAILED;
		}
		return $statuses;
	}

	/**
	 * Colour the two statuses in the admin order list.
	 *
	 * WooCommerce styles only its own statuses, so a custom one renders in the
	 * default grey and is indistinguishable at a glance from "pending" -- which is
	 * precisely the confusion this feature exists to remove.
	 *
	 * @return void
	 */
	public function status_list_styles() {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( ! $screen ) {
			return;
		}
		$is_orders_screen = ( isset( $screen->id ) && in_array( $screen->id, array( 'edit-shop_order', 'woocommerce_page_wc-orders' ), true ) );
		if ( ! $is_orders_screen ) {
			return;
		}
		?>
		<style>
			.order-status.status-out-for-delivery {
				background: #d7e7f5;
				color: #1c4966;
			}
			.order-status.status-delivery-failed {
				background: #f8dda7;
				color: #94660c;
			}
		</style>
		<?php
	}
}
