<?php
/**
 * Small markup helpers shared by the admin pages.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Admin;

defined( 'ABSPATH' ) || exit;

/**
 * Icons, badges, key figures, dates and one-button forms. Everything returned is escaped.
 */
final class Ui {

	const BADGE_ICONS = array(
		'success' => 'check',
		'info'    => 'clock',
		'warning' => 'alert',
		'error'   => 'ban',
		'neutral' => 'minus',
	);

	/**
	 * A decorative icon.
	 *
	 * @param string $name Name of a shape in assets/icons.svg, which Header::open() prints, without "ao-".
	 * @return string
	 */
	public static function icon( $name ) {
		return '<svg class="ao-i" aria-hidden="true" focusable="false"><use href="#ao-' . esc_attr( $name ) . '"/></svg>';
	}

	/**
	 * A status badge. The text carries the meaning; the colour and icon only repeat it.
	 *
	 * @param string $text Text.
	 * @param string $tone success|info|warning|error|neutral.
	 * @param string $icon Icon name; default is the tone's own icon.
	 * @return string
	 */
	public static function badge( $text, $tone, $icon = '' ) {
		$icon = '' !== $icon ? $icon : self::BADGE_ICONS[ $tone ];
		return '<span class="almostout-badge is-' . esc_attr( $tone ) . '">' . self::icon( $icon ) . esc_html( $text ) . '</span>';
	}

	/**
	 * Print the drawing of three jars, from full to almost empty. Decoration only.
	 */
	public static function jars() {
		?>
		<svg class="ao-jars" viewBox="0 0 300 146" aria-hidden="true" focusable="false">
			<?php foreach ( array( array( 10, 49, 80 ), array( 114, 87, 42 ), array( 218, 121, 8 ) ) as $jar ) : ?>
				<g transform="translate(<?php echo (int) $jar[0]; ?> 0)">
					<rect class="ao-jar-lid" x="8" y="22" width="54" height="12" rx="3"/>
					<rect class="ao-jar" x="2" y="38" width="66" height="96" rx="10"/>
					<rect class="<?php echo $jar[2] < 10 ? 'ao-jar-low' : 'ao-jar-fill'; ?>" x="7" y="<?php echo (int) $jar[1]; ?>" width="56" height="<?php echo (int) $jar[2]; ?>" rx="5"/>
				</g>
			<?php endforeach; ?>
			<path class="ao-jar" d="M0 135h300"/>
		</svg>
		<?php
	}

	/**
	 * Print key figures as a row of cards.
	 *
	 * @param array[] $cards Each: label, value and note (both escaped HTML), optional class.
	 */
	public static function figures( array $cards ) {
		?>
		<h2 class="screen-reader-text"><?php esc_html_e( 'Key figures', 'almostout' ); ?></h2>
		<dl class="almostout-kpis">
			<?php foreach ( $cards as $card ) : ?>
				<div class="almostout-kpi">
					<dt><?php echo esc_html( $card['label'] ); ?></dt>
					<dd class="almostout-kpi-value <?php echo esc_attr( isset( $card['class'] ) ? $card['class'] : '' ); ?>"><?php echo $card['value']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?></dd>
					<dd class="almostout-muted"><?php echo $card['note']; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped by the caller. ?></dd>
				</div>
			<?php endforeach; ?>
		</dl>
		<?php
	}

	/**
	 * A UTC datetime as a date in the store timezone.
	 *
	 * @param string $utc UTC datetime.
	 * @return string
	 */
	public static function date( $utc ) {
		return wp_date( get_option( 'date_format' ), strtotime( $utc . ' UTC' ) );
	}

	/**
	 * A form that is just one button, posting to admin-post.php.
	 *
	 * @param string $action   Action, also used for the nonce.
	 * @param string $label    Button label.
	 * @param string $classes  Button classes.
	 * @param string $icon     Icon name, or empty.
	 * @param array  $fields   Extra hidden fields (name => value).
	 * @param bool   $disabled Whether the button is disabled.
	 * @return string
	 */
	public static function post_button( $action, $label, $classes = 'button', $icon = '', array $fields = array(), $disabled = false ) {
		$hidden = '';
		foreach ( array( 'action' => $action ) + $fields as $name => $value ) {
			$hidden .= '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( $value ) . '">';
		}
		return sprintf(
			'<form method="post" action="%1$s" class="almostout-inline-form">%2$s%3$s<button type="submit" class="%4$s"%5$s>%6$s%7$s</button></form>',
			esc_url( admin_url( 'admin-post.php' ) ),
			$hidden,
			wp_nonce_field( $action, '_wpnonce', false, false ),
			esc_attr( $classes ),
			$disabled ? ' disabled' : '',
			'' !== $icon ? self::icon( $icon ) : '',
			esc_html( $label )
		);
	}

	/**
	 * A notice with an icon. WordPress moves it under the page title.
	 *
	 * @param string $tone        success|info|warning|error.
	 * @param string $message     Message, not escaped.
	 * @param bool   $dismissible Whether it can be closed.
	 * @return string Escaped HTML.
	 */
	public static function notice( $tone, $message, $dismissible = true ) {
		$icon = in_array( $tone, array( 'warning', 'error' ), true ) ? 'alert' : ( 'success' === $tone ? 'check' : 'info' );
		return '<div class="notice notice-' . esc_attr( $tone ) . ( $dismissible ? ' is-dismissible' : '' ) . ' ao-note">' . self::icon( $icon ) . '<p>' . esc_html( $message ) . '</p></div>';
	}
}
