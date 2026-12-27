<?php
/**
 * The default invoice.
 *
 * To change it, copy this file to yourtheme/woocommerce/pdf/invoice.php. The file receives one
 * variable, $doc: the document data array (see the keys below). Its keys are versioned: a version-1
 * template keeps working in later versions of the plugin.
 *
 * Keep it to CSS 2.1 (tables and block layout) and local files: the PDF engine loads nothing remote.
 *
 * @version 1
 * @package Performant\PdfInvoices
 *
 * @var array<string, mixed> $doc
 */

defined( 'ABSPATH' ) || exit;

$perfpdf_accent = sanitize_hex_color( (string) $doc['shop']['accent'] );
$perfpdf_accent = $perfpdf_accent ? $perfpdf_accent : '#333333';
?>
<!DOCTYPE html>
<html lang="<?php echo esc_attr( str_replace( '_', '-', (string) $doc['locale'] ) ); ?>" dir="<?php echo $doc['rtl'] ? 'rtl' : 'ltr'; ?>">
<head>
<meta http-equiv="Content-Type" content="text/html; charset=utf-8">
<title><?php echo esc_html( __( 'Invoice', 'performant-pdf-invoices' ) . ' ' . $doc['document']['number'] ); ?></title>
<?php if ( '' !== (string) $doc['shop']['name'] ) : ?>
<meta name="author" content="<?php echo esc_attr( (string) $doc['shop']['name'] ); ?>">
<?php endif; ?>
<?php // Dompdf fills the PDF's Subject from "description"; it ignores name="subject". ?>
<meta name="description" content="<?php echo esc_attr__( 'Invoice', 'performant-pdf-invoices' ); ?>">
<style>
	@page { margin: 18mm 16mm; }
	body { font-family: "DejaVu Sans", "Droid Sans Fallback", sans-serif; font-size: 10pt; color: #222222; line-height: 1.4; margin: 0; }
	table { width: 100%; border-collapse: collapse; }
	th, td { vertical-align: top; text-align: left; padding: 0; }
	[dir="rtl"] th, [dir="rtl"] td { text-align: right; }
	h1 { font-size: 20pt; color: <?php echo esc_html( $perfpdf_accent ); ?>; margin: 0 0 6pt 0; }
	h2 { font-size: 9pt; text-transform: uppercase; letter-spacing: 0.5pt; color: <?php echo esc_html( $perfpdf_accent ); ?>; margin: 0 0 4pt 0; }
	.shop-name { font-size: 14pt; font-weight: bold; margin: 0 0 4pt 0; }
	.logo { max-width: 180pt; max-height: 70pt; margin: 0 0 4pt 0; }
	.muted { color: #666666; }
	.header, .parties { margin: 0 0 18pt 0; }
	.header td, .parties td { width: 50%; }
	.meta th { font-weight: normal; color: #666666; padding: 0 8pt 2pt 0; width: 45%; }
	.meta td { padding: 0 0 2pt 0; }
	.items th { border-bottom: 1.5pt solid <?php echo esc_html( $perfpdf_accent ); ?>; padding: 4pt; font-size: 9pt; }
	.items td { border-bottom: 0.5pt solid #dddddd; padding: 5pt 4pt; }
	.items .num, .totals td { text-align: right; white-space: nowrap; }
	[dir="rtl"] .items .num, [dir="rtl"] .totals td { text-align: left; }
	.item-meta { font-size: 8.5pt; color: #666666; margin: 2pt 0 0 0; }
	.totals { width: 55%; margin: 10pt 0 0 45%; }
	[dir="rtl"] .totals { margin: 10pt 45% 0 0; }
	.totals th { font-weight: normal; padding: 3pt 4pt; }
	.totals td { padding: 3pt 4pt; }
	.totals .order_total th, .totals .order_total td { font-weight: bold; border-top: 1pt solid #222222; }
	.tax-summary { margin: 14pt 0 0 0; }
	.tax-summary caption { text-align: left; font-size: 9pt; font-weight: bold; color: <?php echo esc_html( $perfpdf_accent ); ?>; padding: 0 0 4pt 0; }
	[dir="rtl"] .tax-summary caption { text-align: right; }
	.tax-summary th { border-bottom: 1pt solid #dddddd; padding: 3pt 4pt; font-size: 8.5pt; font-weight: normal; color: #666666; }
	.tax-summary td { border-bottom: 0.5pt solid #eeeeee; padding: 3pt 4pt; font-size: 9pt; }
	.tax-summary .num { text-align: right; white-space: nowrap; }
	[dir="rtl"] .tax-summary .num { text-align: left; }
	.footer { margin: 24pt 0 0 0; padding: 8pt 0 0 0; border-top: 0.5pt solid #dddddd; font-size: 8.5pt; color: #666666; }
</style>
</head>
<body>

<table class="header">
	<tr>
		<td>
			<?php if ( '' !== $doc['shop']['logo_path'] ) : ?>
				<img class="logo" src="<?php echo esc_attr( $doc['shop']['logo_path'] ); ?>" alt="<?php echo esc_attr( $doc['shop']['name'] ); ?>"><br>
			<?php endif; ?>
			<div class="shop-name"><?php echo esc_html( $doc['shop']['name'] ); ?></div>
			<div class="muted">
				<?php echo implode( '<br>', array_map( 'esc_html', (array) $doc['shop']['address'] ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each line is escaped. ?>
				<?php if ( '' !== $doc['shop']['tax_id'] ) : ?>
					<br><?php echo esc_html( $doc['shop']['tax_id'] ); ?>
				<?php endif; ?>
			</div>
		</td>
		<td>
			<h1><?php esc_html_e( 'Invoice', 'performant-pdf-invoices' ); ?></h1>
			<table class="meta">
				<tr><th scope="row"><?php esc_html_e( 'Invoice number', 'performant-pdf-invoices' ); ?></th><td><?php echo esc_html( $doc['document']['number'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Invoice date', 'performant-pdf-invoices' ); ?></th><td><?php echo esc_html( substr( (string) $doc['document']['date'], 0, 10 ) ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Order number', 'performant-pdf-invoices' ); ?></th><td><?php echo esc_html( $doc['order']['number'] ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Order date', 'performant-pdf-invoices' ); ?></th><td><?php echo esc_html( substr( (string) $doc['order']['date'], 0, 10 ) ); ?></td></tr>
				<tr><th scope="row"><?php esc_html_e( 'Payment method', 'performant-pdf-invoices' ); ?></th><td><?php echo esc_html( $doc['order']['payment_method'] ); ?></td></tr>
			</table>
		</td>
	</tr>
</table>

<table class="parties">
	<tr>
		<?php foreach ( array( 'billing' => __( 'Bill to', 'performant-pdf-invoices' ), 'shipping' => __( 'Ship to', 'performant-pdf-invoices' ) ) as $perfpdf_key => $perfpdf_label ) : ?>
			<td>
				<?php if ( '' !== $doc[ $perfpdf_key ]['name'] || array() !== $doc[ $perfpdf_key ]['address'] ) : ?>
					<h2><?php echo esc_html( $perfpdf_label ); ?></h2>
					<?php
					$perfpdf_lines = array_filter( array_merge( array( $doc[ $perfpdf_key ]['name'], $doc[ $perfpdf_key ]['company'] ), (array) $doc[ $perfpdf_key ]['address'] ), 'strlen' );
					echo implode( '<br>', array_map( 'esc_html', $perfpdf_lines ) ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Each line is escaped.
					?>
				<?php endif; ?>
			</td>
		<?php endforeach; ?>
	</tr>
</table>

<table class="items">
	<thead>
		<tr>
			<th scope="col"><?php esc_html_e( 'Product', 'performant-pdf-invoices' ); ?></th>
			<th scope="col" class="num"><?php esc_html_e( 'Quantity', 'performant-pdf-invoices' ); ?></th>
			<th scope="col" class="num"><?php esc_html_e( 'Price', 'performant-pdf-invoices' ); ?></th>
			<th scope="col" class="num"><?php esc_html_e( 'Total', 'performant-pdf-invoices' ); ?></th>
		</tr>
	</thead>
	<tbody>
		<?php foreach ( $doc['lines'] as $perfpdf_line ) : ?>
			<tr>
				<td>
					<?php echo esc_html( $perfpdf_line['name'] ); ?>
					<?php foreach ( $perfpdf_line['meta'] as $perfpdf_meta ) : ?>
						<div class="item-meta"><?php echo esc_html( $perfpdf_meta['label'] . ': ' . $perfpdf_meta['value'] ); ?></div>
					<?php endforeach; ?>
				</td>
				<td class="num"><?php echo esc_html( (string) $perfpdf_line['quantity'] ); ?></td>
				<td class="num"><?php echo esc_html( $perfpdf_line['price']['text'] ); ?></td>
				<td class="num"><?php echo esc_html( $perfpdf_line['total']['text'] ); ?></td>
			</tr>
		<?php endforeach; ?>
	</tbody>
</table>

<table class="totals">
	<?php foreach ( $doc['totals'] as $perfpdf_total ) : ?>
		<tr class="<?php echo esc_attr( $perfpdf_total['key'] ); ?>">
			<th scope="row"><?php echo esc_html( rtrim( $perfpdf_total['label'], ': ' ) ); ?></th>
			<td><?php echo esc_html( $perfpdf_total['value'] ); ?></td>
		</tr>
	<?php endforeach; ?>
</table>

<?php // Printed from the issue-time record only; a record from before v0.2 has no key and a tax-free order an empty list. ?>
<?php if ( ! empty( $doc['tax_summary'] ) ) : ?>
	<table class="tax-summary">
		<caption><?php esc_html_e( 'Tax summary', 'performant-pdf-invoices' ); ?></caption>
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Tax', 'performant-pdf-invoices' ); ?></th>
				<th scope="col" class="num"><?php esc_html_e( 'Rate', 'performant-pdf-invoices' ); ?></th>
				<th scope="col" class="num"><?php esc_html_e( 'Taxable amount', 'performant-pdf-invoices' ); ?></th>
				<th scope="col" class="num"><?php esc_html_e( 'Tax amount', 'performant-pdf-invoices' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php foreach ( (array) $doc['tax_summary'] as $perfpdf_tax ) : ?>
				<tr>
					<td><?php echo esc_html( $perfpdf_tax['label'] ); ?></td>
					<td class="num"><?php echo esc_html( $perfpdf_tax['rate'] . '%' ); ?></td>
					<td class="num"><?php echo esc_html( $perfpdf_tax['base']['text'] ); ?></td>
					<td class="num"><?php echo esc_html( $perfpdf_tax['tax']['text'] ); ?></td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>
<?php endif; ?>

<?php if ( '' !== $doc['shop']['footer'] ) : ?>
	<div class="footer"><?php echo nl2br( esc_html( $doc['shop']['footer'] ) ); ?></div>
<?php endif; ?>

</body>
</html>
