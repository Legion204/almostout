<?php
/**
 * One-click unsubscribe without login.
 *
 * @package AlmostOut
 */

namespace AlmostOut\Frontend;

use AlmostOut\Repository\Contacts;
use AlmostOut\Repository\Events;
use AlmostOut\Repository\UnsubscribeTokens;

defined( 'ABSPATH' ) || exit;

/**
 * GET shows a confirmation page with a button (so link scanners cannot unsubscribe people);
 * POST unsubscribes. Mail apps use RFC 8058 one-click POST (List-Unsubscribe=One-Click).
 * The secret token in the URL is the authorisation; no login, no customer data shown.
 */
final class Unsubscribe {

	/**
	 * Register hooks.
	 */
	public function register() {
		add_action( 'template_redirect', array( $this, 'maybe_handle' ), 1 );
	}

	/**
	 * Read the token from the request.
	 *
	 * @return string
	 */
	private function token() {
		// phpcs:disable WordPress.Security.NonceVerification -- The secret token is the authorisation; RFC 8058 one-click POSTs cannot carry a nonce.
		if ( isset( $_POST['token'] ) ) {
			return sanitize_text_field( wp_unslash( $_POST['token'] ) );
		}
		if ( isset( $_GET[ Urls::UNSUBSCRIBE_VAR ] ) ) {
			return sanitize_text_field( wp_unslash( $_GET[ Urls::UNSUBSCRIBE_VAR ] ) );
		}
		// phpcs:enable WordPress.Security.NonceVerification
		return '';
	}

	/**
	 * Handle the request if it is ours.
	 */
	public function maybe_handle() {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Routing check only.
		if ( ! isset( $_GET[ Urls::UNSUBSCRIBE_VAR ] ) ) {
			return;
		}
		$this->no_cache();

		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';
		$result = $this->handle( $method, $this->token() );

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- See token().
		if ( 'POST' === $method && isset( $_POST['List-Unsubscribe'] ) ) {
			status_header( 'invalid' === $result ? 400 : 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			echo 'invalid' === $result ? 'Invalid link' : 'Unsubscribed';
			exit;
		}

		$this->render( $result );
		exit;
	}

	/**
	 * Core logic (testable without exiting).
	 *
	 * @param string $method HTTP method.
	 * @param string $token  Raw token.
	 * @return string confirm|done|invalid
	 */
	public function handle( $method, $token ) {
		$contact_id = ( new UnsubscribeTokens() )->find_contact_id( $token );
		if ( ! $contact_id ) {
			return 'invalid';
		}
		if ( 'POST' !== $method ) {
			return 'confirm';
		}
		$contacts = new Contacts();
		if ( ! $contacts->find( $contact_id ) ) {
			return 'invalid';
		}
		$contacts->unsubscribe( $contact_id );
		\AlmostOut\Scheduler::instance()->schedule_contact( (int) $contact_id );
		Events::log( Events::UNSUBSCRIBED, array( 'contact_id' => $contact_id ) );
		/**
		 * Fires after a contact unsubscribed.
		 *
		 * @param int $contact_id Contact ID.
		 */
		do_action( 'almostout_unsubscribed', $contact_id );
		return 'done';
	}

	/**
	 * Prevent caching and indexing; do not leak the token via Referer.
	 */
	private function no_cache() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- Standard cache-plugin constant.
		}
		nocache_headers();
		header( 'X-Robots-Tag: noindex, nofollow' );
		header( 'Referrer-Policy: no-referrer' );
	}

	/**
	 * Render the page.
	 *
	 * @param string $state confirm|done|invalid.
	 */
	private function render( $state ) {
		status_header( 'invalid' === $state ? 404 : 200 );
		wc_get_template(
			'unsubscribe.php',
			array(
				'state'      => $state,
				'token'      => $this->token(),
				'action_url' => isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '',
				'shop_url'   => wc_get_page_permalink( 'shop' ),
			),
			'almostout/',
			ALMOSTOUT_DIR . 'templates/'
		);
	}
}
