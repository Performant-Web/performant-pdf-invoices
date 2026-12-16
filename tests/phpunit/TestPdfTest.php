<?php
/**
 * The Status tab's "Print a test PDF" route (#28; F5, P2, P4).
 *
 * @package Performant\PdfInvoices
 */

namespace Performant\PdfInvoices\Tests;

use Performant\PdfInvoices\Admin\SettingsScreen;
use Performant\PdfInvoices\Admin\StatusScreen;
use Performant\PdfInvoices\Admin\TestPdf;
use Performant\PdfInvoices\Sequence;
use WP_UnitTestCase;

require_once __DIR__ . '/PdfText.php';

/**
 * Covers src/Admin/TestPdf.php and its notice on the Status tab.
 */
class TestPdfTest extends WP_UnitTestCase {

	public function set_up() {
		parent::set_up();
		if ( ! class_exists( 'WooCommerce' ) ) {
			$this->markTestSkipped( 'WooCommerce is not installed in this test environment.' );
		}
	}

	public function tear_down() {
		unset( $_GET['test'], $_GET['tab'], $GLOBALS['title'] );
		parent::tear_down();
	}

	public function test_the_route_is_for_logged_in_users_only() {
		( new TestPdf() )->register();

		$this->assertNotFalse( has_action( 'admin_post_perfpdf_test_pdf' ) );
		$this->assertFalse( has_action( 'admin_post_nopriv_perfpdf_test_pdf' ) );
	}

	public function test_a_shop_manager_gets_the_sample_as_a_pdf() {
		Sequence::install();
		$this->as_role( 'shop_manager' );
		$before = Sequence::all();

		$response = TestPdf::response( wp_create_nonce( TestPdf::ACTION ) );

		$this->assertSame( 200, $response['status'], $response['body'] );
		$this->assertSame( 'application/pdf', $response['headers']['Content-Type'] );
		$this->assertSame( 'inline; filename="pdf-invoices-test.pdf"', $response['headers']['Content-Disposition'] );
		$this->assertStringStartsWith( '%PDF-', $response['body'] );
		$this->assertSame( $before, Sequence::all(), 'A test print takes no number.' );

		$text = PdfText::extract( $response['body'] );
		if ( null === $text ) {
			$this->markTestSkipped( 'pdftotext is not in this dev image.' );
		}
		foreach ( array( 'TEST', 'Zoë Müller', 'Αθήνα', 'Москва' ) as $part ) {
			$this->assertStringContainsString( $part, $text );
		}
	}

	public function test_the_tab_shows_the_last_test_prints_numbers_to_its_user_only() {
		$this->as_role( 'shop_manager' );
		$this->assertStringNotContainsString( 'Last test PDF:', $this->status_tab(), 'Nothing before a test print.' );

		$this->assertSame( 200, TestPdf::response( wp_create_nonce( TestPdf::ACTION ) )['status'] );

		$this->assertMatchesRegularExpression( '#<p class="description" id="perfpdf-test-pdf-stats">Last test PDF: [\d,]+ ms, [\d.,]+ MB peak\.</p>#', $this->status_tab() );

		$this->as_role( 'shop_manager' );
		$this->assertStringNotContainsString( 'Last test PDF:', $this->status_tab(), 'Another user does not see them.' );
	}

	public function test_a_failed_print_shows_no_numbers() {
		$this->as_role( 'shop_manager' );
		add_filter( 'perfpdf_template_path', static fn() => __DIR__ . '/fixtures/broken-template.php', 20 );

		$this->assertSame( 303, TestPdf::response( wp_create_nonce( TestPdf::ACTION ) )['status'] );

		$this->assertStringNotContainsString( 'Last test PDF:', $this->status_tab() );
	}

	public function test_a_bad_nonce_is_403() {
		$this->as_role( 'shop_manager' );

		$this->assertSame( 403, TestPdf::response( 'not-a-nonce' )['status'] );
	}

	public function test_a_user_without_manage_woocommerce_is_403() {
		$this->as_role( 'editor' );

		$this->assertSame( 403, TestPdf::response( wp_create_nonce( TestPdf::ACTION ) )['status'] );
	}

	public function test_an_engine_failure_goes_back_to_the_tab_with_the_cause() {
		$this->as_role( 'shop_manager' );
		add_filter( 'perfpdf_template_path', static fn() => __DIR__ . '/fixtures/broken-template.php', 20 );

		$response = TestPdf::response( wp_create_nonce( TestPdf::ACTION ) );

		$this->assertSame( 303, $response['status'] );
		$location = $response['headers']['Location'];
		$this->assertSame( add_query_arg( 'test', 'failed', SettingsScreen::url( StatusScreen::TAB ) ), $location );
		$this->assertStringNotContainsString( 'table rows', $location, 'The cause stays out of the URL.' );

		$_GET['test'] = 'failed';
		ob_start();
		( new StatusScreen() )->render( 1 );
		$html = (string) ob_get_clean();
		$this->assertMatchesRegularExpression( '#<div class="notice notice-error"><p>The test PDF could not be printed: [^<]+\.</p></div>#', $html );

		// Another user does not see it.
		$this->as_role( 'shop_manager' );
		ob_start();
		( new StatusScreen() )->render( 1 );
		$this->assertStringNotContainsString( 'could not be printed', (string) ob_get_clean() );
	}

	public function test_the_notice_shows_only_after_a_failure() {
		$this->as_role( 'shop_manager' );
		ob_start();
		( new StatusScreen() )->render( 1 );
		$this->assertStringNotContainsString( 'notice-error', (string) ob_get_clean() );
	}

	/**
	 * The Status tab's HTML for the current user.
	 */
	private function status_tab(): string {
		ob_start();
		( new StatusScreen() )->render( 1 );
		return (string) ob_get_clean();
	}

	/**
	 * Log in as a new user with this role.
	 *
	 * @param string $role The role.
	 */
	private function as_role( string $role ): void {
		wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );
	}
}
