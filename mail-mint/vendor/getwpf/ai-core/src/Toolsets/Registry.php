<?php
/**
 * Toolset registry.
 *
 * A toolset groups tools for loading (token cost), the permissions screen and
 * the prompt. Plugins register theirs:
 *
 *     add_action( 'getwpf_ai/register_toolsets', function ( $registry ) {
 *         $registry->add( 'mail-mint.campaigns', array(
 *             'label'     => 'Email campaigns',
 *             'owner'     => 'mail-mint',
 *             'summary'   => 'Create, edit, schedule and analyse email campaigns.',
 *             'abilities' => array( 'mail-mint/list-campaigns', ... ),
 *             'playbook'  => 'Campaign rules: ...',      // prompt text sent with the toolset
 *             'contexts'  => array( 'campaign' ),        // conversation contexts that preload it
 *             'requires'  => null,                       // or callable returning bool
 *         ) );
 *     } );
 *
 * An ability belongs to the first toolset that lists it. Abilities of a
 * plugin that no toolset lists go to "<owner>.other", so nothing is hidden.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Toolsets;

defined( 'ABSPATH' ) || exit;

/**
 * Toolsets by id.
 */
final class Registry {

	/**
	 * Shared instance, built on first use.
	 *
	 * @var Registry|null
	 */
	private static $instance = null;

	/**
	 * Toolsets by id.
	 *
	 * @var array
	 */
	private $toolsets = array();

	/**
	 * Result of all(), until a toolset changes.
	 *
	 * @var array|null
	 */
	private $resolved = null;

	/**
	 * Abilities hidden with an unmet toolset (name => true), from all().
	 *
	 * @var array
	 */
	private $hidden = array();

	/**
	 * Shared registry; fires getwpf_ai/register_toolsets once.
	 *
	 * @return Registry
	 */
	public static function instance(): Registry {
		if ( null === self::$instance ) {
			self::$instance = new self();
			do_action( 'getwpf_ai/register_toolsets', self::$instance );
		}
		return self::$instance;
	}

	/**
	 * Forget the shared registry (tests).
	 *
	 * @return void
	 */
	public static function reset() {
		self::$instance = null;
	}

	/**
	 * Add or replace a toolset.
	 *
	 * @param string $id   Id, e.g. mail-mint.campaigns.
	 * @param array  $args Definition.
	 * @return void
	 */
	public function add( string $id, array $args ) {
		$id = strtolower( trim( $id ) );
		if ( '' === $id ) {
			return;
		}
		$this->resolved        = null;
		$this->toolsets[ $id ] = array(
			'id'        => $id,
			'label'     => isset( $args['label'] ) ? (string) $args['label'] : $id,
			'owner'     => isset( $args['owner'] ) ? (string) $args['owner'] : (string) strtok( $id, '.' ),
			'summary'   => isset( $args['summary'] ) ? (string) $args['summary'] : '',
			'abilities' => isset( $args['abilities'] ) ? array_values( array_unique( array_map( 'strval', (array) $args['abilities'] ) ) ) : array(),
			'playbook'  => isset( $args['playbook'] ) && ( is_string( $args['playbook'] ) || is_callable( $args['playbook'] ) ) ? $args['playbook'] : '',
			'contexts'  => isset( $args['contexts'] ) ? array_map( 'strval', (array) $args['contexts'] ) : array(),
			'always'    => ! empty( $args['always'] ),
			'requires'  => isset( $args['requires'] ) && is_callable( $args['requires'] ) ? $args['requires'] : null,
		);
	}

	/**
	 * Add abilities to an existing toolset (a Pro plugin extending Free's).
	 *
	 * @param string   $id        Toolset id.
	 * @param string[] $abilities Ability names.
	 * @return void
	 */
	public function extend( string $id, array $abilities ) {
		if ( isset( $this->toolsets[ $id ] ) ) {
			$this->resolved                     = null;
			$this->toolsets[ $id ]['abilities'] = array_values( array_unique( array_merge( $this->toolsets[ $id ]['abilities'], array_map( 'strval', $abilities ) ) ) );
		}
	}

