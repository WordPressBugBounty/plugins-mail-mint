<?php
/**
 * "AI-created" marker: posts the assistant (copilot or MCP) creates get a
 * meta flag, cleared the first time a person saves them. Plugins show an
 * "AI-created" badge while it is set.
 *
 * Posts of the types on `getwpf_ai/ai_created_post_types` are handled here.
 * Plugins with their own tables (Mail Mint campaigns) check active() in
 * their create/update paths.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Audit;

defined( 'ABSPATH' ) || exit;

/**
 * AI-created tracking.
 */
final class AiCreated {

	/**
	 * Post meta key (value: ability name that created the post).
	 */
	const META_KEY = '_getwpf_ai_created';

	/**
	 * Abilities executing right now (nesting depth).
	 *
	 * @var int
	 */
	private static $depth = 0;

	/**
	 * Ability being executed (outermost).
	 *
	 * @var string
	 */
	private static $ability = '';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'wp_before_execute_ability', array( __CLASS__, 'enter' ), 1, 1 );
		add_action( 'wp_after_execute_ability', array( __CLASS__, 'leave' ), 999, 1 );
		add_action( 'wp_insert_post', array( __CLASS__, 'onInsert' ), 10, 3 );
	}

	/**
	 * An ability started.
	 *
	 * @param string $name Ability.
	 * @return void
	 */
	public static function enter( $name ) {
		if ( 0 === self::$depth ) {
			self::$ability = (string) $name;
		}
		++self::$depth;
	}

	/**
	 * An ability finished. (Core skips this hook when the ability returns an
	 * error; a request that runs an ability is an AI request anyway.)
	 *
	 * @return void
	 */
	public static function leave() {
		self::$depth = max( 0, self::$depth - 1 );
		if ( 0 === self::$depth ) {
			self::$ability = '';
		}
	}

	/**
	 * Whether code is running inside an AI tool call.
	 *
	 * @return bool
	 */
	public static function active(): bool {
		return self::$depth > 0;
	}

	/**
	 * Ability running now, '' outside a tool call.
	 *
	 * @return string
	 */
	public static function ability(): string {
		return self::$ability;
	}

	/**
	 * Post types tracked.
	 *
	 * @return string[]
	 */
	public static function postTypes(): array {
		$types = apply_filters( 'getwpf_ai/ai_created_post_types', array() );
		return is_array( $types ) ? array_values( array_filter( array_map( 'strval', $types ) ) ) : array();
	}

	/**
	 * Mark a new post made by an AI tool; clear the mark when a person
	 * saves it.
	 *
	 * @param int      $post_id Post id.
	 * @param \WP_Post $post    Post.
	 * @param bool     $update  Update.
	 * @return void
	 */
	public static function onInsert( $post_id, $post, $update ) {
		if ( ! is_object( $post ) || ! in_array( $post->post_type, self::postTypes(), true ) || wp_is_post_revision( $post_id ) || wp_is_post_autosave( $post_id ) ) {
			return;
		}
		if ( self::active() ) {
			if ( ! $update ) {
				update_post_meta( (int) $post_id, self::META_KEY, self::$ability );
			}
			return;
		}
		if ( $update && ! wp_doing_cron() && get_current_user_id() > 0 ) {
			delete_post_meta( (int) $post_id, self::META_KEY );
		}
	}

	/**
	 * Whether a post still carries the mark.
	 *
	 * @param int $post_id Post id.
	 * @return bool
	 */
	public static function isPost( int $post_id ): bool {
		return '' !== (string) get_post_meta( $post_id, self::META_KEY, true );
	}

	/**
	 * Drop the mark (a plugin's own edit path, when it doesn't save the post).
	 *
	 * @param int $post_id Post id.
	 * @return void
	 */
	public static function clearPost( int $post_id ) {
		if ( ! self::active() ) {
			delete_post_meta( $post_id, self::META_KEY );
		}
	}
}
