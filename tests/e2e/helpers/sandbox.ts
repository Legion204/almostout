/**
 * Helpers that talk to the e2e sandbox (never the dev site).
 */
import { execFileSync } from 'node:child_process';
import fs from 'node:fs';
import path from 'node:path';

export const E2E_DIR = path.resolve( __dirname, '..' );
// A second sandbox (another ALMOSTOUT_E2E_PORT and ALMOSTOUT_E2E_DB) can run beside the first one.
const PORT = process.env.ALMOSTOUT_E2E_PORT || '8890';
export const BASE = `http://127.0.0.1:${ PORT }`;
export const SANDBOX_DB = process.env.ALMOSTOUT_E2E_DB || 'wordpress_almostout_e2e';
export const ARTIFACTS = path.join( E2E_DIR, '.artifacts', '8890' === PORT ? '' : PORT );
export const MAIL_DIR = path.join( ARTIFACTS, 'mail' );
export const SHOTS = path.join( ARTIFACTS, 'screenshots' );
export const ADMIN = { user: 'qa_admin', pass: 'qa-admin-pass' };

/** WP-CLI against the sandbox (bin/sandbox.sh refuses any database not ending in _e2e). */
export function wp( ...args: string[] ): string {
	return execFileSync( path.join( E2E_DIR, 'bin/sandbox.sh' ), [ 'wp', ...args ], {
		encoding: 'utf8',
		stdio: [ 'ignore', 'pipe', 'pipe' ],
	} ).trim();
}

/** Run PHP in the sandbox. The code must `echo wp_json_encode( ... );` */
export function php<T = any>( code: string ): T {
	const out = wp( 'eval', code );
	try {
		return JSON.parse( out.split( '\n' ).pop() as string );
	} catch ( e ) {
		throw new Error( `Sandbox PHP did not return JSON:\n${ out }` );
	}
}

/** Run due AlmostOut background jobs for the given hooks (as WP-Cron would). */
export function runJobs( hooks: string ): string {
	return wp( 'action-scheduler', 'run', `--hooks=${ hooks }`, '--group=almostout', '--force' );
}

/**
 * Action Scheduler marks its posts-to-tables migration "incomplete" whenever any plugin is
 * deactivated, and a queued migration job sets it back. A live site runs that job within a
 * minute; the sandbox has WP-Cron and the async runner off, so do that work here.
 * Until it runs, AS uses its hybrid store, which rejects `--group=almostout` claims.
 */
export function asMigrationStatus(): string {
	return php<string>( `echo wp_json_encode( (string) get_option( 'action_scheduler_migration_status', '' ) );` );
}

export function completeAsMigration(): void {
	wp( 'action-scheduler', 'migrate' ); // Same work as the queued migration job, run now.
	const status = asMigrationStatus();
	if ( status !== 'complete' ) {
		throw new Error( `Action Scheduler migration did not complete (status: ${ status })` );
	}
}

export type Mail = { to: string[]; subject: string; message: string; headers: string[]; time: number; file: string };

/** Emails captured by the sandbox (nothing is really sent). */
export function mailsTo( email: string ): Mail[] {
	if ( ! fs.existsSync( MAIL_DIR ) ) {
		return [];
	}
	return fs
		.readdirSync( MAIL_DIR )
		.filter( ( f ) => f.endsWith( '.json' ) )
		.map( ( f ) => ( { ...JSON.parse( fs.readFileSync( path.join( MAIL_DIR, f ), 'utf8' ) ), file: f } ) )
		.filter( ( m: Mail ) => m.to.some( ( t ) => t.toLowerCase().includes( email.toLowerCase() ) ) )
		.sort( ( a: Mail, b: Mail ) => a.time - b.time );
}

/** A unique, obviously fake address for this run. */
export function uniqueEmail( tag: string ): string {
	return `qa-${ tag }-${ Date.now() }@example.test`;
}

/** Create a published simple product WITHOUT refill days (the test sets them in the admin). */
export function createProduct( name: string, price = '250' ): number {
	return php<number>( `
		$p = new WC_Product_Simple();
		$p->set_name( ${ JSON.stringify( name ) } );
		$p->set_regular_price( ${ JSON.stringify( price ) } );
		$p->set_status( 'publish' );
		$p->set_manage_stock( false );
		$p->set_stock_status( 'instock' );
		$p->save();
		echo wp_json_encode( $p->get_id() );
	` );
}

