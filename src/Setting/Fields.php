<?php declare( strict_types=1 );

namespace DeepWebSolutions\Framework\WooCommerce\Setting;

use DeepWebSolutions\Framework\Core\Storage\StoredData;
use DeepWebSolutions\Framework\Settings\Forms;
use DeepWebSolutions\Framework\Shared\Exception\InvalidArgumentException;

\defined( 'ABSPATH' ) || exit;

/**
 * Claims, sanitizes, renders and reports the fields of one WooCommerce settings helper's sections.
 *
 * @since   2.0.0
 * @version 2.0.0
 *
 * @internal
 *
 * @phpstan-import-type Field from Forms
 */
final class Fields {
	// region FIELDS AND CONSTANTS

	/**
	 * The fields the helper owns, by id.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @var     array<string, Field>
	 */
	protected array $owned = array();

	// endregion

	// region MAGIC METHODS

	/**
	 * Constructor.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   list<string> $section_ids The ids of the helper's sections.
	 */
	public function __construct(
		protected array $section_ids
	) {}

	// endregion

	// region METHODS

	/**
	 * Registers the hooks that claim the fields of the helper's sections on the tab and sanitize them.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $tab_id The id of the tab that holds the sections.
	 *
	 * @return  void
	 */
	public function register_hooks( string $tab_id ): void {
		add_filter( "woocommerce_get_settings_$tab_id", array( $this, 'claim' ), \PHP_INT_MAX, 2 );
		add_filter( 'woocommerce_admin_settings_sanitize_option', array( $this, 'sanitize_option' ), 10, 3 );
	}

