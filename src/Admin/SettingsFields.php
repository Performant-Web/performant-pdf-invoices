<?php
/**
 * The settings screen's fields: what each one is and its markup.
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Admin;

use Performant\PdfInvoices\Settings;

/**
 * Field definitions and renderers for SettingsScreen. Every input is named `perfpdf_settings[<key>]` and has
 * the id `perfpdf-<key>`; a group of checkboxes or radios is a fieldset whose legend repeats the row's label.
 *
 * @phpstan-type Field array{section: string, label: string, type: string, group: bool, help?: string, min?: int, max?: int}
 */
final class SettingsFields {

	/**
	 * Every field, in screen order.
	 *
	 * @return array<string, Field>
	 */
	public function all(): array {
		$placeholders = __( 'You can use {year}, {month} and {day}.', 'performant-pdf-invoices' );
		return array(
			'shop_name'                 => $this->field( 'shop', __( 'Shop name', 'performant-pdf-invoices' ), 'text' ),
			'address'                   => $this->field( 'shop', __( 'Address', 'performant-pdf-invoices' ), 'textarea' ),
			'tax_id'                    => $this->field( 'shop', __( 'Tax ID', 'performant-pdf-invoices' ), 'text' ),
			'logo'                      => $this->field( 'shop', __( 'Logo', 'performant-pdf-invoices' ), 'logo', true ),
			'accent'                    => $this->field( 'shop', __( 'Accent colour', 'performant-pdf-invoices' ), 'colour' ),
			'footer'                    => $this->field( 'shop', __( 'Footer text', 'performant-pdf-invoices' ), 'textarea' ),
			'invoice_statuses'          => $this->field( 'documents', __( 'Create the invoice when an order becomes', 'performant-pdf-invoices' ), 'statuses', true ),
			'packing_slip_statuses'     => $this->field( 'documents', __( 'Create the packing slip when an order becomes', 'performant-pdf-invoices' ), 'statuses', true ),
			'background_invoices'       => $this->field( 'documents', __( 'Make checkout invoices in the background', 'performant-pdf-invoices' ), 'checkbox' ) + array(
				'help' => __( 'The order confirmation email goes without the invoice and says it will follow; the invoice is sent in a separate email a few moments later. Turn this on if placing an order is slow on your hosting.', 'performant-pdf-invoices' ),
			),
			'attach_einvoice'           => $this->field( 'documents', __( 'Attach the e-invoice (XML) to the invoice email', 'performant-pdf-invoices' ), 'checkbox' ) + array(
				'help' => __( 'Adds invoice-<number>.xml, a UBL 2.1 e-invoice, after the PDF in every email that carries the invoice. Invoices issued before version 0.2 are sent without it.', 'performant-pdf-invoices' ),
			),
			'paper'                     => $this->field( 'documents', __( 'Paper size', 'performant-pdf-invoices' ), 'paper', true ) + array(
				'help' => __( 'Invoices already kept as files keep the paper they were first printed on.', 'performant-pdf-invoices' ),
			),
			'prefix'                    => $this->field( 'numbers', __( 'Prefix', 'performant-pdf-invoices' ), 'text' ) + array( 'help' => $placeholders ),
			'suffix'                    => $this->field( 'numbers', __( 'Suffix', 'performant-pdf-invoices' ), 'text' ) + array( 'help' => $placeholders ),
			'padding'                   => $this->field( 'numbers', __( 'Digits', 'performant-pdf-invoices' ), 'number' ) + array(
				'min'  => 0,
				'max'  => 10,
				'help' => __( 'Shorter numbers are filled with zeros. 0 means no filling.', 'performant-pdf-invoices' ),
			),
			'yearly_reset'              => $this->field( 'numbers', __( 'Start again at 1 each year', 'performant-pdf-invoices' ), 'checkbox' ),
			'start_number'              => $this->field( 'numbers', __( 'Start numbering at', 'performant-pdf-invoices' ), 'number' ) + array(
				'min'  => 1,
				'help' => __( 'Used for the first invoice, and whenever it is higher than the last number used. Numbers never go down, so no number is used twice.', 'performant-pdf-invoices' ),
			),
			'storage'                   => $this->field( 'storage', __( 'Issued invoices', 'performant-pdf-invoices' ), 'storage', true ) + array(
				'help' => __( 'An issued invoice never changes either way. PDFs already kept stay in uploads/performant-pdf-invoices.', 'performant-pdf-invoices' ),
			),
			'delete_files_on_uninstall' => $this->field( 'storage', __( 'Delete stored PDF files when the plugin is deleted', 'performant-pdf-invoices' ), 'checkbox' ) + array(
				'help' => __( 'Invoices are accounting records. Keep a copy before you tick this.', 'performant-pdf-invoices' ),
			),
		);
	}

