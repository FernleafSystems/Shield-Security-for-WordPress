#!/usr/bin/env bash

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

is_truthy() {
	case "$1" in
		1|true|TRUE|True|yes|YES|on|ON) return 0 ;;
		*) return 1 ;;
	esac
}

shield_is_verbose() {
	is_truthy "${SHIELD_TEST_VERBOSE:-}" \
		|| is_truthy "${SHIELD_DEBUG:-}" \
		|| is_truthy "${SHIELD_DEBUG_PATHS:-}"
}

shield_debug() {
	if shield_is_verbose; then
		echo "$@"
	fi
}

shield_debug "=== SHIELD DEBUG: install-wp-tests.sh starting ==="
shield_debug "Arguments provided:"
shield_debug "  DB_NAME: $1"
shield_debug "  DB_USER: $2"
shield_debug "  DB_PASS: $3"
shield_debug "  DB_HOST: $4"
shield_debug "  WP_VERSION: $5"
shield_debug "  SKIP_DB_CREATE: $6"
shield_debug "Current directory: $(pwd)"
shield_debug "SHIELD_PACKAGE_PATH: ${SHIELD_PACKAGE_PATH:-not set}"
shield_debug "=== END DEBUG HEADER ==="

TMPDIR=${TMPDIR-/tmp}
TMPDIR=$(echo $TMPDIR | sed -e "s/\/$//")
WP_TESTS_DIR=${WP_TESTS_DIR-$TMPDIR/wordpress-tests-lib}
WP_CORE_DIR=${WP_CORE_DIR-$TMPDIR/wordpress/}
# The archive the install was unpacked from. It's kept, as it says what the install should hold.
WP_CORE_ARCHIVE="$TMPDIR/wordpress.tar.gz"

wp_core_valid() {
	local http_bootstrap="$WP_CORE_DIR/wp-includes/class-wp-http.php"
	local diff_renderer="$WP_CORE_DIR/wp-includes/Text/Diff/Renderer.php"
	local inline_diff_renderer="$WP_CORE_DIR/wp-includes/Text/Diff/Renderer/inline.php"

	[ -f "$WP_CORE_DIR/wp-load.php" ] || return 1
	[ -f "$http_bootstrap" ] || return 1
	[ -f "$diff_renderer" ] || return 1
	[ -f "$inline_diff_renderer" ] || return 1
	# No test loads the front controller, so it's among the first files to go from an install that's being
	# cleared out. With no archive to check against, its absence is what says the install is damaged.
	[ -f "$WP_CORE_DIR/index.php" ] || return 1

	if grep -q 'Requests/src/Autoload.php' "$http_bootstrap"; then
		[ -f "$WP_CORE_DIR/wp-includes/Requests/src/Autoload.php" ]
		return $?
	fi

	if grep -q 'class-requests.php' "$http_bootstrap"; then
		[ -f "$WP_CORE_DIR/wp-includes/class-requests.php" ]
		return $?
	fi

	return 0
}

wp_version_from() {
	grep -o "wp_version = '[^']*'" | sed "s/.*'\(.*\)'/\1/"
}

# The install is kept between runs, where anything that clears out unused files can take some of it away. It can
# only be checked against the archive it came from, so it has to be that archive's version of WordPress.
wp_core_matches_archive() {
	local version_file="$WP_CORE_DIR/wp-includes/version.php"
	local installed archived

	[ -f "$WP_CORE_ARCHIVE" ] && [ -f "$version_file" ] || return 1

	installed=$(wp_version_from < "$version_file")
	archived=$(tar -xzOf "$WP_CORE_ARCHIVE" wordpress/wp-includes/version.php 2>/dev/null | wp_version_from)
	[ -n "$installed" ] && [ "$installed" = "$archived" ]
}

