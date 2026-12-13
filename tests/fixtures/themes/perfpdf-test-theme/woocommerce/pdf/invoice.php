<?php
/**
 * Test override of the invoice template.
 *
 * @version 1
 * @package Performant\PdfInvoices
 */

defined( 'ABSPATH' ) || exit;
?>
<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>override</title></head><body><p>THEME OVERRIDE <?php echo esc_html( $doc['document']['number'] ); ?></p></body></html>
