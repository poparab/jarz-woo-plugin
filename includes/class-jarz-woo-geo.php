<?php
/**
 * E1 -- the customer map pin.
 *
 * A MapLibre GL JS picker on the classic checkout and on the My Account address
 * form. The pin is written to the order as `_jarz_lat` / `_jarz_lng`, which is
 * exactly what `geo_passthrough.extract_order_pin()` reads on the ERPNext side,
 * and to user meta so a returning customer does not have to drop it twice.
 *
 * THE PIN IS NEVER A GATE
 * -----------------------
 * Egyptian addresses are landmark-based prose. "Behind the Shell station, blue
 * building, third floor, ask for Hany" is a *good* address here and a geocoder
 * cannot parse it. The pin makes the courier's last 200 metres faster; it does
 * not replace the text and it must never stand between a customer and a
 * completed order. Concretely:
 *
 *   - no `woocommerce_checkout_process` validation, no `wc_add_notice( ..., 'error' )`;
 *   - a missing, malformed or out-of-range pin is dropped in silence;
 *   - a failed nonce check drops the pin and lets the order through. A stale
 *     nonce (cached page, session expiry, a customer who left the tab open over
 *     lunch) is common, and refusing the *order* over it would be trading real
 *     revenue for a coordinate we do not need;
 *   - if the tile server, the CDN or the browser's geolocation fails, the field
 *     simply is not there.
 *
 * WHY MAPLIBRE + OSM AND NOT GOOGLE MAPS JS
 * -----------------------------------------
 * The Google Maps JavaScript API bills per *map load*. A picker on the checkout
 * loads on every checkout view, including the ones that never convert and every
 * bot that crawls the page, so the meter runs on traffic that earns nothing.
 * MapLibre GL JS is BSD-licensed and free, and raster tiles come from a tile
 * server we choose. See `jarz_woo_map_tile_url` before going to production: the
 * default points at `tile.openstreetmap.org`, whose usage policy is meant for
 * modest traffic and asks for attribution (rendered below the map). A busy store
 * should point that filter at a paid or self-hosted tile endpoint.
 *
 * There is deliberately no address search box. Nominatim's usage policy rules out
 * using it as a checkout autocomplete, and a landmark address would not geocode
 * anyway -- the customer knows where they live better than a geocoder does.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

/**
 * Checkout + account map pin.
 */
class Jarz_Woo_Geo {

	const NONCE_ACTION = 'jarz_woo_geo';
	const NONCE_FIELD  = 'jarz_woo_geo_nonce';

	const FIELD_LAT      = 'jarz_lat';
	const FIELD_LNG      = 'jarz_lng';
	const FIELD_ACCURACY = 'jarz_pin_accuracy';

	/** Cairo, Tahrir-ish. A default the whole customer base recognises. */
	const DEFAULT_LAT  = 30.0444;
	const DEFAULT_LNG  = 31.2357;
	const DEFAULT_ZOOM = 11;

	/** Zoom used once there is an actual pin to show -- close enough to see a street. */
	const PINNED_ZOOM = 16;

	/**
	 * Singleton.
	 *
	 * @var Jarz_Woo_Geo|null
	 */
	private static $instance = null;

	/**
	 * @return Jarz_Woo_Geo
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
		add_action( 'wp_enqueue_scripts', array( $this, 'enqueue_assets' ) );

		/**
		 * Where the picker is rendered on the classic checkout.
		 *
		 * Default is `woocommerce_before_order_notes`, which puts the map directly
		 * under the address fields it belongs to and above the order notes. Themes
		 * move things around, hence the filter.
		 *
		 * @param string $hook Action name.
		 */
		$checkout_hook = apply_filters( 'jarz_woo_checkout_map_hook', 'woocommerce_before_order_notes' );
		add_action( $checkout_hook, array( $this, 'render_checkout_picker' ), 10 );

		// Save: CRUD, so it works identically on HPOS and the legacy posts table.
		add_action( 'woocommerce_checkout_create_order', array( $this, 'save_pin_to_order' ), 10, 2 );

