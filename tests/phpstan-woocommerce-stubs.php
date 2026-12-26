<?php
/**
 * The few WooCommerce classes and functions the plugin calls, for PHPStan only (never loaded at runtime).
 *
 * Hand-written to avoid a stubs dependency (AGENTS.md: no new Composer dependency without approval).
 * Signatures follow WooCommerce 11; add a member here when src/ starts using it.
 *
 * @package Performant\PdfInvoices
 */

// phpcs:ignoreFile -- stubs mirror WooCommerce's own names.

namespace {
	class WC_DateTime extends DateTime {}

	class WC_Product {
		/** @return string */
		public function get_sku( string $context = 'view' ) {}
	}

	class WC_Order_Item {
		/** @return int */
		public function get_id() {}
		/** @return string */
		public function get_name( string $context = 'view' ) {}
		/** @return string */
		public function get_total( string $context = 'view' ) {}
		/** @return array{total: array<int|string, string>, subtotal?: array<int|string, string>} */
		public function get_taxes( string $context = 'view' ) {}
		/** @return array<string, object{key: string, value: mixed, display_key: string, display_value: string}> */
		public function get_formatted_meta_data( string $hideprefix = '_', bool $include_all = false ) {}
	}

	class WC_Order_Item_Tax extends WC_Order_Item {
		/** @return int */
		public function get_rate_id( string $context = 'view' ) {}
		/** @return string */
		public function get_label( string $context = 'view' ) {}
		/** @return float|null */
		public function get_rate_percent( string $context = 'view' ) {}
		/** @return string */
		public function get_tax_total( string $context = 'view' ) {}
		/** @return string */
		public function get_shipping_tax_total( string $context = 'view' ) {}
	}

	class WC_Order_Item_Product extends WC_Order_Item {
		/** @return string */
		public function get_subtotal_tax( string $context = 'view' ) {}
		/** @return WC_Product|false|null */
		public function get_product() {}
		/** @return int|float */
		public function get_quantity( string $context = 'view' ) {}
	}

	class WC_Order {
		/** @return int */
		public function get_id() {}
		/** @return string */
		public function get_order_number() {}
		/** @return WC_DateTime|null */
		public function get_date_created( string $context = 'view' ) {}
		/** @return string */
		public function get_status( string $context = 'view' ) {}
		/** @return string */
		public function get_currency( string $context = 'view' ) {}
		/** @return bool */
		public function get_prices_include_tax( string $context = 'view' ) {}
		/** @return string */
		public function get_payment_method_title( string $context = 'view' ) {}
		/** @return string */
		public function get_customer_note( string $context = 'view' ) {}
		/** @return string */
		public function get_formatted_billing_full_name() {}
		/** @return string */
		public function get_formatted_shipping_full_name() {}
		/** @return string */
		public function get_billing_company( string $context = 'view' ) {}
		/** @return string */
		public function get_billing_email( string $context = 'view' ) {}
		/** @return string */
		public function get_billing_phone( string $context = 'view' ) {}
		/** @return string */
		public function get_shipping_company( string $context = 'view' ) {}
		/** @return array<string, string> */
		public function get_address( string $address_type = 'billing' ) {}
		/** @return bool */
		public function has_shipping_address() {}
		/** @return string */
		public function get_shipping_method() {}
		/**
		 * @param string|string[] $types Item types.
		 * @return array<int, WC_Order_Item>
		 */
		public function get_items( $types = 'line_item' ) {}
		/**
		 * @param mixed $item Item.
		 * @return float
		 */
		public function get_item_subtotal( $item, bool $inc_tax = false, bool $round = true ) {}
		/**
		 * @param mixed $item Item.
		 * @return float
		 */
		public function get_line_subtotal( $item, bool $inc_tax = false, bool $round = true ) {}
		/** @return array<string, array{label: string, value: string}> */
		public function get_order_item_totals( string $tax_display = '' ) {}
		/** @return mixed */
		public function get_meta( string $key = '', bool $single = true, string $context = 'view' ) {}
		/** @return void */
		public function read_meta_data( bool $force_read = false ) {}
		/**
		 * @param mixed $value Value.
		 * @return void
		 */
		public function update_meta_data( string $key, $value, int $meta_id = 0 ) {}
		/** @return void */
		public function delete_meta_data( string $key ) {}
		/** @return int */
		public function save() {}
		/** @return int */
		public function get_customer_id( string $context = 'view' ) {}
		/** @return string */
		public function get_edit_order_url() {}
		/** @return int */
		public function add_order_note( string $note, int $is_customer_note = 0, bool $added_by_user = false ) {}
		/** @return string */
		public function get_total( string $context = 'view' ) {}
		/** @return float */
		public function get_total_refunded() {}
		/** @return string */
		public function get_subtotal() {}
		/** @return string */
		public function get_discount_total( string $context = 'view' ) {}
		/** @return string */
		public function get_shipping_total( string $context = 'view' ) {}
		/** @return float */
		public function get_total_fees() {}
		/** @return string */
		public function get_total_tax( string $context = 'view' ) {}
	}

	class WC_Order_Refund {
		/** @return int */
		public function get_id() {}
		/** @return string */
		public function get_amount( string $context = 'view' ) {}
	}

	class WC_Countries {
		/** @return string */
		public function get_base_country() {}

		/**
		 * @param array<string, string> $args Address parts.
		 * @return string
		 */
		public function get_formatted_address( array $args = array(), string $separator = '<br/>' ) {}
	}