/** Everything AlmostOut knows about one customer, plus their AlmostOut jobs. */
export type State = {
	contact: any;
	reminders: any[];
	items: any[];
	actions: { action_id: string; hook: string; status: string; args: string; scheduled_date_gmt: string }[];
	order_results: any[];
};

export function stateFor( email: string ): State {
	return php<State>( `
		global $wpdb;
		$c = ( new \\AlmostOut\\Repository\\Contacts() )->find_by_email( ${ JSON.stringify( email ) } );
		$out = array( 'contact' => $c, 'reminders' => array(), 'items' => array(), 'actions' => array(), 'order_results' => array() );
		if ( $c ) {
			$out['reminders'] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY id', \\AlmostOut\\Install::table( 'reminders' ), $c->id ) );
			$out['items']     = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY id', \\AlmostOut\\Install::table( 'reminder_items' ), $c->id ) );
			$out['order_results'] = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE contact_id = %d ORDER BY id', \\AlmostOut\\Install::table( 'order_results' ), $c->id ) );
			foreach ( $out['reminders'] as $r ) {
				$rows = $wpdb->get_results( $wpdb->prepare(
					"SELECT a.action_id, a.hook, a.status, a.args, a.scheduled_date_gmt FROM {$wpdb->prefix}actionscheduler_actions a
					 INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id
					 WHERE g.slug = 'almostout' AND a.args = %s ORDER BY a.action_id",
					wp_json_encode( array( (int) $r->id ) )
				) );
				$out['actions'] = array_merge( $out['actions'], $rows );
			}
		}
		echo wp_json_encode( $out );
	` );
}

/** Fast setup (no UI): refill days on a product. */
export function setRefillDaysDirect( productId: number, days: number ) {
	php( `$p = wc_get_product( ${ productId } ); $p->update_meta_data( '_almostout_refill_days', ${ days } ); $p->save(); echo wp_json_encode( true );` );
}

export function setStock( productId: number, status: 'instock' | 'outofstock' ) {
	php( `$p = wc_get_product( ${ productId } ); $p->set_stock_status( '${ status }' ); $p->save(); echo wp_json_encode( true );` );
}

/**
 * Fast setup (no UI): a completed guest order, processed by AlmostOut the way the
 * background job does it. Returns the order ID.
 */
export function seedCompletedOrder( o: { email: string; first: string; last?: string; phone?: string; productId: number; qty?: number } ): number {
	return php<number>( `
		$order = wc_create_order();
		$order->add_product( wc_get_product( ${ o.productId } ), ${ o.qty ?? 1 } );
		$order->set_billing_email( ${ JSON.stringify( o.email ) } );
		$order->set_billing_first_name( ${ JSON.stringify( o.first ) } );
		$order->set_billing_last_name( ${ JSON.stringify( o.last ?? 'Tester' ) } );
		$order->set_billing_phone( ${ JSON.stringify( o.phone ?? '' ) } );
		$order->set_billing_country( 'BD' );
		$order->set_payment_method( 'cod' );
		$order->calculate_totals();
		$order->save();
		$order->update_status( 'completed' );
		\\AlmostOut\\Scheduler::instance()->process_order( $order->get_id() );
		echo wp_json_encode( $order->get_id() );
	` );
}

/** Only AlmostOut emails (reminder / follow-up), not WooCommerce's order emails. */
export function almostoutMailsTo( email: string ): Mail[] {
	return mailsTo( email ).filter( ( m ) => m.message.includes( 'almostout_reorder=' ) );
}

/** Pending AlmostOut jobs for a reminder, by plain SQL (works while the plugin is inactive). */
export function pendingJobs( reminderId: number ): number {
	return php<number>( `
		global $wpdb;
		echo wp_json_encode( (int) $wpdb->get_var( $wpdb->prepare(
			"SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions a INNER JOIN {$wpdb->prefix}actionscheduler_groups g ON g.group_id = a.group_id
			 WHERE g.slug = 'almostout' AND a.status = 'pending' AND a.args = %s",
			wp_json_encode( array( ${ reminderId } ) )
		) ) );
	` );
}