# Puts back every file of the archive that the install no longer has. Files that are there are left as they are.
restore_missing_wp_core_files() {
	local list="$TMPDIR/wordpress-missing-files.txt"
	local entry

	tar -tzf "$WP_CORE_ARCHIVE" | while IFS= read -r entry; do
		case "$entry" in
			*/) ;;
			*) [ -e "$WP_CORE_DIR/${entry#wordpress/}" ] || echo "$entry" ;;
		esac
	done > "$list"

	if [ -s "$list" ]; then
		tar --strip-components=1 -zxmf "$WP_CORE_ARCHIVE" -C "$WP_CORE_DIR" -T "$list"
		echo "Restored $(wc -l < "$list" | tr -d ' ') missing WordPress files from the cached archive."
	fi
	rm -f "$list"
}

wp_tests_lib_valid() {
	[ -f "$WP_TESTS_DIR/includes/functions.php" ] && [ -f "$WP_TESTS_DIR/includes/bootstrap.php" ]
}

check_svn_installed() {
    shield_debug "=== SHIELD DEBUG: Checking for SVN installation ==="
    if ! command -v svn >/dev/null 2>&1; then
        shield_debug "=== SHIELD DEBUG: SVN not found, attempting to install ==="
        if command -v apt-get >/dev/null 2>&1; then
            shield_debug "=== SHIELD DEBUG: Using apt-get to install subversion ==="
            sudo apt-get update && sudo apt-get install -y subversion
        elif command -v yum >/dev/null 2>&1; then
            shield_debug "=== SHIELD DEBUG: Using yum to install subversion ==="
            sudo yum install -y subversion
        else
            echo "=== SHIELD ERROR: No package manager found, cannot install SVN ==="
            exit 1
        fi
    else
        shield_debug "=== SHIELD DEBUG: SVN found at: $(which svn) ==="
        shield_debug "=== SHIELD DEBUG: SVN version: $(svn --version --quiet) ==="
    fi
}

download() {
    if [ `which curl` ]; then
        curl -s "$1" > "$2";
    elif [ `which wget` ]; then
        wget -nv -O "$2" "$1"
    fi
}

# Ensure SVN is available (required for WordPress test suite download)
check_svn_installed

if [ -n "$SHIELD_PACKAGE_PATH" ]; then
    shield_debug "=== SHIELD DEBUG: Package-based testing enabled ==="
    shield_debug "=== SHIELD DEBUG: Package path: $SHIELD_PACKAGE_PATH ==="
    if [ ! -f "$SHIELD_PACKAGE_PATH/icwp-wpsf.php" ]; then
        echo "=== SHIELD ERROR: Plugin file not found at: $SHIELD_PACKAGE_PATH/icwp-wpsf.php ==="
        exit 1
    else
        shield_debug "=== SHIELD DEBUG: Plugin file verified at package path ==="
    fi
fi

if [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+\-(beta|RC)[0-9]+$ ]]; then
	WP_BRANCH=${WP_VERSION%\-*}
	WP_TESTS_TAG="branches/$WP_BRANCH"

elif [[ $WP_VERSION =~ ^[0-9]+\.[0-9]+$ ]]; then
	WP_TESTS_TAG="branches/$WP_VERSION"
elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0-9]+ ]]; then
	if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
		# version x.x.0 means the first release of the major version, so strip off the .0 and download version x.x
		WP_TESTS_TAG="tags/${WP_VERSION%??}"
	else
		WP_TESTS_TAG="tags/$WP_VERSION"
	fi
