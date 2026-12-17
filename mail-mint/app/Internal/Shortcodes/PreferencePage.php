<?php
/**
 * Mail Mint
 *
 * @author [MRM Team]
 * @email [support@getwpfunnels.com]
 * @create date 2022-08-09 11:03:17
 * @modify date 2022-08-09 11:03:17
 * @package /app/Internal/Shortcodes
 */

namespace Mint\MRM\Internal\ShortCode;

use Mint\MRM\DataBase\Models\ContactModel;
use Mint\MRM\DataBase\Models\CustomFieldModel;
use Mint\MRM\Internal\Optin\PreferenceCenter;
use MRM\Common\MrmCommon;

/**
 * Renders the email preference page: the `[preference_page]` shortcode.
 *
 * Contacts reach it from the "Manage preferences" link in an email, which
 * carries their link token (`hash`). Without a valid token the page explains
 * how to get here; a site admin sees a preview with sample data instead.
 *
 * Shortcode attributes: `title`, `description`, `button_text`, `class`.
 *
 * @package /app/Internal/Shortcodes
 * @since 1.0.0
 */
class PreferencePage {

	/**
	 * Shortcode attributes
	 *
	 * @var array
	 * @since 1.0.0
	 */
	protected $attributes = array();

	/**
	 * Whether the page is an admin preview with sample data.
	 *
	 * @var bool
	 * @since 1.33.0
	 */
	protected $is_preview = false;

	/**
	 * Initializes class functionalities
	 *
	 * @param array $attributes Shortcode attributes.
	 * @since 1.0.0
	 */
	public function __construct( $attributes = array() ) {
		$this->attributes = $this->parse_attributes( $attributes );
	}

	/**
	 * Get shortcode attributes.
	 *
	 * @return array
	 * @since  1.0.0
	 */
	public function get_attributes() {
		return $this->attributes;
	}

	/**
	 * Parses shortcode attributes
	 *
	 * @param array $attributes Shortcode attributes.
	 *
	 * @return array
	 * @since 1.0.0
	 * @since 1.33.0 Adds `description` and `button_text`.
	 */
	protected function parse_attributes( $attributes ) {
		return shortcode_atts(
			array(
				'class'       => '',
				'title'       => __( 'Email preferences', 'mrm' ),
				'description' => __( 'Choose the emails you want to get from us and keep your details up to date.', 'mrm' ),
				'button_text' => __( 'Save preferences', 'mrm' ),
			),
			$attributes,
			'preference_page'
		);
	}

	/**
	 * Content of the preference page.
	 *
	 * @return string
	 * @since 1.0.0
	 */
	public function get_content() {
		$get      = $this->get_query_args();
		$hash     = isset( $get['hash'] ) && is_string( $get['hash'] ) ? $get['hash'] : '';
		$settings = PreferenceCenter::get_settings();

		$contact_id = MrmCommon::resolve_contact_id_by_link_hash( $hash );
		$contact    = $contact_id ? ContactModel::get( $contact_id ) : array();

		if ( empty( $contact ) && current_user_can( 'manage_options' ) ) {
			$this->is_preview = true;
			$hash             = '';
			$contact_id       = 0;
			$contact          = $this->get_sample_contact();
		}

		ob_start();
		?>
		<section class="mintmrm-default-pages mintmrm-preference-page <?php echo esc_attr( $this->attributes['class'] ); ?>">
			<div class="mintmrm-card-wrapper">
				<?php if ( '' !== trim( $this->attributes['title'] ) ) : ?>
					<h2 class="mintmrm-card-title"><?php echo esc_html( $this->attributes['title'] ); ?></h2>
				<?php endif; ?>
				<?php if ( '' !== trim( $this->attributes['description'] ) ) : ?>
					<p class="mintmrm-pref-intro"><?php echo esc_html( $this->attributes['description'] ); ?></p>
				<?php endif; ?>
				<div class="mintmrm-card mintmrm-pref-card">
					<?php
					if ( empty( $settings['enable'] ) ) {
						$this->render_message(
							__( 'Preferences are not available', 'mrm' ),
							__( 'Email preferences cannot be changed here at the moment.', 'mrm' )
						);
					} elseif ( empty( $contact ) ) {
						$this->render_message(
							__( 'Open this page from one of our emails', 'mrm' ),
							__( 'Your preferences are private, so this page needs the personal link from the "Manage preferences" link at the bottom of any email we sent you. The link may also have expired.', 'mrm' )
						);
					} else {
						$this->render_preference_center( $settings, $contact, $contact_id, $hash, ! empty( $get['mrm_saved'] ) );
					}
					?>
				</div>
			</div>
		</section>
		<?php
		return ob_get_clean();
	}

