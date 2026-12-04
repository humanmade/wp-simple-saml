<?php
/**
 * SAML replay regression test: real php-saml validation and MySQL, stubbed WordPress.
 *
 * Usage: php tests/replay-test.php (needs a disposable MySQL; see SAML_DB_* below).
 *
 * phpcs:disable
 */

namespace {
	use HumanMade\SimpleSaml as Plugin;
	use OneLogin\Saml2\Utils;

	error_reporting( E_ALL & ~E_DEPRECATED );
	$root = dirname( __DIR__ );
	require $root . '/vendor/autoload.php';
	require $root . '/inc/namespace.php';
	require $root . '/inc/admin/namespace.php';

	class WP_Error {
		public $code;
		public function __construct( $code, $message = '' ) { $this->code = $code; }
		public function get_error_message() { return $this->code; }
	}
	class WP_User { public $ID = 1; }
	class Test_WPDB {
		public $conn;
		public function __construct( $db = null ) {
			mysqli_report( MYSQLI_REPORT_OFF );
			$this->conn = new mysqli( getenv( 'SAML_DB_HOST' ) ?: '127.0.0.1', getenv( 'SAML_DB_USER' ) ?: 'root', getenv( 'SAML_DB_PASSWORD' ) ?: '', $db ?? '', (int) ( getenv( 'SAML_DB_PORT' ) ?: 3306 ) );
			if ( $this->conn->connect_error ) { throw new RuntimeException( $this->conn->connect_error ); }
		}
		public function get_blog_prefix( $id ) { return 1 === $id ? 'wp_' : "wp_{$id}_"; }
		public function prepare( $sql, ...$args ) {
			return vsprintf( str_replace( '%s', "'%s'", $sql ), array_map( [ $this->conn, 'real_escape_string' ], $args ) );
		}
		public function query( $sql ) { return $this->conn->query( $sql ) ? $this->conn->affected_rows : false; }
	}

	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function __( $s ) { return $s; }
	function esc_html__( $s ) { return $s; }
	function esc_html( $s ) { return $s; }
	function wp_json_encode( $v ) { return json_encode( $v ); }
	function trailingslashit( $s ) { return rtrim( $s, '/' ) . '/'; }
	function is_multisite() { return (bool) getenv( 'SAML_MAIN_SITE' ); }
	function get_main_site_id() { return (int) ( getenv( 'SAML_MAIN_SITE' ) ?: 1 ); }
	function is_plugin_active_for_network() { return false; }
	function plugin_basename( $s ) { return $s; }
	function home_url( $s = '/' ) { return 'https://sp.example.test' . $s; }
	function is_ssl() { return true; }
	function get_user_by( $field, $value ) { return 'admin@example.test' === $value ? new WP_User() : false; }
	function wp_set_auth_cookie( $id ) { $GLOBALS['cookie'] = $id; }
	function get_option( $key, $default = false ) {
		$options = [ 'sso_sp_base' => 'https://sp.example.test/', 'sso_idp_metadata' => file_get_contents( getenv( 'SAML_FIXTURES' ) . '/metadata.xml' ) ];
		return $options[ $key ] ?? $default;
	}
	function apply_filters( $name, $value ) {
		if ( 'wpsimplesaml_idp_metadata_xml' === $name ) { return get_option( 'sso_idp_metadata' ); }
		if ( 'wpsimplesaml_config' === $name ) { return Plugin\Admin\get_config(); }
		return $value;
	}