elif [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
	WP_TESTS_TAG="trunk"
else
	# http serves a single offer, whereas https serves multiple. we only want one
	shield_debug "=== SHIELD DEBUG: Downloading latest WordPress version info ==="
	download http://api.wordpress.org/core/version-check/1.7/ /tmp/wp-latest.json
	if [ -f /tmp/wp-latest.json ]; then
		shield_debug "=== SHIELD DEBUG: wp-latest.json downloaded successfully ==="
		shield_debug "=== SHIELD DEBUG: wp-latest.json contents: $(head -c 200 /tmp/wp-latest.json) ==="
	else
		echo "=== SHIELD ERROR: Failed to download wp-latest.json ==="
		exit 1
	fi
	grep '[0-9]+\.[0-9]+(\.[0-9]+)?' /tmp/wp-latest.json
	LATEST_VERSION=$(grep -o '"version":"[^"]*' /tmp/wp-latest.json | sed 's/"version":"//')
	if [[ -z "$LATEST_VERSION" ]]; then
		echo "=== SHIELD ERROR: Latest WordPress version could not be found ==="
		shield_debug "=== SHIELD DEBUG: wp-latest.json content: $(cat /tmp/wp-latest.json) ==="
		exit 1
	fi
	shield_debug "=== SHIELD DEBUG: Latest WordPress version found: $LATEST_VERSION ==="
	WP_TESTS_TAG="tags/$LATEST_VERSION"
	shield_debug "=== SHIELD DEBUG: WP_TESTS_TAG set to: $WP_TESTS_TAG ==="
fi
if shield_is_verbose; then
	set -ex
else
	set -e
fi

# The cached install and test library are kept between runs, so a request for "latest" would otherwise stay on
# whatever WordPress was latest when they were first installed. Where the request names one release, an install
# of any other is replaced, test library and all.
remove_install_of_another_release() {
	local version_file="$WP_CORE_DIR/wp-includes/version.php"
	local wanted installed

	[[ $WP_TESTS_TAG == tags/* ]] && [ -f "$version_file" ] || return 0
	wanted=${WP_TESTS_TAG#tags/}
	installed=$(wp_version_from < "$version_file")
	[ "$installed" = "$wanted" ] && return 0

	echo "Replacing the cached WordPress ${installed:-(unknown)} test install with WordPress $wanted."
	rm -rf "$WP_CORE_DIR" "$WP_TESTS_DIR" "$WP_CORE_ARCHIVE"
}

install_wp() {

	# An install that can be checked against its archive first has its missing files put back.
	if [ -d "$WP_CORE_DIR" ] && wp_core_matches_archive; then
		restore_missing_wp_core_files
	fi

	if [ -d "$WP_CORE_DIR" ] && ! wp_core_valid; then
		rm -rf "$WP_CORE_DIR"
	fi

	if [ -d "$WP_CORE_DIR" ]; then
		return;
	fi

	mkdir -p "$WP_CORE_DIR"

	if [[ $WP_VERSION == 'nightly' || $WP_VERSION == 'trunk' ]]; then
		mkdir -p $TMPDIR/wordpress-nightly
		download https://wordpress.org/nightly-builds/wordpress-latest.zip  $TMPDIR/wordpress-nightly/wordpress-nightly.zip
		unzip -q $TMPDIR/wordpress-nightly/wordpress-nightly.zip -d $TMPDIR/wordpress-nightly/
		mv $TMPDIR/wordpress-nightly/wordpress/* $WP_CORE_DIR
	else
		if [ $WP_VERSION == 'latest' ]; then
			# The release the test library comes from: "latest" itself can move on between the two downloads.
			local ARCHIVE_NAME="wordpress-$LATEST_VERSION"
		elif [[ $WP_VERSION =~ [0-9]+\.[0-9]+ ]]; then
			# https serves multiple offers, whereas http serves single.
			download https://api.wordpress.org/core/version-check/1.7/ $TMPDIR/wp-latest.json
			if [[ $WP_VERSION =~ [0-9]+\.[0-9]+\.[0] ]]; then
				# version x.x.0 means the first release of the major version, so strip off the .0 and download version x.x
				LATEST_VERSION=${WP_VERSION%??}
			else
				# otherwise, scan the releases and get the most up to date minor version of the major release
				local VERSION_ESCAPED=`echo $WP_VERSION | sed 's/\./\\\\./g'`
				LATEST_VERSION=$(grep -o '"version":"'$VERSION_ESCAPED'[^"]*' $TMPDIR/wp-latest.json | sed 's/"version":"//' | head -1)
			fi
			if [[ -z "$LATEST_VERSION" ]]; then
				local ARCHIVE_NAME="wordpress-$WP_VERSION"
			else
				local ARCHIVE_NAME="wordpress-$LATEST_VERSION"
			fi
		else
			local ARCHIVE_NAME="wordpress-$WP_VERSION"
		fi
		download https://wordpress.org/${ARCHIVE_NAME}.tar.gz  "$WP_CORE_ARCHIVE"
		tar --strip-components=1 -zxmf "$WP_CORE_ARCHIVE" -C $WP_CORE_DIR
	fi

	download https://raw.github.com/markoheijnen/wp-mysqli/master/db.php $WP_CORE_DIR/wp-content/db.php
}

install_test_suite() {
	# portable in-place argument for both GNU sed and Mac OSX sed
	if [[ $(uname -s) == 'Darwin' ]]; then
		local ioption='-i.bak'
	else
		local ioption='-i'
	fi

	if [ -d "$WP_TESTS_DIR" ] && ! wp_tests_lib_valid; then
		rm -rf "$WP_TESTS_DIR"
	fi

	# set up testing suite if it doesn't yet exist
	if [ ! -d "$WP_TESTS_DIR" ]; then
		shield_debug "=== SHIELD DEBUG: Creating WordPress test directory: $WP_TESTS_DIR ==="
		# set up testing suite
		mkdir -p $WP_TESTS_DIR
		shield_debug "=== SHIELD DEBUG: Checking out WordPress test includes from: https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/includes/ ==="
		svn co --quiet https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/includes/ $WP_TESTS_DIR/includes
		if [ $? -eq 0 ]; then
			shield_debug "=== SHIELD DEBUG: SVN checkout for includes successful ==="
		else
			echo "=== SHIELD ERROR: SVN checkout for includes failed with exit code: $? ==="
		fi
		shield_debug "=== SHIELD DEBUG: Checking out WordPress test data from: https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/data/ ==="
		svn co --quiet https://develop.svn.wordpress.org/${WP_TESTS_TAG}/tests/phpunit/data/ $WP_TESTS_DIR/data
		if [ $? -eq 0 ]; then
			shield_debug "=== SHIELD DEBUG: SVN checkout for data successful ==="
		else
			echo "=== SHIELD ERROR: SVN checkout for data failed with exit code: $? ==="
		fi
	else
		shield_debug "=== SHIELD DEBUG: WordPress test directory already exists: $WP_TESTS_DIR ==="
	fi
	
	shield_debug "=== SHIELD DEBUG: Verifying WordPress test framework installation ==="
	if [ -f "$WP_TESTS_DIR/includes/functions.php" ]; then
		shield_debug "=== SHIELD DEBUG: WordPress test functions.php found at: $WP_TESTS_DIR/includes/functions.php ==="
	else
		echo "=== SHIELD ERROR: WordPress test functions.php NOT found at: $WP_TESTS_DIR/includes/functions.php ==="
		shield_debug "=== SHIELD DEBUG: Listing contents of $WP_TESTS_DIR: ==="
		if shield_is_verbose; then
			ls -la "$WP_TESTS_DIR" 2>/dev/null || echo "Directory does not exist"
		fi
		shield_debug "=== SHIELD DEBUG: Listing contents of $WP_TESTS_DIR/includes: ==="
		if shield_is_verbose; then
			ls -la "$WP_TESTS_DIR/includes" 2>/dev/null || echo "Directory does not exist"
		fi
	fi

	if [ ! -f "$WP_TESTS_DIR/wp-tests-config.php" ]; then
		local GH_CONFIG_REF=""
		if [[ "$WP_TESTS_TAG" == tags/* ]]; then
			GH_CONFIG_REF="${WP_TESTS_TAG#tags/}"
		elif [[ "$WP_TESTS_TAG" == branches/* ]]; then
			GH_CONFIG_REF="${WP_TESTS_TAG#branches/}"
		else
			GH_CONFIG_REF="$WP_TESTS_TAG"
		fi

		if ! curl -fsSL --retry 3 --retry-delay 10 "https://raw.githubusercontent.com/WordPress/wordpress-develop/${GH_CONFIG_REF}/wp-tests-config-sample.php" -o "$WP_TESTS_DIR"/wp-tests-config.php; then
			echo "=== SHIELD WARN: GitHub config download failed, falling back to SVN ==="
			download https://develop.svn.wordpress.org/${WP_TESTS_TAG}/wp-tests-config-sample.php "$WP_TESTS_DIR"/wp-tests-config.php
		fi
		# remove all forward slashes in the end
		WP_CORE_DIR=$(echo $WP_CORE_DIR | sed "s:/\+$::")
		sed $ioption "s:dirname( __FILE__ ) . '/src/':'$WP_CORE_DIR/':" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/youremptytestdbnamehere/$DB_NAME/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/yourusernamehere/$DB_USER/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s/yourpasswordhere/$DB_PASS/" "$WP_TESTS_DIR"/wp-tests-config.php
		sed $ioption "s|localhost|${DB_HOST}|" "$WP_TESTS_DIR"/wp-tests-config.php
	fi

}

recreate_db() {
	shopt -s nocasematch
	if [[ $1 =~ ^(y|yes)$ ]]
	then
		mysqladmin drop $DB_NAME -f --user="$DB_USER" ${DB_PASS:+--password="$DB_PASS"}$EXTRA
		create_db
		echo "Recreated the database ($DB_NAME)."
	else
		echo "Leaving the existing database ($DB_NAME) as is."
	fi
	shopt -u nocasematch
}

create_db() {
	mysqladmin create $DB_NAME --user="$DB_USER" ${DB_PASS:+--password="$DB_PASS"}$EXTRA
}

install_db() {

	if [ ${SKIP_DB_CREATE} = "true" ]; then
		return 0
	fi

	# parse DB_HOST for port or socket references
	local PARTS=(${DB_HOST//\:/ })
	local DB_HOSTNAME=${PARTS[0]};
	local DB_SOCK_OR_PORT=${PARTS[1]};
	local EXTRA=""

	if ! [ -z $DB_HOSTNAME ] ; then
		if [ $(echo $DB_SOCK_OR_PORT | grep -e '^[0-9]\{1,\}$') ]; then
			EXTRA=" --host=$DB_HOSTNAME --port=$DB_SOCK_OR_PORT --protocol=tcp"
		elif ! [ -z $DB_SOCK_OR_PORT ] ; then
			EXTRA=" --socket=$DB_SOCK_OR_PORT"
		elif ! [ -z $DB_HOSTNAME ] ; then
			EXTRA=" --host=$DB_HOSTNAME --protocol=tcp"
		fi
	fi

	# create database
	if [ $(mysql --user="$DB_USER" ${DB_PASS:+--password="$DB_PASS"}$EXTRA --execute="SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE schema_name = '$DB_NAME';" | tail -1) != 0 ]
	then
		# In CI environments (GitHub Actions, etc.), automatically recreate the database
		if [ -n "$CI" ] || [ -n "$GITHUB_ACTIONS" ] || [ -n "$CONTINUOUS_INTEGRATION" ]; then
			echo "CI environment detected - automatically recreating database '$DB_NAME'"
			recreate_db "y"
		else
			echo "Recreate the existing database '$DB_NAME'? [y/N]"
			read REPLY
			recreate_db $REPLY
		fi
	else
		create_db
	fi
}

remove_install_of_another_release
install_wp
install_test_suite
install_db
