<?php
/**
 * Multisite: every site has its sequence table before it can issue an invoice (#51; SPEC §5 Must never 2
 * and 5, §7 Numbering).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Documents;
use Performant\PdfInvoices\Plugin;
use Performant\PdfInvoices\Sequence;
use WP_UnitTestCase;

/**
 * Covers Plugin::activate(), Plugin::initialize_site() and the issue-path fallback in Documents::issue().
 *
 * Runs only as multisite (bin/check --full runs PHPUnit both ways). The tables are real, not the suite's
 * temporary stand-ins, because Sequence::install() checks with SHOW TABLES, which doesn't list temporary
 * tables. DDL commits the suite's transaction, so tear_down() deletes what the test made, by hand.
 */
class MultisiteActivationTest extends WP_UnitTestCase {

	/**
	 * Sites made by the current test, deleted in tear_down().
	 *
	 * @var int[]
	 */
	private array $site_ids = array();

	/**
	 * The network's active plugins (active_sitewide_plugins) before the test.
	 *
	 * @var mixed
	 */
	private $network_plugins;

	public function set_up() {
		parent::set_up();
		if ( ! is_multisite() ) {
			$this->markTestSkipped( 'Multisite only; bin/check --full runs it with WP_MULTISITE=1.' );
		}
		remove_filter( 'query', array( $this, '_drop_temporary_tables' ) );
		remove_filter( 'query', array( $this, '_create_temporary_tables' ) );
		$this->network_plugins = get_site_option( 'active_sitewide_plugins' );
	}

	public function tear_down() {
		global $wpdb;
		if ( is_multisite() ) {
			foreach ( $this->site_ids as $id ) {
				$this->on_site( $id, array( $this, 'drop_table' ) );
				wp_delete_site( $id );
			}
			$this->drop_table();
			delete_option( Sequence::VERSION_OPTION );
			update_site_option( 'active_sitewide_plugins', $this->network_plugins );
			$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		}
		$this->site_ids = array();
		parent::tear_down();
	}

	public function test_network_activation_installs_on_every_site_and_restores_the_current_blog() {
		$this->site();
		$this->site();
		$current = get_current_blog_id();
		$this->drop_table();
		delete_option( Sequence::VERSION_OPTION );

		Plugin::activate( true );

		$this->assertSame( $current, get_current_blog_id() );
		$this->assertFalse( ms_is_switched() );
		$ids = get_sites(
			array(
				'fields' => 'ids',
				'number' => 0,
			)
		);
		$this->assertGreaterThanOrEqual( 3, count( $ids ) );
		foreach ( $ids as $id ) {
			$this->on_site(
				(int) $id,
				function () use ( $id ) {
					$this->assertTrue( $this->has_table(), "Site {$id} has no sequence table." );
					$this->assertSame( Sequence::DB_VERSION, get_option( Sequence::VERSION_OPTION ), "Site {$id} has no schema version." );
				}
			);
		}
	}

	public function test_a_site_made_after_network_activation_gets_its_table() {
		update_site_option( 'active_sitewide_plugins', array( plugin_basename( PERFPDF_FILE ) => time() ) );

		$id = $this->site();

		$this->on_site(
			$id,
			function () {
				$this->assertTrue( $this->has_table() );
				$this->assertSame( Sequence::DB_VERSION, get_option( Sequence::VERSION_OPTION ) );
			}
		);
	}

	public function test_a_site_made_while_not_network_active_gets_no_table() {
		update_site_option( 'active_sitewide_plugins', array() );

		$id = $this->site();

		$this->on_site(
			$id,
			function () {
				$this->assertFalse( $this->has_table() );
			}
		);
	}

	public function test_issuing_on_a_site_without_the_table_creates_it_and_takes_number_one() {
		$this->needs_woocommerce();
		$id = $this->store();

		$this->on_site(
			$id,
			function () {
				$this->drop_table();
				$this->assertFalse( $this->has_table() );

				$record = Documents::issue( $this->order() );

				$this->assertIsArray( $record );
				$this->assertSame( 1, $record['number'] );
				$this->assertTrue( $this->has_table() );
			}
		);
	}