	/**
	 * Print one field (add_settings_field's callback).
	 *
	 * @param array<string, mixed> $args The field, plus its key.
	 */
	public static function render( array $args ): void {
		$key   = (string) $args['key'];
		$value = Settings::get()[ $key ] ?? '';
		$help  = isset( $args['help'] ) ? (string) $args['help'] : '';
		$id    = 'perfpdf-' . $key;
		$name  = Settings::OPTION . '[' . $key . ']';
		$attrs = sprintf( 'id="%s" name="%s"', esc_attr( $id ), esc_attr( $name ) ) . ( $help ? sprintf( ' aria-describedby="%s-help"', esc_attr( $id ) ) : '' );

		if ( $args['group'] ) {
			printf( '<fieldset><legend class="screen-reader-text">%s</legend>', esc_html( (string) $args['label'] ) );
		}
		switch ( $args['type'] ) {
			case 'textarea':
				printf( '<textarea %s rows="4" class="large-text">%s</textarea>', $attrs, esc_textarea( (string) $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				break;
			case 'colour':
				printf( '<input type="color" %s value="%s">', $attrs, esc_attr( (string) $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				break;
			case 'number':
				$range = sprintf( ' min="%d"', (int) $args['min'] ) . ( isset( $args['max'] ) ? sprintf( ' max="%d"', (int) $args['max'] ) : '' );
				printf( '<input type="number" %s value="%d" class="small-text" step="1"%s>', $attrs, (int) $value, $range ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				break;
			case 'checkbox':
				printf( '<input type="checkbox" %s value="1"%s>', $attrs, checked( (bool) $value, true, false ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
				break;
			case 'statuses':
				self::statuses( $name, $id, (array) $value );
				break;
			case 'storage':
				self::storage( $name, $id, (string) $value );
				break;
			case 'paper':
				self::paper( $name, $id, (string) $value );
				break;
			case 'logo':
				self::logo( $name, $id, (int) $value );
				break;
			default:
				printf( '<input type="text" %s value="%s" class="regular-text">', $attrs, esc_attr( (string) $value ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
		}
		if ( $help ) {
			printf( '<p class="description" id="%s-help">%s</p>', esc_attr( $id ), esc_html( $help ) );
		}
		if ( $args['group'] ) {
			echo '</fieldset>';
		}
	}

	/**
	 * A field's common parts.
	 *
	 * @param string $section Section key.
	 * @param string $label   Visible label.
	 * @param string $type    Input type.
	 * @param bool   $group   Whether it is a group of inputs (a fieldset) rather than one input.
	 * @return Field
	 */
	private function field( string $section, string $label, string $type, bool $group = false ): array {
		return array(
			'section' => $section,
			'label'   => $label,
			'type'    => $type,
			'group'   => $group,
		);
	}

	/**
	 * A checkbox per WooCommerce order status.
	 *
	 * @param string   $name    Input name.
	 * @param string   $id      Id prefix.
	 * @param string[] $checked The ticked statuses.
	 */
	private static function statuses( string $name, string $id, array $checked ): void {
		foreach ( Settings::statuses() as $slug => $label ) {
			printf(
				'<label for="%1$s-%2$s"><input type="checkbox" id="%1$s-%2$s" name="%3$s[]" value="%2$s"%4$s> %5$s</label><br>',
				esc_attr( $id ),
				esc_attr( $slug ),
				esc_attr( $name ),
				checked( in_array( $slug, $checked, true ), true, false ),
				esc_html( $label )
			);
		}
	}

	/**
	 * The storage radio pair.
	 *
	 * @param string $name    Input name.
	 * @param string $id      Id prefix.
	 * @param string $current The saved mode.
	 */
	private static function storage( string $name, string $id, string $current ): void {
		$modes = array(
			'files'    => __( 'Keep each issued PDF as a file', 'performant-pdf-invoices' ),
			'snapshot' => __( "Keep no files: save the order's details when the invoice is issued and rebuild the PDF from them when needed", 'performant-pdf-invoices' ),
		);
		self::radios( $name, $id, $current, $modes );
	}

	/**
	 * The paper radio group: automatic (the store's country), A4 or Letter.
	 *
	 * @param string $name    Input name.
	 * @param string $id      Id prefix.
	 * @param string $current The saved choice.
	 */
	private static function paper( string $name, string $id, string $current ): void {
		$papers = array(
			'auto'   => sprintf(
				/* translators: 1: the countries that print on Letter, 2: the paper for the rest. */
				__( 'Automatic (%1$s; %2$s elsewhere)', 'performant-pdf-invoices' ),
				__( 'Letter in the US, Canada, Mexico and the Philippines', 'performant-pdf-invoices' ),
				'A4'
			),
			'A4'     => __( 'A4', 'performant-pdf-invoices' ),
			'letter' => __( 'Letter', 'performant-pdf-invoices' ),
		);
		self::radios( $name, $id, $current, $papers );
	}

	/**
	 * One radio per option, each value named by its key.
	 *
	 * @param string                $name    Input name.
	 * @param string                $id      Id prefix.
	 * @param string                $current The saved value.
	 * @param array<string, string> $options Value => label.
	 */
	private static function radios( string $name, string $id, string $current, array $options ): void {
		foreach ( $options as $value => $label ) {
			printf(
				'<label for="%1$s-%2$s"><input type="radio" id="%1$s-%2$s" name="%3$s" value="%2$s" aria-describedby="%1$s-help"%4$s> %5$s</label><br>',
				esc_attr( $id ),
				esc_attr( (string) $value ),
				esc_attr( $name ),
				checked( $current, (string) $value, false ),
				esc_html( $label )
			);
		}
	}

	/**
	 * The logo: a preview, the attachment ID and the media library buttons (assets/admin/settings.js).
	 *
	 * @param string $name Input name.
	 * @param string $id   Input id.
	 * @param int    $logo Attachment ID, or 0.
	 */
	private static function logo( string $name, string $id, int $logo ): void {
		printf( '<input type="hidden" id="%s" name="%s" value="%d">', esc_attr( $id ), esc_attr( $name ), (int) $logo );
		printf( '<div id="%s-preview">', esc_attr( $id ) );
		if ( $logo ) {
			echo wp_get_attachment_image( $logo, 'medium', false, array( 'style' => 'max-width:200px;height:auto' ) );
		}
		echo '</div><p>';
		printf(
			'<button type="button" class="button" id="%1$s-choose" data-title="%2$s" data-button="%3$s">%4$s</button> ',
			esc_attr( $id ),
			esc_attr__( 'Choose logo', 'performant-pdf-invoices' ),
			esc_attr__( 'Use this logo', 'performant-pdf-invoices' ),
			esc_html__( 'Choose logo', 'performant-pdf-invoices' )
		);
		printf(
			'<button type="button" class="button" id="%s-remove"%s>%s</button>',
			esc_attr( $id ),
			$logo ? '' : ' style="display:none"',
			esc_html__( 'Remove logo', 'performant-pdf-invoices' )
		);
		echo '</p>';
	}
}