	/**
	 * Throws unless WooCommerce keeps the tab or section id as it is, because it passes the ids through sanitize_title() and the fields are claimed by the ids it passes.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   string $id The tab or section id.
	 *
	 * @throws  InvalidArgumentException Thrown when sanitize_title() changes the id.
	 *
	 * @return  void
	 */
	public static function check_id( string $id ): void {
		if ( sanitize_title( $id ) !== $id ) {
			throw new InvalidArgumentException( "Id '$id' is not one that WooCommerce's sanitize_title() keeps as it is." ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Developer-facing, never rendered.
		}
	}

	// endregion

	// region HOOKS

	/**
	 * Takes ownership of the fields of one of the helper's sections, as WooCommerce's settings filter leaves them, gives each one WooCommerce draws the attributes Forms renders its type with unless it sets them, and hooks the row printer to each type among them that WooCommerce does not draw and Forms does.
	 *
	 * WooCommerce prints only a field's own attributes, so a number field without a step would take the browser's step of 1 while its save accepts any.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   array<mixed> $settings   The section's settings.
	 * @param   string       $section_id The section's id.
	 *
	 * @return  array<mixed>
	 */
	public function claim( array $settings, string $section_id ): array {
		if ( ! \in_array( $section_id, $this->section_ids, true ) ) {
			return $settings;
		}

		foreach ( $settings as $index => $setting ) {
			if ( ! self::is_field( $setting ) ) {
				continue;
			}

			if ( self::is_drawn_by_forms( $setting ) ) {
				add_action( "woocommerce_admin_field_{$setting['type']}", array( $this, 'render_row' ) );
			} elseif ( isset( Forms::DEFAULT_CUSTOM_ATTRIBUTES[ $setting['type'] ] ) ) {
				$setting['custom_attributes'] = ( $setting['custom_attributes'] ?? array() ) + Forms::DEFAULT_CUSTOM_ATTRIBUTES[ $setting['type'] ];
				$settings[ $index ]           = $setting;
			}

			$this->owned[ $setting['id'] ?? '' ] = $setting; // is_field() has checked the id, which the Field shape leaves optional.
		}

		return $settings;
	}

	/**
	 * Returns the value to store for an owned field's submission, or null, under which WooCommerce keeps the stored value, and any other option's value unchanged.
	 *
	 * A disabled field is never saved, and a field the form did not post keeps its value, but for a checkbox or multiselect, which WooCommerce's form posts nothing for when cleared, so it is stored cleared. A number field without validate goes through Forms' number sanitizer, which holds it to its min, max and step, and any other field WooCommerce draws without validate stores WooCommerce's value.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed $value  WooCommerce's value for the option.
	 * @param   mixed $option The option's setting.
	 * @param   mixed $raw    The unslashed submission, which over REST is WooCommerce's normalized value and is null when the form posted nothing for the field.
	 *
	 * @throws  InvalidArgumentException Thrown when the value validate returns holds anything but scalars, null and arrays, before it is stored.
	 *
	 * @return  mixed
	 */
	public function sanitize_option( mixed $value, mixed $option, mixed $raw ): mixed {
		$field = $this->get_owned( $option );
		if ( \is_null( $field ) ) {
			return $value;
		}

		// WooCommerce prints no hidden input before its own checkboxes and multi-value selects, so a cleared one posts nothing, while any other field that posts nothing was not rendered.
		$raw ??= match ( $field['type'] ) {
			'checkbox'                              => 'no',
			'multiselect', 'multi_select_countries' => array(),
			default                                 => null,
		};
		if ( ! isset( $field['validate'] ) && ! self::is_drawn_by_forms( $field ) && 'number' !== $field['type'] ) {
			$field['validate'] = static fn (): mixed => StoredData::is_storable_data( $value ) ? $value : null;
		}

		$id     = $field['id'] ?? '';
		$result = Forms::sanitize_fields( array( $field ), \is_null( $raw ) ? array() : array( $id => $raw ) );
		StoredData::check_values( $result['values'] );
		if ( isset( $result['errors'][ $id ] ) ) {
			// The message is plain text, because WooCommerce escapes its settings errors when it prints them.
			\WC_Admin_Settings::add_error( Forms::get_rejection_message( Forms::get_title( $field ), $result['errors'][ $id ] ) );
		}

		return $result['values'][ $id ] ?? null;
	}

	/**
	 * Prints an owned field in WooCommerce's settings row, with its control from Forms::render_control().
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   array<mixed> $resolved The field as WooCommerce prepared it for its row, with its stored value, field name and row class.
	 *
	 * @return  void
	 */
	public function render_row( array $resolved ): void {
		$field = $this->get_owned( $resolved );
		if ( \is_null( $field ) ) {
			return;
		}

		$id             = $field['id'] ?? '';
		$field['title'] = Forms::get_title( $field );
		$name           = \is_string( $resolved['field_name'] ?? null ) && '' !== $resolved['field_name'] ? $resolved['field_name'] : $id;
		$row_class      = \is_string( $resolved['row_class'] ?? null ) ? $resolved['row_class'] : '';

		echo '<tr class="' . esc_attr( $row_class ) . '"><th scope="row" class="titledesc">';
		// A group's legend names it, so its row heading is plain text.
		echo Forms::is_group( $field ) ? esc_html( $field['title'] ) : '<label for="' . Forms::escape_attribute( $id ) . '">' . esc_html( $field['title'] ) . '</label>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Forms::escape_attribute() escapes the id as the control's id is.
		echo '</th><td class="forminp forminp-' . esc_attr( sanitize_title( $field['type'] ) ) . '">';
		echo Forms::render_control( $field, $resolved['value'] ?? '', $name, $id ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- render_control() escapes the control.
		echo '</td></tr>';
	}

	// endregion

	// region HELPERS

	/**
	 * Returns the owned field a WooCommerce setting names by its id, or null.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   mixed $setting The setting.
	 *
	 * @return  Field|null
	 */
	protected function get_owned( mixed $setting ): ?array {
		return \is_array( $setting ) && \is_string( $setting['id'] ?? null ) ? ( $this->owned[ $setting['id'] ] ?? null ) : null;
	}

	/**
	 * Returns whether a setting is a field a helper can own, which takes a string id and a string type.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @phpstan-assert-if-true Field $setting
	 *
	 * @param   mixed $setting The setting.
	 *
	 * @return  bool
	 */
	protected static function is_field( mixed $setting ): bool {
		return \is_array( $setting ) && \is_string( $setting['id'] ?? null ) && \is_string( $setting['type'] ?? null );
	}

	/**
	 * Returns whether the field asks Forms to draw it, as a field with a render callable or a checkboxes group does, which WooCommerce honors only for a type it does not draw itself.
	 *
	 * @since   2.0.0
	 * @version 2.0.0
	 *
	 * @param   Field $field The field.
	 *
	 * @return  bool
	 */
	protected static function is_drawn_by_forms( array $field ): bool {
		return isset( $field['render'] ) || 'checkboxes' === $field['type'];
	}

	// endregion
}
