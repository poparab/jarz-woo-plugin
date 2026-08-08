<?php
/**
 * Bilingual strings (English + Egyptian Arabic) with an RTL helper.
 *
 * WHY THIS EXISTS RATHER THAN JUST `__()`
 * ---------------------------------------
 * WordPress translation needs a compiled binary `.mo` file per locale. A plugin
 * shipped as source into a repo cannot carry a meaningful one, and "we'll
 * generate the .mo later" is how a store ends up serving English to Arabic
 * customers for a year.
 *
 * So every customer-facing string is declared here in both languages and looked
 * up by key. `__()` is still called with the English text as the msgid, so if
 * proper `.mo` files are ever added they transparently take over -- but the
 * Arabic works today, with no build step.
 *
 * Locale detection is deliberately loose (`ar` prefix): Egyptian stores run
 * `ar`, `ar_EG`, `ary` and occasionally a custom locale, and the cost of getting
 * it wrong is asymmetric -- Arabic shown to an English reader is confusing,
 * English shown to an Arabic reader is unusable.
 *
 * @package Jarz_Woo
 */

defined( 'ABSPATH' ) || exit;

/**
 * String table + direction helpers.
 */
class Jarz_Woo_I18n {

	/**
	 * English / Egyptian-Arabic pairs, keyed.
	 *
	 * The Arabic is colloquial-leaning Modern Standard: what a Cairo customer
	 * reads without effort, not textbook fusha.
	 *
	 * @return array<string, array{en: string, ar: string}>
	 */
	private static function table() {
		return array(
			// E1 -- map pin picker.
			'pin_section_title'   => array(
				'en' => 'Pin your location on the map (optional)',
				'ar' => 'حدد موقعك على الخريطة (اختياري)',
			),
			'pin_section_help'    => array(
				'en' => 'This helps the courier find you faster. Your written address is still what we deliver to.',
				'ar' => 'ده يساعد المندوب يوصلك أسرع. العنوان المكتوب هو الأساس في التوصيل.',
			),
			'pin_use_my_location' => array(
				'en' => 'Use my current location',
				'ar' => 'استخدم موقعي الحالي',
			),
			'pin_locating'        => array(
				'en' => 'Finding your location…',
				'ar' => 'جاري تحديد موقعك…',
			),
			'pin_drag_hint'       => array(
				'en' => 'Tap the map or drag the marker to move the pin.',
				'ar' => 'اضغط على الخريطة أو اسحب المؤشر لتحريك الدبوس.',
			),
			'pin_clear'           => array(
				'en' => 'Remove pin',
				'ar' => 'إزالة الدبوس',
			),
			'pin_saved'           => array(
				'en' => 'Location pinned',
				'ar' => 'تم تحديد الموقع',
			),
			'pin_none'            => array(
				'en' => 'No pin yet',
				'ar' => 'لم يتم تحديد موقع',
			),
			'pin_denied'          => array(
				'en' => 'We could not read your location. You can still drag the pin by hand.',
				'ar' => 'مش قادرين نقرأ موقعك. يمكنك تحريك الدبوس يدويًا.',
			),
			'pin_unsupported'     => array(
				'en' => 'This browser cannot share your location. Drag the pin instead.',
				'ar' => 'المتصفح مش بيسمح بمشاركة الموقع. حرك الدبوس يدويًا.',
			),
			'pin_map_failed'      => array(
				'en' => 'The map could not load. This does not affect your order.',
				'ar' => 'الخريطة ما اتحملتش. ده مش بيأثر على الأوردر.',
			),
			'pin_accuracy'        => array(
				'en' => 'Accuracy: about %s m',
				'ar' => 'دقة الموقع: حوالي %s متر',
			),

			// E2 -- order statuses.
			'status_ofd'          => array(
				'en' => 'Out for delivery',
				'ar' => 'في الطريق إليك',
			),
			'status_failed'       => array(
				'en' => 'Delivery attempt failed',
				'ar' => 'محاولة التوصيل لم تنجح',
			),

			// E3 -- tracking.
			'track_button'        => array(
				'en' => 'Track your order',
				'ar' => 'تتبع أوردرك',
			),
			'track_email_intro'   => array(
				'en' => 'Follow your order live:',
				'ar' => 'اتابع أوردرك مباشرة:',
			),
			'track_whatsapp_send' => array(
				'en' => 'Send tracking link on WhatsApp',
				'ar' => 'ابعت لينك التتبع على واتساب',
			),
			'track_share'         => array(
				'en' => 'Share on WhatsApp',
				'ar' => 'شارك على واتساب',
			),
			'whatsapp_message'    => array(
				'en' => 'Hello %1$s, you can follow order #%2$s live here: %3$s',
				'ar' => 'أهلاً %1$s، تقدر تتابع أوردر رقم %2$s من هنا: %3$s',
			),

			// E2 emails.
			'email_ofd_subject'   => array(
				'en' => 'Your order #{order_number} is out for delivery',
				'ar' => 'أوردرك رقم {order_number} في الطريق إليك',
			),
			'email_ofd_heading'   => array(
				'en' => 'Your order is on its way',
				'ar' => 'أوردرك في الطريق',
			),
			'email_ofd_body'      => array(
				'en' => 'Our courier is on the way with your order. Please keep your phone nearby.',
				'ar' => 'المندوب في الطريق ومعاه أوردرك. خلي موبايلك جانبك لو سمحت.',
			),
			'email_failed_subject' => array(
				'en' => 'We could not deliver order #{order_number} today',
				'ar' => 'مقدرناش نوصّل أوردر رقم {order_number} النهاردة',
			),
			'email_failed_heading' => array(
				'en' => 'We will try again',
				'ar' => 'هنحاول تاني',
			),
			'email_failed_body'   => array(
				'en' => 'Today\'s delivery attempt did not succeed. Your order is still with us and we will try again. Our team may call you to agree a new time.',
				'ar' => 'محاولة التوصيل النهاردة ما نجحتش. أوردرك لسه معانا وهنحاول تاني، وممكن فريقنا يكلمك لتحديد وقت جديد.',
			),
		);
	}

