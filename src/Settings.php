<?php
/**
 * Plugin settings stored in one option.
 *
 * @package SWNewspaper2
 */

declare(strict_types=1);

namespace SWNewspaper2;

final class Settings {

	public const OPTION = 'swnewspaper2_settings';

	/**
	 * @return array{dflip_id: int, media_folder_id: int}
	 */
	public function get(): array {
		$stored = get_option( self::OPTION, array() );
		$stored = is_array( $stored ) ? $stored : array();

		return array(
			'dflip_id'        => isset( $stored['dflip_id'] ) ? (int) $stored['dflip_id'] : 0,
			'media_folder_id' => isset( $stored['media_folder_id'] ) ? (int) $stored['media_folder_id'] : 0,
		);
	}

	/**
	 * Persist settings after validating that the referenced objects exist.
	 */
	public function save( int $dflip_id, int $media_folder_id ): void {
		if ( $dflip_id > 0 && 'dflip' !== get_post_type( $dflip_id ) ) {
			$dflip_id = 0;
		}
		if ( $media_folder_id > 0 && ! term_exists( $media_folder_id, Newspaper_Repository::FOLDER_TAXONOMY ) ) {
			$media_folder_id = 0;
		}

		update_option(
			self::OPTION,
			array(
				'dflip_id'        => $dflip_id,
				'media_folder_id' => $media_folder_id,
			),
			false
		);
	}

	/**
	 * Update the configured dFlip book, preserving unrelated book settings.
	 * A zero PDF ID clears the book when the archive becomes empty.
	 */
	public function update_dflip( int $pdf_id, int $thumbnail_id ): void {
		$dflip_id = $this->get()['dflip_id'];
		if ( $dflip_id < 1 || 'dflip' !== get_post_type( $dflip_id ) ) {
			return;
		}

		$data = get_post_meta( $dflip_id, '_dflip_data', true );
		$data = is_array( $data ) ? $data : array();

		$data['pdf_source'] = $pdf_id > 0 ? (string) wp_get_attachment_url( $pdf_id ) : '';
		$data['pdf_thumb']  = $thumbnail_id > 0 ? (string) wp_get_attachment_url( $thumbnail_id ) : '';

		update_post_meta( $dflip_id, '_dflip_data', $data );
	}

	/**
	 * Available dFlip book configurations (empty when dFlip is not installed).
	 *
	 * @return array<int, \WP_Post>
	 */
	public function dflip_configs(): array {
		if ( ! post_type_exists( 'dflip' ) ) {
			return array();
		}
		return get_posts(
			array(
				'post_type'      => 'dflip',
				'post_status'    => 'any',
				'posts_per_page' => 100,
				'orderby'        => 'title',
				'order'          => 'ASC',
			)
		);
	}

	/**
	 * Media folders of the WP Media Folder plugin (empty when it is not installed).
	 *
	 * @return array<int, \WP_Term>
	 */
	public function media_folders(): array {
		if ( ! taxonomy_exists( Newspaper_Repository::FOLDER_TAXONOMY ) ) {
			return array();
		}
		$terms = get_terms(
			array(
				'taxonomy'   => Newspaper_Repository::FOLDER_TAXONOMY,
				'hide_empty' => false,
			)
		);
		return is_wp_error( $terms ) ? array() : $terms;
	}
}
