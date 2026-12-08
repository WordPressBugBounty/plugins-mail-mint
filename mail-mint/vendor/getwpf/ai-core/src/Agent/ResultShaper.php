<?php
/**
 * Keeps tool traffic small:
 *   - list tools accept `fields[]` (only those columns of each row) and
 *     default to 10 rows a page;
 *   - an oversized result is cut at whole rows with a note on how to get
 *     the rest, instead of being chopped into broken JSON;
 *   - in the history sent to the model, tool results of older turns become
 *     one-line stubs.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Agent;

defined( 'ABSPATH' ) || exit;

/**
 * Result shaping helpers.
 */
final class ResultShaper {

	/**
	 * Default page size added when the model gives none.
	 */
	const DEFAULT_PER_PAGE = 10;

	/**
	 * Turns whose tool results stay whole in the history.
	 */
	const KEEP_TURNS = 2;

	/**
	 * Whether a tool lists rows (gets `fields[]` and a page default).
	 *
	 * @param string $name   Tool.
	 * @param array  $schema Input schema.
	 * @return bool
	 */
	public static function isList( string $name, array $schema ): bool {
		$short = substr( $name, (int) strpos( $name, '/' ) + 1 );
		return 0 === strpos( $short, 'list-' ) || ( isset( $schema['properties'] ) && is_array( $schema['properties'] ) && isset( $schema['properties']['per_page'] ) );
	}

	/**
	 * Add the `fields` property to a list tool's schema (when it has none).
	 *
	 * @param string $name   Tool.
	 * @param mixed  $schema Normalised schema.
	 * @return mixed
	 */
	public static function schema( string $name, $schema ) {
		if ( ! is_array( $schema ) || ! self::isList( $name, $schema ) || ! is_array( isset( $schema['properties'] ) ? $schema['properties'] : null ) || isset( $schema['properties']['fields'] ) ) {
			return $schema;
		}
		$schema['properties']['fields'] = array(
			'type'        => 'array',
			'items'       => array( 'type' => 'string' ),
			'description' => 'Only these keys of each row (id is always kept).',
		);
		return $schema;
	}

	/**
	 * Prepare arguments: take out `fields` the tool doesn't know, add the
	 * default page size.
	 *
	 * @param array $arguments Arguments.
	 * @param array $schema    The ability's own input schema.
	 * @param string $name     Tool.
	 * @return array { arguments, fields }
	 */
	public static function arguments( array $arguments, array $schema, string $name ): array {
		$own    = isset( $schema['properties'] ) && is_array( $schema['properties'] ) ? $schema['properties'] : array();
		$fields = array();
		if ( isset( $arguments['fields'] ) && ! isset( $own['fields'] ) ) {
			$fields = array_values( array_filter( array_map( 'strval', (array) $arguments['fields'] ) ) );
			unset( $arguments['fields'] );
		}
		if ( isset( $own['per_page'] ) && ! isset( $arguments['per_page'] ) && self::isList( $name, $schema ) ) {
			$default = isset( $own['per_page']['default'] ) ? (int) $own['per_page']['default'] : 0;
			if ( 0 === $default || $default > self::DEFAULT_PER_PAGE ) {
				$arguments['per_page'] = self::DEFAULT_PER_PAGE;
			}
		}
		return array(
			'arguments' => $arguments,
			'fields'    => $fields,
		);
	}

	/**
	 * Keep only some keys of every row of the result's lists.
	 *
	 * @param mixed $result Result.
	 * @param array $fields Keys.
	 * @return mixed
	 */
	public static function project( $result, array $fields ) {
		if ( empty( $fields ) || ! is_array( $result ) ) {
			return $result;
		}
		$keep = array_flip( array_merge( array( 'id' ), $fields ) );
		if ( self::isRows( $result ) ) {
			return array_map(
				static function ( $row ) use ( $keep ) {
					return array_intersect_key( $row, $keep );
				},
				$result
			);
		}
		foreach ( $result as $key => $value ) {
			if ( is_array( $value ) && self::isRows( $value ) ) {
				$result[ $key ] = self::project( $value, $fields );
			}
		}
		return $result;
	}

