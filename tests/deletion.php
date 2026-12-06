<?php
/**
 * Standalone deletion regressions using in-memory WordPress doubles.
 * Run: php tests/deletion.php
 *
 * @package SWNewspaper2
 */
declare(strict_types=1);

use SWNewspaper2\Admin\Admin_Page;
use SWNewspaper2\Newspaper_Repository;
use SWNewspaper2\Pdf_Thumbnailer;
use SWNewspaper2\Settings;
use SWNewspaper2\Upload_Service;

final class WP_Post {
	public function __construct( public int $ID, public string $post_type = 'attachment' ) {}
}
final class Deletion_Redirect extends RuntimeException {}
function get_option( string $name, mixed $default = false ): mixed { return $GLOBALS['options'][ $name ] ?? $default; }
function get_post_type( int $id ): string|false { return $GLOBALS['posts'][ $id ]->post_type ?? false; }
function get_post_meta( int $id, string $key, bool $single ): mixed { return $GLOBALS['meta'][ $id ][ $key ] ?? ''; }
function update_post_meta( int $id, string $key, mixed $value ): void { $GLOBALS['meta'][ $id ][ $key ] = $value; }
function get_posts( array $args ): array {
	$posts = array_filter( $GLOBALS['posts'], static fn( WP_Post $post ): bool =>
		'attachment' === $post->post_type && '1' === (string) get_post_meta( $post->ID, Newspaper_Repository::META_FLAG, true )
	);
	usort( $posts, static fn( WP_Post $a, WP_Post $b ): int => strcmp(
		get_post_meta( $b->ID, Newspaper_Repository::META_DATE, true ),
		get_post_meta( $a->ID, Newspaper_Repository::META_DATE, true )
	) );
	return $args['posts_per_page'] > 0 ? array_slice( $posts, 0, $args['posts_per_page'] ) : $posts;
}
function wp_get_attachment_url( int $id ): string|false { return isset( $GLOBALS['posts'][ $id ] ) ? 'https://example.test/media/' . $id : false; }
function wp_delete_attachment( int $id, bool $force ): WP_Post|false|null {
	if ( array_key_exists( $id, $GLOBALS['blocked'] ) ) { return $GLOBALS['blocked'][ $id ]; }
	$post = $GLOBALS['posts'][ $id ] ?? null;
	unset( $GLOBALS['posts'][ $id ], $GLOBALS['meta'][ $id ] );
	return $post;
}
function absint( mixed $value ): int { return abs( (int) $value ); }
function check_admin_referer( string $action ): void {}
function current_user_can( string $capability, int $id ): bool { return true; }
function admin_url( string $path ): string { return 'https://example.test/wp-admin/' . $path; }
function add_query_arg( array $args, string $url ): string { return $url . '?' . http_build_query( $args ); }
function wp_safe_redirect( string $url ): never { throw new Deletion_Redirect( $url ); }
function check( bool $condition, string $message ): void {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
	echo 'PASS: ' . $message . PHP_EOL;
}
function fixture(): Admin_Page {
	$GLOBALS['posts'] = array( 1 => new WP_Post( 1 ), 2 => new WP_Post( 2 ), 11 => new WP_Post( 11 ), 12 => new WP_Post( 12 ), 20 => new WP_Post( 20, 'dflip' ) );
	$GLOBALS['meta'] = array(
		1 => array( Newspaper_Repository::META_FLAG => 1, Newspaper_Repository::META_DATE => '2024-02-01', Newspaper_Repository::META_THUMB_ID => 11 ),
		2 => array( Newspaper_Repository::META_FLAG => 1, Newspaper_Repository::META_DATE => '2024-01-01', Newspaper_Repository::META_THUMB_ID => 12 ),
		20 => array( '_dflip_data' => array( 'pdf_source' => wp_get_attachment_url( 1 ), 'pdf_thumb' => wp_get_attachment_url( 11 ), 'other' => 'kept' ) ),
	);
	$GLOBALS['options'] = array( Settings::OPTION => array( 'dflip_id' => 20 ) );
	$GLOBALS['blocked'] = array();
	$settings = new Settings();
	$repository = new Newspaper_Repository();
	return new Admin_Page( $settings, $repository, new Upload_Service( $settings, $repository, new Pdf_Thumbnailer() ) );
}
function delete_issue( Admin_Page $admin, int $id ): string {
	$_POST = array( 'newspaper_id' => (string) $id );
	try { $admin->handle_delete(); } catch ( Deletion_Redirect $redirect ) { return $redirect->getMessage(); }
	throw new RuntimeException( 'The deletion handler did not redirect.' );
}

