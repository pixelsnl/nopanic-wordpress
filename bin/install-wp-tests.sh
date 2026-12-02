#!/usr/bin/env bash
# Installs WordPress and its PHPUnit test library for the integration tests.
# Usage: bin/install-wp-tests.sh <db-name> <db-user> <db-pass> [db-host] [wp-version|latest] [skip-database-creation]

if [ $# -lt 3 ]; then
	echo "usage: $0 <db-name> <db-user> <db-pass> [db-host] [wp-version] [skip-database-creation]"
	exit 1
fi

DB_NAME=$1
DB_USER=$2
DB_PASS=$3
DB_HOST=${4-localhost}
WP_VERSION=${5-latest}
SKIP_DB_CREATE=${6-false}

TMPDIR=${TMPDIR-/tmp}
TMPDIR=$(echo "$TMPDIR" | sed -e "s/\/$//")
WP_TESTS_DIR=${WP_TESTS_DIR-$TMPDIR/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMPDIR/wordpress/}

set -e

if [[ $WP_VERSION == 'latest' ]]; then
	WP_VERSION=$(curl -fsSL https://api.wordpress.org/core/version-check/1.7/ | php -r '$d = json_decode(stream_get_contents(STDIN), true); echo $d["offers"][0]["version"];')
fi

if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
	WP_VERSION=$(curl -fsSL https://api.wordpress.org/core/stable-check/1.0/ | php -r '$d = array_keys(json_decode(stream_get_contents(STDIN), true)); $m = array_filter($d, static function ($v) { return 0 === strpos($v, $_SERVER["argv"][1] . "."); }); usort($m, "version_compare"); echo end($m) ?: $_SERVER["argv"][1];' "$WP_VERSION")
fi

if [[ -z $WP_VERSION ]]; then
	echo "Could not determine the WordPress version."
	exit 1
fi

download() {
	curl -fsSL "$1" -o "$2"
}

install_wp() {
	if [ -d "$WP_CORE_DIR" ] && [ -f "$WP_CORE_DIR/.nopanic-version" ] && [ "$(cat "$WP_CORE_DIR/.nopanic-version")" == "$WP_VERSION" ]; then
		return
	fi

	rm -rf "$WP_CORE_DIR"
	mkdir -p "$WP_CORE_DIR"

	download "https://wordpress.org/wordpress-${WP_VERSION}.tar.gz" "$TMPDIR/wordpress.tar.gz"
	tar --strip-components=1 -zxmf "$TMPDIR/wordpress.tar.gz" -C "$WP_CORE_DIR"

	echo "$WP_VERSION" > "$WP_CORE_DIR/.nopanic-version"
}

install_test_suite() {
	if [ -f "$WP_TESTS_DIR/.nopanic-version" ] && [ "$(cat "$WP_TESTS_DIR/.nopanic-version")" == "$WP_VERSION" ]; then
		return
	fi

	rm -rf "$WP_TESTS_DIR"
	mkdir -p "$WP_TESTS_DIR"

	local EXTRACT_DIR
	EXTRACT_DIR=$(mktemp -d)
	download "https://github.com/WordPress/wordpress-develop/archive/refs/tags/${WP_VERSION}.tar.gz" "$TMPDIR/wordpress-develop.tar.gz"
	tar --strip-components=1 -zxmf "$TMPDIR/wordpress-develop.tar.gz" -C "$EXTRACT_DIR"
	cp -R "$EXTRACT_DIR/tests/phpunit/includes" "$EXTRACT_DIR/tests/phpunit/data" "$WP_TESTS_DIR/"
	rm -rf "$EXTRACT_DIR"
	download "https://raw.githubusercontent.com/WordPress/wordpress-develop/${WP_VERSION}/wp-tests-config-sample.php" "$WP_TESTS_DIR/wp-tests-config.php"

	WP_CORE_DIR_ESCAPED=$(echo "$WP_CORE_DIR" | sed 's:/\+$::')
	sed -i.bak "s:dirname( __FILE__ ) . '/src/':'$WP_CORE_DIR_ESCAPED/':" "$WP_TESTS_DIR/wp-tests-config.php"
	sed -i.bak "s/youremptytestdbnamehere/$DB_NAME/" "$WP_TESTS_DIR/wp-tests-config.php"
	sed -i.bak "s/yourusernamehere/$DB_USER/" "$WP_TESTS_DIR/wp-tests-config.php"
	sed -i.bak "s/yourpasswordhere/$DB_PASS/" "$WP_TESTS_DIR/wp-tests-config.php"
	sed -i.bak "s|localhost|${DB_HOST}|" "$WP_TESTS_DIR/wp-tests-config.php"
	rm -f "$WP_TESTS_DIR"/wp-tests-config.php.bak

	echo "$WP_VERSION" > "$WP_TESTS_DIR/.nopanic-version"
}

install_db() {
	if [ "${SKIP_DB_CREATE}" = "true" ]; then
		return 0
	fi

	local PARTS
	PARTS=(${DB_HOST//\:/ })
	local DB_HOSTNAME=${PARTS[0]}
	local DB_SOCK_OR_PORT=${PARTS[1]}
	local EXTRA=""

	if [ -n "$DB_HOSTNAME" ]; then
		if [[ "$DB_SOCK_OR_PORT" =~ ^[0-9]+$ ]]; then
			EXTRA=" --host=$DB_HOSTNAME --port=$DB_SOCK_OR_PORT --protocol=tcp"
		elif [ -n "$DB_SOCK_OR_PORT" ]; then
			EXTRA=" --socket=$DB_SOCK_OR_PORT"
		else
			EXTRA=" --host=$DB_HOSTNAME --protocol=tcp"
		fi
	fi

	mysqladmin create "$DB_NAME" --user="$DB_USER" --password="$DB_PASS"$EXTRA 2>/dev/null || true
}

install_wp
install_test_suite
install_db