	/**
	 * The page's query string arguments, sanitized.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	protected function get_query_args() {
		$param = MrmCommon::get_sanitized_get_post();
		return isset( $param['get'] ) && is_array( $param['get'] ) ? $param['get'] : array();
	}

	/**
	 * Sample contact for the admin preview.
	 *
	 * @return array
	 * @since 1.33.0
	 */
	protected function get_sample_contact() {
		return array(
			'first_name' => __( 'Alex', 'mrm' ),
			'last_name'  => __( 'Morgan', 'mrm' ),
			'email'      => 'alex@example.com',
			'status'     => 'subscribed',
		);
	}

	/**
	 * Renders a centred message instead of the form.
	 *
	 * @param string $heading Heading.
	 * @param string $text    Explanation.
	 * @return void
	 * @since 1.33.0
	 */
	protected function render_message( $heading, $text ) {
		?>
		<div class="mintmrm-pref-message">
			<h3 class="mintmrm-pref-message-title"><?php echo esc_html( $heading ); ?></h3>
			<p class="mintmrm-pref-message-text"><?php echo esc_html( $text ); ?></p>
		</div>
		<?php
	}

	/**
	 * Renders the form for a contact (or the sample contact in a preview).
	 *
	 * @param array  $settings   Preference settings.
	 * @param array  $contact    Contact row.
	 * @param int    $contact_id Contact ID; 0 in a preview.
	 * @param string $hash       Contact link token; empty in a preview.
	 * @param bool   $saved      Whether the page was reloaded after saving.
	 * @return void
	 * @since 1.33.0
	 */
	protected function render_preference_center( $settings, $contact, $contact_id, $hash, $saved ) {
		$lists          = PreferenceCenter::get_manageable_lists( $settings );
		$custom_fields  = $this->get_custom_fields( $contact_id );
		$show_names     = PreferenceCenter::is_field_editable( $settings, 'first_name' ) || PreferenceCenter::is_field_editable( $settings, 'last_name' );
		$show_status    = PreferenceCenter::is_field_editable( $settings, 'status' );
		$has_anything   = $show_names || ! empty( $custom_fields ) || ! empty( $lists ) || $show_status;
		$first_name     = isset( $contact['first_name'] ) ? (string) $contact['first_name'] : '';
		$masked_email   = PreferenceCenter::mask_email( isset( $contact['email'] ) ? $contact['email'] : '' );
		$contact_lists  = $contact_id ? PreferenceCenter::get_contact_list_ids( $contact_id ) : array_slice( array_column( $lists, 'id' ), 0, 1 );
		$current_status = isset( $contact['status'] ) ? (string) $contact['status'] : '';

		if ( $this->is_preview ) {
			?>
			<div class="mintmrm-pref-notice" role="note">
				<strong><?php esc_html_e( 'Preview', 'mrm' ); ?></strong>
				<?php esc_html_e( 'This is what contacts see when they open the "Manage preferences" link in your emails, with their own details. Visitors without that link see a short explanation instead. This preview cannot be saved.', 'mrm' ); ?>
				<a href="<?php echo esc_url( admin_url( 'admin.php?page=mrm-admin#/settings/general' ) ); ?>"><?php esc_html_e( 'Change what contacts can edit', 'mrm' ); ?></a>
			</div>
			<?php
		}
		?>
		<div class="mintmrm-pref-greeting">
			<span class="mintmrm-pref-avatar" aria-hidden="true"><?php echo esc_html( $this->get_initial( $first_name, isset( $contact['email'] ) ? $contact['email'] : '' ) ); ?></span>
			<div class="mintmrm-pref-greeting-text">
				<p class="mintmrm-pref-greeting-name">
					<?php
					if ( '' !== $first_name ) {
						/* translators: %s: contact's first name */
						echo esc_html( sprintf( __( 'Hi %s,', 'mrm' ), $first_name ) );
					} else {
						esc_html_e( 'Hi there,', 'mrm' );
					}
					?>
				</p>
				<?php if ( '' !== $masked_email ) : ?>
					<p class="mintmrm-pref-greeting-email">
						<?php
						/* translators: %s: masked email address, e.g. j***@example.com */
						echo esc_html( sprintf( __( 'You are managing emails sent to %s', 'mrm' ), $masked_email ) );
						?>
					</p>
				<?php endif; ?>
			</div>
		</div>

		<div class="response mintmrm-pref-response<?php echo $saved ? ' mintmrm-success' : ''; ?>" role="status" aria-live="polite"><?php echo $saved ? esc_html__( 'Your preferences have been saved.', 'mrm' ) : ''; ?></div>

		<?php
		if ( ! $has_anything ) {
			echo '<p class="mintmrm-pref-empty">' . esc_html__( 'There is nothing to update here right now.', 'mrm' ) . '</p>';
			return;
		}
		?>
		<form method="post" id="mrm-preference-form" class="mintmrm-preference-form mintmrm-pref-form" data-preview="<?php echo $this->is_preview ? '1' : '0'; ?>" data-status="<?php echo esc_attr( $current_status ); ?>" novalidate>
			<input type="hidden" name="contact_hash" value="<?php echo esc_attr( $hash ); ?>">

			<?php if ( $show_names || ! empty( $custom_fields ) ) : ?>
				<fieldset class="mintmrm-pref-section">
					<legend class="mintmrm-pref-section-title"><?php esc_html_e( 'Your details', 'mrm' ); ?></legend>
					<div class="mintmrm-pref-fields">
						<?php
						if ( PreferenceCenter::is_field_editable( $settings, 'first_name' ) ) {
							$this->render_text_field( 'first_name', __( 'First name', 'mrm' ), $first_name, 'given-name' );
						}
						if ( PreferenceCenter::is_field_editable( $settings, 'last_name' ) ) {
							$this->render_text_field( 'last_name', __( 'Last name', 'mrm' ), isset( $contact['last_name'] ) ? (string) $contact['last_name'] : '', 'family-name' );
						}
						foreach ( $custom_fields as $field ) {
							$this->render_custom_field( $field );
						}
						?>
					</div>
				</fieldset>
			<?php endif; ?>

			<?php if ( ! empty( $lists ) ) : ?>
				<fieldset class="mintmrm-pref-section mintmrm-pref-lists">
					<legend class="mintmrm-pref-section-title"><?php esc_html_e( 'Email subscriptions', 'mrm' ); ?></legend>
					<p class="mintmrm-pref-section-hint"><?php esc_html_e( 'Choose the lists you want to hear from.', 'mrm' ); ?></p>
					<?php if ( count( $lists ) > 1 ) : ?>
						<div class="mintmrm-pref-list-tools">
							<?php if ( count( $lists ) > 6 ) : ?>
								<input type="search" class="mintmrm-pref-list-search" placeholder="<?php esc_attr_e( 'Search lists', 'mrm' ); ?>" aria-label="<?php esc_attr_e( 'Search lists', 'mrm' ); ?>">
							<?php endif; ?>
							<button type="button" class="mintmrm-pref-link-button" data-pref-select="all"><?php esc_html_e( 'Select all', 'mrm' ); ?></button>
							<button type="button" class="mintmrm-pref-link-button" data-pref-select="none"><?php esc_html_e( 'Clear all', 'mrm' ); ?></button>
						</div>
					<?php endif; ?>
					<div class="mintmrm-pref-list-items">
						<?php foreach ( $lists as $list ) : ?>
							<?php $input_id = 'mrm-pref-list-' . $list['id']; ?>
							<label class="mintmrm-pref-list-item" for="<?php echo esc_attr( $input_id ); ?>" data-title="<?php echo esc_attr( strtolower( $list['title'] ) ); ?>">
								<input type="checkbox" id="<?php echo esc_attr( $input_id ); ?>" name="mrm_list[]" value="<?php echo esc_attr( $list['id'] ); ?>" <?php checked( in_array( (int) $list['id'], $contact_lists, true ) ); ?>>
								<span class="mintmrm-pref-list-text">
									<span class="mintmrm-pref-list-title"><?php echo esc_html( $list['title'] ); ?></span>
									<?php if ( '' !== $list['description'] ) : ?>
										<span class="mintmrm-pref-list-description"><?php echo esc_html( $list['description'] ); ?></span>
									<?php endif; ?>
								</span>
							</label>
						<?php endforeach; ?>
						<p class="mintmrm-pref-list-none" hidden><?php esc_html_e( 'No lists match your search.', 'mrm' ); ?></p>
					</div>
				</fieldset>
			<?php endif; ?>

			<?php
			if ( $show_status ) {
				$this->render_status_section( $current_status );
			}
			?>

			<div class="mintmrm-pref-actions">
				<button type="submit" class="mrm-pref-submit-button mintmrm-card-button" <?php disabled( $this->is_preview ); ?>>
					<?php echo esc_html( $this->attributes['button_text'] ); ?>
					<span class="mintmrm-loader"></span>
				</button>
			</div>
		</form>
		<?php
	}

