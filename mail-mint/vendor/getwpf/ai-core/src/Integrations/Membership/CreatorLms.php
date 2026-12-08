<?php
/**
 * CreatorLMS memberships.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Membership;

defined( 'ABSPATH' ) || exit;

/**
 * CreatorLMS: `crlms-membership` posts and {prefix}crlms_user_membership.
 */
final class CreatorLms implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'creatorlms';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return post_type_exists( 'crlms-membership' );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return array
	 */
	public function levels(): array {
		return array_map(
			static function ( $post ) {
				return array(
					'id'     => (int) $post->ID,
					'name'   => $post->post_title,
					'source' => 'creatorlms',
				);
			},
			get_posts(
				array(
					'post_type'   => 'crlms-membership',
					'post_status' => 'any',
					'numberposts' => 200,
				)
			)
		);
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $user_id User.
	 * @return array
	 */
	public function memberships( int $user_id ): array {
		$rows = array();
		foreach ( $this->query( 'user_id', $user_id ) as $row ) {
			$rows[] = array(
				'source'   => $this->id(),
				'level_id' => (int) $row['membership_id'],
				'level'    => get_the_title( (int) $row['membership_id'] ),
			) + $this->state( $row );
		}
		return $rows;
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $level_id Level.
	 * @return array
	 */
	public function members( int $level_id ): array {
		$rows = array();
		foreach ( $this->query( 'membership_id', $level_id ) as $row ) {
			$rows[ (int) $row['user_id'] ] = $this->state( $row );
		}
		return $rows;
	}

	/**
	 * Rows.
	 *
	 * @param string $column user_id|membership_id.
	 * @param int    $value  Id.
	 * @return array
	 */
	private function query( string $column, int $value ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'crlms_user_membership';
		$sql   = 'user_id' === $column
			? "SELECT * FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT 200"
			: "SELECT * FROM {$table} WHERE membership_id = %d ORDER BY id DESC LIMIT 2000";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $value ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Status and dates.
	 *
	 * @param array $row Row.
	 * @return array
	 */
	private function state( array $row ): array {
		return array(
			'status' => (string) $row['status'],
			'start'  => $row['start_date'] ? mysql2date( 'Y-m-d', $row['start_date'] ) : null,
			'end'    => $row['end_date'] ? mysql2date( 'Y-m-d', $row['end_date'] ) : null,
		);
	}
}