		// My Account -> Addresses. Both forms, so whichever the store exposes works.
		add_action( 'woocommerce_after_edit_address_form_shipping', array( $this, 'render_account_picker' ), 10 );
		add_action( 'woocommerce_after_edit_address_form_billing', array( $this, 'render_account_picker' ), 10 );
		add_action( 'woocommerce_customer_save_address', array( $this, 'save_pin_to_user' ), 10, 2 );
	}

	/* -----------------------------------------------------------------------
	 * Assets
	 * -------------------------------------------------------------------- */

	/**
	 * Whether the current request is a page that shows a picker.
	 *
	 * @return bool
	 */
	private function needs_map() {
		if ( ! function_exists( 'is_checkout' ) ) {
			return false;
		}
		$needs = ( is_checkout() && ! is_wc_endpoint_url( 'order-received' ) )
			|| is_wc_endpoint_url( 'edit-address' );

		/**
		 * Force the map assets on or off for the current request.
		 *
		 * @param bool $needs Detected value.
		 */
		return (bool) apply_filters( 'jarz_woo_needs_map_assets', $needs );
	}

	/**
	 * Enqueue MapLibre and our picker, only where a picker is rendered.
	 *
	 * Loaded from a CDN by default and pinned to an exact version -- an
	 * unversioned URL is a third party who can change our checkout. Both URLs are
	 * filterable so a store that would rather self-host (or that has a CSP with no
	 * external script-src) can drop the files into its own theme.
	 *
	 * @return void
	 */
	public function enqueue_assets() {
		if ( ! $this->needs_map() ) {
			return;
		}

		$maplibre_version = '4.7.1';

		/** @param string $url MapLibre GL JS URL. */
		$js_url = apply_filters(
			'jarz_woo_maplibre_js_url',
			'https://unpkg.com/maplibre-gl@' . $maplibre_version . '/dist/maplibre-gl.js'
		);
		/** @param string $url MapLibre GL CSS URL. */
		$css_url = apply_filters(
			'jarz_woo_maplibre_css_url',
			'https://unpkg.com/maplibre-gl@' . $maplibre_version . '/dist/maplibre-gl.css'
		);

		wp_enqueue_style( 'maplibre-gl', $css_url, array(), $maplibre_version );
		wp_enqueue_script( 'maplibre-gl', $js_url, array(), $maplibre_version, true );

		wp_enqueue_style(
			'jarz-woo-map',
			JARZ_WOO_PLUGIN_URL . 'assets/css/jarz-map-picker.css',
			array( 'maplibre-gl' ),
			JARZ_WOO_VERSION
		);
		wp_enqueue_script(
			'jarz-woo-map',
			JARZ_WOO_PLUGIN_URL . 'assets/js/jarz-map-picker.js',
			array( 'maplibre-gl' ),
			JARZ_WOO_VERSION,
			true
		);

		wp_localize_script(
			'jarz-woo-map',
			'jarzWooMap',
			array(
				'tileUrl'     => $this->tile_url(),
				'tileSize'    => 256,
				'maxZoom'     => 19,
				'attribution' => $this->tile_attribution(),
				'defaultLat'  => (float) apply_filters( 'jarz_woo_default_lat', self::DEFAULT_LAT ),
				'defaultLng'  => (float) apply_filters( 'jarz_woo_default_lng', self::DEFAULT_LNG ),
				'defaultZoom' => (int) apply_filters( 'jarz_woo_default_zoom', self::DEFAULT_ZOOM ),
				'pinnedZoom'  => (int) apply_filters( 'jarz_woo_pinned_zoom', self::PINNED_ZOOM ),
				'isRtl'       => Jarz_Woo_I18n::is_rtl(),
				'i18n'        => Jarz_Woo_I18n::js_strings(),
			)
		);
	}

	/**
	 * Raster tile template.
	 *
	 * @return string
	 */
	private function tile_url() {
		/**
		 * Raster tile URL template ({z}/{x}/{y}).
		 *
		 * The OSM default is fine for a modest store and free; it is NOT a CDN for
		 * heavy commercial traffic. Point this at a paid or self-hosted endpoint
		 * before the store gets busy.
		 *
		 * @param string $url Tile template.
		 */
		return (string) apply_filters( 'jarz_woo_map_tile_url', 'https://tile.openstreetmap.org/{z}/{x}/{y}.png' );
	}

	/**
	 * Attribution shown under the map. Required by the OSM tile usage policy, and
	 * simple courtesy for any other tile source.
	 *
	 * @return string
	 */
	private function tile_attribution() {
		/** @param string $html Attribution markup. */
		return (string) apply_filters(
			'jarz_woo_map_attribution',
			'&copy; <a href="https://www.openstreetmap.org/copyright" target="_blank" rel="noopener noreferrer">OpenStreetMap</a>'
		);
	}

	/* -----------------------------------------------------------------------
	 * Rendering
	 * -------------------------------------------------------------------- */

	/**
	 * The picker on the checkout.
	 *
	 * @return void
	 */
	public function render_checkout_picker() {
		$stored = $this->get_user_pin( get_current_user_id() );
		$this->render_picker( 'checkout', $stored );
	}

	/**
	 * The picker on the My Account address form.
	 *
	 * @return void
	 */
	public function render_account_picker() {
		$stored = $this->get_user_pin( get_current_user_id() );
		$this->render_picker( 'account', $stored );
	}

	/**
	 * Render one picker instance.
	 *
	 * The two hidden inputs are the only thing that has to survive; everything
	 * else is chrome. If the script never runs they stay empty and the order is
	 * submitted without a pin -- which is a perfectly acceptable outcome.
	 *
	 * @param string                                       $context 'checkout' or 'account'.
	 * @param array{lat: float|null, lng: float|null, accuracy: float|null} $stored Prefill.
	 * @return void
	 */
	private function render_picker( $context, $stored ) {
		$uid   = 'jarz-map-' . $context;
		$dir   = Jarz_Woo_I18n::is_rtl() ? 'rtl' : 'ltr';
		$lat   = isset( $stored['lat'] ) ? $stored['lat'] : '';
		$lng   = isset( $stored['lng'] ) ? $stored['lng'] : '';
		$acc   = isset( $stored['accuracy'] ) ? $stored['accuracy'] : '';
		$class = 'jarz-map-picker jarz-map-picker--' . sanitize_html_class( $context );
		?>
		<div
			id="<?php echo esc_attr( $uid ); ?>"
			class="<?php echo esc_attr( $class ); ?>"
			dir="<?php echo esc_attr( $dir ); ?>"
			data-jarz-map-picker="1"
			data-context="<?php echo esc_attr( $context ); ?>"
		>
			<h3 class="jarz-map-picker__title"><?php echo esc_html( Jarz_Woo_I18n::t( 'pin_section_title' ) ); ?></h3>
			<p class="jarz-map-picker__help"><?php echo esc_html( Jarz_Woo_I18n::t( 'pin_section_help' ) ); ?></p>

			<div class="jarz-map-picker__canvas" data-role="canvas" aria-hidden="true"></div>

			<div class="jarz-map-picker__bar">
				<button
					type="button"
					class="button jarz-map-picker__locate"
					data-role="locate"
				><?php echo esc_html( Jarz_Woo_I18n::t( 'pin_use_my_location' ) ); ?></button>

				<button
					type="button"
					class="jarz-map-picker__clear"
					data-role="clear"
					hidden
				><?php echo esc_html( Jarz_Woo_I18n::t( 'pin_clear' ) ); ?></button>

				<span class="jarz-map-picker__state" data-role="state" role="status" aria-live="polite">
					<?php echo esc_html( Jarz_Woo_I18n::t( $lat && $lng ? 'pin_saved' : 'pin_none' ) ); ?>
				</span>
			</div>

			<p class="jarz-map-picker__attribution"><?php echo wp_kses_post( $this->tile_attribution() ); ?></p>

			<input type="hidden" name="<?php echo esc_attr( self::FIELD_LAT ); ?>" data-role="lat" value="<?php echo esc_attr( $lat ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( self::FIELD_LNG ); ?>" data-role="lng" value="<?php echo esc_attr( $lng ); ?>" />
			<input type="hidden" name="<?php echo esc_attr( self::FIELD_ACCURACY ); ?>" data-role="accuracy" value="<?php echo esc_attr( $acc ); ?>" />
			<?php wp_nonce_field( self::NONCE_ACTION, self::NONCE_FIELD, false ); ?>
		</div>
		<?php
	}

	/* -----------------------------------------------------------------------
	 * Coordinate validation
	 * -------------------------------------------------------------------- */

	/**
	 * Validate a coordinate pair, mirroring `geo_passthrough.make_pin()`.
	 *
	 * The same three rejections as the Python side, on purpose -- data that would
	 * be discarded downstream should not be stored upstream:
	 *
	 *   - out of range;
	 *   - non-numeric;
	 *   - Null Island (0,0), which is what an empty field or a failed geolocation
	 *     looks like and never a delivery address for this store.
	 *
	 * Rounded to 6 decimals to match the Float precision of the ERPNext columns
	 * (~11 cm, far finer than any phone GPS).
	 *
	 * @param mixed $raw_lat Latitude.
	 * @param mixed $raw_lng Longitude.
	 * @return array{0: float, 1: float}|null
	 */
	public static function validate_pin( $raw_lat, $raw_lng ) {
		if ( ! is_numeric( $raw_lat ) || ! is_numeric( $raw_lng ) ) {
			return null;
		}

		$lat = (float) $raw_lat;
		$lng = (float) $raw_lng;

		if ( ! is_finite( $lat ) || ! is_finite( $lng ) ) {
			return null;
		}
		if ( abs( $lat ) > 90.0 || abs( $lng ) > 180.0 ) {
			return null;
		}
		if ( abs( $lat ) < 0.0000005 && abs( $lng ) < 0.0000005 ) {
			return null;
		}

		return array( round( $lat, 6 ), round( $lng, 6 ) );
	}

	/**
	 * GPS accuracy radius in metres, or null.
	 *
	 * @param mixed $raw Accuracy.
	 * @return float|null
	 */
	private static function validate_accuracy( $raw ) {
		if ( ! is_numeric( $raw ) ) {
			return null;
		}
		$value = (float) $raw;
		if ( $value < 0 || $value > 100000 ) {
			return null;
		}
		return round( $value, 2 );
	}

	/**
	 * Read a submitted pin out of $_POST.
	 *
	 * Returns null on anything at all suspicious. The nonce is verified here and
	 * a failure is a *silent* skip: see the class docblock -- an expired nonce
	 * must cost us a coordinate, never an order.
	 *
	 * @return array{lat: float, lng: float, accuracy: float|null}|null
	 */
	private function read_posted_pin() {
		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified on the next line.
		$nonce = isset( $_POST[ self::NONCE_FIELD ] ) ? sanitize_text_field( wp_unslash( $_POST[ self::NONCE_FIELD ] ) ) : '';
		if ( ! $nonce || ! wp_verify_nonce( $nonce, self::NONCE_ACTION ) ) {
			return null;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Missing -- verified above.
		$raw_lat = isset( $_POST[ self::FIELD_LAT ] ) ? wp_unslash( $_POST[ self::FIELD_LAT ] ) : '';
		$raw_lng = isset( $_POST[ self::FIELD_LNG ] ) ? wp_unslash( $_POST[ self::FIELD_LNG ] ) : '';
		$raw_acc = isset( $_POST[ self::FIELD_ACCURACY ] ) ? wp_unslash( $_POST[ self::FIELD_ACCURACY ] ) : '';
		// phpcs:enable WordPress.Security.NonceVerification.Missing

		$pin = self::validate_pin( $raw_lat, $raw_lng );
		if ( null === $pin ) {
			return null;
		}

		return array(
			'lat'      => $pin[0],
			'lng'      => $pin[1],
			'accuracy' => self::validate_accuracy( $raw_acc ),
		);
	}

	/* -----------------------------------------------------------------------
	 * Persistence
	 * -------------------------------------------------------------------- */

	/**
	 * Store the checkout pin on the order (and on the user, for next time).
	 *
	 * Hooked on `woocommerce_checkout_create_order` rather than the older
	 * `woocommerce_checkout_update_order_meta`: this runs *before* the order is
	 * first saved, so the meta lands in the same write instead of a second one,
	 * and it uses CRUD, which is what makes it HPOS-safe.
	 *
	 * Wrapped in a try/catch with no rethrow. An exception escaping this hook
	 * aborts the checkout, and nothing about a map pin is worth that.
	 *
	 * @param WC_Order $order Order being created.
	 * @param array    $data  Posted checkout data (unused).
	 * @return void
	 */
	public function save_pin_to_order( $order, $data = array() ) {
		unset( $data );

		try {
			if ( ! $order instanceof WC_Order ) {
				return;
			}

			$pin = $this->read_posted_pin();
			if ( null === $pin ) {
				return;
			}

			$order->update_meta_data( JARZ_WOO_META_LAT, (string) $pin['lat'] );
			$order->update_meta_data( JARZ_WOO_META_LNG, (string) $pin['lng'] );
			// Redundant combined copy: ERPNext reads it when the split pair is absent.
			$order->update_meta_data( JARZ_WOO_META_LOCATION, $pin['lat'] . ',' . $pin['lng'] );

			if ( null !== $pin['accuracy'] ) {
				$order->update_meta_data( JARZ_WOO_META_ACCURACY, (string) $pin['accuracy'] );
			}

			$user_id = $order->get_customer_id();
			if ( $user_id ) {
				$this->store_user_pin( $user_id, $pin );
			}

			/**
			 * A customer pin was captured on an order.
			 *
			 * @param WC_Order $order Order.
			 * @param array    $pin   lat/lng/accuracy.
			 */
			do_action( 'jarz_woo_order_pin_saved', $order, $pin );
		} catch ( Exception $e ) {
			$this->log( 'save_pin_to_order failed: ' . $e->getMessage() );
		} catch ( Throwable $e ) {
			$this->log( 'save_pin_to_order failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Store the pin from the My Account address form on the user.
	 *
	 * This is the half that makes the feature worth having: most orders come from
	 * returning customers, so a pin that only ever lived on one order would have
	 * to be re-dropped every time.
	 *
	 * @param int    $user_id      Customer.
	 * @param string $address_type 'billing' or 'shipping'.
	 * @return void
	 */
	public function save_pin_to_user( $user_id, $address_type = '' ) {
		try {
			$user_id = (int) $user_id;
			if ( ! $user_id ) {
				return;
			}

			$pin = $this->read_posted_pin();
			if ( null === $pin ) {
				return;
			}

			$this->store_user_pin( $user_id, $pin, $address_type );

			/**
			 * A customer pin was saved from the account address form.
			 *
			 * @param int    $user_id      Customer.
			 * @param array  $pin          lat/lng/accuracy.
			 * @param string $address_type Address form it came from.
			 */
			do_action( 'jarz_woo_user_pin_saved', $user_id, $pin, $address_type );
		} catch ( Exception $e ) {
			$this->log( 'save_pin_to_user failed: ' . $e->getMessage() );
		} catch ( Throwable $e ) {
			$this->log( 'save_pin_to_user failed: ' . $e->getMessage() );
		}
	}

	/**
	 * Write user meta.
	 *
	 * Stored twice: once unqualified (the pin we prefill the checkout with) and
	 * once per address type, so editing the billing form does not silently
	 * overwrite a carefully placed shipping pin.
	 *
	 * @param int                                                  $user_id      Customer.
	 * @param array{lat: float, lng: float, accuracy: float|null}  $pin          Pin.
	 * @param string                                               $address_type Optional scope.
	 * @return void
	 */
	private function store_user_pin( $user_id, $pin, $address_type = '' ) {
		update_user_meta( $user_id, JARZ_WOO_USER_META_LAT, (string) $pin['lat'] );
		update_user_meta( $user_id, JARZ_WOO_USER_META_LNG, (string) $pin['lng'] );

		if ( null !== $pin['accuracy'] ) {
			update_user_meta( $user_id, JARZ_WOO_USER_META_ACCURACY, (string) $pin['accuracy'] );
		}

		$type = in_array( $address_type, array( 'billing', 'shipping' ), true ) ? $address_type : '';
		if ( $type ) {
			update_user_meta( $user_id, $type . '_' . JARZ_WOO_USER_META_LAT, (string) $pin['lat'] );
			update_user_meta( $user_id, $type . '_' . JARZ_WOO_USER_META_LNG, (string) $pin['lng'] );
		}
	}

	/**
	 * Read a stored pin for prefill.
	 *
	 * @param int $user_id Customer, 0 for a guest.
	 * @return array{lat: float|null, lng: float|null, accuracy: float|null}
	 */
	public function get_user_pin( $user_id ) {
		$empty = array(
			'lat'      => null,
			'lng'      => null,
			'accuracy' => null,
		);

		$user_id = (int) $user_id;
		if ( ! $user_id ) {
			return $empty;
		}

		$pin = self::validate_pin(
			get_user_meta( $user_id, JARZ_WOO_USER_META_LAT, true ),
			get_user_meta( $user_id, JARZ_WOO_USER_META_LNG, true )
		);
		if ( null === $pin ) {
			return $empty;
		}

		return array(
			'lat'      => $pin[0],
			'lng'      => $pin[1],
			'accuracy' => self::validate_accuracy( get_user_meta( $user_id, JARZ_WOO_USER_META_ACCURACY, true ) ),
		);
	}

	/**
	 * Read the pin off an order, for the admin panel.
	 *
	 * @param WC_Order $order Order.
	 * @return array{lat: float|null, lng: float|null, accuracy: float|null}
	 */
	public static function get_order_pin( $order ) {
		$empty = array(
			'lat'      => null,
			'lng'      => null,
			'accuracy' => null,
		);

		if ( ! $order instanceof WC_Order ) {
			return $empty;
		}

		$pin = self::validate_pin(
			$order->get_meta( JARZ_WOO_META_LAT, true ),
			$order->get_meta( JARZ_WOO_META_LNG, true )
		);
		if ( null === $pin ) {
			return $empty;
		}

		$accuracy = $order->get_meta( JARZ_WOO_META_ACCURACY, true );

		return array(
			'lat'      => $pin[0],
			'lng'      => $pin[1],
			'accuracy' => is_numeric( $accuracy ) ? (float) $accuracy : null,
		);
	}

	/**
	 * Log to the WooCommerce logger, never to the screen.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private function log( $message ) {
		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'jarz-woo-geo' ) );
		}
	}
}