	/**
	 * Whether to render Arabic.
	 *
	 * @return bool
	 */
	public static function is_arabic() {
		$locale = function_exists( 'determine_locale' ) ? determine_locale() : get_locale();
		$locale = strtolower( (string) $locale );

		/**
		 * Force the language of this plugin's own strings.
		 *
		 * @param bool   $is_arabic Detected value.
		 * @param string $locale    Resolved locale.
		 */
		return (bool) apply_filters( 'jarz_woo_is_arabic', 0 === strpos( $locale, 'ar' ) || 0 === strpos( $locale, 'ary' ), $locale );
	}

	/**
	 * Whether the UI should be laid out right-to-left.
	 *
	 * `is_rtl()` covers a properly configured Arabic site; the Arabic check is the
	 * fallback for a store running an English admin locale with an Arabic front end.
	 *
	 * @return bool
	 */
	public static function is_rtl() {
		return (bool) apply_filters( 'jarz_woo_is_rtl', ( function_exists( 'is_rtl' ) && is_rtl() ) || self::is_arabic() );
	}

	/**
	 * Look up a string.
	 *
	 * @param string $key     Table key.
	 * @param string $fallback Returned verbatim when the key is unknown.
	 * @return string
	 */
	public static function t( $key, $fallback = '' ) {
		$table = self::table();
		if ( ! isset( $table[ $key ] ) ) {
			return $fallback;
		}

		$english = $table[ $key ]['en'];

		if ( ! self::is_arabic() ) {
			// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- msgid is a constant per key.
			return __( $english, 'jarz-woo' );
		}

		/*
		 * A real .mo file, if one is ever shipped, wins over the built-in table:
		 * a translator's wording beats a developer's. `__()` returning something
		 * other than the msgid is the signal that a translation exists.
		 */
		// phpcs:ignore WordPress.WP.I18n.NonSingularStringLiteralText -- msgid is a constant per key.
		$translated = __( $english, 'jarz-woo' );
		if ( $translated !== $english ) {
			return $translated;
		}

		return $table[ $key ]['ar'];
	}

	/**
	 * Every string the front-end JavaScript needs, ready for wp_localize_script.
	 *
	 * @return array<string, string>
	 */
	public static function js_strings() {
		$keys = array(
			'pin_use_my_location',
			'pin_locating',
			'pin_drag_hint',
			'pin_clear',
			'pin_saved',
			'pin_none',
			'pin_denied',
			'pin_unsupported',
			'pin_map_failed',
			'pin_accuracy',
		);

		$out = array();
		foreach ( $keys as $key ) {
			$out[ $key ] = self::t( $key );
		}
		return $out;
	}
}
