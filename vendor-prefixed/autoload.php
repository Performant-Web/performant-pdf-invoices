<?php
/**
 * Loads the bundled libraries (Dompdf and what it needs), which live under
 * Performant\PdfInvoices\Vendor\. Written by bin/prefix: do not edit.
 *
 * Nothing includes this file on a front-end or checkout request (SPEC.md,
 * Must never 6): only the code that makes a PDF does.
 *
 * @package Performant\PdfInvoices
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

( static function () {
	$classes = require __DIR__ . '/composer/autoload_classmap.php';
	spl_autoload_register(
		static function ( $name ) use ( $classes ) {
			if ( isset( $classes[ $name ] ) ) {
				require $classes[ $name ];
			}
		}
	);
	foreach ( require __DIR__ . '/composer/autoload_files.php' as $file ) {
		require_once $file;
	}
} )();
