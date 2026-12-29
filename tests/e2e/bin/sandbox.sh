#!/usr/bin/env bash
# AlmostOut e2e sandbox.
#
# Runs this site's existing WordPress + WooCommerce files (nothing is reinstalled) on a
# second PHP web server, against a COPY of the development database. The development
# database and wp-config.php are never modified.
#
#   tests/e2e/bin/sandbox.sh create   # copy the dev DB into the sandbox DB and prepare it
#   tests/e2e/bin/sandbox.sh start    # start the sandbox server (http://127.0.0.1:8890)
#   tests/e2e/bin/sandbox.sh stop     # stop it
#   tests/e2e/bin/sandbox.sh wp ...   # WP-CLI against the sandbox
#   ALMOSTOUT_E2E_PORT=8891 ALMOSTOUT_E2E_DB=wordpress_almostout_2_e2e tests/e2e/bin/sandbox.sh create
#                                     # a second sandbox, to run half of the specs beside the first
#   tests/e2e/bin/sandbox.sh destroy  # stop the server and drop the sandbox DB
set -euo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
E2E="$(dirname "$HERE")"
WP_ROOT="$(cd "$E2E/../../../../.." && pwd)"
PREPEND="$E2E/server/prepend.php"
ROUTER="$E2E/server/router.php"
PORT="${ALMOSTOUT_E2E_PORT:-8890}"
ART="$E2E/.artifacts"
[[ "$PORT" == 8890 ]] || ART="$ART/$PORT"
E2E_DB="${ALMOSTOUT_E2E_DB:-wordpress_almostout_e2e}"
export ALMOSTOUT_E2E_DB="$E2E_DB" ALMOSTOUT_E2E_PORT="$PORT"

mkdir -p "$ART"

if [[ ! "$E2E_DB" =~ ^[A-Za-z0-9_]+_e2e$ ]]; then
	echo "Refusing: sandbox database name must end in _e2e (got '$E2E_DB')." >&2
	exit 1
fi

# WP-CLI for the dev site (read-only use: credentials and source DB name).
dev_wp() { wp --path="$WP_ROOT" --skip-plugins --skip-themes "$@"; }
# WP-CLI for the sandbox: the prepend file switches DB and URL before wp-config.php runs.
sandbox_wp() { php -d auto_prepend_file="$PREPEND" -d display_errors=stderr -d error_reporting=0 "$(command -v wp)" --path="$WP_ROOT" "$@"; }

# Abort unless sandbox WP-CLI really talks to the sandbox database (never the dev one).
assert_sandbox() {
	local seen
	seen="$(sandbox_wp eval 'global $wpdb; echo DB_NAME . "|" . $wpdb->get_var( "SELECT DATABASE()" ) . "|" . home_url();' 2>/dev/null)"
	if [[ "$seen" != "$E2E_DB|$E2E_DB|http://127.0.0.1:$PORT" ]]; then
		echo "Refusing: sandbox WP-CLI is not connected to '$E2E_DB' (got '$seen')." >&2
		exit 1
	fi
}

db_env() {
	DB_USER="$(dev_wp config get DB_USER)"
	DB_HOST="$(dev_wp config get DB_HOST)"
	SRC_DB="$(dev_wp config get DB_NAME)"
	export MYSQL_PWD="$(dev_wp config get DB_PASSWORD)"
	if [[ "$SRC_DB" == "$E2E_DB" ]]; then
		echo "Refusing: sandbox DB equals the site DB." >&2
		exit 1
	fi
}

