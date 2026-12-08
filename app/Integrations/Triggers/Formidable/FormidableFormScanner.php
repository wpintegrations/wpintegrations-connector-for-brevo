<?php
/**
 * Lists Formidable Forms forms and the fields each declares, so the admin UI
 * can offer forms and fields before any submission arrives.
 *
 * @package WPIntegrations\BrevoConnector
 */

namespace WPIntegrations\BrevoConnector\Integrations\Triggers\Formidable;

defined( 'ABSPATH' ) || exit;

final class FormidableFormScanner {

	const CACHE_KEY = 'wpi_brevo_formidable_forms';
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Field types that carry layout, uploads, secrets, spam checks or
	 * payments rather than something worth sending to a contact.
	 */
	const SKIPPED_TYPES = array(
		'html',
		'divider',
		'end_divider',
		'break',
		'form',
		'summary',
		'submit',
		'captcha',
		'password',
		'file',
		'signature',
		'credit_card',
		'gateway',
		'product',
		'quantity',
		'total',
	);

	/**
	 * Parts a compound field submits. The mapping source id is
	 * "<field id>.<part>".
	 */
	const PARTS = array(
		'name'    => array(
			'first'  => 'First name',
			'middle' => 'Middle name',
			'last'   => 'Last name',
		),
		'address' => array(
			'line1'   => 'Address line 1',
			'line2'   => 'Address line 2',
			'city'    => 'City',
			'state'   => 'State',
			'zip'     => 'Postal code',
			'country' => 'Country',
		),
	);

	/**
	 * All Formidable forms on the site.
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
	 * A form's fields that carry something worth sending.
	 *
	 * @param int $form_id Form id.
	 * @return object[] Field rows.
	 */
	public static function declared( int $form_id ): array {
		if ( ! class_exists( '\FrmField' ) ) {
			return array();
		}
		return array_values(
			array_filter(
				(array) \FrmField::get_all_for_form( $form_id ),
				static fn( $field ) => is_object( $field ) && ! in_array( (string) $field->type, self::SKIPPED_TYPES, true )
			)
		);
	}

	/**
	 * The parts a name or address field submits.
	 *
	 * @param object $field Field row.
	 * @return array<string, string> part => label.
	 */
	public static function parts( $field ): array {
		$type = (string) $field->type;
		if ( ! isset( self::PARTS[ $type ] ) ) {
			return array();
		}
		if ( 'name' === $type ) {
			// The layout names the parts shown, e.g. "first_middle_last".
			$layout = (string) ( $field->field_options['name_layout'] ?? '' );
			$shown  = explode( '_', '' !== $layout ? $layout : 'first_last' );
			return array_intersect_key( self::PARTS['name'], array_flip( $shown ) );
		}
		return self::PARTS[ $type ];
	}

	private function scan(): array {
		// Published, top-level forms: no templates, drafts or repeater children.
		if ( ! class_exists( '\FrmForm' ) ) {
			return array();
		}

		$forms = array();
		foreach ( (array) \FrmForm::get_published_forms() as $form ) {
			if ( ! is_object( $form ) || empty( $form->id ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) $form->name );

			$forms[] = array(
				'id'     => (string) (int) $form->id,
				'name'   => '' !== $name ? $name : __( 'Untitled form', 'wpintegrations-connector-for-brevo' ),
				'fields' => $this->fields( (int) $form->id ),
			);
		}

		return $forms;
	}

	/**
	 * Normalize a form's fields. The numeric field id is the key the entry
	 * stores values under.
	 */
	private function fields( int $form_id ): array {
		$fields = array();

		foreach ( self::declared( $form_id ) as $field ) {
			$id    = (string) (int) $field->id;
			$label = sanitize_text_field( (string) $field->name );
			$label = '' !== $label ? $label : sprintf( /* translators: %s: field id. */ __( 'Field %s', 'wpintegrations-connector-for-brevo' ), $id );

			$parts = self::parts( $field );
			if ( ! $parts ) {
				$fields[] = array(
					'id'       => $id,
					'label'    => $label,
					'type'     => sanitize_text_field( (string) $field->type ),
					'required' => ! empty( $field->required ),
				);
				continue;
			}

			foreach ( $parts as $part => $part_label ) {
				$fields[] = array(
					'id'       => $id . '.' . $part,
					'label'    => $label . ' — ' . $part_label,
					'type'     => 'text',
					'required' => false,
				);
			}
		}

		return $fields;
	}
}
