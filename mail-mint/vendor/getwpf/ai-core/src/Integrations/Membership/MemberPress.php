<?php
/**
 * MemberPress.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Integrations\Membership;

defined( 'ABSPATH' ) || exit;

/**
 * MemberPress: memberships are `memberpressproduct` posts; a member's
 * access comes from MeprUser and its transactions.
 */
final class MemberPress implements Adapter {

	/**
	 * {@inheritDoc}
	 *
	 * @return string
	 */
	public function id(): string {
		return 'memberpress';
	}

	/**
	 * {@inheritDoc}
	 *
	 * @return bool
	 */
	public function active(): bool {
		return class_exists( 'MeprUser' );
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
					'source' => 'memberpress',
				);
			},
			get_posts(
				array(
					'post_type'   => 'memberpressproduct',
					'post_status' => 'publish',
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
		$user   = new \MeprUser( $user_id );
		$active = array_map( 'intval', (array) $user->active_product_subscriptions( 'ids' ) );
		$rows   = array();
		foreach ( $this->transactions( 'user_id', $user_id ) as $txn ) {
			$level = (int) $txn->product_id;
			if ( isset( $rows[ $level ] ) ) {
				continue;
			}
			$rows[ $level ] = array(
				'source'   => $this->id(),
				'level_id' => $level,
				'level'    => get_the_title( $level ),
				'status'   => in_array( $level, $active, true ) ? 'active' : 'inactive',
				'start'    => $txn->created_at ? mysql2date( 'Y-m-d', $txn->created_at ) : null,
				'end'      => ( $txn->expires_at && '0000-00-00 00:00:00' !== $txn->expires_at ) ? mysql2date( 'Y-m-d', $txn->expires_at ) : null,
			);
		}
		return array_values( $rows );
	}

	/**
	 * {@inheritDoc}
	 *
	 * @param int $level_id Level.
	 * @return array
	 */
	public function members( int $level_id ): array {
		$rows = array();
		$now  = current_time( 'mysql', true );
		foreach ( $this->transactions( 'product_id', $level_id ) as $txn ) {
			$user = (int) $txn->user_id;
			if ( isset( $rows[ $user ] ) ) {
				continue;
			}
			$open          = ! $txn->expires_at || '0000-00-00 00:00:00' === $txn->expires_at || $txn->expires_at > $now;
			$rows[ $user ] = array(
				'status' => in_array( $txn->status, array( 'complete', 'confirmed' ), true ) && $open ? 'active' : 'inactive',
				'start'  => $txn->created_at ? mysql2date( 'Y-m-d', $txn->created_at ) : null,
				'end'    => $open ? null : mysql2date( 'Y-m-d', $txn->expires_at ),
			);
		}
		return $rows;
	}

	/**
	 * Latest transactions first.
	 *
	 * @param string $column user_id|product_id.
	 * @param int    $value  Id.
	 * @return array
	 */
	private function transactions( string $column, int $value ): array {
		global $wpdb;
		$table = $wpdb->prefix . 'mepr_transactions';
		$sql   = 'user_id' === $column
			? "SELECT * FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT 500"
			: "SELECT * FROM {$table} WHERE product_id = %d ORDER BY id DESC LIMIT 5000";
		$rows  = $wpdb->get_results( $wpdb->prepare( $sql, $value ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $rows ) ? $rows : array();
	}
}
