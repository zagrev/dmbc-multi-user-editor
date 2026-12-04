<?php
/**
 * Integration checks against a disposable/local WordPress database.
 * Run with DMBC_WP_ROOT pointing to the WordPress installation.
 */

declare(strict_types=1);

$root = getenv( 'DMBC_WP_ROOT' );
if ( ! $root ) {
	throw new RuntimeException( 'Set DMBC_WP_ROOT to a local/test WordPress installation before running this test.' );
}
require rtrim( $root, '/\\' ) . '/wp-load.php';

if ( ! class_exists( \Dmbc\MultiUserEditor\Wal_Store::class ) ) {
	throw new RuntimeException( 'Activate the DMBC plugin before running storage tests.' );
}
$admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'fields' => 'ID' ) );
if ( ! $admins ) {
	throw new RuntimeException( 'The test installation needs an administrator.' );
}
$admin_id = (int) $admins[0];
wp_set_current_user( $admin_id );
$post_id = wp_insert_post( array( 'post_title' => 'Temporary WAL integration test', 'post_status' => 'draft', 'post_author' => $admin_id ), true );
if ( is_wp_error( $post_id ) ) {
	throw new RuntimeException( 'Could not create the temporary test post.' );
}
$base = '/dmbc-editor/v1/documents/' . $post_id;

function expect( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function request_wal( string $method, string $route, array $params = array() ): WP_REST_Response {
	$request = new WP_REST_Request( $method, $route );
	if ( 'GET' === $method ) {
		$request->set_query_params( $params );
	} else {
		$request->set_header( 'Content-Type', 'application/json' );
		$request->set_body( wp_json_encode( $params ) );
	}
	return rest_do_request( $request );
}

try {
	wp_set_current_user( 0 );
	expect( 403 === request_wal( 'GET', $base )->get_status(), 'Anonymous storage access was not denied.' );
	wp_set_current_user( $admin_id );
	$initial = request_wal( 'GET', $base );
	expect( 200 === $initial->get_status(), 'Storage load failed: ' . wp_json_encode( $initial->get_data() ) );
	expect( 0 === $initial->get_data()['headSeq'], 'A new document has unexpected history.' );

	// Storage is deliberately binary-opaque; Yjs validation happens before the server calls this API.
	$data   = base64_encode( "\x00\xff\x00\x27\x5c" );
	$append = array( 'seq' => 1, 'data' => $data, 'userId' => $admin_id );
	expect( 201 === request_wal( 'POST', $base . '/updates', $append )->get_status(), 'First append failed.' );
	expect( 200 === request_wal( 'POST', $base . '/updates', $append )->get_status(), 'An exact retry was not idempotent.' );
	expect( 409 === request_wal( 'POST', $base . '/updates', array_merge( $append, array( 'data' => 'AAA=' ) ) )->get_status(), 'Conflicting retry was not rejected.' );
	expect( 409 === request_wal( 'POST', $base . '/updates', array_merge( $append, array( 'seq' => 3 ) ) )->get_status(), 'Sequence gap was not rejected.' );
	expect( 400 === request_wal( 'POST', $base . '/updates', array_merge( $append, array( 'seq' => 0 ) ) )->get_status(), 'Invalid sequence was not rejected.' );
	expect( 400 === request_wal( 'POST', $base . '/updates', array_merge( $append, array( 'data' => '!invalid!' ) ) )->get_status(), 'Invalid base64 was not rejected.' );
	expect( 413 === request_wal( 'POST', $base . '/updates', array_merge( $append, array( 'data' => base64_encode( str_repeat( 'x', 1048577 ) ) ) ) )->get_status(), 'Oversized update was not rejected.' );
	expect( 403 === request_wal( 'POST', $base . '/updates', array_merge( $append, array( 'userId' => PHP_INT_MAX ) ) )->get_status(), 'An unauthorized actor was not rejected.' );
	$loaded = request_wal( 'GET', $base )->get_data();
	expect( $loaded['updates'][0]['data'] === $data && 1 === count( $loaded['updates'] ), 'Binary round trip or idempotency failed.' );

	for ( $seq = 2; $seq <= 103; $seq++ ) {
		expect( 201 === request_wal( 'POST', $base . '/updates', array_merge( $append, array( 'seq' => $seq ) ) )->get_status(), 'Sequential append failed.' );
	}
	$page = request_wal( 'GET', $base )->get_data();
	expect( 100 === count( $page['updates'] ) && $page['hasMore'] && 100 === $page['nextAfter'], 'First history page is not bounded correctly.' );
	$tail = request_wal( 'GET', $base, array( 'after' => 100, 'through' => 103 ) )->get_data();
	expect( 3 === count( $tail['updates'] ) && ! $tail['hasMore'] && 103 === $tail['nextAfter'], 'Frozen-head history pagination failed.' );
	expect( 409 === request_wal( 'GET', $base, array( 'after' => 104 ) )->get_status(), 'Invalid recovery cursor was not rejected.' );

	$checkpoint = array( 'seq' => 100, 'data' => $data );
	expect( 200 === request_wal( 'POST', $base . '/snapshot', $checkpoint )->get_status(), 'Checkpoint failed.' );
	expect( 200 === request_wal( 'POST', $base . '/snapshot', $checkpoint )->get_status(), 'Checkpoint retry failed.' );
	expect( 409 === request_wal( 'POST', $base . '/snapshot', array( 'seq' => 99, 'data' => $data ) )->get_status(), 'Checkpoint regression was not rejected.' );
	expect( 409 === request_wal( 'POST', $base . '/snapshot', array( 'seq' => 104, 'data' => $data ) )->get_status(), 'Future checkpoint was not rejected.' );
	expect( 409 === request_wal( 'POST', $base . '/snapshot', array( 'seq' => 100, 'data' => 'AAA=' ) )->get_status(), 'Conflicting checkpoint retry was not rejected.' );
	$loaded = request_wal( 'GET', $base )->get_data();
	expect( 100 === $loaded['snapshot']['seq'] && 3 === count( $loaded['updates'] ), 'Checkpoint plus tail recovery failed.' );
	expect( 200 === request_wal( 'POST', $base . '/updates', $append )->get_status(), 'Checkpointing removed the audit log or broke old retries.' );
	echo "WordPress WAL integration checks passed.\n";
} finally {
	wp_delete_post( $post_id, true );
	global $wpdb;
	foreach ( array( 'dmbc_doc_log', 'dmbc_doc_snapshots' ) as $suffix ) {
		$count = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$wpdb->prefix}{$suffix} WHERE post_id = %d", $post_id ) );
		expect( '0' === (string) $count, 'Deleting a post did not remove its collaboration history.' );
	}
}
