<?php
/**
 * Test override of the packing slip that declares no template version, for the Status tab's warning.
 *
 * @package Performant\PdfInvoices
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>override</title></head><body><p>THEME PACKING SLIP <?php echo esc_html( $doc['order']['number'] ); ?></p></body></html>
