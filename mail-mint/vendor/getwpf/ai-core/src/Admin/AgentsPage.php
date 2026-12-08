<?php
/**
 * WP admin screens for external AI agents (spec §7.3, §7.4):
 *   Settings → AI approvals  (getwpf-ai-approvals)  approve/deny queued MCP calls (Pro)
 *   Settings → AI agents     (getwpf-ai-agents)     MCP clients: create, scope, toolsets, revoke
 * plus an admin notice with the number of pending approvals.
 *
 * Plain server-rendered pages, so they work the same whichever plugin
 * (Mail Mint, WPFunnels or both) ships ai-core.
 *
 * @package GetWPF\AICore
 */

namespace GetWPF\AICore\Admin;

defined( 'ABSPATH' ) || exit;

use GetWPF\AICore\Mcp\Approvals;
use GetWPF\AICore\Mcp\Clients;
use GetWPF\AICore\Mcp\Digest;
use GetWPF\AICore\Mcp\Server;
use GetWPF\AICore\Toolsets\Registry;

/**
 * External agents admin pages.
 */
final class AgentsPage {

	const CLIENTS_PAGE = 'getwpf-ai-agents';
	const NONCE        = 'getwpf_ai_agents';

	/**
	 * Password of a client just created, shown once.
	 *
	 * @var string
	 */
	const FLASH = 'getwpf_ai_agents_flash_';

	/**
	 * Hooks.
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_getwpf_ai_decide', array( __CLASS__, 'handleDecide' ) );
		add_action( 'admin_post_getwpf_ai_client', array( __CLASS__, 'handleClient' ) );
		add_action( 'admin_post_getwpf_ai_digest', array( __CLASS__, 'handleDigest' ) );
	}

	/**
	 * Menu entries.
	 *
	 * @return void
	 */
	public static function menu() {
		if ( Approvals::available() ) {
			add_options_page(
				__( 'AI approvals', 'getwpf-ai' ),
				__( 'AI approvals', 'getwpf-ai' ),
				'manage_options',
				Approvals::PAGE,
				array( __CLASS__, 'renderApprovals' )
			);
		}
		add_options_page(
			__( 'AI agents', 'getwpf-ai' ),
			__( 'AI agents', 'getwpf-ai' ),
			'manage_options',
			self::CLIENTS_PAGE,
			array( __CLASS__, 'renderClients' )
		);
	}