	public function test_when_the_table_cannot_be_made_no_number_is_taken_and_an_error_returned() {
		$this->needs_woocommerce();
		$id = $this->store();

		$this->on_site(
			$id,
			function () {
				$this->drop_table();
				add_filter( 'dbdelta_create_queries', '__return_empty_array' );
				try {
					$order  = $this->order();
					$result = Documents::issue( $order );
				} finally {
					remove_filter( 'dbdelta_create_queries', '__return_empty_array' );
				}

				$this->assertWPError( $result );
				$this->assertSame( 'perfpdf_no_number', $result->get_error_code() );
				$this->assertFalse( $this->has_table() );
				wp_cache_flush();
				$this->assertNull( Documents::get( wc_get_order( $order->get_id() ) ) );
			}
		);
	}

	public function test_two_sites_number_independently() {
		$this->needs_woocommerce();
		$two   = $this->store();
		$three = $this->store();
		Plugin::activate( true );

		$numbers = array();
		foreach ( array( $two, $three, $two, $three, $two ) as $id ) {
			$this->on_site(
				$id,
				function () use ( $id, &$numbers ) {
					$numbers[ $id ][] = Documents::issue( $this->order() )['number'];
				}
			);
		}

		$this->assertSame( array( 1, 2, 3 ), $numbers[ $two ] );
		$this->assertSame( array( 1, 2 ), $numbers[ $three ] );
	}

	/**
	 * Make a site, deleted in tear_down().
	 */
	private function site(): int {
		$id               = (int) self::factory()->blog->create();
		$this->site_ids[] = $id;
		return $id;
	}

	/**
	 * Make a site with WooCommerce's tables, set up as the bootstrap sets up the main site.
	 */
	private function store(): int {
		$id = $this->site();
		$this->on_site(
			$id,
			static function () {
				\WC_Install::install();
				// WooCommerce schedules through Action Scheduler on order saves; its tables are made per site.
				( new \ActionScheduler_StoreSchema() )->register_tables( true );
				( new \ActionScheduler_LoggerSchema() )->register_tables( true );
				wc_get_container()->get( \Automattic\WooCommerce\Internal\DataStores\Orders\DataSynchronizer::class )->create_database_tables();
				update_option( 'woocommerce_custom_orders_table_enabled', 'yes' );
				update_option( 'woocommerce_custom_orders_table_data_sync_enabled', 'no' );
			}
		);
		return $id;
	}

	/**
	 * Run $run switched to site $id.
	 *
	 * @param int      $id  Site ID.
	 * @param callable $run What to run there.
	 */
	private function on_site( int $id, callable $run ): void {
		switch_to_blog( $id );
		try {
			$run();
		} finally {
			restore_current_blog();
		}
	}

	/**
	 * Skip without WooCommerce.
	 */
	private function needs_woocommerce(): void {
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
	}

	/**
	 * A saved order with one line, on the current site.
	 */
	private function order(): \WC_Order {
		$order = wc_create_order();
		$order->set_address(
			array(
				'first_name' => 'Erika',
				'last_name'  => 'Mustermann',
				'country'    => 'DE',
			),
			'billing'
		);
		$item = new \WC_Order_Item_Product();
		$item->set_props(
			array(
				'name'     => 'Notebook',
				'quantity' => 1,
				'subtotal' => 10,
				'total'    => 10,
			)
		);
		$order->add_item( $item );
		$order->calculate_totals( false );
		$order->save();
		return $order;
	}

	/**
	 * Whether the current site's sequence table exists.
	 */
	private function has_table(): bool {
		global $wpdb;
		return Sequence::table() === $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( Sequence::table() ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * Drop the current site's sequence table.
	 */
	public function drop_table(): void {
		global $wpdb;
		$wpdb->query( 'DROP TABLE IF EXISTS ' . Sequence::table() ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQL.InterpolatedNotPrepared
	}
}