	class WC_Email {
		/** @var string */
		public $id;
		/** @var bool */
		public $customer_email;
		/** @var string */
		public $title;
		/** @var string */
		public $description;
		/** @var string */
		public $template_base;
		/** @var string */
		public $template_html;
		/** @var string */
		public $template_plain;
		/** @var array<string, string> */
		public $placeholders;
		/** @var mixed */
		public $object;
		/** @var string */
		public $recipient;
		/** @var string */
		public $enabled;
		public function __construct() {}
		/** @return bool */
		public function is_enabled() {}
		/** @return void */
		public function init_settings() {}
		/** @return bool */
		public function setup_locale() {}
		/** @return bool */
		public function restore_locale() {}
		/** @return string */
		public function get_recipient() {}
		/** @return string */
		public function get_subject() {}
		/** @return string */
		public function get_heading() {}
		/** @return string */
		public function get_content() {}
		/** @return string */
		public function get_headers() {}
		/** @return string[] */
		public function get_attachments() {}
		/** @return string */
		public function get_email_type() {}
		/**
		 * @param string   $to          Recipient.
		 * @param string   $subject     Subject.
		 * @param string   $message     Body.
		 * @param string   $headers     Headers.
		 * @param string[] $attachments Files.
		 * @return bool
		 */
		public function send( $to, $subject, $message, $headers, $attachments ) {}
		/**
		 * @param int           $order_id Order ID.
		 * @param WC_Order|bool $order    Order.
		 * @return void
		 */
		public function trigger( $order_id, $order = false ) {}
	}

	class WC_Emails {
		/** @return array<string, WC_Email> */
		public function get_emails() {}
	}

	class WooCommerce {
		/** @var WC_Countries */
		public $countries;
		/** @return WC_Emails */
		public function mailer() {}
		/** @return bool */
		public function is_rest_api_request() {}
	}

	/** @return WooCommerce */
	function WC() {}

	/**
	 * @param string               $template_name Template.
	 * @param array<string, mixed> $args          Arguments.
	 * @return string
	 */
	function wc_get_template_html( $template_name, $args = array(), $template_path = '', $default_path = '' ) {}

	/** @return string */
	function wc_get_page_permalink( string $page ) {}

	/**
	 * @param \WC_DateTime|null $date Date.
	 * @return string
	 */
	function wc_format_datetime( $date, string $format = '' ) {}

	/**
	 * @param float|string $price Price.
	 * @param array<string, mixed> $args Arguments.
	 * @return string
	 */
	function wc_price( $price, array $args = array() ) {}

	/** @return int */
	function wc_get_price_decimals() {}

	/**
	 * @param float|string $number Number.
	 * @param int|false|string $dp Decimal places.
	 * @return string
	 */
	function wc_format_decimal( $number, $dp = false, bool $trim_zeros = false ) {}

	/** @return Automattic\WooCommerce\Container */
	function wc_get_container() {}

	/**
	 * @param array<string, mixed> $args Query arguments; with 'paginate' true, an object comes back.
	 * @return object{orders: WC_Order[], total: int, max_num_pages: int}
	 */
	function wc_get_orders( array $args ) {}

	/**
	 * @param mixed $order Order ID, post or object.
	 * @return WC_Order|WC_Order_Refund|false
	 */
	function wc_get_order( $order = false ) {}

	/** @return string */
	function wc_get_page_screen_id( string $for ) {}

	interface WC_Logger_Interface {
		/**
		 * @param string               $message Message.
		 * @param array<string, mixed> $context Context, with 'source'.
		 * @return void
		 */
		public function error( $message, $context = array() );

		/**
		 * @param string               $message Message.
		 * @param array<string, mixed> $context Context, with 'source'.
		 * @return void
		 */
		public function info( $message, $context = array() );

		/**
		 * @param string               $message Message.
		 * @param array<string, mixed> $context Context, with 'source'.
		 * @return void
		 */
		public function warning( $message, $context = array() );
	}

	/** @return WC_Logger_Interface */
	function wc_get_logger() {}

	/**
	 * Action Scheduler, bundled with WooCommerce.
	 *
	 * @param array<int, mixed> $args Arguments.
	 * @return int
	 */
	function as_enqueue_async_action( string $hook, array $args = array(), string $group = '', bool $unique = false, int $priority = 10 ) {}

	/**
	 * @param array<int, mixed> $args Arguments.
	 * @return int
	 */
	function as_schedule_single_action( int $timestamp, string $hook, array $args = array(), string $group = '', bool $unique = false, int $priority = 10 ) {}

	/**
	 * @param array<int, mixed>|null $args Arguments.
	 * @return int|bool
	 */
	function as_next_scheduled_action( string $hook, ?array $args = null, string $group = '' ) {}

	/**
	 * @param array<string, mixed> $args Query arguments: group, status, per_page, orderby, order.
	 * @return array<int, ActionScheduler_Action>
	 */
	function as_get_scheduled_actions( array $args = array() ) {}

	class ActionScheduler_Store {
		public const STATUS_PENDING = 'pending';
	}

	class ActionScheduler_Action {
		/**
		 * @return array<int|string, mixed>
		 */
		public function get_args() {}

		public function get_schedule(): ActionScheduler_Schedule {}
	}

	class ActionScheduler_Schedule {
		public function get_date(): ?\DateTime {}
	}
}

namespace Automattic\WooCommerce\Utilities {
	class OrderUtil {
		/** @return bool */
		public static function custom_orders_table_usage_is_enabled() {}
	}
}

namespace Automattic\WooCommerce {
	class Container {
		/**
		 * @template T of object
		 * @param class-string<T> $id Class name.
		 * @return T
		 */
		public function get( string $id ) {}
	}
}

namespace Automattic\WooCommerce\Caches {
	class OrderCache {
		/**
		 * @param int|string $id Order ID.
		 * @return bool
		 */
		public function remove( $id ) {}
	}
}