	function saml_xml( array $v = [] ) {
		$v += [ 'issuer' => 'https://idp.example.test/', 'audience' => 'https://sp.example.test/', 'id' => '_assertion_123', 'email' => 'admin@example.test' ];
		$now = gmdate( 'Y-m-d\TH:i:s\Z' );
		$exp = gmdate( 'Y-m-d\TH:i:s\Z', time() + 600 );
		$id = $v['id'] ? ' ID="' . $v['id'] . '"' : '';
		return '<samlp:Response xmlns:samlp="urn:oasis:names:tc:SAML:2.0:protocol" xmlns:saml="urn:oasis:names:tc:SAML:2.0:assertion" ID="_r' . bin2hex( random_bytes( 8 ) ) . '" Version="2.0" IssueInstant="' . $now . '" Destination="https://sp.example.test/sso/verify">'
			. '<saml:Issuer>' . $v['issuer'] . '</saml:Issuer><samlp:Status><samlp:StatusCode Value="urn:oasis:names:tc:SAML:2.0:status:Success"/></samlp:Status>'
			. '<saml:Assertion' . $id . ' Version="2.0" IssueInstant="' . $now . '"><saml:Issuer>' . $v['issuer'] . '</saml:Issuer>'
			. '<saml:Subject><saml:NameID Format="urn:oasis:names:tc:SAML:1.1:nameid-format:emailAddress">' . $v['email'] . '</saml:NameID>'
			. '<saml:SubjectConfirmation Method="urn:oasis:names:tc:SAML:2.0:cm:bearer"><saml:SubjectConfirmationData Recipient="https://sp.example.test/sso/verify" NotOnOrAfter="' . $exp . '"/></saml:SubjectConfirmation></saml:Subject>'
			. '<saml:Conditions NotBefore="' . $now . '" NotOnOrAfter="' . $exp . '"><saml:AudienceRestriction><saml:Audience>' . $v['audience'] . '</saml:Audience></saml:AudienceRestriction></saml:Conditions>'
			. '<saml:AuthnStatement AuthnInstant="' . $now . '"><saml:AuthnContext><saml:AuthnContextClassRef>urn:oasis:names:tc:SAML:2.0:ac:classes:Password</saml:AuthnContextClassRef></saml:AuthnContext></saml:AuthnStatement>'
			. '</saml:Assertion></samlp:Response>';
	}

	$_SERVER = [ 'HTTPS' => 'on', 'HTTP_HOST' => 'sp.example.test', 'SERVER_PORT' => 443, 'REQUEST_URI' => '/sso/verify', 'SCRIPT_NAME' => '/sso/verify', 'SERVER_NAME' => 'sp.example.test' ];

	// Worker: one login attempt in a fresh process, printing JSON.
	if ( 'worker' === ( $argv[1] ?? '' ) ) {
		$wpdb = new Test_WPDB( getenv( 'SAML_DB_NAME' ) );
		$_POST['SAMLResponse'] = base64_encode( file_get_contents( getenv( 'SAML_FIXTURES' ) . "/{$argv[2]}.xml" ) );
		if ( $start = (float) getenv( 'SAML_START' ) ) { usleep( max( 0, (int) ( ( $start - microtime( true ) ) * 1e6 ) ) ); }
		$user = Plugin\get_sso_user();
		if ( $user instanceof WP_User ) { Plugin\signon( $user ); }
		echo json_encode( [ 'ok' => $user instanceof WP_User, 'error' => is_wp_error( $user ) ? $user->code : null, 'cookie' => $GLOBALS['cookie'] ?? null ] );
		exit;
	}

	// Runner.
	$db = 'saml_replay_test_' . bin2hex( random_bytes( 4 ) );
	$fixtures = sys_get_temp_dir() . '/' . $db;
	mkdir( $fixtures );
	putenv( "SAML_FIXTURES=$fixtures" );
	putenv( "SAML_DB_NAME=$db" );
	$admin = new Test_WPDB();
	$admin->conn->query( "CREATE DATABASE `$db`" );
	$admin->conn->select_db( $db );
	$reset = function () use ( $admin ) {
		foreach ( [ 'wp_options', 'wp_9_options' ] as $t ) {
			$admin->conn->query( "DROP TABLE IF EXISTS $t" );
			$admin->conn->query( "CREATE TABLE $t (option_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT NOT NULL, autoload VARCHAR(20) NOT NULL)" );
		}
	};
	$run = function ( $fixture, array $env = [] ) {
		$prefix = '';
		foreach ( $env as $k => $v ) { $prefix .= "$k=" . escapeshellarg( $v ) . ' '; }
		$GLOBALS['procs'][] = proc_open( $prefix . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . " worker $fixture", [ 1 => [ 'pipe', 'w' ] ], $pipes );
		return $pipes[1];
	};
	$login = function ( $fixture, array $env = [] ) use ( $run ) {
		$out = stream_get_contents( $run( $fixture, $env ) );
		return json_decode( $out, true ) ?: [ 'ok' => false, 'error' => 'crash: ' . $out, 'cookie' => null ];
	};
	$failed = 0;
	$check = function ( $name, $result, $ok, $error = null ) use ( &$failed ) {
		$pass = $result['ok'] === $ok && ( null === $error || $result['error'] === $error ) && ( $result['cookie'] !== null ) === $ok;
		$failed += $pass ? 0 : 1;
		echo ( $pass ? 'PASS' : 'FAIL' ) . " $name" . ( $pass ? '' : ' ' . json_encode( $result ) ) . "\n";
	};