	/**
	 * Every toolset whose requirement holds, with the abilities that exist
	 * on this site, plus "<owner>.other" for unlisted abilities. Sorted by id.
	 *
	 * @return array id => toolset.
	 */
	public function all(): array {
		if ( null !== $this->resolved ) {
			return $this->resolved;
		}
		$registered   = self::registeredAbilities();
		$listed       = array();
		$this->hidden = array();
		$out          = array();
		foreach ( $this->toolsets as $id => $toolset ) {
			if ( null !== $toolset['requires'] && ! call_user_func( $toolset['requires'] ) ) {
				// Hidden with its toolset: not moved to "<owner>.other".
				foreach ( $toolset['abilities'] as $name ) {
					if ( ! isset( $listed[ $name ] ) ) {
						$listed[ $name ]       = '';
						$this->hidden[ $name ] = true;
					}
				}
				continue;
			}
			$abilities = array();
			foreach ( $toolset['abilities'] as $name ) {
				if ( ( null === $registered || isset( $registered[ $name ] ) ) && ! isset( $listed[ $name ] ) ) {
					$abilities[]     = $name;
					$listed[ $name ] = $id;
				}
			}
			$toolset['abilities'] = $abilities;
			$out[ $id ]           = $toolset;
		}

		// Abilities of a toolset owner that no toolset lists.
		$owners = array();
		foreach ( $this->toolsets as $toolset ) {
			$owners[ $toolset['owner'] ] = true;
		}
		foreach ( null === $registered ? array() : array_keys( $registered ) as $name ) {
			$owner = (string) strtok( $name, '/' );
			if ( isset( $listed[ $name ] ) || ! isset( $owners[ $owner ] ) ) {
				continue;
			}
			$id = $owner . '.other';
			if ( ! isset( $out[ $id ] ) ) {
				$out[ $id ] = array(
					'id'        => $id,
					'label'     => __( 'Other tools', 'getwpf-ai' ),
					'owner'     => $owner,
					'summary'   => __( 'Tools not in another toolset.', 'getwpf-ai' ),
					'abilities' => array(),
					'playbook'  => '',
					'contexts'  => array(),
					'always'    => false,
					'requires'  => null,
				);
			}
			$out[ $id ]['abilities'][] = $name;
		}

		foreach ( $out as $id => $toolset ) {
			if ( empty( $toolset['abilities'] ) ) {
				unset( $out[ $id ] );
				continue;
			}
			sort( $out[ $id ]['abilities'] );
		}
		ksort( $out );
		// Only cache once the abilities exist (they register on init).
		if ( null !== $registered && function_exists( 'did_action' ) && did_action( 'wp_abilities_api_init' ) ) {
			$this->resolved = $out;
		}
		return $out;
	}

	/**
	 * One toolset.
	 *
	 * @param string $id Id.
	 * @return array|null
	 */
	public function get( string $id ) {
		$all = $this->all();
		return isset( $all[ $id ] ) ? $all[ $id ] : null;
	}

	/**
	 * Playbook text of a toolset (a callable playbook is built on demand).
	 *
	 * @param string $id Toolset.
	 * @return string
	 */
	public function playbook( string $id ): string {
		$toolset = $this->get( $id );
		if ( ! $toolset ) {
			return '';
		}
		$playbook = $toolset['playbook'];
		return is_callable( $playbook ) ? (string) call_user_func( $playbook ) : (string) $playbook;
	}

	/**
	 * Toolset of an ability.
	 *
	 * @param string $name Ability.
	 * @return string|null
	 */
	public function toolsetOf( string $name ) {
		foreach ( $this->all() as $id => $toolset ) {
			if ( in_array( $name, $toolset['abilities'], true ) ) {
				return $id;
			}
		}
		return null;
	}

	/**
	 * Whether an ability is hidden because its toolset's requirement fails.
	 *
	 * @param string $name Ability.
	 * @return bool
	 */
	public function isHidden( string $name ): bool {
		$this->all();
		return isset( $this->hidden[ $name ] );
	}

	/**
	 * Toolsets loaded up front for a conversation context, plus the
	 * always-on ones.
	 *
	 * @param string $owner        Plugin slug (host source).
	 * @param string $context_type Conversation context.
	 * @return string[]
	 */
	public function preloadFor( string $owner, string $context_type ): array {
		$ids = array();
		foreach ( $this->all() as $id => $toolset ) {
			$own = $owner === $toolset['owner'];
			// "<owner>.other" holds tools nobody grouped: always sent to the owner's copilot.
			if ( $toolset['always'] || ( $own && ( in_array( $context_type, $toolset['contexts'], true ) || $owner . '.other' === $id ) ) ) {
				$ids[] = $id;
			}
		}
		return $ids;
	}

	/**
	 * Registered ability names as a set, or null when the Abilities API is
	 * missing (then toolsets keep every listed name).
	 *
	 * @return array|null
	 */
	private static function registeredAbilities() {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return null;
		}
		$names = array();
		foreach ( wp_get_abilities() as $ability ) {
			$names[ $ability->get_name() ] = true;
		}
		return $names;
	}
}