	/**
	 * JSON for the model, at most $limit characters. Over the limit, rows are
	 * dropped from the end of the largest list and a `_truncated` note says
	 * how many were left out and how to get them.
	 *
	 * @param mixed $result Result.
	 * @param int   $limit  Characters.
	 * @return string
	 */
	public static function encode( $result, int $limit ): string {
		$encoded = wp_json_encode( $result );
		if ( false === $encoded ) {
			return '"<unencodable result>"';
		}
		if ( strlen( $encoded ) <= $limit ) {
			return $encoded;
		}

		if ( is_array( $result ) ) {
			$path = self::largestList( $result );
			if ( null !== $path ) {
				$rows  = '' === $path ? $result : $result[ $path ];
				$total = count( $rows );
				$keep  = $total;
				while ( $keep > 0 ) {
					$keep    = (int) floor( $keep * 0.75 );
					$trimmed = $result;
					if ( '' === $path ) {
						$trimmed = array_slice( $rows, 0, $keep );
						$trimmed = array(
							'rows'       => $trimmed,
							'_truncated' => self::note( $keep, $total ),
						);
					} else {
						$trimmed[ $path ]      = array_slice( $rows, 0, $keep );
						$trimmed['_truncated'] = self::note( $keep, $total );
					}
					$encoded = wp_json_encode( $trimmed );
					if ( false !== $encoded && strlen( $encoded ) <= $limit ) {
						return $encoded;
					}
				}
			}
		}

		return (string) wp_json_encode(
			array(
				'_truncated' => 'The result was too large to show. Ask for less: filters, a smaller per_page, or fields[].',
				'preview'    => substr( $encoded, 0, max( 0, $limit - 200 ) ),
			)
		);
	}

	/**
	 * History with tool results of older turns replaced by stubs. Assistant
	 * calls and tool_call ids stay, so every provider still pairs them.
	 *
	 * @param array $messages Messages (content as JSON string or array).
	 * @return array
	 */
	public static function compact( array $messages ): array {
		$user_turns = 0;
		$cutoff     = -1;
		for ( $i = count( $messages ) - 1; $i >= 0; $i-- ) {
			if ( 'user' === ( isset( $messages[ $i ]['role'] ) ? $messages[ $i ]['role'] : '' ) ) {
				++$user_turns;
				if ( self::KEEP_TURNS === $user_turns ) {
					$cutoff = $i; // Start of the oldest turn kept whole.
					break;
				}
			}
		}
		if ( $cutoff <= 0 ) {
			return $messages;
		}
		foreach ( $messages as $i => $message ) {
			if ( $i >= $cutoff || 'tool' !== ( isset( $message['role'] ) ? $message['role'] : '' ) ) {
				continue;
			}
			$content = isset( $message['content'] ) ? $message['content'] : array();
			$as_json = is_string( $content );
			$content = $as_json ? json_decode( $content, true ) : $content;
			if ( ! is_array( $content ) || ! isset( $content['content'] ) ) {
				continue;
			}
			$content['content']        = (string) wp_json_encode( array( '_compacted' => self::stub( (string) ( isset( $content['name'] ) ? $content['name'] : '' ), (string) $content['content'] ) ) );
			$messages[ $i ]['content'] = $as_json ? (string) wp_json_encode( $content ) : $content;
		}
		return $messages;
	}

	/**
	 * One-line description of an old tool result.
	 *
	 * @param string $name    Tool.
	 * @param string $content Result JSON.
	 * @return string
	 */
	public static function stub( string $name, string $content ): string {
		$data = json_decode( $content, true );
		$what = strlen( $content ) . ' chars';
		if ( is_array( $data ) ) {
			$path = self::largestList( $data );
			if ( null !== $path ) {
				$rows = '' === $path ? $data : $data[ $path ];
				$ids  = array_values( array_filter( array_column( $rows, 'id' ), 'is_scalar' ) );
				$what = count( $rows ) . ' rows' . ( $ids ? ', ids ' . implode( ',', array_slice( $ids, 0, 10 ) ) . ( count( $ids ) > 10 ? ',...' : '' ) : '' );
			} elseif ( isset( $data['id'] ) && is_scalar( $data['id'] ) ) {
				$what = 'id ' . $data['id'];
			} elseif ( isset( $data['error'] ) && is_scalar( $data['error'] ) ) {
				$what = 'error ' . $data['error'];
			}
		}
		return sprintf( '[%s: %s; earlier result, call the tool again if you need it]', $name, $what );
	}

	/**
	 * Whether an array is a list of rows (arrays).
	 *
	 * @param array $value Value.
	 * @return bool
	 */
	private static function isRows( array $value ): bool {
		if ( empty( $value ) || array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
			return false;
		}
		foreach ( $value as $row ) {
			if ( ! is_array( $row ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Key of the longest list of rows in a result ('' for the result itself),
	 * or null when there is none.
	 *
	 * @param array $result Result.
	 * @return string|null
	 */
	private static function largestList( array $result ) {
		if ( self::isRows( $result ) ) {
			return '';
		}
		$best = null;
		$size = 0;
		foreach ( $result as $key => $value ) {
			if ( is_array( $value ) && self::isRows( $value ) && count( $value ) > $size ) {
				$best = (string) $key;
				$size = count( $value );
			}
		}
		return $best;
	}

	/**
	 * Truncation note.
	 *
	 * @param int $shown Rows shown.
	 * @param int $total Rows the tool returned.
	 * @return string
	 */
	private static function note( int $shown, int $total ): string {
		return sprintf( 'Showing %1$d of %2$d rows to stay within size. Ask for the next page, a smaller per_page, or fewer fields[].', $shown, $total );
	}
}