create() {
	db_env
	echo "Copying '$SRC_DB' -> '$E2E_DB' (the source is only read)..."
	mysql -u"$DB_USER" -h"$DB_HOST" -e "DROP DATABASE IF EXISTS \`$E2E_DB\`; CREATE DATABASE \`$E2E_DB\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_520_ci;"
	mysqldump -u"$DB_USER" -h"$DB_HOST" --single-transaction --no-tablespaces --skip-triggers "$SRC_DB" | mysql -u"$DB_USER" -h"$DB_HOST" "$E2E_DB"

	echo "Preparing the sandbox..."
	assert_sandbox
	sandbox_wp option update home "http://127.0.0.1:$PORT" >/dev/null
	sandbox_wp option update siteurl "http://127.0.0.1:$PORT" >/dev/null
	# Jobs copied from the dev site are cancelled so no copied customer is processed.
	sandbox_wp eval 'as_unschedule_all_actions( "", array(), "almostout" ); echo "copied AlmostOut jobs cancelled\n";'
	sandbox_wp user get qa_admin >/dev/null 2>&1 || sandbox_wp user create qa_admin qa_admin@example.test --role=administrator --user_pass=qa-admin-pass >/dev/null
	sandbox_wp wc payment_gateway update cod --enabled=true --user=qa_admin >/dev/null
	sandbox_wp eval '
		$zone = new WC_Shipping_Zone( 0 );
		$has  = false;
		foreach ( $zone->get_shipping_methods() as $m ) { $has = $has || "free_shipping" === $m->id; }
		if ( ! $has ) { $zone->add_shipping_method( "free_shipping" ); }
		update_option( "woocommerce_coming_soon", "no" );
		update_option( "admin_email_lifespan", time() + YEAR_IN_SECONDS ); // Without it WordPress may ask to confirm the address at login.
		update_option( "woocommerce_enable_guest_checkout", "yes" );
		\AlmostOut\Settings::update( array( "auto_send" => true, "consent_mode" => "opt_out", "followup_enabled" => true, "reminder_days_before" => 3, "followup_days_after" => 5 ) );
		update_option( "woocommerce_almostout_reminder_settings", array_merge( (array) get_option( "woocommerce_almostout_reminder_settings", array() ), array( "enabled" => "yes", "email_type" => "html" ) ) );
		update_option( "woocommerce_almostout_followup_settings", array_merge( (array) get_option( "woocommerce_almostout_followup_settings", array() ), array( "enabled" => "yes", "email_type" => "html" ) ) );
		echo "sandbox store prepared\n";
	'
	sandbox_wp rewrite flush >/dev/null
	echo "Sandbox ready: DB '$E2E_DB', admin qa_admin / qa-admin-pass"
}

start() {
	if [[ -f "$ART/server.pid" ]] && kill -0 "$(cat "$ART/server.pid")" 2>/dev/null; then
		echo "Sandbox server already running (pid $(cat "$ART/server.pid"))."
		return
	fi
	PHP_CLI_SERVER_WORKERS=4 nohup php -d auto_prepend_file="$PREPEND" -d display_errors=0 -d log_errors=1 -d error_log="$ART/php-server-errors.log" \
		-S "127.0.0.1:$PORT" -t "$WP_ROOT" "$ROUTER" >"$ART/server.log" 2>&1 &
	echo $! >"$ART/server.pid"
	for _ in $(seq 1 50); do
		if curl -s -o /dev/null "http://127.0.0.1:$PORT/wp-login.php"; then
			echo "Sandbox server on http://127.0.0.1:$PORT (pid $(cat "$ART/server.pid"))"
			return
		fi
		sleep 0.2
	done
	echo "Sandbox server did not start; see $ART/server.log" >&2
	exit 1
}

stop() {
	if [[ -f "$ART/server.pid" ]]; then
		kill "$(cat "$ART/server.pid")" 2>/dev/null || true
		rm -f "$ART/server.pid"
		echo "Sandbox server stopped."
	fi
}

destroy() {
	stop
	db_env
	mysql -u"$DB_USER" -h"$DB_HOST" -e "DROP DATABASE IF EXISTS \`$E2E_DB\`;"
	echo "Sandbox database '$E2E_DB' dropped."
}

case "${1:-}" in
	create) create ;;
	start) start ;;
	stop) stop ;;
	destroy) destroy ;;
	wp) shift; sandbox_wp "$@" ;;
	*) sed -n '2,15p' "$0"; exit 1 ;;
esac