foreach ( array( 'Newspaper_Repository', 'Settings', 'Pdf_Thumbnailer', 'Upload_Service', 'Admin/Admin_Page' ) as $class ) {
	require dirname( __DIR__ ) . '/src/' . $class . '.php';
}

$admin = fixture();
$expected = array( 'pdf_source' => wp_get_attachment_url( 2 ), 'pdf_thumb' => wp_get_attachment_url( 12 ), 'other' => 'kept' );
check( str_contains( delete_issue( $admin, 1 ), 'swnp_notice=deleted' ), 'Deleting the current issue succeeds.' );
check( $expected === get_post_meta( 20, '_dflip_data', true ), 'Deleting the current issue restores the previous PDF and cover, preserving other dFlip settings.' );
check( ! isset( $GLOBALS['posts'][1] ) && ! isset( $GLOBALS['posts'][11] ), 'The deleted PDF and cover are removed.' );
check( str_contains( delete_issue( $admin, 2 ), 'swnp_notice=deleted' ), 'Deleting the final issue succeeds.' );
check( array( 'pdf_source' => '', 'pdf_thumb' => '', 'other' => 'kept' ) === get_post_meta( 20, '_dflip_data', true ), 'An empty archive clears both dFlip references.' );

$admin = fixture();
$expected = get_post_meta( 20, '_dflip_data', true );
delete_issue( $admin, 2 );
check( $expected === get_post_meta( 20, '_dflip_data', true ), 'Deleting an older issue keeps the current preview.' );

foreach ( array( false, null ) as $deletion_result ) {
	$admin = fixture();
	$GLOBALS['blocked'][1] = $deletion_result;
	$expected = get_post_meta( 20, '_dflip_data', true );
	check( str_contains( delete_issue( $admin, 1 ), 'swnp_notice=delete_failed' ), 'An unsuccessful PDF deletion reports failure.' );
	check( isset( $GLOBALS['posts'][1], $GLOBALS['posts'][11] ) && $expected === get_post_meta( 20, '_dflip_data', true ), 'An unsuccessful PDF deletion preserves the PDF, cover and preview.' );
}

$admin = fixture();
unset( $GLOBALS['meta'][2][ Newspaper_Repository::META_THUMB_ID ] );
delete_issue( $admin, 1 );
check( wp_get_attachment_url( 2 ) === get_post_meta( 20, '_dflip_data', true )['pdf_source'] && '' === get_post_meta( 20, '_dflip_data', true )['pdf_thumb'], 'A previous issue without a cover clears the removed thumbnail.' );

$admin = fixture();
$GLOBALS['meta'][20]['_dflip_data'] = 'corrupt';
delete_issue( $admin, 1 );
check( array( 'pdf_source' => wp_get_attachment_url( 2 ), 'pdf_thumb' => wp_get_attachment_url( 12 ) ) === get_post_meta( 20, '_dflip_data', true ), 'Corrupt dFlip data is replaced with the remaining issue.' );

foreach ( array( 0, 999, 2 ) as $dflip_id ) {
	$admin = fixture();
	$GLOBALS['options'][ Settings::OPTION ]['dflip_id'] = $dflip_id;
	$expected = get_post_meta( 20, '_dflip_data', true );
	check( str_contains( delete_issue( $admin, 1 ), 'swnp_notice=deleted' ) && $expected === get_post_meta( 20, '_dflip_data', true ), 'Deletion works without a valid configured dFlip book.' );
}
