<?php
/**
 * Forminator trigger.
 *
 * @package WPIntegrations\BrevoConnector
 */

namespace WPIntegrations\BrevoConnector\Integrations\Triggers\Forminator;

use WPIntegrations\BrevoConnector\Integrations\FlowRunner;
use WPIntegrations\BrevoConnector\Integrations\Trigger;

defined( 'ABSPATH' ) || exit;

final class ForminatorTrigger extends Trigger {

	/** @var ForminatorFormScanner */
	private $scanner;

	public function __construct( FlowRunner $runner, ForminatorFormScanner $scanner ) {
		parent::__construct( $runner );
		$this->scanner = $scanner;
	}

	public function key(): string {
		return 'forminator';
	}

	public function label(): string {
		return __( 'Forminator', 'wpintegrations-connector-for-brevo' );
	}

	public function available(): bool {
		return defined( 'FORMINATOR_VERSION' );
	}

	public function sources( bool $refresh = false ): array {
		return $this->scanner->forms( $refresh );
	}

	public function register(): void {
		// Fires once a submission passed validation, with the entry's status
		// (spam, draft, pending payment) already decided.
		add_action( 'forminator_custom_form_submit_before_set_fields', array( $this, 'on_submit' ), 20, 3 );

		// Forms are posts of their own type; rediscover them after a change.
		add_action( 'save_post_' . ForminatorFormScanner::POST_TYPE, array( ForminatorFormScanner::class, 'forget' ) );
		add_action( 'deleted_post', array( ForminatorFormScanner::class, 'forget_post' ) );
		add_action( 'trashed_post', array( ForminatorFormScanner::class, 'forget_post' ) );
	}

	/**
	 * @param object $entry      Forminator_Form_Entry_Model.
	 * @param int    $form_id    Form id.
	 * @param array  $field_data Submitted fields: each {name, value, field_type}.
	 */
	public function on_submit( $entry, $form_id, $field_data ): void {
		$form_id = (int) $form_id;
		if ( ! $form_id || ! is_array( $field_data ) || ! is_object( $entry ) ) {
			return;
		}
		// Only finished submissions: not spam, drafts, abandoned forms, payments
		// still pending, or previews (which never get a status).
		if ( 'active' !== ( $entry->status ?? '' ) || ! empty( $entry->is_spam ) ) {
			return;
		}

		$fields = array();
		foreach ( $field_data as $item ) {
			if ( ! is_array( $item ) || ! isset( $item['name'] ) ) {
				continue;
			}
			$name = sanitize_text_field( (string) $item['name'] );
			$type = (string) ( $item['field_type'] ?? '' );
			// Forminator's own bookkeeping (IP, user id) and skipped types.
			if ( '' === $name || 0 === strpos( $name, '_' ) || in_array( $type, ForminatorFormScanner::SKIPPED_TYPES, true ) ) {
				continue;
			}

			$value = $item['value'] ?? '';
			if ( is_array( $value ) && in_array( $type, array( 'date', 'time' ), true ) ) {
				$fields[ $name ] = $this->clean( $this->moment( $type, $value ) );
				continue;
			}

			// Name and address parts arrive as a map; each is its own source.
			if ( is_array( $value ) && $value && array_keys( $value ) !== range( 0, count( $value ) - 1 ) ) {
				foreach ( $value as $part => $part_value ) {
					if ( is_scalar( $part_value ) && '' !== (string) $part_value ) {
						$fields[ $name . '.' . sanitize_text_field( (string) $part ) ] = $this->clean( $part_value );
					}
				}
				continue;
			}

			$fields[ $name ] = $this->clean( $value );
		}

		if ( ! $fields ) {
			return;
		}

		$source = (string) $form_id;
		$this->remember_shape( $source, array_keys( $fields ), $this->form_name( $form_id ) );
		// Forminator posts over admin-ajax, so the referer is the form's page.
		$this->dispatch( $source, $fields, $this->request_meta() );
	}

	/**
	 * A date or time typed into separate boxes, as one value: "2026-12-31"
	 * or "9:05 AM".
	 *
	 * @param string $type  'date' or 'time'.
	 * @param array  $value The parts.
	 */
	private function moment( string $type, array $value ): string {
		if ( 'date' === $type ) {
			$year  = (int) ( $value['year'] ?? 0 );
			$month = (int) ( $value['month'] ?? 0 );
			$day   = (int) ( $value['day'] ?? 0 );
			return $year && $month && $day ? sprintf( '%04d-%02d-%02d', $year, $month, $day ) : '';
		}

		if ( ! isset( $value['hours'] ) || '' === (string) $value['hours'] ) {
			return '';
		}
		$time = sprintf( '%d:%02d', (int) $value['hours'], (int) ( $value['minutes'] ?? 0 ) );
		$ampm = strtoupper( (string) ( $value['ampm'] ?? '' ) );
		return in_array( $ampm, array( 'AM', 'PM' ), true ) ? $time . ' ' . $ampm : $time;
	}

	private function form_name( int $form_id ): string {
		if ( ! class_exists( '\Forminator_API' ) ) {
			return '';
		}
		$model = \Forminator_API::get_form( $form_id );
		return is_object( $model ) && ! is_wp_error( $model ) ? (string) ( $model->settings['formName'] ?? $model->name ?? '' ) : '';
	}
}
