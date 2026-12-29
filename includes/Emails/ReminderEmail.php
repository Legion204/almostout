<?php
/**
 * Refill reminder email (no discount).
 *
 * @package AlmostOut
 */

namespace AlmostOut\Emails;

defined( 'ABSPATH' ) || exit;

/**
 * WooCommerce email sent a few days before the customer is expected to run out.
 * Subject, heading and body are editable in WooCommerce > Settings > Emails.
 */
class ReminderEmail extends \WC_Email {

	/**
	 * Data for the current send.
	 *
	 * @var array
	 */
	protected $almostout_data = array();

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->customer_email = true;
		$this->template_base  = ALMOSTOUT_DIR . 'templates/';
		$this->template_html  = 'emails/almostout-reminder.php';
		$this->template_plain = 'emails/plain/almostout-reminder.php';
		$this->placeholders   = array(
			'{first_name}' => '',
			'{products}'   => '',
			'{discount}'   => '',
		);
		$this->setup();

		parent::__construct();
	}

	/**
	 * ID, title and description (overridden by the follow-up email).
	 */
	protected function setup() {
		$this->id          = 'almostout_reminder';
		$this->title       = __( 'AlmostOut: refill reminder', 'almostout' );
		$this->description = __( 'Sent a few days before a customer is likely to run out of a product they bought from you, only if they agreed to reminders. Contains a one-tap reorder link and no discount.', 'almostout' );
	}

	/**
	 * Default subject.
	 *
	 * @return string
	 */
	public function get_default_subject() {
		return __( '{first_name}, running low on {products}?', 'almostout' );
	}

	/**
	 * Default heading.
	 *
	 * @return string
	 */
	public function get_default_heading() {
		return __( 'Almost out? Reorder in one tap', 'almostout' );
	}

	/**
	 * Default body text.
	 *
	 * @return string
	 */
	public function get_default_body() {
		return __( 'Based on when your order arrived, you may be running low on the items below. If you would like more, the button below puts the same items in your cart so you can check out in a moment.', 'almostout' );
	}

	/**
	 * Body text (editable).
	 *
	 * @return string
	 */
	public function get_body() {
		return $this->format_string( $this->get_option( 'body', $this->get_default_body() ) );
	}

	/**
	 * Settings fields: standard ones plus an editable body.
	 */
	public function init_form_fields() {
		parent::init_form_fields();
		$fields = array();
		foreach ( $this->form_fields as $key => $field ) {
			$fields[ $key ] = $field;
			if ( 'heading' === $key ) {
				$fields['body'] = array(
					'title'       => __( 'Body text', 'almostout' ),
					'description' => __( 'Shown above the list of products. Placeholders: {first_name}, {products}, {discount}, {site_title}.', 'almostout' ),
					'css'         => 'width:400px; height: 90px;',
					'placeholder' => $this->get_default_body(),
					'type'        => 'textarea',
					'default'     => $this->get_default_body(),
					'desc_tip'    => true,
				);
			}
		}
		$this->form_fields = $fields;
	}

	/**
	 * Send for a reminder.
	 *
	 * @param array $data Keys: recipient, first_name, items, reorder_url, unsubscribe_url.
	 * @return bool
	 */
	public function trigger( array $data ) {
		$this->setup_locale();
		$this->almostout_data = $this->normalize( $data );
		$this->recipient      = (string) $this->almostout_data['recipient'];
		$this->set_placeholders();

		$sent = false;
		if ( $this->is_enabled() && $this->get_recipient() ) {
			add_action( 'phpmailer_init', array( __CLASS__, 'guard_list_unsubscribe' ), PHP_INT_MAX );
			try {
				$sent = (bool) $this->send( $this->get_recipient(), $this->get_subject(), $this->get_content(), $this->get_headers(), $this->get_attachments() );
			} finally {
				remove_action( 'phpmailer_init', array( __CLASS__, 'guard_list_unsubscribe' ), PHP_INT_MAX );
			}
		}
		$this->restore_locale();
		return $sent;
	}

	/**
	 * Fill placeholders. Without a first name, the name is left out of the sentence:
	 * "{first_name}, running low?" becomes "Running low?" and "Hi {first_name}," becomes "Hi,".
	 *
	 * @param mixed $text   Text with placeholders.
	 * @return string
	 */
	public function format_string( $text ) {
		$text = (string) $text;
		if ( isset( $this->placeholders['{first_name}'] ) && '' === $this->placeholders['{first_name}'] ) {
			$text = self::drop_first_name( $text );
		}
		return parent::format_string( $text );
	}

	/**
	 * Remove {first_name} and the punctuation that only made sense with a name.
	 *
	 * @param string $text Text with placeholders.
	 * @return string
	 */
	public static function drop_first_name( $text ) {
		if ( false === strpos( $text, '{first_name}' ) ) {
			return $text;
		}
		// At the start of the text or of a sentence: drop it with its comma, then capitalise.
		$text = preg_replace_callback(
			'/(^|[.!?]\s+)\{first_name\}[,:]?\s*(\p{Ll})?/u',
			static function ( $m ) {
				$letter = isset( $m[2] ) ? $m[2] : '';
				return $m[1] . ( function_exists( 'mb_strtoupper' ) ? mb_strtoupper( $letter, 'UTF-8' ) : strtoupper( $letter ) );
			},
			$text
		);
		// Anywhere else ("Hi {first_name},"): drop it with the space before it.
		return preg_replace( '/[ \t]*\{first_name\}/u', '', $text );
	}

	/**
	 * Fill placeholders from the current data.
	 */
	protected function set_placeholders() {
		$names = wp_list_pluck( $this->almostout_data['items'], 'name' );

		$this->placeholders['{first_name}'] = (string) $this->almostout_data['first_name'];
		$this->placeholders['{products}']   = self::product_list( $names );
		$this->placeholders['{discount}']   = (string) $this->almostout_data['coupon_amount'];
	}

	/**
	 * "A", "A and B", "A, B and 2 more".
	 *
	 * @param string[] $names Names.
	 * @return string
	 */
	public static function product_list( array $names ) {
		$names = array_values( $names );
		$count = count( $names );
		if ( 0 === $count ) {
			return '';
		}
		if ( 1 === $count ) {
			return $names[0];
		}
		if ( 2 === $count ) {
			/* translators: 1: product name, 2: product name */
			return sprintf( __( '%1$s and %2$s', 'almostout' ), $names[0], $names[1] );
		}
		/* translators: 1: product name, 2: product name, 3: number of other products */
		return sprintf( _n( '%1$s, %2$s and %3$d more', '%1$s, %2$s and %3$d more', $count - 2, 'almostout' ), $names[0], $names[1], $count - 2 );
	}

	/**
	 * Normalise data and turn products into plain rows for the template.
	 *
	 * @param array $data Raw data.
	 * @return array
	 */
	protected function normalize( array $data ) {
		$data               = wp_parse_args(
			$data,
			array(
				'recipient'       => '',
				'first_name'      => '',
				'items'           => array(),
				'reorder_url'     => home_url( '/' ),
				'unsubscribe_url' => '',
				'coupon_code'     => '',
				'coupon_expires'  => '',
				'coupon_amount'   => '',
				'consented'       => null,
			)
		);
		$data['first_name'] = trim( wp_strip_all_tags( (string) $data['first_name'] ) );

		$items = array();
		foreach ( (array) $data['items'] as $row ) {
			if ( isset( $row['product'] ) && $row['product'] instanceof \WC_Product ) {
				$image   = wp_get_attachment_image_src( $row['product']->get_image_id(), 'thumbnail' );
				$items[] = array(
					'name'      => wp_strip_all_tags( $row['product']->get_name() ),
					'quantity'  => isset( $row['quantity'] ) ? (int) $row['quantity'] : 1,
					'image_url' => $image ? $image[0] : '',
				);
			} elseif ( isset( $row['name'] ) ) {
				$items[] = array(
					'name'      => (string) $row['name'],
					'quantity'  => isset( $row['quantity'] ) ? (int) $row['quantity'] : 1,
					'image_url' => isset( $row['image_url'] ) ? (string) $row['image_url'] : '',
				);
			}
		}
		$data['items'] = $items;
		return $data;
	}

	/**
	 * Sample data for WooCommerce's email preview.
	 *
	 * @return array
	 */
	protected function preview_data() {
		return $this->normalize(
			array(
				'recipient'       => get_option( 'admin_email' ),
				'first_name'      => __( 'Sam', 'almostout' ),
				'items'           => array(
					array(
						'name'     => __( 'Pure Ghee 500g', 'almostout' ),
						'quantity' => 1,
					),
					array(
						'name'     => __( 'Wildflower Honey 250g', 'almostout' ),
						'quantity' => 2,
					),
				),
				'reorder_url'     => home_url( '/' ),
				'unsubscribe_url' => home_url( '/' ),
				'coupon_code'     => \AlmostOut\Settings::get( 'coupon_prefix' ) . '-SAMPLE',
				'coupon_expires'  => wp_date( get_option( 'date_format' ), time() + WEEK_IN_SECONDS ),
				'coupon_amount'   => '10%',
			)
		);
	}

	/**
	 * Why the customer gets this email, shown above the unsubscribe link.
	 *
	 * @return string
	 */
	protected function reason_text() {
		$consented = $this->almostout_data['consented'];
		if ( null === $consented ) {
			$consented = \AlmostOut\Domain\ContactStatus::MODE_OPT_IN === \AlmostOut\Domain\ContactStatus::mode();
		}
		return $consented
			? __( 'You are getting this because you asked to be reminded when you might be running low.', 'almostout' )
			: __( 'You are getting this because you ordered these products from us.', 'almostout' );
	}

	/**
	 * The shop's base colour for emails. WooCommerce keeps colours that are being tried out
	 * in its email preview in transients.
	 *
	 * @return string Hex colour.
	 */
	private static function base_color() {
		$color = apply_filters( 'woocommerce_is_email_preview', false ) ? get_transient( 'woocommerce_email_base_color' ) : ''; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- WooCommerce core hook.
		$color = sanitize_hex_color( $color ? $color : get_option( 'woocommerce_email_base_color' ) );
		return $color ? $color : '#720eec';
	}

	/**
	 * Black or white, whichever is easier to read on a colour (WCAG contrast, at least 4.5 to 1).
	 *
	 * @param string $color Hex colour.
	 * @return string
	 */
	public static function text_on( $color ) {
		$light = 0;
		foreach ( array_combine( array( 'R', 'G', 'B' ), array( 0.2126, 0.7152, 0.0722 ) ) as $channel => $weight ) {
			$value  = wc_rgb_from_hex( $color )[ $channel ] / 255;
			$light += $weight * ( $value <= 0.04045 ? $value / 12.92 : pow( ( $value + 0.055 ) / 1.055, 2.4 ) );
		}
		return $light > 0.179 ? '#000000' : '#ffffff';
	}

	/**
	 * Template arguments.
	 *
	 * @param bool $plain_text Plain text.
	 * @return array
	 */
	protected function template_args( $plain_text ) {
		if ( empty( $this->almostout_data['items'] ) ) {
			$this->almostout_data = $this->preview_data();
			$this->set_placeholders();
		}
		return array(
			'email_heading'      => $this->get_heading(),
			'body'               => $this->get_body(),
			'first_name'         => $this->placeholders['{first_name}'],
			'items'              => $this->almostout_data['items'],
			'reorder_url'        => $this->almostout_data['reorder_url'],
			'unsubscribe_url'    => $this->almostout_data['unsubscribe_url'],
			'coupon_code'        => $this->almostout_data['coupon_code'],
			'coupon_expires'     => $this->almostout_data['coupon_expires'],
			'coupon_amount'      => $this->almostout_data['coupon_amount'],
			'additional_content' => $this->get_additional_content(),
			'reason_text'        => $this->reason_text(),
			'button_color'       => self::base_color(),
			'button_text_color'  => self::text_on( self::base_color() ),
			'sent_to_admin'      => false,
			'plain_text'         => $plain_text,
			'email'              => $this,
		);
	}

	/**
	 * HTML content.
	 *
	 * @return string
	 */
	public function get_content_html() {
		return wc_get_template_html( $this->template_html, $this->template_args( false ), '', $this->template_base );
	}

	/**
	 * Plain content.
	 *
	 * @return string
	 */
	public function get_content_plain() {
		return wc_get_template_html( $this->template_plain, $this->template_args( true ), '', $this->template_base );
	}

	/**
	 * Option set when List-Unsubscribe headers had to be dropped because of the mail transport.
	 */
	const HEADER_DROPPED_OPTION = 'almostout_list_unsubscribe_dropped';

	/**
	 * When WordPress sends through PHP mail(), PHPMailer RFC 2047-encodes any header longer
	 * than about 53 characters, which turns the List-Unsubscribe URL into something mail apps
	 * cannot use. In that case drop both headers rather than send a broken one; the
	 * unsubscribe link in the email body still works. SMTP transports are unaffected.
	 *
	 * @param \PHPMailer\PHPMailer\PHPMailer $phpmailer Mailer.
	 */
	public static function guard_list_unsubscribe( $phpmailer ) {
		$value = null;
		foreach ( $phpmailer->getCustomHeaders() as $pair ) {
			if ( 'List-Unsubscribe' === $pair[0] ) {
				$value = trim( (string) $pair[1] );
			}
		}
		if ( null === $value ) {
			return;
		}
		if ( self::header_survives( $phpmailer->Mailer, $value ) ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- PHPMailer property.
			delete_option( self::HEADER_DROPPED_OPTION );
			return;
		}
		$phpmailer->clearCustomHeader( 'List-Unsubscribe' );
		$phpmailer->clearCustomHeader( 'List-Unsubscribe-Post' );
		update_option( self::HEADER_DROPPED_OPTION, time(), false );
	}

	/**
	 * Whether PHPMailer will send this header value unencoded.
	 *
	 * @param string $mailer PHPMailer transport (mail, smtp, sendmail, qmail).
	 * @param string $value  Header value.
	 * @return bool
	 */
	public static function header_survives( $mailer, $value ) {
		$limit = 'mail' === $mailer ? 63 : 998;
		// PHPMailer reserves room for "=?us-ascii?Q?...?=" (8 + charset length).
		return strlen( $value ) <= $limit - 16;
	}

	/**
	 * Headers, plus one-click unsubscribe headers (RFC 8058) for mail apps.
	 *
	 * @return string
	 */
	public function get_headers() {
		$headers = parent::get_headers();
		$url     = isset( $this->almostout_data['unsubscribe_url'] ) ? (string) $this->almostout_data['unsubscribe_url'] : '';
		if ( '' !== $url ) {
			$headers .= 'List-Unsubscribe: <' . esc_url_raw( $url ) . ">\r\n";
			$headers .= "List-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n";
		}
		return $headers;
	}
}
