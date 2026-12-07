<?php
/**
 * Deletion and dFlip fallback against real WordPress posts, metadata and caches.
 * Requires the disposable database described in tests/README.md.
 *
 * @package SWNewspaper2
 */
declare(strict_types=1);

use SWNewspaper2\Admin\Admin_Page;
use SWNewspaper2\Newspaper_Repository;
use SWNewspaper2\Pdf_Thumbnailer;
use SWNewspaper2\Settings;
use SWNewspaper2\Upload_Service;

require __DIR__ . '/wordpress.php';
final class Deletion_WP_Redirect extends RuntimeException {}
$redirect = static function ( string $url ): never { throw new Deletion_WP_Redirect( $url ); };
add_filter( 'wp_redirect', $redirect );
register_post_type( 'dflip' );
$settings = new Settings();
$repository = new Newspaper_Repository();
$admin = new Admin_Page( $settings, $repository, new Upload_Service( $settings, $repository, new Pdf_Thumbnailer() ) );
$ids = array();
$dflip_id = 0;
$keep = null;
$delete = static function ( int $id ) use ( $admin ): string {
	$_POST = array( 'newspaper_id' => (string) $id );
	$_REQUEST = array( '_wpnonce' => wp_create_nonce( 'swnewspaper2_delete_' . $id ) );
	try { $admin->handle_delete(); } catch ( Deletion_WP_Redirect $stop ) { return $stop->getMessage(); }
	throw new RuntimeException( 'Deletion did not redirect.' );
};
try {
	swnewspaper2_check( array() === $repository->all(), 'Deletion regressions start with an empty archive.' );
	// Insert out of issue-date order: fallback must not use insertion order.
	foreach ( array( '2024-02-01', '2024-01-01', '2024-03-01' ) as $date ) {
		$pdf = wp_insert_attachment( array( 'post_title' => $date, 'post_status' => 'inherit', 'post_mime_type' => 'application/pdf' ), 'deletion-' . $date . '.pdf' );
		$cover = wp_insert_attachment( array( 'post_title' => $date . ' cover', 'post_status' => 'inherit', 'post_mime_type' => 'image/png' ), 'deletion-' . $date . '.png' );
		$ids[] = $pdf;
		$ids[] = $cover;
		$repository->mark( $pdf, $cover, $date );
	}
	$dflip_id = wp_insert_post( array( 'post_type' => 'dflip', 'post_title' => 'Deletion preview', 'post_status' => 'publish' ) );
	$settings->save( $dflip_id, 0 );
	$expected = array( 'pdf_source' => wp_get_attachment_url( $ids[4] ), 'pdf_thumb' => wp_get_attachment_url( $ids[5] ), 'other' => 'kept' );
	update_post_meta( $dflip_id, '_dflip_data', $expected );
	// Prime the latest query and book metadata before mutation.
	swnewspaper2_check( $ids[4] === $repository->latest()->ID, 'The newest issue is selected by issue date.' );
	$keep = static fn( $delete, $post ) => $ids[4] === $post->ID ? false : $delete;
	add_filter( 'pre_delete_attachment', $keep, 10, 2 );
	swnewspaper2_check( str_contains( $delete( $ids[4] ), 'swnp_notice=delete_failed' ), 'A blocked current PDF reports failure.' );
	swnewspaper2_check( null !== get_post( $ids[5] ) && $expected === get_post_meta( $dflip_id, '_dflip_data', true ), 'Blocking only the PDF preserves its cover and dFlip preview.' );
	remove_filter( 'pre_delete_attachment', $keep );
	$keep = null;

	$delete( $ids[2] );
	swnewspaper2_check( $expected === get_post_meta( $dflip_id, '_dflip_data', true ), 'Deleting an older issue leaves the current dFlip preview unchanged.' );
	$expected['pdf_source'] = wp_get_attachment_url( $ids[0] );
	$expected['pdf_thumb'] = wp_get_attachment_url( $ids[1] );
	swnewspaper2_check( str_contains( $delete( $ids[4] ), 'swnp_notice=deleted' ), 'Deleting the current issue succeeds in WordPress.' );
	swnewspaper2_check( $expected === get_post_meta( $dflip_id, '_dflip_data', true ) && $ids[0] === $repository->latest()->ID, 'The previous issue and cover replace the deleted current issue, including warm caches.' );
	swnewspaper2_check( null === get_post( $ids[4] ) && null === get_post( $ids[5] ), 'WordPress deletes the current PDF and cover.' );
	$delete( $ids[0] );
	swnewspaper2_check( null === $repository->latest() && array( 'pdf_source' => '', 'pdf_thumb' => '', 'other' => 'kept' ) === get_post_meta( $dflip_id, '_dflip_data', true ), 'Deleting the final issue clears the book without losing unrelated settings.' );
} finally {
	if ( null !== $keep ) { remove_filter( 'pre_delete_attachment', $keep ); }
	remove_filter( 'wp_redirect', $redirect );
	$_POST = $_REQUEST = array();
	foreach ( $ids as $id ) { wp_delete_attachment( $id, true ); }
	if ( $dflip_id > 0 ) { wp_delete_post( $dflip_id, true ); }
	delete_option( Settings::OPTION );
}
