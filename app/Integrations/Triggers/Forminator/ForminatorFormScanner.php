<?php
/**
 * Lists Forminator forms and the fields each declares, so the admin UI can
 * offer forms and fields before any submission arrives.
 *
 * @package WPIntegrations\BrevoConnector
 */

namespace WPIntegrations\BrevoConnector\Integrations\Triggers\Forminator;

defined( 'ABSPATH' ) || exit;

final class ForminatorFormScanner {

	const CACHE_KEY = 'wpi_brevo_forminator_forms';
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/** Forms post type, used to notice edits. */
	const POST_TYPE = 'forminator_forms';

	/**
	 * Field types that carry layout, uploads, secrets, spam checks or
	 * payments rather than something worth sending to a contact.
	 */
	const SKIPPED_TYPES = array(
		'html',
		'section',
		'page-break',
		'group',
		'captcha',
		'password',
		'upload',
		'signature',
		'stripe',
		'stripe-ocs',
		'paypal',
		'calculation',
		'postdata',
	);

	/**
	 * Parts a compound field submits, keyed by the field setting that
	 * switches each one on. The mapping source id is "<field id>.<part>".
	 */
	const PARTS = array(
		'name'    => array(
			'prefix' => array( 'prefix', 'Prefix' ),
			'fname'  => array( 'first-name', 'First name' ),
			'mname'  => array( 'middle-name', 'Middle name' ),
			'lname'  => array( 'last-name', 'Last name' ),
		),
		'address' => array(
			'street_address'  => array( 'street_address', 'Street address' ),
			'address_line'    => array( 'address_line', 'Address line 2' ),
			'address_city'    => array( 'city', 'City' ),
			'address_state'   => array( 'state', 'State' ),
			'address_zip'     => array( 'zip', 'Postal code' ),
			'address_country' => array( 'country', 'Country' ),
		),
	);

	/**
	 * All Forminator forms on the site.
	 *
	 * @param bool $refresh Bypass the cache and rescan.
	 * @return array[] Each: id, name, fields[] of {id, label, type, required}.
	 */
	public function forms( bool $refresh = false ): array {
		if ( ! $refresh ) {
			$cached = get_transient( self::CACHE_KEY );
			if ( is_array( $cached ) ) {
				return $cached;
			}
		}

		$forms = $this->scan();
		set_transient( self::CACHE_KEY, $forms, self::CACHE_TTL );

		return $forms;
	}

	/**
	 * Drop the cached scan when a form changes.
	 */
	public static function forget(): void {
		delete_transient( self::CACHE_KEY );
	}

	/**
	 * Drop the cache when a saved post is a Forminator form.
	 *
	 * @param int $post_id Post id.
	 */
	public static function forget_post( $post_id ): void {
		if ( self::POST_TYPE === get_post_type( (int) $post_id ) ) {
			self::forget();
		}
	}

	private function scan(): array {
		if ( ! class_exists( '\Forminator_API' ) ) {
			return array();
		}

		$models = \Forminator_API::get_forms( null, 1, 500 );
		if ( ! is_array( $models ) ) {
			return array();
		}

		$forms = array();
		foreach ( $models as $model ) {
			if ( ! is_object( $model ) || empty( $model->id ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) ( $model->settings['formName'] ?? $model->name ?? '' ) );

			$forms[] = array(
				'id'     => (string) (int) $model->id,
				'name'   => '' !== $name ? $name : __( 'Untitled form', 'wpintegrations-connector-for-brevo' ),
				'fields' => $this->fields( (array) ( method_exists( $model, 'get_fields' ) ? $model->get_fields() : array() ) ),
			);
		}

		return $forms;
	}

	/**
	 * Normalize a form's fields. The element id ("email-1") is the key the
	 * submission uses.
	 *
	 * @param array $declared Forminator_Form_Field_Model objects.
	 */
	private function fields( array $declared ): array {
		$fields = array();

		foreach ( $declared as $field ) {
			if ( ! is_object( $field ) || ! method_exists( $field, 'to_formatted_array' ) ) {
				continue;
			}
			$settings = (array) $field->to_formatted_array();
			$type     = (string) ( $settings['type'] ?? '' );
			$id       = (string) ( $settings['element_id'] ?? '' );
			if ( '' === $id || in_array( $type, self::SKIPPED_TYPES, true ) ) {
				continue;
			}

			$label = sanitize_text_field( (string) ( $settings['field_label'] ?? '' ) );
			$label = '' !== $label ? $label : $id;

			$parts = $this->parts( $type, $settings );
			if ( ! $parts ) {
				$fields[] = array(
					'id'       => sanitize_text_field( $id ),
					'label'    => $label,
					'type'     => sanitize_text_field( $type ),
					'required' => self::flag( $settings['required'] ?? false ),
				);
				continue;
			}

			foreach ( $parts as $part => $part_label ) {
				$fields[] = array(
					'id'       => sanitize_text_field( $id . '.' . $part ),
					'label'    => $label . ' — ' . $part_label,
					'type'     => 'text',
					'required' => false,
				);
			}
		}

		return $fields;
	}

	/**
	 * The parts a compound field submits, given its settings. A name field
	 * without "multiple" is a single input.
	 *
	 * @return array<string, string> part key => label.
	 */
	private function parts( string $type, array $settings ): array {
		if ( ! isset( self::PARTS[ $type ] ) ) {
			return array();
		}
		if ( 'name' === $type && ! self::flag( $settings['multiple_name'] ?? false ) ) {
			return array();
		}

		$parts = array();
		foreach ( self::PARTS[ $type ] as $setting => $part ) {
			if ( self::flag( $settings[ $setting ] ?? false ) ) {
				$parts[ $part[0] ] = $part[1];
			}
		}
		return $parts;
	}

	/**
	 * Forminator stores switches as true, "true" or "1".
	 *
	 * @param mixed $value Setting value.
	 */
	private static function flag( $value ): bool {
		return true === $value || in_array( (string) $value, array( 'true', '1' ), true );
	}
}