	try {
		$key = openssl_pkey_new( [ 'private_key_bits' => 2048 ] );
		openssl_x509_export( openssl_csr_sign( openssl_csr_new( [ 'commonName' => 'Test IdP' ], $key ), null, $key, 1 ), $cert );
		openssl_pkey_export( $key, $pem );
		$other = openssl_pkey_new( [ 'private_key_bits' => 2048 ] );
		openssl_pkey_export( $other, $other_pem );
		file_put_contents( "$fixtures/metadata.xml", '<md:EntityDescriptor xmlns:md="urn:oasis:names:tc:SAML:2.0:metadata" entityID="https://idp.example.test/"><md:IDPSSODescriptor protocolSupportEnumeration="urn:oasis:names:tc:SAML:2.0:protocol"><md:KeyDescriptor use="signing"><ds:KeyInfo xmlns:ds="http://www.w3.org/2000/09/xmldsig#"><ds:X509Data><ds:X509Certificate>' . preg_replace( '/-----[^\n]+-----|\s/', '', $cert ) . '</ds:X509Certificate></ds:X509Data></ds:KeyInfo></md:KeyDescriptor><md:SingleSignOnService Binding="urn:oasis:names:tc:SAML:2.0:bindings:HTTP-Redirect" Location="https://idp.example.test/sso"/></md:IDPSSODescriptor></md:EntityDescriptor>' );
		$sign = function ( $xml, $k = null ) use ( $pem, $cert ) { return Utils::addSign( $xml, $k ?? $pem, $cert ); };
		$fx = [
			'valid' => $sign( saml_xml() ),
			'resigned' => $sign( saml_xml() ),
			'other-issuer' => $sign( saml_xml( [ 'issuer' => 'https://other-idp.example.test/' ] ) ),
			'other-id' => $sign( saml_xml( [ 'id' => '_assertion_456' ] ) ),
			'no-id' => $sign( saml_xml( [ 'id' => '' ] ) ),
			'unsigned' => saml_xml(),
			'wrong-key' => $sign( saml_xml(), $other_pem ),
		];
		$fx['tampered'] = str_replace( 'admin@example.test', 'attacker@example.test', $fx['valid'] );
		foreach ( $fx as $name => $xml ) { file_put_contents( "$fixtures/$name.xml", $xml ); }

		$reset();
		foreach ( [ 'unsigned', 'tampered', 'wrong-key' ] as $f ) { $check( "reject $f response", $login( $f ), false, 'invalid-saml' ); }
		$check( 'invalid responses do not consume the assertion', $login( 'valid' ), true );
		$check( 'reject replay', $login( 'valid' ), false, 'replayed-assertion' );
		$check( 'reject re-signed response with same assertion ID', $login( 'resigned' ), false, 'replayed-assertion' );
		$check( 'response issuer cannot bypass replay check', $login( 'other-issuer' ), false );
		$check( 'accept a different assertion', $login( 'other-id' ), true );
		$check( 'reject missing assertion ID', $login( 'no-id' ), false );
		$rows = $admin->conn->query( "SELECT autoload FROM wp_options WHERE option_name LIKE 'wpsimplesaml_used_assertion_%'" )->fetch_all();
		$check( 'one non-autoloaded row per assertion', [ 'ok' => 2 === count( $rows ) && [ 'no' ] === array_unique( array_column( $rows, 0 ) ), 'error' => null, 'cookie' => count( $rows ) === 2 ? 1 : null ], true );

		$admin->conn->query( 'DROP TABLE wp_options' );
		$check( 'database failure blocks sign-in', $login( 'valid' ), false, 'assertion-storage-failed' );

		$reset();
		$check( 'multisite claims in main site table', $login( 'valid', [ 'SAML_MAIN_SITE' => '9' ] ), true );
		$check( 'replay rejected across network', $login( 'valid', [ 'SAML_MAIN_SITE' => '9' ] ), false, 'replayed-assertion' );

		$reset();
		$start = (string) ( microtime( true ) + 1.5 );
		$pipes = [];
		for ( $i = 0; $i < 12; $i++ ) { $pipes[] = $run( 'valid', [ 'SAML_START' => $start ] ); }
		$results = array_map( function ( $p ) { return json_decode( stream_get_contents( $p ), true ); }, $pipes );
		$accepted = count( array_filter( array_column( $results, 'ok' ) ) );
		$check( "12 concurrent submissions: $accepted accepted", [ 'ok' => 1 === $accepted, 'error' => null, 'cookie' => 1 === $accepted ? 1 : null ], true );
	} finally {
		$admin->conn->query( "DROP DATABASE `$db`" );
		array_map( 'unlink', glob( "$fixtures/*" ) );
		rmdir( $fixtures );
	}
	echo $failed ? "$failed failed\n" : "All passed\n";
	exit( $failed ? 1 : 0 );
}
