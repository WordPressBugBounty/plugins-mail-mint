<?php
/**
 * Mail Mint
 *
 * @author [MRM Team]
 * @email [support@getwpfunnels.com]
 * @create date 2022-08-09 11:03:17
 * @modify date 2022-08-09 11:03:17
 * @package /app
 */

namespace MRM\Common;

use DateTime;
use DateTimeZone;
use MailMint\App\Helper;
use Mint\MRM\Constants;
use Mint\MRM\DataBase\Models\ContactGroupModel;
use Mint\MRM\DataBase\Models\ContactGroupPivotModel;
use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\CustomFieldModel;
use Mint\MRM\DataBase\Models\EmailModel;
use Mint\MRM\DataBase\Tables\ContactSchema;
use Mint\MRM\Utilites\Helper\Import;
use WC_Customer;
use WC_Order;
use WP_REST_Request;

/**
 * [Manage Common mrm function ]
 *
 * @desc Manages Common function in mrm
 * @package /app/Internal/Ajax
 * @since 1.0.0
 */
class MrmCommon {

	/**
	 * Returns an unguessable alphanumeric token for a contact.
	 *
	 * SECURITY: this value is the *only* credential protecting the contact-facing
	 * links Mail Mint emails out — preference centre, unsubscribe, resubscribe,
	 * unsubscribe survey and double opt-in confirmation. It must therefore be
	 * unpredictable to anyone who does not already hold the link.
	 *
	 * Until 1.31.2 this returned `md5( $email )`, which meant anybody who knew a
	 * contact's email address could compute their token offline and read or modify
	 * that contact's record, unsubscribe them, or confirm their double opt-in.
	 * The token is now drawn from a CSPRNG and carries no relationship to the email
	 * address. The `$email` parameter is retained only for call-site compatibility
	 * and is deliberately unused.
	 *
	 * @param string $email Unused. Kept so existing call sites keep working.
	 * @param mixed  $len   Token length in characters (max 64, min 32).
	 *
	 * @return string Hex token of `$len` characters.
	 */
	public static function get_rand_hash( $email = '', $len = 32 ) { // phpcs:ignore Generic.CodeAnalysis.UnusedFunctionParameter
		$len = min( 64, max( 32, (int) $len ) );

		// 32 bytes => 64 hex characters, enough to satisfy the maximum length.
		return substr( bin2hex( self::random_bytes_compat( 32 ) ), 0, $len );
	}


	/**
	 * Cryptographically secure random bytes with a graceful fallback.
	 *
	 * `random_bytes()` is available on every supported PHP version (7.4+), but it
	 * throws when the platform has no usable entropy source. Fall back to
	 * `openssl_random_pseudo_bytes()` and finally to WordPress' own salted
	 * generator so token creation can never fatal a contact import.
	 *
	 * @param int $length Number of bytes required.
	 *
	 * @return string Raw bytes.
	 * @since 1.31.2
	 */
	private static function random_bytes_compat( $length ) {
		$length = max( 1, (int) $length );

		try {
			return random_bytes( $length );
		} catch ( \Exception $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			// Fall through to the alternatives below.
		} catch ( \Error $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement
			// Fall through to the alternatives below.
		}

		if ( function_exists( 'openssl_random_pseudo_bytes' ) ) {
			$strong = false;
			$bytes  = openssl_random_pseudo_bytes( $length, $strong );
			if ( $strong && false !== $bytes ) {
				return $bytes;
			}
		}

		// Last resort: wp_generate_password() seeds from wp_rand(), which itself
		// prefers random_int(). Weaker than the above but never predictable from
		// the contact's email address, which is the property that matters here.
		return substr( hash( 'sha256', wp_generate_password( 64, true, true ) . microtime( true ), true ), 0, $length );
	}


	/**
	 * Validate the shape of a contact/email link token before it is used in a lookup.
	 *
	 * Tokens are hex strings. Rejecting malformed input up front keeps obviously
	 * bogus values (probes, fuzzing payloads) from reaching the database at all.
	 *
	 * @param mixed $hash Candidate token.
	 *
	 * @return bool
	 * @since 1.31.2
	 */
	public static function is_valid_link_hash( $hash ) {
		return is_string( $hash ) && (bool) preg_match( '/^[a-f0-9]{16,64}$/i', $hash );
	}


	/**
	 * Whether a stored token is a legacy, forgeable one.
	 *
	 * Before 1.31.2 a contact's token was `md5( $email )` — computable offline by
	 * anyone who knew the address. Recognising those at lookup time closes the hole
	 * for every existing contact instantly and without a single write, which is why
	 * Mail Mint does not rewrite the whole contacts table on upgrade: `hash` carries
	 * no index, so a mass UPDATE would scan and rewrite every row on lists that can
	 * run to hundreds of thousands of contacts.
	 *
	 * The cost is one md5() per lookup on a row already in memory.
	 *
	 * @param mixed  $hash  Stored token.
	 * @param string $email The contact's email address.
	 *
	 * @return bool True when the token must be refused and re-issued.
	 * @since 1.31.2
	 */
	public static function is_legacy_link_token( $hash, $email ) {
		if ( ! is_string( $hash ) || '' === $hash ) {
			return true;
		}

		$email = (string) $email;

		// Both spellings were produced over the plugin's history.
		return hash_equals( md5( $email ), $hash )
			|| hash_equals( md5( strtolower( trim( $email ) ) ), $hash );
	}


