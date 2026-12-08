<?php
/**
 * Formidable Forms trigger.
 *
 * @package WPIntegrations\BrevoConnector
 */

namespace WPIntegrations\BrevoConnector\Integrations\Triggers\Formidable;

use WPIntegrations\BrevoConnector\Integrations\FlowRunner;
use WPIntegrations\BrevoConnector\Integrations\Trigger;

defined( 'ABSPATH' ) || exit;

final class FormidableTrigger extends Trigger {

	/** @var FormidableFormScanner */
	private $scanner;

	public function __construct( FlowRunner $runner, FormidableFormScanner $scanner ) {
		parent::__construct( $runner );
		$this->scanner = $scanner;
	}

	public function key(): string {
		return 'formidable';
	}

	public function label(): string {
		return __( 'Formidable Forms', 'wpintegrations-connector-for-brevo' );
	}

	public function available(): bool {
		return class_exists( '\FrmEntry' ) && class_exists( '\FrmField' );
	}

	public function sources( bool $refresh = false ): array {
		return $this->scanner->forms( $refresh );
	}

	public function register(): void {
		// Fires once the entry and its values are saved.
		add_action( 'frm_after_create_entry', array( $this, 'on_submit' ), 30, 3 );

		// Forms changed, so rediscover them on the next request.
		add_action( 'frm_update_form', array( FormidableFormScanner::class, 'forget' ) );
		add_action( 'frm_after_duplicate_form', array( FormidableFormScanner::class, 'forget' ) );
		add_action( 'frm_destroy_form', array( FormidableFormScanner::class, 'forget' ) );
		add_action( 'frm_after_field_created', array( FormidableFormScanner::class, 'forget' ) );
	}

	/**
	 * @param int   $entry_id Entry id.
	 * @param int   $form_id  Form id.
	 * @param array $args     Includes is_child for repeater rows.
	 */
	public function on_submit( $entry_id, $form_id, $args = array() ): void {
		// A repeater row is saved as an entry of its own; the parent entry
		// carries the submission.
		if ( ! empty( $args['is_child'] ) ) {
			return;
		}

		$entry = \FrmEntry::getOne( (int) $entry_id, true );
		if ( ! is_object( $entry ) || (int) $entry->form_id !== (int) $form_id ) {
			return;
		}
		// Drafts (1), in-progress saves and spam (4) are not submissions.
		if ( ! empty( $entry->is_draft ) ) {
			return;
		}

		$metas  = (array) ( $entry->metas ?? array() );
		$fields = array();
		foreach ( FormidableFormScanner::declared( (int) $form_id ) as $field ) {
			$id    = (string) (int) $field->id;
			$value = $metas[ (int) $field->id ] ?? null;
			if ( null === $value || '' === $value ) {
				continue;
			}
			$value = maybe_unserialize( $value );

			// Name and address parts map one by one.
			$parts = FormidableFormScanner::parts( $field );
			if ( $parts ) {
				foreach ( array_keys( $parts ) as $part ) {
					if ( is_array( $value ) && isset( $value[ $part ] ) && '' !== (string) $value[ $part ] ) {
						$fields[ $id . '.' . $part ] = $this->clean( $value[ $part ] );
					}
				}
				continue;
			}

			$fields[ $id ] = $this->clean( $value );
		}

		if ( ! $fields ) {
			return;
		}

		$source = (string) (int) $form_id;
		$form   = class_exists( '\FrmForm' ) ? \FrmForm::getOne( (int) $form_id ) : null;
		$this->remember_shape( $source, array_keys( $fields ), is_object( $form ) ? (string) $form->name : '' );
		$this->dispatch( $source, $fields, $this->request_meta( $this->page_url( $entry ), (int) ( $entry->user_id ?? 0 ) ) );
	}

	/**
	 * The page the form was on. Formidable records it with the entry; a form
	 * that posts back to its own page sends no usable referer.
	 *
	 * @param object $entry The entry.
	 */
	private function page_url( $entry ): string {
		$description = $entry->description ?? array();
		if ( is_string( $description ) ) {
			$description = json_decode( $description, true );
		}
		return is_array( $description ) ? (string) ( $description['referrer'] ?? '' ) : '';
	}
}