	/**
	 * Notice with the pending count.
	 *
	 * @return void
	 */
	public static function notice() {
		if ( ! Approvals::available() || ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		if ( $screen && false !== strpos( (string) $screen->id, Approvals::PAGE ) ) {
			return;
		}
		$count = Approvals::pendingCount();
		if ( $count < 1 ) {
			return;
		}
		printf(
			'<div class="notice notice-warning"><p>%s <a href="%s">%s</a></p></div>',
			esc_html(
				sprintf(
					/* translators: %d: number of requests */
					_n( 'An external AI agent is waiting for your approval (%d request).', 'External AI agents are waiting for your approval (%d requests).', $count, 'getwpf-ai' ),
					$count
				)
			),
			esc_url( Approvals::approveUrl() ),
			esc_html__( 'Review', 'getwpf-ai' )
		);
	}

	/**
	 * Approvals screen.
	 *
	 * @return void
	 */
	public static function renderApprovals() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$focus   = isset( $_GET['id'] ) ? sanitize_text_field( wp_unslash( $_GET['id'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$pending = Approvals::query( Approvals::PENDING, 100 );
		$recent  = array_filter(
			Approvals::query( '', 50 ),
			static function ( $row ) {
				return Approvals::PENDING !== $row['status'];
			}
		);

		echo '<div class="wrap"><h1>' . esc_html__( 'AI approvals', 'getwpf-ai' ) . '</h1>';
		self::flashMessage();
		echo '<p>' . esc_html__( 'External AI agents (Claude, ChatGPT, Cursor...) asked to run these tools. An approved call runs exactly as shown, with these arguments, the next time the agent checks. Requests expire after 24 hours.', 'getwpf-ai' ) . '</p>';

		echo '<h2>' . esc_html__( 'Waiting', 'getwpf-ai' ) . '</h2>';
		if ( empty( $pending ) ) {
			echo '<p>' . esc_html__( 'Nothing is waiting.', 'getwpf-ai' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Request', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Agent', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'User', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Asked', 'getwpf-ai' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $pending as $row ) {
				$user  = get_userdata( (int) $row['user_id'] );
				$style = $focus === $row['id'] ? ' style="outline:2px solid #2271b1"' : '';
				echo '<tr' . $style . '><td><strong>' . esc_html( $row['tool'] ) . '</strong><br>' . esc_html( $row['summary'] ) . '<details><summary>' . esc_html__( 'Arguments', 'getwpf-ai' ) . '</summary><pre style="white-space:pre-wrap;max-width:640px">' . esc_html( (string) wp_json_encode( json_decode( (string) $row['args'], true ), JSON_PRETTY_PRINT ) ) . '</pre></details></td>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- $style is a fixed string.
				echo '<td>' . esc_html( '' !== $row['client_name'] ? $row['client_name'] : __( 'Unknown', 'getwpf-ai' ) ) . '</td>';
				echo '<td>' . esc_html( $user ? $user->display_name : '#' . $row['user_id'] ) . '</td>';
				echo '<td>' . esc_html( self::ago( $row['created_at'] ) ) . '</td><td>';
				self::decideForm( $row['id'], 'approve', __( 'Approve', 'getwpf-ai' ), 'button-primary' );
				self::decideForm( $row['id'], 'deny', __( 'Deny', 'getwpf-ai' ), 'button' );
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		echo '<h2>' . esc_html__( 'Recent decisions', 'getwpf-ai' ) . '</h2>';
		if ( empty( $recent ) ) {
			echo '<p>' . esc_html__( 'None yet.', 'getwpf-ai' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Request', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Agent', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Status', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Asked', 'getwpf-ai' ) . '</th></tr></thead><tbody>';
			foreach ( $recent as $row ) {
				echo '<tr><td><strong>' . esc_html( $row['tool'] ) . '</strong><br>' . esc_html( $row['summary'] ) . '</td><td>' . esc_html( $row['client_name'] ) . '</td><td>' . esc_html( $row['status'] ) . '</td><td>' . esc_html( self::ago( $row['created_at'] ) ) . '</td></tr>';
			}
			echo '</tbody></table>';
		}

		$digest = Digest::settings();
		echo '<h2>' . esc_html__( 'Email me about waiting requests', 'getwpf-ai' ) . '</h2>';
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="getwpf_ai_digest">';
		echo '<p><label><input type="checkbox" name="enabled" value="1"' . checked( $digest['enabled'], true, false ) . '> ' . esc_html__( 'Send one email every 15 minutes while new requests are waiting. It holds only a link to this screen.', 'getwpf-ai' ) . '</label></p>';
		echo '<p><label>' . esc_html__( 'Send to', 'getwpf-ai' ) . ' <input type="email" name="to" class="regular-text" value="' . esc_attr( $digest['to'] ) . '"></label> ';
		echo '<button type="submit" class="button">' . esc_html__( 'Save', 'getwpf-ai' ) . '</button></p></form>';
		echo '</div>';
	}

	/**
	 * admin-post: save the digest setting.
	 *
	 * @return void
	 */
	public static function handleDigest() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'getwpf-ai' ), 403 );
		}
		check_admin_referer( self::NONCE );
		Digest::save( ! empty( $_POST['enabled'] ), isset( $_POST['to'] ) ? sanitize_email( wp_unslash( $_POST['to'] ) ) : '' );
		self::flash( __( 'Saved.', 'getwpf-ai' ) );
		wp_safe_redirect( Approvals::approveUrl() );
		exit;
	}

	/**
	 * One approve/deny button.
	 *
	 * @param string $id       Approval id.
	 * @param string $decision approve|deny.
	 * @param string $label    Button label.
	 * @param string $class    Button class.
	 * @return void
	 */
	private static function decideForm( string $id, string $decision, string $label, string $class ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="display:inline-block;margin-right:6px">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="getwpf_ai_decide"><input type="hidden" name="id" value="' . esc_attr( $id ) . '"><input type="hidden" name="decision" value="' . esc_attr( $decision ) . '">';
		echo '<button type="submit" class="' . esc_attr( $class ) . '">' . esc_html( $label ) . '</button></form>';
	}

	/**
	 * admin-post: approve or deny.
	 *
	 * @return void
	 */
	public static function handleDecide() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'getwpf-ai' ), 403 );
		}
		check_admin_referer( self::NONCE );
		$id       = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$decision = isset( $_POST['decision'] ) && 'approve' === $_POST['decision'] ? 'approve' : 'deny';
		$result   = Approvals::decide( $id, $decision );
		self::flash( is_wp_error( $result ) ? $result->get_error_message() : ( 'approve' === $decision ? __( 'Approved. It runs the next time the agent checks.', 'getwpf-ai' ) : __( 'Denied.', 'getwpf-ai' ) ) );
		wp_safe_redirect( Approvals::approveUrl() );
		exit;
	}

	/**
	 * Clients screen.
	 *
	 * @return void
	 */
	public static function renderClients() {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}
		$enabled  = Clients::enabled();
		$toolsets = array();
		foreach ( Registry::instance()->all() as $id => $toolset ) {
			if ( Clients::CORE_TOOLSET !== $id ) {
				$toolsets[ $id ] = isset( $toolset['label'] ) ? (string) $toolset['label'] : $id;
			}
		}

		echo '<div class="wrap"><h1>' . esc_html__( 'AI agents', 'getwpf-ai' ) . '</h1>';
		self::flashMessage();
		echo '<p>' . esc_html__( 'External AI agents connect to this site over MCP at:', 'getwpf-ai' ) . ' <code>' . esc_html( Server::url() ) . '</code></p>';
		if ( ! $enabled ) {
			echo '<div class="notice notice-info inline"><p>' . esc_html__( 'Every connected agent has full scope in the free version. Pro adds read-only and write scopes, toolsets per agent, revoking and approvals.', 'getwpf-ai' ) . '</p></div>';
		}

		$clients = Clients::all();
		echo '<h2>' . esc_html__( 'Connected agents', 'getwpf-ai' ) . '</h2>';
		if ( empty( $clients ) ) {
			echo '<p>' . esc_html__( 'No agent has called a tool yet.', 'getwpf-ai' ) . '</p>';
		} else {
			echo '<table class="widefat striped"><thead><tr><th>' . esc_html__( 'Name', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'User', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Type', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Created', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Last used', 'getwpf-ai' ) . '</th><th>' . esc_html__( 'Scope and toolsets', 'getwpf-ai' ) . '</th><th></th></tr></thead><tbody>';
			foreach ( $clients as $client ) {
				$c = Clients::present( $client );
				echo '<tr><td>' . esc_html( $c['name'] ) . '</td><td>' . esc_html( $c['user_name'] ) . '</td><td>' . esc_html( Clients::TYPE_OAUTH === $c['type'] ? 'OAuth (' . $c['plugin'] . ')' : __( 'Application Password', 'getwpf-ai' ) ) . '</td>';
				echo '<td>' . esc_html( wp_date( get_option( 'date_format' ), (int) $c['created'] ) ) . '</td><td>' . esc_html( $c['last_used'] ? self::ago( gmdate( 'Y-m-d H:i:s', (int) $c['last_used'] ) ) : '—' ) . '</td><td>';
				if ( $c['revoked'] ) {
					echo esc_html__( 'Revoked', 'getwpf-ai' ) . '</td><td></td></tr>';
					continue;
				}
				if ( $enabled ) {
					self::clientForm( 'update', $c, $toolsets );
				} else {
					echo esc_html__( 'Full', 'getwpf-ai' );
				}
				echo '</td><td>';
				if ( $enabled ) {
					echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
					wp_nonce_field( self::NONCE );
					echo '<input type="hidden" name="action" value="getwpf_ai_client"><input type="hidden" name="op" value="revoke"><input type="hidden" name="id" value="' . esc_attr( $c['id'] ) . '"><button class="button button-link-delete" type="submit">' . esc_html__( 'Revoke', 'getwpf-ai' ) . '</button></form>';
				}
				echo '</td></tr>';
			}
			echo '</tbody></table>';
		}

		if ( $enabled ) {
			echo '<h2>' . esc_html__( 'Add an agent', 'getwpf-ai' ) . '</h2><p>' . esc_html__( 'Creates an Application Password for you, limited to the scope and toolsets you pick. One-click OAuth connections (Claude, ChatGPT) appear above after their first call; set their scope there.', 'getwpf-ai' ) . '</p>';
			self::clientForm( 'create', array(), $toolsets );
		}
		echo '</div>';
	}

	/**
	 * Create/update form for a client.
	 *
	 * @param string $op       create|update.
	 * @param array  $client   Client (update).
	 * @param array  $toolsets id => label.
	 * @return void
	 */
	private static function clientForm( string $op, array $client, array $toolsets ) {
		$scope    = isset( $client['scope'] ) ? $client['scope'] : Clients::SCOPE_READ;
		$selected = isset( $client['toolsets'] ) ? (array) $client['toolsets'] : array();
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '">';
		wp_nonce_field( self::NONCE );
		echo '<input type="hidden" name="action" value="getwpf_ai_client"><input type="hidden" name="op" value="' . esc_attr( $op ) . '">';
		if ( 'update' === $op ) {
			echo '<input type="hidden" name="id" value="' . esc_attr( $client['id'] ) . '">';
		} else {
			echo '<p><label>' . esc_html__( 'Name', 'getwpf-ai' ) . ' <input type="text" name="name" required class="regular-text" placeholder="' . esc_attr__( 'Reporting bot', 'getwpf-ai' ) . '"></label></p>';
		}
		$labels = array(
			Clients::SCOPE_READ  => __( 'Read only', 'getwpf-ai' ),
			Clients::SCOPE_WRITE => __( 'Read and write', 'getwpf-ai' ),
			Clients::SCOPE_FULL  => __( 'Full (what the policy allows)', 'getwpf-ai' ),
		);
		echo '<select name="scope">';
		foreach ( $labels as $value => $label ) {
			echo '<option value="' . esc_attr( $value ) . '"' . selected( $scope, $value, false ) . '>' . esc_html( $label ) . '</option>';
		}
		echo '</select> <details style="display:inline-block"><summary>' . esc_html( empty( $selected ) ? __( 'All toolsets', 'getwpf-ai' ) : sprintf( /* translators: %d: count */ _n( '%d toolset', '%d toolsets', count( $selected ), 'getwpf-ai' ), count( $selected ) ) ) . '</summary>';
		foreach ( $toolsets as $id => $label ) {
			echo '<label style="display:block"><input type="checkbox" name="toolsets[]" value="' . esc_attr( $id ) . '"' . checked( in_array( $id, $selected, true ), true, false ) . '> ' . esc_html( $label ) . '</label>';
		}
		echo '<em>' . esc_html__( 'None ticked = all toolsets.', 'getwpf-ai' ) . '</em></details> ';
		echo '<button type="submit" class="button' . ( 'create' === $op ? ' button-primary' : '' ) . '">' . esc_html( 'create' === $op ? __( 'Create', 'getwpf-ai' ) : __( 'Save', 'getwpf-ai' ) ) . '</button></form>';
	}

	/**
	 * admin-post: create, update or revoke a client.
	 *
	 * @return void
	 */
	public static function handleClient() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Sorry, you are not allowed to do that.', 'getwpf-ai' ), 403 );
		}
		check_admin_referer( self::NONCE );
		$op       = isset( $_POST['op'] ) ? sanitize_key( wp_unslash( $_POST['op'] ) ) : '';
		$id       = isset( $_POST['id'] ) ? sanitize_text_field( wp_unslash( $_POST['id'] ) ) : '';
		$scope    = isset( $_POST['scope'] ) ? sanitize_key( wp_unslash( $_POST['scope'] ) ) : '';
		$toolsets = isset( $_POST['toolsets'] ) ? array_map( 'sanitize_text_field', (array) wp_unslash( $_POST['toolsets'] ) ) : array();

		if ( ! Clients::enabled() ) {
			self::flash( __( 'Scoped MCP clients need a Pro license.', 'getwpf-ai' ) );
		} elseif ( 'revoke' === $op ) {
			self::flash( Clients::revoke( $id ) ? __( 'Revoked. The agent can no longer connect with that credential.', 'getwpf-ai' ) : __( 'Client not found.', 'getwpf-ai' ) );
		} elseif ( 'update' === $op ) {
			$r = Clients::update(
				$id,
				array(
					'scope'    => $scope,
					'toolsets' => $toolsets,
				)
			);
			self::flash( is_wp_error( $r ) ? $r->get_error_message() : __( 'Saved.', 'getwpf-ai' ) );
		} elseif ( 'create' === $op ) {
			$r = Clients::create(
				array(
					'name'     => isset( $_POST['name'] ) ? sanitize_text_field( wp_unslash( $_POST['name'] ) ) : '',
					'scope'    => $scope,
					'toolsets' => $toolsets,
				)
			);
			if ( is_wp_error( $r ) ) {
				self::flash( $r->get_error_message() );
			} else {
				/* translators: 1: username, 2: application password */
				self::flash( sprintf( __( 'Created. Connect the agent with username %1$s and this password (shown once): %2$s', 'getwpf-ai' ), $r['username'], $r['password'] ) );
			}
		}
		wp_safe_redirect( admin_url( 'options-general.php?page=' . self::CLIENTS_PAGE ) );
		exit;
	}

	/**
	 * Store a one-time message for the current user.
	 *
	 * @param string $message Message.
	 * @return void
	 */
	private static function flash( string $message ) {
		set_transient( self::FLASH . get_current_user_id(), $message, 5 * MINUTE_IN_SECONDS );
	}

	/**
	 * Print and clear the one-time message.
	 *
	 * @return void
	 */
	private static function flashMessage() {
		$key     = self::FLASH . get_current_user_id();
		$message = get_transient( $key );
		if ( $message ) {
			delete_transient( $key );
			echo '<div class="notice notice-success"><p>' . esc_html( (string) $message ) . '</p></div>';
		}
	}

	/**
	 * "5 minutes ago" for a UTC datetime.
	 *
	 * @param string $utc UTC datetime.
	 * @return string
	 */
	private static function ago( string $utc ): string {
		/* translators: %s: time span */
		return sprintf( __( '%s ago', 'getwpf-ai' ), human_time_diff( (int) strtotime( $utc . ' UTC' ), time() ) );
	}
}
