<?php
/**
 * Worker for SequenceTest's concurrency test: a separate PHP process, with its own database connection,
 * that takes numbers from one sequence and prints them one per line.
 *
 * Usage: php sequence-worker.php <wp-tests-config.php> <table prefix> <sequence name> <count> <start at (unix time)>
 *
 * @package Performant\PdfInvoices
 */

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound, WordPress.WP.GlobalVariablesOverride.Prohibited -- WordPress reads $table_prefix by this name.
// phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped -- CLI output read by the test.

if ( 'cli' !== PHP_SAPI || 6 !== $argc ) {
	exit( 2 );
}

list( , $perfpdf_config, $perfpdf_prefix, $perfpdf_name, $perfpdf_count, $perfpdf_start_at ) = $argv;

require $perfpdf_config;
$table_prefix = $perfpdf_prefix;

// The database layer only: no plugins, no theme.
define( 'SHORTINIT', true );
require ABSPATH . 'wp-settings.php';

require dirname( __DIR__, 3 ) . '/src/SequenceUnavailable.php';
require dirname( __DIR__, 3 ) . '/src/Sequence.php';

// Start together, so the workers really overlap.
while ( microtime( true ) < (float) $perfpdf_start_at ) {
	usleep( 1000 );
}

for ( $perfpdf_i = 0; $perfpdf_i < (int) $perfpdf_count; $perfpdf_i++ ) {
	echo Performant\PdfInvoices\Sequence::next( $perfpdf_name ), "\n";
}
