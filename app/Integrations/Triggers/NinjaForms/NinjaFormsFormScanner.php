<?php
/**
 * Lists Ninja Forms forms and the fields each declares, so the admin UI can
 * offer forms and fields before any submission arrives.
 *
 * @package WPIntegrations\BrevoConnector
 */

namespace WPIntegrations\BrevoConnector\Integrations\Triggers\NinjaForms;

defined( 'ABSPATH' ) || exit;

final class NinjaFormsFormScanner {

	const CACHE_KEY = 'wpi_brevo_ninjaforms_forms';
	const CACHE_TTL = 12 * HOUR_IN_SECONDS;

	/**
	 * Field types that carry layout, uploads, secrets, spam checks or
	 * payments rather than something worth sending to a contact.
	 */
	const SKIPPED_TYPES = array(
		'submit',
		'button',
		'save',
		'html',
		'hr',
		'note',
		'unknown',
		'repeater',
		'recaptcha',
		'recaptcha_v3',
		'hcaptcha',
		'turnstile',
		'spam',
		'timedsubmit',
		'password',
		'passwordconfirm',
		'confirm',
		'file_upload',
		'signature',
		'creditcard',
		'creditcardcvc',
		'creditcardexpiration',
		'creditcardfullname',
		'creditcardnumber',
		'creditcardzip',
		'product',
		'quantity',
		'shipping',
		'total',
		'listmodifier',
	);

	/**
	 * All Ninja Forms forms on the site.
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

	private function scan(): array {
		if ( ! function_exists( 'Ninja_Forms' ) ) {
			return array();
		}

		$forms = array();
		foreach ( (array) Ninja_Forms()->form()->get_forms() as $form ) {
			if ( ! is_object( $form ) || ! method_exists( $form, 'get_id' ) ) {
				continue;
			}
			$id   = (int) $form->get_id();
			$name = sanitize_text_field( (string) $form->get_setting( 'title' ) );

			$forms[] = array(
				'id'     => (string) $id,
				'name'   => '' !== $name ? $name : __( 'Untitled form', 'wpintegrations-connector-for-brevo' ),
				'fields' => $this->fields( (array) Ninja_Forms()->form( $id )->get_fields() ),
			);
		}

		return $forms;
	}

	/**
	 * Normalize a form's fields. The numeric field id is the key the
	 * submission uses; it stays the same when the field's key is edited.
	 *
	 * @param array $declared Field models.
	 */
	private function fields( array $declared ): array {
		$fields = array();

		foreach ( $declared as $field ) {
			if ( ! is_object( $field ) || ! method_exists( $field, 'get_setting' ) ) {
				continue;
			}
			$type = (string) $field->get_setting( 'type' );
			if ( in_array( $type, self::SKIPPED_TYPES, true ) ) {
				continue;
			}

			$id    = (string) (int) $field->get_id();
			$label = sanitize_text_field( (string) $field->get_setting( 'label' ) );
			$label = '' !== $label ? $label : sprintf( /* translators: %s: field id. */ __( 'Field %s', 'wpintegrations-connector-for-brevo' ), $id );

			$fields[] = array(
				'id'       => $id,
				'label'    => $label,
				'type'     => sanitize_text_field( $type ),
				'required' => ! empty( $field->get_setting( 'required' ) ),
			);
		}

		return $fields;
	}
}