	/**
	 * Return a contact's link token, re-issuing it first if it is still a legacy one.
	 *
	 * This is the migration, spread out: instead of rewriting the whole contacts table
	 * on upgrade, a contact's token is replaced on the single row, at the moment a link
	 * is actually generated for them. Contacts who are never emailed are never written
	 * to — and they are also never at risk, because is_legacy_link_token() already
	 * refuses their old token at lookup.
	 *
	 * Costs one indexed UPDATE per contact, once, spread across normal sending.
	 *
	 * @param int    $contact_id Contact id. Pass 0 to resolve by `$email` instead.
	 * @param string $email      Contact email, when the caller already has it.
	 * @param string $hash       Current stored token, when the caller already has it.
	 *
	 * @return string A usable, unpredictable token, or '' when the contact is unknown.
	 * @since 1.31.2
	 */
	public static function ensure_link_token( $contact_id, $email = null, $hash = null ) {
		global $wpdb;
		// `$hash` is intentionally unused: the stored value is the only trusted source.
		unset( $hash );

		static $cache = array();

		$contact_id = (int) $contact_id;
		$table      = $wpdb->prefix . ContactSchema::$table_name;

		if ( $contact_id <= 0 ) {
			// Some senders build a contact array by hand (transactional automation mail)
			// and carry no id. `email` is indexed, so recovering the row is cheap — and
			// without it those messages would carry no unsubscribe link at all.
			if ( empty( $email ) || ! is_string( $email ) ) {
				return '';
			}

			$contact_id = (int) $wpdb->get_var( $wpdb->prepare( "SELECT `id` FROM {$table} WHERE `email` = %s", $email ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( $contact_id <= 0 ) {
				return '';
			}
		}

		if ( isset( $cache[ $contact_id ] ) ) {
			return $cache[ $contact_id ];
		}

		// Caller-supplied email/hash are never trusted when an id is known: they can
		// originate from visitor-controlled contact meta. Always read the stored row.
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT `email`, `hash` FROM {$table} WHERE `id` = %d", $contact_id ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( empty( $row ) ) {
			return '';
		}
		$stored_email = isset( $row['email'] ) ? $row['email'] : '';
		$stored_hash  = isset( $row['hash'] ) ? (string) $row['hash'] : '';

		if ( ! self::is_legacy_link_token( $stored_hash, $stored_email ) ) {
			$cache[ $contact_id ] = $stored_hash;
			return $stored_hash;
		}

		$token = self::get_rand_hash();

		// Compare-and-set on the old stored hash so concurrent senders never overwrite
		// each other's freshly issued token.
		if ( null === $row['hash'] ) {
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET `hash` = %s WHERE `id` = %d AND `hash` IS NULL", $token, $contact_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		} else {
			$updated = $wpdb->query( $wpdb->prepare( "UPDATE {$table} SET `hash` = %s WHERE `id` = %d AND `hash` = %s", $token, $contact_id, $stored_hash ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		// A failed write must not hand out a token the database does not hold, or the
		// link would 404 for the recipient. Fall back to no link rather than a broken one.
		if ( false === $updated ) {
			return '';
		}

		if ( 0 === $updated ) {
			// Lost the race: another process rotated it. Return what is stored now.
			$current = (string) $wpdb->get_var( $wpdb->prepare( "SELECT `hash` FROM {$table} WHERE `id` = %d", $contact_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( '' === $current || self::is_legacy_link_token( $current, $stored_email ) ) {
				return '';
			}
			$cache[ $contact_id ] = $current;
			return $current;
		}

		$cache[ $contact_id ] = $token;
		return $token;
	}

	/**
	 * Contact keys that visitor-controlled meta must never override.
	 *
	 * Every `mint_contacts` column plus the `meta_fields` container.
	 *
	 * @return string[]
	 * @since 1.32.2
	 */
	public static function get_reserved_contact_keys() {
		return array(
			'id',
			'wp_user_id',
			'hash',
			'email',
			'first_name',
			'last_name',
			'scores',
			'source',
			'status',
			'stage',
			'last_activity',
			'created_by',
			'created_at',
			'updated_at',
			'meta_fields',
		);
	}

	/**
	 * Flatten `meta_fields` into the contact array without letting meta shadow real columns.
	 *
	 * @param array $contact Contact row, optionally holding a `meta_fields` array.
	 *
	 * @return array Contact with meta merged in; real columns always win. `meta_fields` removed.
	 * @since 1.32.2
	 */
	public static function flatten_contact_meta( $contact ) {
		if ( ! is_array( $contact ) ) {
			return array();
		}
		$meta = isset( $contact['meta_fields'] ) && is_array( $contact['meta_fields'] ) ? $contact['meta_fields'] : array();
		unset( $contact['meta_fields'] );
		$reserved = array_flip( self::get_reserved_contact_keys() );
		foreach ( array_keys( $meta ) as $key ) {
			if ( is_string( $key ) && isset( $reserved[ strtolower( trim( $key ) ) ] ) ) {
				unset( $meta[ $key ] );
			}
		}
		return array_merge( $meta, $contact );
	}


	/**
	 * Resolve a contact id from a link token, with format validation.
	 *
	 * Single entry point for every contact-facing link Mail Mint emails out — the
	 * preference centre, unsubscribe, resubscribe, the unsubscribe survey and double
	 * opt-in confirmation. Each of those had its own copy of the lookup, so a fix
	 * applied to one did not reach the others.
	 *
	 * The token is checked against the per-send email token first (mint_emails.email_hash)
	 * and falls back to the contact's own token (mint_contacts.hash), matching the
	 * previous behaviour of every caller.
	 *
	 * Note the two token families age differently. A legacy `email_hash` was
	 * `md5( random_bytes( $id ) )16 . md5( email )16`, where `$id` (a campaign,
	 * automation or contact id) set the number of random bytes. With 3+ bytes the
	 * leading half is not practical to guess and those tokens stay valid; with 1 or
	 * 2 bytes (id 1, id 2, every MCP-sent email) it is, and is_guessable_email_hash()
	 * refuses them. The contact's own `hash` was once fully derived from the address;
	 * ContactModel::get_by_hash() refuses those.
	 *
	 * SECURITY: malformed tokens are rejected before any query runs, and legacy
	 * guessable or derived tokens are refused.
	 *
	 * @param mixed $hash Candidate token from the request.
	 *
	 * @return int Contact id, or 0 when the token does not resolve.
	 * @since 1.31.2
	 */
	public static function resolve_contact_id_by_link_hash( $hash ) {
		if ( ! self::is_valid_link_hash( $hash ) ) {
			return 0;
		}

		$row = EmailModel::get_contact_id_by_hash( $hash );

		if ( ! empty( $row ) && self::is_guessable_email_hash( $hash, isset( $row['email_address'] ) ? $row['email_address'] : '' ) ) {
			return 0;
		}

		$contact_id = ! empty( $row['contact_id'] ) ? (int) $row['contact_id'] : 0;

		if ( ! $contact_id ) {
			$row        = ContactModel::get_by_hash( $hash );
			$contact_id = ! empty( $row['id'] ) ? (int) $row['id'] : 0;
		}

		return $contact_id;
	}


	/**
	 * Returns request query params or body values
	 *
	 * @param  WP_REST_Request $request Get Request type .
	 *
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_api_params_values( WP_REST_Request $request ) {
		if ( $request->sanitize_params() ) {
			$query_params   = $request->get_query_params();
			$request_params = $request->get_params();

			return array_replace( $query_params, $request_params );
		}

		return array();
	}

	/**
	 * Prepares and returns request parameters from a WP_REST_Request object.
	 *
	 * This function prepares and returns an array of request parameters from the provided WP_REST_Request object.
	 *
	 * @access public
	 *
	 * @param WP_REST_Request $request The WP_REST_Request object.
	 * @return array An array containing the request parameters.
	 * @since 1.5.1
	 */
	public static function prepare_request_params( WP_REST_Request $request ) {
		if ( $request->sanitize_params() ) {
			$params = array();

			$method = $request->get_method();

			if ( 'GET' === $method ) {
				$params = $request->get_params();
			} elseif ( 'POST' === $method ) {
				$body_params = $request->get_body_params();
				$file_params = $request->get_file_params();
				$json_params = $request->get_json_params();

				$params = array_merge(
					$body_params ? $body_params : array(),
					$file_params ? $file_params : array(),
					$json_params ? $json_params : array()
				);
			}

			return $params;
		}

		return array();
	}

	/**
	 * Return created by or author id
	 *
	 * @return int
	 * @since 1.0.0
	 */
	public static function get_current_user_id() {
		if ( is_user_logged_in() ) {
			return get_current_user_id();
		}
		return get_current_user_id();
	}


	/**
	 * Get the list of CSV mime types.
	 *
	 * This function returns an array of mime types that are associated with CSV files.
	 *
	 * @access public
	 *
	 * @return array An array of CSV mime types.
	 * @since 1.5.1
	 */
	public static function csv_mimes() {
		/**
		 * Apply a filter to customize the supported CSV mime types.
		 *
		 * This function applies the 'mint_csv_mimes' filter hook, allowing other parts of the code
		 * to modify the array of CSV mime types before it is used to determine valid CSV file types.
		 *
		 * @return array An array containing various CSV mime types that are recognized as valid.
		 * @since 1.5.1
		 */
		return apply_filters(
			'mint_csv_mimes',
			array(
				'text/csv',
				'text/plain',
				'application/csv',
				'text/comma-separated-values',
				'application/excel',
				'application/vnd.ms-excel',
				'application/vnd.msexcel',
				'text/anytext',
				'application/octet-stream',
				'application/txt',
			)
		);
	}


	/**
	 * Create a slug from a string
	 *
	 * @param mixed $str get string .
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function create_slug( $str ) {
		return preg_replace( '/[^A-Za-z0-9-]+/', '-', $str );
	}


	/**
	 * Sanitize global variables
	 *
	 * @param array $data An optional array of data to sanitize.
	 *
	 * @return array An array containing sanitized data from $_GET, $_POST, $_COOKIE, and $_SERVER.
	 * @since 1.0.0
	 * @modified 1.8.2 Use htmlspecialchars function instead of deprecated FILTER_SANITIZE_STRING
	 */
	public static function get_sanitized_get_post( $data = array() ) {
		if ( is_array( $data ) && ! empty( $data ) ) {
			return array_map(
				function( $item ) {
					return is_string( $item ) ? htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) : $item;
				},
				$data
			);
		}

		$get    = filter_input_array( INPUT_GET, FILTER_DEFAULT );
		$post   = filter_input_array( INPUT_POST, FILTER_DEFAULT );
		$cookie = filter_input_array( INPUT_COOKIE, FILTER_DEFAULT );
		$server = filter_input_array( INPUT_SERVER, FILTER_DEFAULT );

		return array(
			'get'    => is_array( $get ) ? array_map(
				function( $item ) {
					return is_string( $item ) ? htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) : $item;
				},
				$get
			) : array(),
			'post'   => is_array( $post ) ? array_map(
				function( $item ) {
					return is_string( $item ) ? htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) : $item;
				},
				$post
			) : array(),
			'cookie' => is_array( $cookie ) ? array_map(
				function( $item ) {
					return is_string( $item ) ? htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) : $item;
				},
				$cookie
			) : array(),
			'server' => is_array( $server ) ? array_map(
				function( $item ) {
					return is_string( $item ) ? htmlspecialchars( $item, ENT_QUOTES, 'UTF-8' ) : $item;
				},
				$server
			) : array(),
		);
	}


	/**
	 * Partially hide or mask email address
	 *
	 * @param mixed $email  get email address .
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function obfuscate_email( $email ) {
		$em   = explode( '@', $email );
		$name = implode( '@', array_slice( $em, 0, count( $em ) - 1 ) );
		$len  = floor( strlen( $name ) / 2 );

		return substr( $name, 0, $len ) . str_repeat( '*', $len ) . '@' . end( $em );
	}

	/**
	 * Get the page id by a page slug
	 *
	 * @param mixed $page_slug  Page slug to get id.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_page_id_by_slug( $page_slug ) {
		$page = get_page_by_path( $page_slug );
		if ( $page ) {
			return $page->ID;
		} else {
			return null;
		}
	}


	/**
	 * Get the page id by a page slug
	 *
	 * @param mixed $page_slug  Page slug to get id.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_page_title_by_slug( $page_slug ) {
		$page = get_page_by_path( $page_slug );
		if ( $page ) {
			return $page->post_title;
		} else {
			return null;
		}
	}
	/**
	 * Check List and lage are exist or not
	 *
	 * @param array  $data Get Setting data.
	 * @param string $type Get Group Type.
	 *
	 * @return array
	 */
	public static function is_list_exist( $data, $type ) {
		$all_list = ContactGroupModel::get_all_lists_or_tags( $type );
		$result   = array();
		foreach ( $data as $key => $list ) {
			$result[] = self::search_for_id( $list['id'], $all_list );
		}
		return $result;
	}

	/**
	 * Helper Function for List  Check ID value.
	 *
	 * @param int   $id Get ID form LIST.
	 * @param array $array Get List data.
	 *
	 * @return array|null
	 */
	public static function search_for_id( $id, $array ) {
		foreach ( $array as $key => $val ) {
			if ( $val['id'] === $id ) {
				$data = array(
					'id'    => $val['id'],
					'title' => $val['title'],
				);
				return $data;
			}
		}
		return null;
	}
	/**
	 * Get Mint Created Page
	 *
	 * @param string $slug Set Page Slug.
	 *
	 * @return int
	 */
	public static function get_mint_page_id( $slug ) {
		if ( get_page_by_path( $slug, OBJECT ) ) {
			$page = get_page_by_path( $slug, OBJECT );
			return $page->ID;
		}
		return false;
	}

	/**
	 * Get default Preference Page.
	 *
	 * @return false|string
	 */
	public static function get_default_preference_page_id_title() {
		$settings = get_option( '_mrm_general_preference' ); //phpcs:ignore
		if ( isset( $settings['preference_page_id'] ) ) {
			$page_id = isset( $settings['preference_page_id'] ) ? $settings['preference_page_id'] : '';
		} else {
			$page_id = self::get_mint_page_id( 'preference_page' );
		}
		// Force the admin-configured scheme so preference links stay https:// behind
		// TLS-terminating proxies (e.g. Cloudflare Flexible SSL), where get_permalink()
		// would otherwise inherit is_ssl()'s http:// on the origin. Matches the behaviour
		// of self::get_site_url_with_configured_scheme() for the other in-email links.
		$permalink = get_permalink( $page_id );
		$scheme    = wp_parse_url( get_option( 'siteurl' ), PHP_URL_SCHEME );
		return $scheme ? set_url_scheme( $permalink, $scheme ) : $permalink;
	}

	/**
	 * Simple check for validating a URL, it must start with http:// or https://.
	 * and pass FILTER_VALIDATE_URL validation.
	 *
	 * @param  string $url to check.
	 * @return bool
	 * @since 1.0.0
	 */
	public static function is_valid_url( $url ) {

		// Must start with http:// or https://.
		if ( 0 !== strpos( $url, 'http://' ) && 0 !== strpos( $url, 'https://' ) ) {
			return false;
		}

		// Must pass validation.
		if ( ! filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return false;
		}

		return true;
	}


	/**
	 * Function used to prepare double opt-in default configuration
	 *
	 * @return array
	 * @since 1.0.0
	 * @since 1.10.3 Added editor_type and json_data to the response.
	 */
	public static function double_optin_default_configuration() {
		return array(
			'enable'            => true,
			'email_subject'     => 'Confirm your subscription to {{site_title}}',
			'preview_text'      => 'Confirm your subscription to {{site_title}} for exclusive updates and offers.',
			'email_body'        => '<p>Hello,</p>
			<p>You&#039;ve received this message because you subscribed to {{site_title}}. Please confirm your subscription to receive emails from us:</p>
			<p>Click <a href="{{subscribe_link}}" data-wplink-url-error="true">here</a> to confirm your subscription.</p>
			<p>If you received this email by mistake, simply delete it. You won&#039;t receive any more emails from us unless you confirm your subscription.</p>
			<p>Thank you,</p>
            <p>{{site_title}}</p>',
			'confirmation_type' => 'redirect-page',
			'page_id'           => self::get_page_id_by_slug( 'optin_confirmation' ),
			'page_title'        => self::get_page_title_by_slug( 'optin_confirmation' ),
			'editor_type'       => 'classic-editor',
			'json_data'         => array(),
		);
	}


	/**
	 * Function used to prepare reCAPTCHA default configuration
	 *
	 * @return array
	 * @since 1.0.0
	 */
	public static function recaptcha_default_configuration() {
		return array(
			'enable'       => false,
			'v3_invisible' => array(
				'site_key'   => '',
				'secret_key' => '',
			),
			'v2_visible'   => array(
				'site_key'   => '',
				'secret_key' => '',
			),
			'api_version'  => 'v2_visible',
		);
	}

	/**
	 * Verify reCaptcha response.
	 *
	 * @param string $token response from the user.
	 *
	 * @return bool
	 * @since 1.1.0
	 */
	public static function get_recaptcha_response( $token ) {
		$verify_url = 'https://www.google.com/recaptcha/api/siteverify';

		$settings = get_option( '_mint_recaptcha_settings' );
		$version  = isset( $settings['api_version'] ) ? $settings['api_version'] : '';
		$version  = isset( $settings['api_version'] ) ? $settings['api_version'] : '';

		$v3_secret_key = isset( $settings['v3_invisible']['secret_key'] ) ? $settings['v3_invisible']['secret_key'] : array();
		$v2_secret_key = isset( $settings['v2_visible']['secret_key'] ) ? $settings['v2_visible']['secret_key'] : array();

		$response = wp_remote_post(
			$verify_url,
			array(
				'method' => 'POST',
				'body'   => array(
					'secret'   => 'v3_invisible' === $version ? $v3_secret_key : $v2_secret_key,
					'response' => $token,
				),
			)
		);

		$is_valid = false;

		if ( ! is_wp_error( $response ) ) {
			$result = json_decode( wp_remote_retrieve_body( $response ) );
			if ( 'v3_invisible' === $version && $result->success ) {
				$score       = $result->score;
				$check_score = apply_filters( 'mail_mint_recaptcha_v3_ref_score', 0.5 );
				$is_valid    = $score >= $check_score;
			} else {
				$is_valid = $result->success;
			}
		}

		return $is_valid;
	}


	/**
	 * Function used to prepare business settings default configuration
	 *
	 * @return array
	 * @since 1.0.0
	 */
	public static function business_settings_default_configuration() {
		$business_name = get_bloginfo() ;	
		return array(
			'business_name'    => $business_name ? html_entity_decode( $business_name, ENT_QUOTES ) : '',
			'phone'            => '',
			'business_address' => array(
				'address_line_1' => '',
				'postal'         => '',
				'address_line_2' => '',
				'country'        => '',
				'state'          => '',
			),
			'logo_url'         => '',
		);
	}


	/**
	 * Function used to check is double opt-in enable or disable
	 *
	 * @return bool
	 * @since 1.0.0
	 */
	public static function is_double_optin_enable() {
		$default  = self::double_optin_default_configuration();
		$settings = get_option( '_mrm_optin_settings', $default );
		$settings = is_array( $settings ) && ! empty( $settings ) ? $settings : $default;
		return isset( $settings['enable'] ) && ! empty( $settings['enable'] ) ? true : false;
	}


	/**
	 * Function used to prepare server domain link
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_domain_link() {
		$sanitize_server = self::get_sanitized_get_post();
		$sanitize_server = !empty( $sanitize_server[ 'server' ] ) ? $sanitize_server[ 'server' ] : array();
		$server          = !empty( $sanitize_server['SERVER_PROTOCOL'] ) ? $sanitize_server['SERVER_PROTOCOL'] : '';
		$protocol        = strpos( strtolower( $server ), 'https' ) === false ? 'http' : 'https';
		return $protocol . '://' . $sanitize_server['HTTP_HOST'];
	}

	/**
	 * Build a site URL whose scheme is taken from the saved Site Address
	 * (the `siteurl` option) rather than from is_ssl().
	 *
	 * WordPress core's site_url()/get_site_url() overwrite the stored URL's
	 * scheme with whatever is_ssl() returns at request time. Behind a TLS-
	 * terminating proxy such as Cloudflare Flexible SSL, the origin server
	 * receives plain HTTP, so is_ssl() is false and links are emitted as
	 * http:// even though the admin configured an https:// Site Address.
	 * Because these URLs are frozen into outgoing emails (tracking pixel,
	 * click-tracking wrapper, unsubscribe/subscribe/preference links), the
	 * wrong scheme cannot be corrected by the recipient's browser later.
	 * Deriving the scheme from the saved option keeps the links on the
	 * scheme the admin actually configured. When the option has no parseable
	 * scheme, we fall back to core's default behaviour.
	 *
	 * @param string $path Optional path relative to the site URL.
	 * @return string Site URL with the admin-configured scheme.
	 * @since 1.24.5
	 */
	public static function get_site_url_with_configured_scheme( $path = '' ) {
		$scheme = wp_parse_url( get_option( 'siteurl' ), PHP_URL_SCHEME );
		return get_site_url( null, $path, $scheme ? $scheme : null );
	}

	/**
	 * Returns a fresh per-send email token (mint_emails.email_hash).
	 *
	 * The token is the only credential the unsubscribe, preference centre and
	 * related links carry, so it must be unguessable. It is 128 random bits
	 * encoded as 32 hex characters — the same length and alphabet as before, so
	 * storage and link validation are unchanged.
	 *
	 * SECURITY: before 1.32.5 the token was `md5( random_bytes( $id ) )16 . md5( $email )16`,
	 * with the campaign/automation/contact id used as the number of random bytes.
	 * For id 1 that left 256 possible tokens per address. Neither argument is used
	 * for randomness any more; both are kept so existing callers (including Pro)
	 * keep working.
	 *
	 * @param string $email Recipient email address. Unused, kept for compatibility.
	 * @param mixed  $id    Campaign, automation or contact id. Unused, kept for compatibility.
	 *
	 * @return string 32-character hex token.
	 */
	public static function get_rand_email_hash( $email = '', $id = 0 ) {
		unset( $email, $id );
		return bin2hex( self::random_bytes_compat( 16 ) );
	}


	/**
	 * Whether a stored per-send email token is a legacy, guessable one.
	 *
	 * Legacy tokens were `last16( md5( random_bytes( $id ) ) ) . last16( md5( $email ) )`.
	 * When `$id` was 1 or 2 the random half had only 256 or 65,536 possible values,
	 * so anyone who knew the recipient's address could find the token online. Those
	 * tokens are refused at lookup — no table rewrite, mirroring is_legacy_link_token().
	 * Legacy tokens built from 3+ random bytes are not practical to guess and stay valid,
	 * so links in most already-delivered mail keep working.
	 *
	 * The expensive part (up to 65,792 md5 calls) only runs when the token's second
	 * half matches the recipient's address, which no token issued since 1.32.5 does
	 * except by a 1 in 2^64 chance.
	 *
	 * @param mixed  $hash  Stored email token.
	 * @param string $email Recipient address stored with the token.
	 *
	 * @return bool True when the token must be refused.
	 * @since 1.32.5
	 */
	public static function is_guessable_email_hash( $hash, $email ) {
		if ( ! is_string( $hash ) || 32 !== strlen( $hash ) ) {
			return false;
		}

		$hash   = strtolower( $hash );
		$email  = (string) $email;
		$suffix = substr( $hash, 16 );

		// Only tokens in the legacy layout carry the address-derived second half.
		if ( ! hash_equals( substr( md5( $email ), -16 ), $suffix )
			&& ! hash_equals( substr( md5( strtolower( trim( $email ) ) ), -16 ), $suffix ) ) {
			return false;
		}

		$prefix = substr( $hash, 0, 16 );

		for ( $a = 0; $a < 256; $a++ ) {
			$byte = chr( $a );
			if ( substr( md5( $byte ), -16 ) === $prefix ) {
				return true;
			}
			for ( $b = 0; $b < 256; $b++ ) {
				if ( substr( md5( $byte . chr( $b ) ), -16 ) === $prefix ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * HTML-entity-decode email content without corrupting HTML attributes.
	 *
	 * Email bodies are run through entity decoding before sending (e.g. so that click
	 * tracking can read clean `&` in URLs and double-encoded text is normalised). A plain
	 * `html_entity_decode()` also decodes quote entities (`&quot;`, `&#34;`, `&#39;`, …).
	 * When content is pasted from rich editors — Word, Google Docs, Notion, Lark/Feishu —
	 * those editors embed JSON or quoted values inside attributes (e.g.
	 * `data-*="{&quot;a&quot;:1}"`). Decoding the quotes turns them back into real `"`,
	 * which prematurely closes the attribute and makes clients such as Gmail render the raw
	 * markup as visible text (the broken footer users reported).
	 *
	 * This decoder preserves quote entities so attribute boundaries always survive, while
	 * still decoding every other entity (`&amp;`, `&lt;`, `&gt;`, named/numeric, …) exactly
	 * like `html_entity_decode()`. Quote entities left in text still render as quotes in all
	 * mail clients, so visible output is unchanged. Source-agnostic: works for any paste
	 * origin, not a single editor.
	 *
	 * Use this for HTML email bodies. For genuine plain-text bodies (no markup), keep using
	 * `html_entity_decode()` so quotes are decoded for display.
	 *
	 * @param string $content HTML email content.
	 * @return string Decoded content with attribute-safe quote handling.
	 * @since 1.24.1
	 */
	public static function safe_html_entity_decode( $content ) {
		if ( ! is_string( $content ) || '' === $content ) {
			return $content;
		}

		// Shield quote entities from decoding; they delimit HTML attributes.
		$protected = array(
			'&quot;'  => "\x01MMDQ\x01",
			'&#34;'   => "\x01MMDQ\x01",
			'&#034;'  => "\x01MMDQ\x01",
			'&#x22;'  => "\x01MMDQ\x01",
			'&apos;'  => "\x01MMSQ\x01",
			'&#39;'   => "\x01MMSQ\x01",
			'&#039;'  => "\x01MMSQ\x01",
			'&#x27;'  => "\x01MMSQ\x01",
		);

		$content = str_ireplace( array_keys( $protected ), array_values( $protected ), $content );
		$content = html_entity_decode( $content );

		return str_replace( array( "\x01MMDQ\x01", "\x01MMSQ\x01" ), array( '&quot;', '&#39;' ), $content );
	}

	/**
	 * Strip rich-editor clipboard metadata from an outgoing email body.
	 *
	 * Pasting into the email builder from rich editors (Lark/Feishu, and similar) injects
	 * empty wrapper elements carrying huge serialized blobs in `data-*` attributes (e.g.
	 * `data-lark-record-data` can be 10-15 KB each). These blobs:
	 *   - break rendering: once any `html_entity_decode()` turns their escaped quotes into
	 *     real quotes, the attribute closes early and clients such as Gmail dump the raw JSON
	 *     as visible text (the broken footer users reported);
	 *   - bloat the email: several of them push the message past Gmail's ~102 KB clipping
	 *     threshold, which hides the footer behind "View entire message".
	 *
	 * They carry no visible content, so they are removed entirely. This runs at the single
	 * mailer chokepoint, so it cleans every send path (campaign, test, automation) no matter
	 * how the body was encoded upstream, and it is robust to both still-escaped and
	 * already-corrupted (raw-quote) markup.
	 *
	 * @param string $html Final email HTML.
	 * @return string Cleaned HTML.
	 * @since 1.24.1
	 */
	public static function clean_pasted_clipboard_artifacts( $html ) {
		if ( ! is_string( $html ) || '' === $html ) {
			return $html;
		}

		// 1) Remove empty clipboard wrapper spans (e.g. Lark/Feishu `lark-record-clipboard`).
		//    `[^<]` (not `[^>]`) lets the match survive even when the metadata JSON has already
		//    been corrupted into raw quotes/brackets by an earlier decode.
		$cleaned = preg_replace( '/<span\b[^<]*?lark-record-clipboard[^<]*?>\s*<\/span>/i', '', $html );
		if ( null === $cleaned ) {
			return $html; // preg failure — keep original rather than risk data loss.
		}

		// 2) Source-agnostic safety net: drop any `data-*` attribute whose value is an
		//    oversized serialized blob. Legitimate email markup never needs a 400+ char data
		//    attribute, so this catches metadata from any editor without an allow-list.
		$stripped = preg_replace( '/\s+data-[\w:-]+="[^"]{400,}"/i', '', $cleaned );

		return null === $stripped ? $cleaned : $stripped;
	}

	/**
	 * Gets unique value from a multidimensional array
	 *
	 * @param array  $array Array data.
	 * @param string $key Array key.
	 *
	 * @return array
	 */
	public static function array_multidim_unique( $array, $key ) {
		$i          = 0;
		$temp_array = array();
		$key_array  = array();

		foreach ( $array as $val ) {
			if ( ! in_array( $val[ $key ], $key_array, true ) ) {
				$key_array[ $i ]  = $val[ $key ];
				$temp_array[ $i ] = $val;
			}
			$i ++;
		}

		return $temp_array;
	}


	/**
	 * Get user's IP address
	 *
	 * @return string
	 *
	 * @since 1.0.0
	 */
	public static function get_user_ip() {
		$server = self::get_sanitized_get_post();
		$server = !empty( $server[ 'server' ] ) ? $server[ 'server' ] : array();

		if ( isset( $server[ 'HTTP_CLIENT_IP' ] ) && $server[ 'HTTP_CLIENT_IP' ] ) {
			return wp_unslash( $server[ 'HTTP_CLIENT_IP' ] );
		} elseif ( isset( $server[ 'HTTP_X_FORWARDED_FOR' ] ) && $server[ 'HTTP_X_FORWARDED_FOR' ] ) {
			return wp_unslash( $server[ 'HTTP_X_FORWARDED_FOR' ] );
		} elseif ( isset( $server[ 'HTTP_X_FORWARDED' ] ) && $server[ 'HTTP_X_FORWARDED' ] ) {
			return wp_unslash( $server[ 'HTTP_X_FORWARDED' ] );
		} elseif ( isset( $server[ 'HTTP_FORWARDED_FOR' ] ) && $server[ 'HTTP_FORWARDED_FOR' ] ) {
			return wp_unslash( $server[ 'HTTP_FORWARDED_FOR' ] );
		} elseif ( isset( $server[ 'HTTP_FORWARDED' ] ) && $server[ 'HTTP_FORWARDED' ] ) {
			return wp_unslash( $server[ 'HTTP_FORWARDED' ] );
		} elseif ( isset( $server[ 'REMOTE_ADDR' ] ) && $server[ 'REMOTE_ADDR' ] ) {
			return wp_unslash( $server[ 'REMOTE_ADDR' ] );
		}
		return __( 'UNKNOWN', 'mrm' );
	}


	/**
	 * Check if wc is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function is_wc_active() {
		if ( in_array( 'woocommerce/woocommerce.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) { //phpcs:ignore
			return true;
		} elseif ( function_exists( 'is_plugin_active' ) ) {
			if ( is_plugin_active( 'woocommerce/woocommerce.php' ) ) {
				return true;
			}
		}
		return false;
	}


	/**
	 * Build the list of post types offered as recurring-campaign sending-condition
	 * sources (e.g. "Blog posts", "Pages", "WooCommerce products", plus any public
	 * custom post type registered on the site).
	 *
	 * Returns the WordPress public post types as `{ value, label }` pairs so the
	 * recurring-campaign condition dropdowns can render them directly. The
	 * `attachment` type is excluded — media has no "published within N days"
	 * meaning for content digests.
	 *
	 * @return array<int,array{value:string,label:string}> List of post type options.
	 * @since 1.20.4
	 */
	public static function get_condition_post_types() {
		$post_types = get_post_types( array( 'public' => true ), 'objects' );
		unset( $post_types['attachment'] );

		/**
		 * Filters the post types offered as recurring-campaign sending-condition
		 * sources. Allows sites to add or remove content sources from the dropdown.
		 *
		 * @param WP_Post_Type[] $post_types Public post type objects, keyed by name.
		 * @since 1.20.4
		 */
		$post_types = apply_filters( 'mint_condition_post_types', $post_types );

		$options = array();
		foreach ( $post_types as $name => $post_type ) {
			$options[] = array(
				'value' => $name,
				'label' => isset( $post_type->label ) ? $post_type->label : $name,
			);
		}

		return $options;
	}


	/**
	 * Check if wc is installed
	 *
	 * @return bool
	 * @since  1.0.0
	 * @since 1.10.7 Added EDD Pro plugin check.
	 */
	public static function is_edd_active() {
		$active_plugins = apply_filters('active_plugins', get_option('active_plugins'));
		if (in_array('easy-digital-downloads/easy-digital-downloads.php', $active_plugins) || 
			in_array('easy-digital-downloads-pro/easy-digital-downloads.php', $active_plugins)) { //phpcs:ignore
			return true;
		} elseif (function_exists('is_plugin_active')) {
			if (is_plugin_active('easy-digital-downloads/easy-digital-downloads.php') || 
				is_plugin_active('easy-digital-downloads-pro/easy-digital-downloads.php')) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get woocommerce customer id by Email.
	 *
	 * @param string $email email.
	 * @return int
	 * @since  1.0.0
	 */
	public static function get_customer_id_by_email( $email ) {
		if ( empty( $email ) ) {
			return;
		}

		// Global.
		global $wpdb;

		// Result, select from "wc_customer_lookup".
		$result = $wpdb->get_row( $wpdb->prepare( "SELECT customer_id, date_last_active FROM {$wpdb->prefix}wc_customer_lookup WHERE email = %s", $email ), ARRAY_A ); //phpcs:ignore
		// NOT empty.
		if ( ! empty( $result ) ) {
			return $result;
		}

		return array();
	}

	/**
	 * Summary: Retrieves orders based on customer ID and optional time filter.
	 *
	 * Description: This static method retrieves orders associated with a specific customer ID.
	 * Optionally, a time filter ('lifetime', 'month', or 'year') can be applied to narrow down the orders based on their creation date.
	 *
	 * @access public
	 * @static
	 *
	 * @param string $email  The email address of the customer for which orders are to be retrieved.
	 * @param string $filter The time period filter for retrieving orders ('lifetime', 'month', or 'year'). Default is 'lifetime'.
	 *
	 * @return array Returns an array containing order details for the specified customer ID within the specified time period and with certain order statuses.
	 *
	 * @since 1.0.0
	 * @modified 1.7.2 Use email address instead of customer ID.
	 */
	public static function get_orders_by_customer_email( $email, $filter = 'lifetime' ) {
		if ( empty( $email ) || !self::is_wc_active() ) {
			return array();
		}

		$last_order_date = '';

		// Apply date filter based on $filter parameter.
		if ( 'month' === $filter ) {
			$last_order_date = date( 'Y-m-d', strtotime( '-30 days' ) );
		} elseif ( 'year' === $filter ) {
			$last_order_date = date( 'Y-m-d', strtotime( '-1 year' ) );
		}

		$args = array(
			'customer'   => $email,
			'status'     => array( 'wc-processing', 'wc-completed' ),
			'date_after' => $last_order_date,
			'limit'      => -1,
		);

		$customer_orders = wc_get_orders( $args );
		if ( empty( $customer_orders ) ) {
			return array();
		}

		$formatted_orders = array();

		foreach ( $customer_orders as $order ) {
			$formatted_orders[] = array(
				'total_amount' => $order->get_total(),
			);
		}
		return $formatted_orders;
	}


	/**
	 * Set a cookie - wrapper for setcookie using WP constants.
	 *
	 * @param string  $name Name of the cookie being set.
	 * @param string  $value Value of the cookie.
	 * @param integer $expire Expiry of the cookie.
	 * @param bool    $secure Whether the cookie should be served only over https.
	 * @since 1.0.0
	 */
	public static function set_cookie( $name, $value, $expire = 0, $secure = false ) {
		if ( headers_sent() ) {
			return;
		}
		setcookie( $name, $value, $expire, COOKIEPATH ? COOKIEPATH : '/', COOKIE_DOMAIN, $secure ); //phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.cookies_setcookie
	}

	/**
	 * Format date and time based on WP core settings
	 *
	 * @param mixed $date_time mail mint date and time.
	 * @return string
	 * @since 1.0.0
	 */
	public static function date_time_format_with_core( $date_time ) {
		$date_time_at = new \DateTimeImmutable( $date_time, wp_timezone() );
		$date_format  = get_option( 'date_format' );
		$time_format  = get_option( 'time_format' );
		return $date_time_at->format( $date_format . ' ' . $time_format );
	}


	/**
	 * Return customer email address from order
	 *
	 * @param mixed $order_id WooCommerce order id.
	 * @return string
	 * @since 1.0.0
	 */
	public static function get_email_from_wc_order( $order_id ) {
		$is_wc_active = self::is_wc_active();

		if ( $is_wc_active ) {
			$order = wc_get_order( $order_id );
			// Get the customer ID.
			if ( $order ) {
				return $order->get_billing_email();
			}
			return false;
		}
	}


	/**
	 * Business Setting address Formate for email.
	 *
	 * @param array $setting Get business Setting data.
	 * @return string
	 */
	public static function business_address_formate_for_email( $setting ) {
		$address_line_1 = !empty( $setting[ 'business_address' ]['address_line_1'] ) ? $setting[ 'business_address' ]['address_line_1'] : '';
		$address_line_2 = !empty( $setting[ 'business_address' ]['address_line_2'] ) ? ', ' . $setting[ 'business_address' ]['address_line_2'] : '';
		$city           = !empty( $setting[ 'business_address' ]['city'] ) ? ', ' . $setting[ 'business_address' ]['city'] : '';
		$state          = !empty( $setting[ 'business_address' ]['state'] ) ? '<br>' . $setting[ 'business_address' ]['state'] : '';
		$postal         = !empty( $setting[ 'business_address' ]['postal'] ) ? ', ' . $setting[ 'business_address' ]['postal'] : '';
		$country        = !empty( $setting[ 'business_address' ]['country'] ) ? ', ' . $setting[ 'business_address' ]['country'] : '';
		return $address_line_1 . $address_line_2 . $city . $state . $postal . $country;
	}

	/**
	 * Check if Mail Mint Pro is active
	 *
	 * @return bool
	 *
	 * @since 1.0.0
	 */
	public static function is_mailmint_pro_active() {
		return apply_filters( 'is_mail_mint_pro_active', false );
	}

	/**
	 * Check if Mail Mint Pro license is active
	 *
	 * @return bool
	 *
	 * @since 1.0.0
	 */
	public static function is_mailmint_pro_license_active() {
		return apply_filters( 'is_mail_mint_pro_license_active', false );
	}

	/**
	 * Format price with WooCommerce currency setting
	 *
	 * @param mixed $price Revenue price to concate with WooCoomerce sysbol.
	 * @return string
	 * @since 1.0.0
	 */
	public static function price_format_with_wc_currency( $price ) {
		$is_acive = self::is_wc_active();
		$format   = '';
		if ( $is_acive ) {
			$symbol             = html_entity_decode( get_woocommerce_currency_symbol() ); //phpcs:ignore
			$currency_pos       = get_option( 'woocommerce_currency_pos', 'left' );
			$minor_unit         = wc_get_price_decimals();
			$decimal_separator  = wc_get_price_decimal_separator();
			$thousand_separator = wc_get_price_thousand_separator();

			$price = number_format( (float) ( $price ), $minor_unit, $decimal_separator, $thousand_separator );

			switch ( $currency_pos ) {
				case 'left_space':
					$format = $symbol . ' ' . $price;
					break;
				case 'left':
					$format = $symbol . $price;
					break;
				case 'right_space':
					$format = $price . ' ' . $symbol;
					break;
				case 'right':
					$format = $price . $symbol;
					break;
			}
		}
		return $format;
	}

	/**
	 * Decide whether the "Powered by Mail Mint" email footer branding must be shown.
	 *
	 * Hiding the branding is a licensed Pro capability. The stored
	 * `_mrm_general_footer_watermark` preference is therefore only honoured while
	 * Pro is active AND its license is valid; otherwise the branding is restored
	 * regardless of what the user saved while they were licensed.
	 *
	 * @return bool True when the footer branding should be rendered.
	 *
	 * @since 1.0.0
	 */
	public static function is_footer_watermark() {
		$show = apply_filters( 'mail_mint_remove_email_footer_watermark', true );

		// Pro missing or license expired: the saved 'no' preference no longer applies.
		if ( ! self::is_mailmint_pro_active() || ! self::is_mailmint_pro_license_active() ) {
			return true;
		}

		return (bool) $show;
	}


	/**
	 * Return 24 hours list
	 *
	 * @return array
	 * @since 1.0.0
	 */
	public static function get_last_day_hours() {
		$current_time = date_i18n( get_option( 'time_format' ) );
		$current_hour = date( 'H', strtotime( $current_time ) );

		// Create an array to store hourly values.
		$hour_array = array();

		// Loop through 24 hours and initialize values to 0.
		$current_hour = intval( $current_hour );

		// Loop through the last 24 hours and create array keys.
		for ( $i = 0; $i < 24; $i++ ) {
			// Calculate the hour for the current iteration.
			$hour = ( $current_hour - $i + 24 ) % 24;

			// Determine whether it's AM or PM.
			$am_pm = ( $hour < 12 ) ? 'AM' : 'PM';

			// Adjust the hour if it's 0 to represent 12 AM.
			$hour = ( $hour == 0 ) ? 12 : $hour;

			// Format the hour with leading zeros if it's a single digit.
			$formatted_hour = sprintf( '%02d', $hour );

			// Combine the hour and AM/PM and add to the array as a key.
			$hour_array[ $formatted_hour . ' ' . $am_pm ] = 0;
		}

		return $hour_array;
	}


	/**
	 * Get action action scheduler group id by group slug
	 *
	 * @param string $slug Actions scheduler group slug.
	 *
	 * @return int|string|null
	 *
	 * @since 1.0.0
	 */
	public static function get_as_group_id( string $slug ) {
		if ( empty( $slug ) ) {
			return 0;
		}
		global $wpdb;
		return $wpdb->get_var( $wpdb->prepare( "SELECT `group_id` FROM {$wpdb->prefix}actionscheduler_groups WHERE `slug` = %s", $slug ) ); //phpcs:ignore
	}

	/**
	 * Delete completed actions [from Mail Mint] by action schedulers
	 *
	 * @param string $slug Action scheduler group slug.
	 * @param string $status Action scheduler status.
	 *
	 * @return bool|int|\mysqli_result|resource|null
	 *
	 * @since 1.0.0
	 */
	public static function delete_as_actions( string $slug, $status = '' ) {
		if ( empty( $slug ) ) {
			return false;
		}

		$group_id = self::get_as_group_id( $slug );

		if ( empty( $group_id ) ) {
			return false;
		}

		global $wpdb;

		$query = $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE `group_id` = %d", $group_id );

		if ( $status ) {
			$query .= $wpdb->prepare( ' AND `status` = %s', $status );
		}

		return $wpdb->query( $query ); //phpcs:ignore
	}

	/**
	 * Check if an action already exists
	 *
	 * @param string $hook     Hook.
	 * @param array  $statuses Action statuses to check. Default: array( 'pending' ).
	 *
	 * @return string|null
	 *
	 * @since 1.0.0
	 * @since 1.x.x Added $statuses parameter to check multiple statuses (e.g. 'pending', 'in-progress').
	 */
	public static function mailmint_as_has_scheduled_action( $hook, $statuses = array( 'pending' ) ) {
		global $wpdb;
		$placeholders = implode( ', ', array_fill( 0, count( $statuses ), '%s' ) );
		$query  = "SELECT `action_id` FROM {$wpdb->prefix}actionscheduler_actions ";
		$query .= 'WHERE `hook` = %s ';
		$query .= "AND `status` IN ($placeholders) ";
		$query .= 'ORDER BY `action_id` ASC ';
		$query .= 'LIMIT 1';

		return $wpdb->get_var( $wpdb->prepare( $query, array_merge( array( $hook ), $statuses ) ) ); //phpcs:ignore
	}

	/**
	 * Format campaign date and time based on WP core settings
	 *
	 * @param mixed $date_time campaign array key.
	 * @param mixed $campaign campaign array.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public static function format_campaign_date_time( $date_time, $campaign ) {
		$timezone    = wp_timezone();
		$date_format = get_option( 'date_format' );
		$time_format = get_option( 'time_format' );
		if ( array_key_exists( $date_time, $campaign ) ) {
			if ( isset( $campaign[ $date_time ] ) ) {
				$time = new \DateTimeImmutable( $campaign[ $date_time ], $timezone );
				return $time->format( $date_format . ' ' . $time_format );
			}
		}
		return '';
	}

	/**
	 * Delete completed Action Scheduler actions by hook and status.
	 *
	 * This function deletes Action Scheduler actions from the database that match the specified hook and status.
	 * It is particularly useful for cleaning up completed actions to manage the size of the database.
	 *
	 * @param string $hook   The hook of the Action Scheduler action.
	 * @param string $status The status of the Action Scheduler action (e.g., 'completed').
	 *
	 * @return false|int|void The number of rows affected or false on error.
	 *
	 * @since 1.5.20
	 */
	public static function delete_completed_action_scheduler( $hook, $status ) {
		global $wpdb;
		$query = $wpdb->prepare( "DELETE FROM {$wpdb->prefix}actionscheduler_actions WHERE `hook` = %s AND `status` = %s", $hook, $status );
		$wpdb->query( $query ); //phpcs:ignore
	}


	/**
	 * Check manager permissions on REST API.
	 *
	 * @param string $permission_label Permission label.
	 *
	 * @return bool
	 * @since  1.0.0
	 */
	public static function rest_check_manager_permissions( $permission_label = 'manage' ) {
		$capability = is_multisite() ? 'delete_sites' : 'manage_options';
		return current_user_can( $capability );
	}

	/**
	 * Add form builder html context for WP_kses
	 *
	 * @return array
	 */
	public static function wp_kseser_for_contact() {
		$allowed_html_post = wp_kses_allowed_html( 'post' );
		$allowed_html      = array(
			'input'  => array(
				'type'        => array(),
				'name'        => array(),
				'id'          => array(),
				'placeholder' => array(),
				'required'    => array(),
				'style'       => array(),
				'pattern'     => array(),
				'value'       => array(),
			),
			'select' => array(
				'name'  => true,
				'id'    => true,
				'style' => true,
				'required' => array()
			),
			'option' => array(
				'value'    => true,
				'disabled' => true,
				'selected' => true,
				'hidden'   => true,
			),
			'script' => array(
				'src' => array(),
			),
			'textarea' => array(
				'name'        => array(),
				'id'          => array(),
				'class'       => array(),
				'rows'        => array(),
				'cols'        => array(),
				'required'    => array(),
				'placeholder' => array(),
				'style'       => array(),
			),
		);

		return array_merge( $allowed_html_post, $allowed_html );
	}

	/**
	 * Filters selected group ids [in different modules]
	 * if they still exist
	 *
	 * @param array  $recipients Recipients array.
	 * @param string $status Campaign status.
	 *
	 * @return array
	 *
	 * @since 1.0.0
	 */
	public static function filter_recipients( $recipients, $status ) {
		// get_col() returns strings; cast to int so strict in_array() works against int IDs from the frontend.
		$group_ids   = array_map( 'intval', ContactGroupModel::get_all_group_ids() );
		$subscribers = 0;
		if ( !empty( $recipients[ 'lists' ] ) ) {
			foreach ( $recipients[ 'lists' ] as $index => $list ) {
				if ( !empty( $list[ 'id' ] ) && !in_array( (int) $list[ 'id' ], $group_ids, true ) ) {
					unset( $recipients[ 'lists' ][ $index ] );
				}
			}
			$recipients[ 'lists' ] = array_values( $recipients[ 'lists' ] );
		}
		if ( !empty( $recipients[ 'tags' ] ) ) {
			foreach ( $recipients[ 'tags' ] as $index => $tag ) {
				if ( !empty( $tag[ 'id' ] ) && !in_array( (int) $tag[ 'id' ], $group_ids, true ) ) {
					unset( $recipients[ 'tags' ][ $index ] );
				}
			}
			$recipients[ 'tags' ] = array_values( $recipients[ 'tags' ] );
		}
		if ( !empty( $recipients[ 'segments' ] ) ) {
			foreach ( $recipients[ 'segments' ] as $index => $segment ) {
				if ( !empty( $segment[ 'id' ] ) && !in_array( (int) $segment[ 'id' ], $group_ids, true ) ) {
					unset( $recipients[ 'segments' ][ $index ] );
				}
			}
			$recipients[ 'segments' ] = array_values( $recipients[ 'segments' ] );
		}
		// Excluded segments are never dropped here: a deleted one is marked, so the editor shows it and saving keeps it.
		if ( ! empty( $recipients['exclude_segments'] ) && is_array( $recipients['exclude_segments'] ) ) {
			foreach ( $recipients['exclude_segments'] as $index => $segment ) {
				if ( is_array( $segment ) && ! empty( $segment['id'] ) && ! in_array( (int) $segment['id'], $group_ids, true ) ) {
					$recipients['exclude_segments'][ $index ]['deleted'] = true;
				}
			}
		}
		if ( !empty( $status ) && 'draft' !== $status ) {
			$counted     = \Mint\MRM\Internal\Campaign\CampaignRecipients::count( (array) $recipients );
			$subscribers = is_wp_error( $counted ) ? 0 : $counted;
			// The editor shows why in place of the number. Excluded segments are never pruned here, so a deleted one stays visible.
			if ( is_wp_error( $counted ) && 'mint_campaign_exclusion_problem' === $counted->get_error_code() ) {
				$recipients['recipients_problem'] = $counted->get_error_message();
			}
		}

		$recipients['total_recipients'] = $subscribers;
		return $recipients;
	}

	/**
	 * Get WooCommerce customer revenue history
	 *
	 * @param string $email Customer email.
	 * @param array  $contact Mail Mint contact object.
	 *
	 * @return array
	 */
	public static function get_wc_customer_revenue_history( $email, $contact ) {
		if ( empty( $email ) || empty( $contact ) ) {
			return;
		}

		if ( self::is_wc_active() ) {
			$wc_data                    = self::contact_woocommerce_purchase_history( $email );
			$contact [ 'total_orders' ] = ! empty( $wc_data[ 'total_orders' ] ) ? $wc_data[ 'total_orders' ] : 0;
			$contact [ 'total_spent' ]  = ! empty( $wc_data[ 'total_spent' ] ) ? $wc_data[ 'total_spent' ] : 0;

			$divide_by = 0 === $contact [ 'total_orders' ] ? 1 : $contact [ 'total_orders' ];

			$contact['aov']         = self::price_format_with_wc_currency( $contact['total_spent'] / $divide_by );
			$contact['total_spent'] = self::price_format_with_wc_currency( $contact['total_spent'] );
		}

		return $contact;
	}

	/**
	 * Get WooCommerce customer revenue history
	 *
	 * @param string $email Customer email.
	 * @param array  $contact Mail Mint contact object.
	 *
	 * @return array|void
	 */
	public static function get_edd_customer_revenue_history( $email, $contact ) {
		if ( empty( $email ) || empty( $contact ) ) {
			return;
		}

		if ( self::is_edd_active() ) {
			$edd_data                   = self::contact_edd_purchase_history( $email );
			$contact [ 'total_orders' ] = ! empty( $edd_data[ 'total_orders' ] ) ? $edd_data[ 'total_orders' ] : 0;
			$contact [ 'total_spent' ]  = ! empty( $edd_data[ 'total_spent' ] ) ? $edd_data[ 'total_spent' ] : 0;

			$divide_by         = 0 === $contact [ 'total_orders' ] ? 1 : $contact [ 'total_orders' ];
			$contact [ 'aov' ] = number_format( (float) ( $contact [ 'total_spent' ] / $divide_by ), 2, '.', '' );
		}

		return $contact;
	}

	/**
	 * Contact WooCommerce purchase history.
	 *
	 * @param string $email Customer email.
	 *
	 * @return array
	 * @since 1.0.0
	 * @modified 1.7.3 Use email address instead of customer ID to get order details.
	 */
	public static function contact_woocommerce_purchase_history( $email ) {
		$total_spent  = 0;
		$total_orders = 0;

		$order_details = self::get_orders_by_customer_email( $email, 'lifetime' );

		if ( empty( $order_details ) ) {
			return array(
				'total_orders' => $total_orders,
				'total_spent'  => $total_spent,
			);
		}

		foreach ( $order_details as $order ) {
			if ( $order ) {
				$total_spent += $order['total_amount'];
			}
		}

		return array(
			'total_orders' => count( $order_details ),
			'total_spent'  => $total_spent,
		);
	}

	/**
	 * EDD Customer purchase history
	 *
	 * @param string $email Customer email.
	 *
	 * @return array|int[]
	 */
	public static function contact_edd_purchase_history( $email ) {
		if ( !$email ) {
			return array(
				'total_orders' => 0,
				'total_spent'  => 0,
			);
		}

		if ( self::is_edd_active() ) {
			$customer = new \EDD_Customer( $email );
			// Get Currency.
			$edd_currency        = edd_get_currency();
			$edd_currency_symbol = edd_currency_symbol( $edd_currency );

			return array(
				'total_orders' => ! empty( $customer->purchase_count ) ? $customer->purchase_count : 0, // Get the customer's order count.
				'total_spent'  => ! empty( $customer->purchase_value ) ? $customer->purchase_value : 0, // Get the customer's total spent.
				'edd_currency' => html_entity_decode( $edd_currency_symbol ), //phpcs:ignore PHPCompatibility.ParameterValues.NewHTMLEntitiesFlagsDefault.NotSet
			);
		}

		return array(
			'total_orders' => 0,
			'total_spent'  => 0,
			'edd_currency' => '',
		);
	}


	/**
	 * Get formated product name
	 *
	 * @param Object $product WooCommerce product object.
	 * @param mixed  $formatted_attr product data formated array.
	 *
	 * @return String
	 */
	public static function get_formated_product_name( $product, $formatted_attr = array() ) {
		$_product        = wc_get_product( $product );
		$each_child_attr = array();
		$_title          = '';
		if ( $_product ) {
			if ( !$formatted_attr ) {
				if ( 'variable' === $_product->get_type() || 'variation' === $_product->get_type() || 'subscription_variation' === $_product->get_type() || 'variable-subscription' === $_product->get_type() ) {
					$attr_summary = $_product->get_attribute_summary();
					$attr_array   = explode( ',', $attr_summary );

					foreach ( $attr_array as $ata ) {
						$attr              = strpbrk( $ata, ':' );
						$each_child_attr[] = $attr;
					}
				}
			} else {
				foreach ( $formatted_attr as $attr ) {
					$each_child_attr[] = ucfirst( $attr );
				}
			}
			if ( $each_child_attr ) {
				$each_child_attr_two = array();
				foreach ( $each_child_attr as $eca ) {
					$each_child_attr_two[] = str_replace( ': ', ' ', $eca );
				}
				$_title = $_product->get_title() . ' - ';
				$_title = $_title . implode( ', ', $each_child_attr_two );
			} else {
				$_title = $_product->get_title();
			}
		}

		return $_title;
	}

	/**
	 * Generating 1x1 pixel transparent gif image
	 *
	 * @return void
	 */
	public static function generate_gif() {
		nocache_headers();
		if ( !headers_sent() ) {
			header( 'Content-Type: image/gif', true, 301 ); // this causing the error Cannot modify header information - headers already sent by ...
			// Transparent 1x1 GIF as hex format.
		}
		exit( "\x47\x49\x46\x38\x39\x61\x01\x00\x01\x00\x90\x00\x00\xff\x00\x00\x00\x00\x00\x21\xf9\x04\x05\x10\x00\x00\x00\x2c\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02\x04\x01\x00\x3b" );
	}

	/**
	 * Return contact mapping attributes
	 *
	 * @return array
	 * @since 1.0.8
	 */
	public static function import_contacts_map_attrs() {
		/**
		 * Get existing contact fields
		 */
		$contacts_attrs = Import::get_contact_general_fields();
		return apply_filters( 'mint_contacts_attrs', $contacts_attrs );
	}

	/**
	 * Retrieves all post types registered in WordPress, except for "product" and "product_variation" post types.
	 *
	 * @return array An array of objects containing the names and labels of allowed post types.
	 *
	 * @since 1.0.8
	 * @since 1.14.4 Remove default post type checking and retrieve all post types.
	 */
	public static function get_all_post_types() {
		$post_types = get_post_types( array(), 'objects' );

		// Early return if no post types are found.
		if ( empty( $post_types ) ) {
			return array();
		}

		// Use array_map for cleaner array transformation.
		$allowed_types = array_map( function ( $post_type ) {
			return array(
				'value' => $post_type->name,
				'label' => $post_type->label,
			);
		}, array_values($post_types) );

		return $allowed_types;
	}

	/**
	 * Convert a string from snake_case to CamelCase.
	 *
	 * @param string $string The input string in snake_case format.
	 * @return string The input string converted to CamelCase format.
	 * @since 1.1.0
	 */
	public static function convert_to_camelcase( string $string ): string {
		$string = str_replace( '_', ' ', $string ); // replace underscore with space.
		$string = ucwords( $string ); // capitalize first letter of each word.
		$string = str_replace( ' ', '', $string ); // remove spaces.
		return $string;
	}

	/**
	 * Retrieve the MailMint newsletter subscription from order meta data or post meta.
	 *
	 * @param WC_Order $order The WooCommerce order object.
	 * @param string   $key   The meta key to search for.
	 *
	 * @return string The MailMint newsletter subscription value.
	 */
	public static function get_mailmint_newsletter_subscription_hpos( $order, $key ) {
		$mrm_newsletter_subscription = '';
		if ( $order ) {
			$mrm_newsletter_subscription = get_post_meta( $order->get_id(), $key, true );

			if ( !$mrm_newsletter_subscription ) {
				$meta_data = $order->get_meta_data();
				foreach ( $meta_data as $meta ) {
					if ( $meta->key === $key ) {
						$mrm_newsletter_subscription = $meta->value;
						break;
					}
				}
			}
		}
		return $mrm_newsletter_subscription;
	}

	/**
	 * Sets the default preference settings for a preference page.
	 *
	 * @param int $preference_page_id The ID of the preference page.
	 *  @return bool Whether the option update was successful or not.
	 * @since 1.4.3
	 */
	public static function default_preferance_setting( $preference_page_id ) {
		$preferance_setting = array(
			'enable'                => 1,
			'preference'            => 'no-contact-manage',
			'preference_page_id'    => $preference_page_id,
			'lists'                 => array(),
			'primary_fields'        => array(
				'first_name' => 1,
				'last_name'  => 1,
				'status'     => 1,
			),
			'preference_page_title' => 'Mint Mail Preference',
		);

		return update_option( '_mrm_general_preference', $preferance_setting );
	}
	/**
	 * Sets the default unsubscribe settings for a confirmation page.
	 *
	 * @param int $page_id The ID of the confirmation page.
	 * @return bool Whether the option update was successful or not.
	 * @since 1.4.3
	 */
	public static function default_unsubscribe_setting( $page_id ) {
		$confirmation_data = array(
			'confirmation_page_id'    => $page_id,
			'confirmation_page_title' => 'Mint Mail Unsubscribe Confirmation',
		);

		return update_option( '_mrm_general_unsubscriber_settings', $confirmation_data );
	}

	/**
	 * Finds the active SMTP plugin from the list of plugins.
	 *
	 * @return array|null The active plugin array or null if no active plugin is found.
	 * @since 1.4.3
	 */
	public static function find_active_smtp_plugin() {
		$plugins        = Constants::get_smtp_plugin_list();
		$active_plugins = array();
		if ( empty( $plugins ) || !is_array( $plugins ) ) {
			return false;
		}
		// is_plugin_active() is not loaded on REST requests before WP 6.8.
		if ( ! function_exists( 'is_plugin_active' ) ) {
			require_once ABSPATH . 'wp-admin/includes/plugin.php';
		}
		foreach ( $plugins as $plugin ) {
			if ( isset( $plugin['slug'] ) && is_plugin_active( $plugin['slug'] ) ) {
				$active_plugins[] = $plugin;
			} elseif ( isset( $plugin['class'] ) && class_exists( $plugin['class'] ) ) {
				$active_plugins[] = $plugin;
			} elseif ( isset( $plugin['function'] ) && function_exists( $plugin['function'] ) ) {
				$active_plugins[] = $plugin;
			}
		}
		$get_notice = get_option( 'mint_notice_update', false );
		if ( !empty( $active_plugins ) ) {
			return array(
				'configured' => true,
				'name'       => $active_plugins[0]['name'] ?? '',
			);
		}
		if ( !$get_notice ) {
			return array(
				'configured' => false,
				'name'       => '',
			);
		}
		return false;
	}

	/**
	 * Summary: Retrieves the contact fields based on the specified type.
	 *
	 * Description: Retrieves the contact fields either for a specific type or all types from the options or default values.
	 *
	 * @access public
	 *
	 * @param string $type Optional. Specifies the type of contact fields to retrieve. Default empty.
	 *                    Accepts a string representing the type of contact fields.
	 *
	 * @return array Returns an array of the contact fields based on the specified type. If no type is provided,
	 *               returns all contact fields.
	 * @since 1.5.0
	 */
	public static function retrieve_contact_fields( $type = '' ) {
		$fields = get_option( 'mint_contact_primary_fields', Constants::$primary_contact_fields );
		return isset( $fields[ $type ] ) ? $fields[ $type ] : $fields;
	}

	/**
	 * Summary: Retrieves the stored contact columns.
	 *
	 * Description: Retrieves the stored contact columns from the options or default values and unserializes them.
	 *
	 * @access public
	 *
	 * @return array Returns an array of the stored contact columns.
	 * @since 1.5.0
	 */
	public static function retrieve_stored_columns() {
		$stored_columns = maybe_unserialize(
			get_option(
				'mrm_contact_columns',
				array(
					array(
						'id'    => 'first_name',
						'value' => 'First Name',
					),
					array(
						'id'    => 'last_name',
						'value' => 'Last Name',
					),
					array(
						'id'    => 'lists',
						'value' => 'Lists',
					),
					array(
						'id'    => 'tags',
						'value' => 'Tags',
					),
					array(
						'id'    => 'statuses',
						'value' => 'Status',
					),
				)
			)
		);
		return $stored_columns;
	}

	/**
	 * Retrieves every registered WordPress user role.
	 *
	 * Returns all roles registered on the site — including roles added by themes
	 * and other plugins — so role based settings screens are not limited to the
	 * five WordPress defaults.
	 *
	 * @access public
	 *
	 * @return array Array of roles, each as an array with `role` and `name` keys.
	 * @since 1.31.2
	 */
	public static function get_wp_user_roles() {
		$roles     = array();
		$wp_roles  = wp_roles();
		$all_names = $wp_roles ? $wp_roles->get_names() : array();

		foreach ( $all_names as $role => $name ) {
			$roles[] = array(
				'role' => $role,
				'name' => translate_user_role( $name ),
			);
		}

		return $roles;
	}

	/**
	 * Retrieves the general contact fields.
	 *
	 * Retrieves the general contact fields from the options or default values and formats them into an array.
	 *
	 * @access public
	 *
	 * @return array Returns an array of the general contact fields.
	 * @since 1.0.0
	 */
	public static function get_contact_general_fields() {
		$fields                      = self::retrieve_contact_fields();
		$fields                      = array_reduce( $fields, 'array_merge', array() );
		$segment_primary_field_slugs = array(
			'first_name',
			'last_name',
			'email',
			'country',
			'state',
			'city',
			'company',
			'designation',
			'address_line_1',
			'address_line_2',
			'date_of_birth',
			'phone_number',
		);
		$primary_fields              = array();

		$segment_primary_field_slugs = array_flip( $segment_primary_field_slugs );

		foreach ( $fields as $item ) {
			$slug  = !empty( $item['slug'] ) ? $item['slug'] : '';
			$title = !empty( $item['meta']['label'] ) ? $item['meta']['label'] : '';
			if ( isset( $segment_primary_field_slugs[ $slug ] ) ) {
				$primary_fields[ $slug ] = $title;
			}
		}

		return $primary_fields;
	}

	/**
	 * Retrieves custom fields for contacts.
	 *
	 * This function retrieves the custom fields associated with contacts and returns them in an array.
	 *
	 * @access public
	 *
	 * @return array Returns an array containing custom field values and labels for contacts.
	 * @since 1.5.1
	 */
	public static function get_contact_custom_fields() {
		// Get the custom fields associated with contacts.
		$customer_fields = CustomFieldModel::get_custom_fields_to_segment();
		$new_fields      = array();

		// Iterate through each custom field and extract relevant information.
		foreach ( $customer_fields as $customer_field ) {
			$meta  = isset( $customer_field['meta'] ) ? maybe_unserialize( $customer_field['meta'] ) : array();
			$label = isset( $meta['label'] ) ? $meta['label'] : '';
			$value = isset( $customer_field['value'] ) ? $customer_field['value'] : '';

			// Every field type is a valid merge tag — the stored value is inserted as text.
			if ( ! empty( $value ) ) {
				$new_fields[ $value ] = $label;
			}
		}
		return $new_fields;
	}

	/**
	 * Summary: Checks if the MailMint Pro version is compatible.
	 *
	 * Description: Checks if the installed MailMint Pro version is compatible with the specified version.
	 *
	 * @access public
	 *
	 * @param string $version The version to compare against.
	 *
	 * @return bool Returns true if the MailMint Pro version is compatible, false otherwise.
	 * @since 1.5.0
	 */
	public static function is_mailmint_pro_version_compatible( $version ) {
		return defined( 'MAIL_MINT_PRO_VERSION' ) && version_compare( MAIL_MINT_PRO_VERSION, $version, '>=' );
	}

	/**
	 * Check if HPOS is enabled.
	 *
	 * @since 1.5.5
	 *
	 * @return bool Whether HPOS is enabled or not.
	 */
	public static function is_hpos_enable() {
		if ( 'yes' === get_option( 'woocommerce_custom_orders_table_enabled', true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Check if the WPFunnels (WP Funnel Builder) plugin is active.
	 *
	 * This function checks whether the WP Funnels plugin is active on the WordPress site.
	 *
	 * @return bool True if the WP Funnels plugin is active, false otherwise.
	 * @since  1.5.11
	 */
	public static function is_wpfnl_active() {
		if ( in_array( 'wpfunnels/wpfnl.php', apply_filters( 'active_plugins', get_option( 'active_plugins' ) ) ) ) { //phpcs:ignore
			return true;
		} elseif ( function_exists( 'is_plugin_active' ) ) {
			if ( is_plugin_active( 'wpfunnels/wpfnl.php' ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Check if Mail Mint is running in Right-to-Left (RTL) mode.
	 *
	 * @return bool True if Mail Mint is set to render emails in RTL mode, false otherwise.
	 * @since 1.5.18
	 */
	public static function mail_mint_is_rtl() {
		/**
		 * Filter to determine if Mail Mint should render emails in RTL mode.
		 *
		 * @param bool $is_rtl Whether to render Mail Mint emails in RTL mode.
		 * @since 1.5.18
		 */
		return apply_filters( 'mail_mint_is_rtl', is_rtl() );
	}

	/**
	 * Retrieve placeholder data for a contact.
	 *
	 * @param array $data The input data.
	 *
	 * @return array The modified data with placeholder values replaced.
	 */
	public static function get_contact_placeholder_data( $data ) {
		$contact_id  = wp_rand( 1, 100 );
		$user_ID     = get_current_user_id();
		$user_info   = get_userdata( $user_ID );
		$contact     = ContactModel::get( $contact_id );
		$email       = isset( $contact['email'] ) ? $contact['email'] : $user_info->user_email;
		$first_name  = isset( $contact['first_name'] ) ? $contact['first_name'] : $user_info->first_name;
		$last_name   = isset( $contact['last_name'] ) ? $contact['last_name'] : $user_info->user_lastname;
		$company     = isset( $contact['meta_fields']['company'] ) ? $contact['meta_fields']['company'] : $user_info->user_url;
		$designation = isset( $contact['meta_fields']['designation'] ) ? $contact['meta_fields']['designation'] : '';
		$address_1   = isset( $contact['meta_fields']['address_line_1'] ) ? $contact['meta_fields']['address_line_1'] : '';
		$address_2   = isset( $contact['meta_fields']['address_line_2'] ) ? $contact['meta_fields']['address_line_2'] : '';
		// Re-issue a legacy md5( email ) token on this one row before embedding it in
		// a link. See MrmCommon::ensure_link_token().
		$hash        = self::ensure_link_token( $contact_id, $email, isset( $contact['hash'] ) ? $contact['hash'] : '' );
		$hash        = $hash ? $hash : '#';
		$meta_fields = !empty( $contact['meta_fields'] ) ? $contact['meta_fields'] : array();
		$data        = Helper::replace_placeholder_email_body( $data, $first_name, $last_name, $email, $address_1, $address_2, $company, $designation, $meta_fields );
		$data        = Helper::replace_placeholder_business_setting( $data, $hash );

		return $data;
	}

	public static function get_timezone_offset() {
		$timezone = get_option( 'timezone_string' );
		if ( $timezone ) {
			$timezone_object = new DateTimeZone( $timezone );

			return $timezone_object->getOffset( new DateTime( 'now' ) ) / HOUR_IN_SECONDS;
		} else {
			return floatval( get_option( 'gmt_offset', 0 ) );
		}
	}

	/**
	 * Get the site timezone details for display in the admin UI.
	 *
	 * Returns the configured timezone string (or a UTC offset when no named zone is set),
	 * the numeric hour offset, and a human-readable label such as "Asia/Dhaka (UTC+6)".
	 *
	 * @return array{ string: string, offset: float, label: string }
	 * @since 1.20.0
	 */
	public static function get_site_timezone_info() {
		$offset = self::get_timezone_offset();
		$sign   = $offset < 0 ? '-' : '+';
		$abs    = abs( $offset );
		$hours  = (int) $abs;
		$mins   = (int) round( ( $abs - $hours ) * 60 );
		$utc    = sprintf( 'UTC%s%d%s', $sign, $hours, $mins ? ':' . sprintf( '%02d', $mins ) : '' );

		$timezone_string = get_option( 'timezone_string' );
		$label           = $timezone_string ? sprintf( '%s (%s)', $timezone_string, $utc ) : $utc;

		return array(
			'string' => $timezone_string ? $timezone_string : $utc,
			'offset' => $offset,
			'label'  => $label,
		);
	}

	public static function get_total_batches() {
		$batch_size = 500;
		$contacts   = ContactModel::get_contacts_count();
		$batches    = ceil( $contacts / $batch_size );
		return $batches;
	}

	/**
	 * Get the business full address
	 *
	 * @return string
	 * @since 1.14.0
	 */
	public static function get_business_full_address() {
		$settings = get_option('_mrm_business_basic_info_setting', array(
			'business_name' => '',
			'phone'         => '',
			'business_address' => array(
				'address_line_1' => '',
				'postal'         => '',
				'city'           => '',
				'address_line_2' => '',
				'country'        => '',
				'state'          => '',
			),
			'logo_url'      => '',
		));

		$address = $settings['business_address'];

		$full_address = '';
		if (!empty($address['address_line_1'])) {
			$full_address .= $address['address_line_1'] . ', ';
		}
		if (!empty($address['address_line_2'])) {
			$full_address .= $address['address_line_2'] . ', ';
		}
		if (!empty($address['city'])) {
			$full_address .= $address['city'] . ', ';
		}
		if (!empty($address['state'])) {
			$full_address .= $address['state'] . ', ';
		}
		if (!empty($address['postal'])) {
			$full_address .= $address['postal'] . ', ';
		}
		if (!empty($address['country'])) {
			$full_address .= $address['country'];
		}

		return rtrim($full_address, ', ');
	}

	/**
	 * Get the business name
	 *
	 * @return string
	 * @since 1.14.0
	 */
	public static function get_business_name() {
		$settings = get_option('_mrm_business_basic_info_setting', array(
			'business_name' => '',
			'phone'         => '',
			'business_address' => array(
				'address_line_1' => '',
				'postal'         => '',
				'city'           => '',
				'address_line_2' => '',
				'country'        => '',
				'state'          => '',
			),
			'logo_url'      => '',
		));

		return $settings['business_name'];
	}

	/**
	 * Retrieve the bounce handler configurations for various email services.
	 *
	 * @return array An array containing the bounce handler configurations for various email services.
	 * @since 1.15.0
	 */
	public static function get_bounce_configs(){
        $security_code = get_option('mint_bounce_key');
        if ( !$security_code ) {
            $security_code = 'mint_' . substr( md5( wp_generate_uuid4() ), 0, 14 );
            update_option('mint_bounce_key', $security_code);
        }

        $bounce_settings = array(
			'ses' => array(
				'label'       => __('Amazon SES', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/ses/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/amazon-ses/',
				'input_title' => __('Amazon SES Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please use this bounce handler url in your Amazon SES + SNS settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
            'mailgun' => array(
				'label'       => __('Mailgun', 'mrm'),
                'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/mailgun/handle/' . $security_code),
                'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-mailgun/',
                'input_title' => __('Mailgun Bounce Handler Webhook URL', 'mrm'),
                'input_info'  => __('Please paste this URL into your Mailgun\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
            'sendgrid' => array(
				'label'       => __('SendGrid', 'mrm'),
                'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/sendgrid/handle/' . $security_code),
                'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-sendgrid/',
                'input_title' => __('SendGrid Bounce Handler Webhook URL', 'mrm'),
                'input_info'  => __('Please paste this URL into your SendGrid\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'postmark' => array(
				'label'       => __('Postmark', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/postmark/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-postmark/',
				'input_title' => __('Postmark Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your Postmark\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'brevo' => array(
				'label'       => __('Brevo (Sendinblue)', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/brevo/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-brevo-sendinblue/',
				'input_title' => __('Brevo Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your Brevo\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'sparkpost' => array(
				'label'       => __('SparkPost', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/sparkpost/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-sparkpost/',
				'input_title' => __('SparkPost Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your SparkPost\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'pepipost' => array(
				'label'       => __('Pepipost', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/pepipost/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-pepipost/',
				'input_title' => __('Pepipost Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your Pepipost\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'mailjet' => array(
				'label'       => __('Mailjet', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/mailjet/handle/' . $security_code),
				'doc_url'     => '',
				'input_title' => __('Mailjet Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your Mailjet\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'elasticemail' => array(
				'label'       => __('Elastic Email', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/elasticemail/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-elastic-email/',
				'input_title' => __('Elastic Email Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your Elastic Email\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'postalserver' => array(
				'label'       => __('Postal Server', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/postalserver/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-postal-server/',
				'input_title' => __('Postal Server Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your Postal Server\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
			'smtp2go' => array(
				'label'       => __('SMTP2GO', 'mrm'),
				'webhook_url' => get_rest_url(null, 'mint-mail/v1/bounce_handler/smtp2go/handle/' . $security_code),
				'doc_url'     => 'https://getwpfunnels.com/docs/mail-mint-email-bounce-handling/bounce-handling-with-smtp2go/',
				'input_title' => __('SMTP2GO Bounce Handler Webhook URL', 'mrm'),
				'input_info'  => __('Please paste this URL into your SMTP2GO\'s Webhook settings to enable Bounce Handling with Mail Mint.', 'mrm')
			),
		);

        return apply_filters('mint_bounce_handlers', $bounce_settings, $security_code);
    }

	/**
	 * Retrieve the default advanced settings for the plugin.
	 * 
	 * @return array An array containing the default advanced settings for the plugin.
	 * @since 1.15.5
	 */
	public static function default_advanced_settings() {
		return array(
			'load_3rd_party_libraries' => 'no',
		);
	}
}
