<?php
/**
 * "Approve and allow this tool for this conversation" (spec §5.5): a write
 * tool the person allowed once runs without asking for the rest of the
 * conversation. Never for destructive, egress or admin tools (the floor),
 * and only in the copilot. Grants live 24 hours.
 *
 * The conversation is the one set on Taint::setConversation().
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Policy;

defined( 'ABSPATH' ) || exit;

/**
 * Per-conversation tool grants.
 */
final class ConversationGrants {

	/**
	 * Transient prefix.
	 */
	const KEY = 'getwpf_ai_grants_';

	/**
	 * Allow a tool for the current conversation.
	 *
	 * @param string $name Ability name.
	 * @return bool False when the floor forbids it or no conversation is set.
	 */
	public static function allow( string $name ): bool {
		$conversation = Taint::conversation();
		if ( '' === $conversation || Policy::AUTO !== Policy::floorFor( Tiers::of( $name ) ) ) {
			return false;
		}
		$grants          = self::grants();
		$grants[ $name ] = true;
		set_transient( self::KEY . md5( $conversation ), $grants, DAY_IN_SECONDS );
		return true;
	}

	/**
	 * Whether a tool is allowed for the current conversation.
	 *
	 * @param string $name Ability name.
	 * @return bool
	 */
	public static function allows( string $name ): bool {
		return '' !== Taint::conversation() && ! empty( self::grants()[ $name ] ) && Policy::AUTO === Policy::floorFor( Tiers::of( $name ) );
	}

	/**
	 * Which approval scopes the confirmation card may offer for a tool.
	 *
	 * - conversation: read/write tools (not destructive, egress or admin);
	 * - always: same tools, admins only, and only when per-tool overrides
	 *   are enabled (Pro).
	 *
	 * @param string $name Ability name.
	 * @return array{conversation: bool, always: bool}
	 */
	public static function options( string $name ): array {
		$above_floor = Policy::AUTO === Policy::floorFor( Tiers::of( $name ) );
		return array(
			'conversation' => $above_floor,
			'always'       => $above_floor && Policy::overridesEnabled() && function_exists( 'current_user_can' ) && current_user_can( 'manage_options' ),
		);
	}

	/**
	 * Apply the scope the person chose when approving calls.
	 *
	 * @param string[] $names Approved ability names.
	 * @param string   $scope once|conversation|always.
	 * @return string[] Names the scope was applied to.
	 */
	public static function applyApproval( array $names, string $scope ): array {
		$applied = array();
		foreach ( array_unique( array_filter( $names, 'is_string' ) ) as $name ) {
			$options = self::options( $name );
			if ( 'conversation' === $scope && $options['conversation'] && self::allow( $name ) ) {
				$applied[] = $name;
			} elseif ( 'always' === $scope && $options['always'] && Policy::setToolOverride( Policy::CLIENT_COPILOT, $name, Tiers::of( $name ), Policy::AUTO ) ) {
				$applied[] = $name;
			}
		}
		return $applied;
	}

	/**
	 * Grants of the current conversation.
	 *
	 * @return array<string, bool>
	 */
	private static function grants(): array {
		$conversation = Taint::conversation();
		if ( '' === $conversation ) {
			return array();
		}
		$grants = get_transient( self::KEY . md5( $conversation ) );
		return is_array( $grants ) ? $grants : array();
	}
}