	/**
	 * First letter for the greeting avatar.
	 *
	 * @param string $first_name First name.
	 * @param string $email      Email address.
	 * @return string
	 * @since 1.33.0
	 */
	protected function get_initial( $first_name, $email ) {
		$source = '' !== trim( $first_name ) ? trim( $first_name ) : (string) $email;
		return '' !== $source ? mb_strtoupper( mb_substr( $source, 0, 1 ) ) : '?';
	}

	/**
	 * Renders the "Email status" section with the choices allowed from the
	 * contact's current status.
	 *
	 * @param string $current Current contact status.
	 * @return void
	 * @since 1.33.0
	 */
	protected function render_status_section( $current ) {
		$allowed = PreferenceCenter::get_allowed_statuses( $current );

		switch ( $current ) {
			case 'subscribed':
				$note   = '';
				$labels = array(
					'subscribed'   => __( 'Keep me subscribed', 'mrm' ),
					'unsubscribed' => __( 'Unsubscribe me from all emails', 'mrm' ),
				);
				break;
			case 'unsubscribed':
				$note   = in_array( 'subscribed', $allowed, true )
					? __( 'You are unsubscribed and do not get our emails.', 'mrm' )
					: __( 'You are unsubscribed and do not get our emails. To start getting them again, please contact us.', 'mrm' );
				$labels = array(
					'unsubscribed' => __( 'Stay unsubscribed', 'mrm' ),
					'subscribed'   => __( 'Resubscribe me', 'mrm' ),
				);
				break;
			case 'pending':
				$note   = __( 'Your subscription is waiting for confirmation. Check your inbox for our confirmation email.', 'mrm' );
				$labels = array(
					'pending'      => __( 'Keep my subscription request', 'mrm' ),
					'unsubscribed' => __( 'Cancel it and do not email me', 'mrm' ),
				);
				break;
			default:
				$note   = '';
				$labels = array(
					$current       => __( 'Keep my current settings', 'mrm' ),
					'unsubscribed' => __( 'Unsubscribe me from all emails', 'mrm' ),
				);
		}

		$options = array_intersect_key( $labels, array_flip( $allowed ) );
		?>
		<fieldset class="mintmrm-pref-section mintmrm-pref-status">
			<legend class="mintmrm-pref-section-title"><?php esc_html_e( 'Email status', 'mrm' ); ?></legend>
			<?php if ( '' !== $note ) : ?>
				<p class="mintmrm-pref-section-hint"><?php echo esc_html( $note ); ?></p>
			<?php endif; ?>
			<?php if ( count( $options ) > 1 ) : ?>
				<div class="mintmrm-pref-choices">
					<?php foreach ( $options as $value => $label ) : ?>
						<?php $input_id = 'mrm-pref-status-' . sanitize_html_class( $value ); ?>
						<label class="mintmrm-pref-choice<?php echo 'unsubscribed' === $value && 'unsubscribed' !== $current ? ' is-danger' : ''; ?>" for="<?php echo esc_attr( $input_id ); ?>">
							<input type="radio" id="<?php echo esc_attr( $input_id ); ?>" name="status" value="<?php echo esc_attr( $value ); ?>" <?php checked( $value, $current ); ?>>
							<span><?php echo esc_html( $label ); ?></span>
						</label>
					<?php endforeach; ?>
				</div>
				<?php if ( 'unsubscribed' !== $current ) : ?>
					<p class="mintmrm-pref-warning" data-pref-show-for="unsubscribed" hidden><?php esc_html_e( 'You will stop getting all emails from us, including the lists above.', 'mrm' ); ?></p>
				<?php endif; ?>
			<?php endif; ?>
		</fieldset>
		<?php
	}

