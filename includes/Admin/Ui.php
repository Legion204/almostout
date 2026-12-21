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
		'success' => 'yes-alt',
		'info'    => 'clock',
		'warning' => 'warning',
		'error'   => 'dismiss',
		'neutral' => 'minus',
	);

	/**
	 * A decorative Dashicon.
	 *
	 * @param string $name Dashicon name without the prefix.
	 * @return string
	 */
	public static function icon( $name ) {
		return '<span class="dashicons dashicons-' . esc_attr( $name ) . '" aria-hidden="true"></span>';
	}

	/**
	 * A status badge. The text carries the meaning; the colour and icon only repeat it.
	 *
	 * @param string $text Text.
	 * @param string $tone success|info|warning|error|neutral.
	 * @param string $icon Dashicon name; default is the tone's own icon.
	 * @return string
	 */
	public static function badge( $text, $tone, $icon = '' ) {
		$icon = '' !== $icon ? $icon : self::BADGE_ICONS[ $tone ];
		return '<span class="almostout-badge is-' . esc_attr( $tone ) . '">' . self::icon( $icon ) . esc_html( $text ) . '</span>';
	}

	/**
	 * Print key figures as a row of cards.
	 *
	 * @param array[] $cards Each: icon, tone (accent|sky|lavender), label, value and note (both escaped HTML), optional class.
	 */
	public static function figures( array $cards ) {
		?>
		<h2 class="screen-reader-text"><?php esc_html_e( 'Key figures', 'almostout' ); ?></h2>
		<dl class="almostout-kpis">
			<?php foreach ( $cards as $card ) : ?>
				<div class="almostout-kpi">
					<dt><span class="almostout-kpi-icon is-<?php echo esc_attr( $card['tone'] ); ?>"><?php echo self::icon( $card['icon'] ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Escaped in icon(). ?></span><?php echo esc_html( $card['label'] ); ?></dt>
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
	 * @param string $icon     Dashicon name, or empty.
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
}