	/**
	 * Renders a text input.
	 *
	 * @param string $name         Input name.
	 * @param string $label        Label.
	 * @param string $value        Current value.
	 * @param string $autocomplete Autocomplete token.
	 * @return void
	 * @since 1.33.0
	 */
	protected function render_text_field( $name, $label, $value, $autocomplete = 'off' ) {
		$input_id = 'mrm-pref-' . sanitize_html_class( $name );
		?>
		<div class="mintmrm-pref-field">
			<label class="mintmrm-pref-label" for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $label ); ?></label>
			<input class="mintmrm-pref-input" type="text" id="<?php echo esc_attr( $input_id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $value ); ?>" autocomplete="<?php echo esc_attr( $autocomplete ); ?>">
		</div>
		<?php
	}

	/**
	 * Custom fields with the contact's current values.
	 *
	 * @param int $contact_id Contact ID; 0 in a preview, which shows empty fields.
	 * @return array[] Each item: slug, type, label, value, options.
	 * @since 1.33.0
	 */
	protected function get_custom_fields( $contact_id ) {
		$fields = CustomFieldModel::get_all( 0, 200 );
		$fields = isset( $fields['data'] ) && is_array( $fields['data'] ) ? $fields['data'] : array();
		if ( empty( $fields ) ) {
			return array();
		}

		$values = array();
		if ( $contact_id ) {
			$meta   = ContactModel::get_meta( $contact_id );
			$values = isset( $meta['meta_fields'] ) && is_array( $meta['meta_fields'] ) ? $meta['meta_fields'] : array();
		}

		$result = array();
		foreach ( $fields as $field ) {
			$meta     = ! empty( $field['meta'] ) ? maybe_unserialize( $field['meta'] ) : array();
			$meta     = is_array( $meta ) ? $meta : array();
			$result[] = array(
				'slug'    => (string) $field['slug'],
				'type'    => (string) $field['type'],
				'label'   => isset( $meta['label'] ) ? (string) $meta['label'] : (string) $field['title'],
				'value'   => isset( $values[ $field['slug'] ] ) ? $values[ $field['slug'] ] : '',
				'options' => ! empty( $meta['options'] ) && is_array( $meta['options'] ) ? $meta['options'] : array(),
			);
		}

		return $result;
	}

	/**
	 * Renders one custom field's input, matching its stored type.
	 *
	 * @param array $field Field from get_custom_fields().
	 * @return void
	 * @since 1.24.5
	 * @since 1.33.0 Accessible labels; checkbox fields can be cleared.
	 */
	protected function render_custom_field( $field ) {
		$name     = $field['slug'];
		$input_id = 'mrm-pref-field-' . sanitize_html_class( $name );
		$value    = $field['value'];
		$scalar   = is_scalar( $value ) ? (string) $value : '';

		switch ( $field['type'] ) {
			case 'radioField':
			case 'checkboxField':
				$is_checkbox = 'checkboxField' === $field['type'];
				$selected    = $is_checkbox ? ( is_array( $value ) ? array_map( 'strval', $value ) : array() ) : array( $scalar );
				?>
				<fieldset class="mintmrm-pref-field mintmrm-pref-field-wide">
					<legend class="mintmrm-pref-label"><?php echo esc_html( $field['label'] ); ?></legend>
					<?php if ( $is_checkbox ) : ?>
						<input type="hidden" name="<?php echo esc_attr( $name ); ?>[]" value="">
					<?php endif; ?>
					<div class="mintmrm-pref-choices">
						<?php foreach ( $field['options'] as $index => $option ) : ?>
							<?php $option_id = $input_id . '-' . $index; ?>
							<label class="mintmrm-pref-choice" for="<?php echo esc_attr( $option_id ); ?>">
								<input
									type="<?php echo $is_checkbox ? 'checkbox' : 'radio'; ?>"
									id="<?php echo esc_attr( $option_id ); ?>"
									name="<?php echo esc_attr( $name . ( $is_checkbox ? '[]' : '' ) ); ?>"
									value="<?php echo esc_attr( $option ); ?>"
									<?php checked( in_array( (string) $option, $selected, true ) ); ?>
								>
								<span><?php echo esc_html( $option ); ?></span>
							</label>
						<?php endforeach; ?>
					</div>
				</fieldset>
				<?php
				return;

			case 'selectField':
				?>
				<div class="mintmrm-pref-field">
					<label class="mintmrm-pref-label" for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
					<select class="mintmrm-pref-input" id="<?php echo esc_attr( $input_id ); ?>" name="<?php echo esc_attr( $name ); ?>">
						<option value=""><?php esc_html_e( 'Select an option', 'mrm' ); ?></option>
						<?php foreach ( $field['options'] as $option ) : ?>
							<option value="<?php echo esc_attr( $option ); ?>" <?php selected( (string) $option, $scalar ); ?>><?php echo esc_html( $option ); ?></option>
						<?php endforeach; ?>
					</select>
				</div>
				<?php
				return;

			case 'textArea':
				?>
				<div class="mintmrm-pref-field mintmrm-pref-field-wide">
					<label class="mintmrm-pref-label" for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
					<textarea class="mintmrm-pref-input" id="<?php echo esc_attr( $input_id ); ?>" name="<?php echo esc_attr( $name ); ?>" rows="3"><?php echo esc_textarea( $scalar ); ?></textarea>
				</div>
				<?php
				return;

			default:
				$types = array(
					'date'   => 'date',
					'number' => 'number',
				);
				$type  = isset( $types[ $field['type'] ] ) ? $types[ $field['type'] ] : 'text';
				?>
				<div class="mintmrm-pref-field">
					<label class="mintmrm-pref-label" for="<?php echo esc_attr( $input_id ); ?>"><?php echo esc_html( $field['label'] ); ?></label>
					<input class="mintmrm-pref-input" type="<?php echo esc_attr( $type ); ?>" id="<?php echo esc_attr( $input_id ); ?>" name="<?php echo esc_attr( $name ); ?>" value="<?php echo esc_attr( $scalar ); ?>">
				</div>
				<?php
		}
	}
}
