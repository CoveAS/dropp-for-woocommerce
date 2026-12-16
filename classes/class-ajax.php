<?php
/**
 * Ajax
 *
 * @package dropp-for-woocommerce
 */

namespace Dropp;

use Automattic\WooCommerce\Internal\Admin\Orders\ListTable;
use Dropp\Actions\Get_Shipping_Instance_Data_Action;
use Dropp\Data\Price_Info_Data;
use Dropp\Utility\Admin_Notice_Utility;
use WC_Order_Item_Shipping;
use WC_Cache_Helper;
use Exception;
use Dropp\Models\Dropp_Consignment;
use Dropp\Models\Dropp_PDF;

/**
 * Ajax
 */
class Ajax {
	/**
	 * Setup
	 */
	public static function setup(): void {
		add_action( 'wp_ajax_dropp_set_location', __CLASS__ . '::set_location' );
		add_action( 'wp_ajax_nopriv_dropp_set_location', __CLASS__ . '::set_location' );
		add_action( 'wp_ajax_dropp_booking', __CLASS__ . '::dropp_booking' );
		add_action( 'wp_ajax_dropp_book_order', __CLASS__ . '::dropp_book_order' );
		add_action( 'wp_ajax_dropp_status_update', __CLASS__ . '::dropp_status_update' );
		add_action( 'wp_ajax_dropp_cancel', __CLASS__ . '::dropp_cancel' );
		add_action( 'wp_ajax_dropp_pdf', __CLASS__ . '::dropp_pdf' );
		add_action( 'wp_ajax_dropp_pdf_single', __CLASS__ . '::dropp_pdf_single' );
		add_action( 'wp_ajax_dropp_pdf_merge', __CLASS__ . '::dropp_pdf_merge' );
		add_action( 'wp_ajax_dropp_get_pdf_list', __CLASS__ . '::dropp_get_pdf_list' );
		add_action( 'wp_ajax_dropp_add_extra_pdf', __CLASS__ . '::dropp_add_extra_pdf' );
		add_action( 'wp_ajax_dropp_delete_extra_pdf', __CLASS__ . '::dropp_delete_extra_pdf' );
		add_action( 'wp_ajax_dropp_get_instance_prices', __CLASS__ . '::dropp_get_instance_prices' );
		add_action( 'wp_ajax_dropp_dismiss_admin_notice', __CLASS__ . '::dropp_dismiss_admin_notice' );
	}

	/**
	 * Dropp Set Location
	 */
	public static function set_location(): void {
		$location_id = filter_input( INPUT_POST, 'location_id', FILTER_DEFAULT );
		$instance_id = filter_input( INPUT_POST, 'instance_id', FILTER_DEFAULT );
		if ( empty( $location_id ) || empty( $instance_id ) ) {
			wp_send_json(
				[
					'status'      => 'error',
					'message'     => __( 'Required field, location ID, instance ID or index was empty', 'dropp-for-woocommerce' ),
					'errors'      => '',
				]
			);
			die;
		}

		$old_location = WC()->session->get( 'dropp_session_location' );
		if ( empty( $old_location ) || $old_location['id'] !== $location_id ) {
			// The values come from the browser. A lookup in the Dropp API would make checkout wait.
			$pricetype = filter_input( INPUT_POST, 'location_pricetype', FILTER_DEFAULT );
			if ( ! in_array( $pricetype, [ '0', '1', '2' ], true ) ) {
				wp_send_json(
					[
						'status'  => 'error',
						'message' => __( 'Unknown price type', 'dropp-for-woocommerce' ),
						'errors'  => '',
					]
				);
				die;
			}
			// Invalidate the shipping rate transient.
			WC_Cache_Helper::get_transient_version( 'shipping', true );
			// Save the new location to session.
			WC()->session->set(
				'dropp_session_location',
				[
					'id'        => $location_id,
					'name'      => sanitize_text_field( (string) filter_input( INPUT_POST, 'location_name', FILTER_DEFAULT ) ),
					'address'   => sanitize_text_field( (string) filter_input( INPUT_POST, 'location_address', FILTER_DEFAULT ) ),
					'pricetype' => $pricetype,
				]
			);
		}

		wp_send_json(
			[
				'status'      => 'success',
				'message'     => __( 'Saved location ID', 'dropp-for-woocommerce' ),
				'label'       => '',
				'errors'      => '',
			]
		);
	}

	/**
	 * Admin request verification
	 *
	 * WordPress runs wp_ajax_* handlers for every logged-in user, shop customers included.
	 *
	 * @param string $method 'post' or 'get', where to read the nonce from.
	 */
	public static function admin_verification( string $method = 'post' ): void {
		if ( ! current_user_can( 'edit_shop_orders' ) ) {
			wp_send_json(
				[
					'status'  => 'error',
					'message' => __( 'You do not have permission to do this.', 'dropp-for-woocommerce' ),
				],
				403
			);
		}
		self::nonce_verification( $method );
	}

	/**
	 * Nonce verification
	 */
	public static function nonce_verification( $method = 'post' ): void {
		if ( 'post' === $method ) {
			$nonce = filter_input( INPUT_POST, 'dropp_nonce', FILTER_DEFAULT );
		} else {
			$nonce = filter_input( INPUT_GET, 'dropp_nonce', FILTER_DEFAULT );
		}
		if ( ! wp_verify_nonce( $nonce, 'dropp' ) ) {
			wp_send_json(
				[
					'status'      => 'error',
					'message'     => __( 'Nonce verification failed. Please reload the page and try again.', 'dropp-for-woocommerce' ),
				],
				400
			);
		}
	}

	/**
	 * Dropp booking - book a single consignment
	 * This method is used on the order page using the booking form
	 * @throws Exception
	 */
	public static function dropp_booking(): void {
		self::admin_verification();
		$order_item_id = filter_input( INPUT_POST, 'order_item_id', FILTER_DEFAULT );
		if ( empty( $order_item_id ) || ! ctype_digit( $order_item_id ) ) {
			wp_send_json(
				[
					'status'  => 'error',
					'message' => __( 'Invalid or missing shipping item ID.', 'dropp-for-woocommerce' ),
					'errors'  => [],
				],
				400
			);
		}
		$shipping_item = new WC_Order_Item_Shipping( $order_item_id );
		$order         = $shipping_item->get_order();
		if ( ! $order ) {
			wp_send_json(
				[
					'status'  => 'error',
					'message' => __( 'Could not find order for the specified shipping item.', 'dropp-for-woocommerce' ),
					'errors'  => [],
				],
				400
			);
		}
		$instance_id     = $shipping_item->get_instance_id();
		$shipping_method = new Shipping_Method\Dropp( $instance_id ?: 0 );
		$consignment_id  = filter_input( INPUT_POST, 'consignment_id', FILTER_DEFAULT );

		$params = [
			'comment'      => filter_input( INPUT_POST, 'comment', FILTER_DEFAULT ),
			'day_delivery' => filter_input( INPUT_POST, 'day_delivery', FILTER_DEFAULT ),
			'location_id'  => filter_input( INPUT_POST, 'location_id', FILTER_DEFAULT ),
			'customer'     => filter_input( INPUT_POST, 'customer', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY ),
			'products'     => filter_input( INPUT_POST, 'products', FILTER_DEFAULT, FILTER_REQUIRE_ARRAY ),
			'value'        => $order->get_total(),
		];


		if ( empty( $consignment_id ) ) {
			$consignment = new Dropp_Consignment();
			$create_params =  [
				'shipping_item_id' => $order_item_id,
				'test'             => $shipping_method->test_mode,
				'debug'            => $shipping_method->debug_mode,
				'mynto_id'         => $shipping_item->get_meta('mynto_id'),
			];
			$consignment->fill(
				array_merge(
					$params,
					$create_params
				)
			);
		} else {
			$consignment               = Dropp_Consignment::find( $consignment_id );
			$consignment->comment      = $params['comment'];
			$consignment->day_delivery = ( filter_var( $params['day_delivery'], FILTER_VALIDATE_BOOLEAN ) ? 1 : 0 );
			$consignment->location_id  = $params['location_id'];
			$consignment->set_customer( $params['customer'] );
			$consignment->set_products( $params['products'] );
		}
		$dropp_order_id = $consignment->dropp_order_id;

		if ( empty( $consignment_id ) ) {
			// Save the new order.
			$consignment->save();
		}

		if ( ! $consignment->check_weight() ) {
			$consignment->status         = 'overweight';
			$consignment->status_message = sprintf(
				__( 'Cannot book the order because it\'s over the weight limit of %d Kg', 'dropp-for-woocommerce' ),
				$consignment->get_shipping_method()->weight_limit ?? 10
			);
			$consignment->save();
			wp_send_json(
				[
					'status'      => 'error',
					'consignment' => $consignment->to_array( false ),
					'message'     => $consignment->status_message,
					'errors'      => $consignment->errors,
				]
			);
			die;
		}

		try {
			if ( empty( $dropp_order_id ) ) {
				$consignment->remote_post()->save();
				$consignment->maybe_update_order_status();
			} else {
				$consignment->remote_patch()->save();
			}
		} catch ( \Exception $e ) {
			if ( empty( $dropp_order_id ) ) {
				// New orders should get an error status.
				$consignment->status = 'error';
				// Existing order should not change.
			}
			$consignment->save();

			wp_send_json(
				[
					'status'      => 'error',
					'consignment' => $consignment->to_array( false ),
					'message'     => $e->getMessage(),
					'errors'      => $consignment->errors,
				]
			);
		}

		wp_send_json(
			[
				'status'      => 'success',
				'consignment' => $consignment->to_array( false ),
				'message'     => __( 'Booked! Re-loading page...', 'dropp-for-woocommerce' ),
				'errors'      => [],
			]
		);
	}
	/**
	 * Dropp book order - book all consignments on an order
	 * This method is used on the orders page using the book now button
	 * @throws Exception
	 */
	public static function dropp_book_order(): void {
		self::admin_verification();
		$order_id   = filter_input( INPUT_POST, 'order_id', FILTER_DEFAULT );
		if (! ctype_digit($order_id)) {
			wp_send_json(
				[
					'status'      => 'error',
					'message'     => __( 'Order ID must be an integer', 'dropp-for-woocommerce' ),
				],
				400
			);
		}

		$order = wc_get_order( $order_id );
		$adapter = new Order_Adapter($order);
		if ( $adapter->count_consignments( true ) ) {
			wp_send_json(
				[
					'status'      => 'success',
					'message'     => __( 'The order is already booked', 'dropp-for-woocommerce' ),
					'html' => self::orders_column_html($adapter),
				]
			);
		}
		if ( $adapter->count_consignments(  ) ) {
			wp_send_json(
				[
					'status'      => 'success',
					'message'     => __( 'The booking has already been started or requires manual review', 'dropp-for-woocommerce' ),
					'html' => self::orders_column_html($adapter),
				]
			);
		}
		$booking_data = $adapter->book();
		if (! $booking_data->any_booked) {
			$message = __( 'An unknown error occurred while booking. Please try again later or contact support if the issue persists.', 'dropp-for-woocommerce' );
			if (! empty($booking_data->messages)) {
				$message = array_shift($booking_data->messages);
			}
			wp_send_json(
				[
					'status'      => 'error',
					'message'     => $message,
					'html' => self::orders_column_html($adapter),
				],
			);
		}

		wp_send_json(
			[
				'status'      => 'success',
				'message'     => __("Order {$order_id} has been booked"),
				'url' => $adapter->get_download_url(),
				'html' => self::orders_column_html($adapter),
			]
		);
	}
	private static function orders_column_html($adapter): array {
		$list = new ListTable();
		ob_start();
		$list->render_order_status_column(wc_get_order($adapter->order->get_id()));
		$order_status = ob_get_clean();

		return [
			'shipment_column' => Order_Column::render('shipment_column', $adapter),
			'pdf_column'      => Order_Column::render('pdf_column', $adapter),
			'order_status'    => $order_status,
		];
	}

	/**
	 * Dropp status update
	 */
	public static function dropp_status_update(): void {
		self::admin_verification( 'get' );
		$consignment_id = filter_input( INPUT_GET, 'consignment_id', FILTER_DEFAULT );
		$consignment    = Dropp_Consignment::find( $consignment_id );
		try {
			// Search the API.
			$remote_consignment = Dropp_Consignment::remote_find(
				$consignment->shipping_item_id,
				$consignment->dropp_order_id,
				$consignment->test
			);
			if ( ! $remote_consignment ) {
				throw new Exception( __( 'Dropp could not find this consignment.', 'dropp-for-woocommerce' ) );
			}
			if ( $remote_consignment->status != $consignment->status ) {
				$consignment->status = $remote_consignment->status;
				$consignment->save();
			}
		} catch ( \Exception $e ) {
			wp_send_json(
				[
					'status'      => 'error',
					'consignment' => $consignment->to_array( false ),
					'message'     => $e->getMessage(),
					'errors'      => $consignment->errors,
				]
			);
		}
		wp_send_json(
			[
				'status'      => 'success',
				'consignment' => $consignment->to_array( false ),
				'message'     => '',
				'errors'      => [],
			]
		);
	}

	/**
	 * Dropp cancel booking
	 */
	public static function dropp_cancel(): void {
		self::admin_verification( 'get' );
		$consignment_id = filter_input( INPUT_GET, 'consignment_id', FILTER_DEFAULT );
		$consignment    = Dropp_Consignment::find( $consignment_id );
		try {
			$consignment->remote_delete();
			$consignment->save();
		} catch ( \Exception $e ) {
			wp_send_json(
				[
					'status'      => 'error',
					'consignment' => $consignment->to_array( false ),
					'message'     => $e->getMessage(),
					'errors'      => $consignment->errors,
				]
			);
		}
		wp_send_json(
			[
				'status'      => 'success',
				'consignment' => $consignment->to_array( false ),
				'message'     => '',
				'errors'      => [],
			]
		);
	}

	/**
	 * Dropp pdf
	 */
	public static function dropp_pdf(): void {
		self::admin_verification( 'get' );
		$consignment_id = filter_input( INPUT_GET, 'consignment_id', FILTER_DEFAULT );
		self::dropp_pdf_consignment( $consignment_id );
	}

	/**
	 * Dropp pdf single
	 * @throws Exception
	 */
	public static function dropp_pdf_single(): void {
		self::admin_verification( 'get' );
		$consignment_id = filter_input( INPUT_GET, 'consignment_id', FILTER_DEFAULT );
		$barcode        = filter_input( INPUT_GET, 'barcode', FILTER_DEFAULT );
		$consignment    = Dropp_Consignment::find( $consignment_id );
		if ( empty( $consignment ) || null === $consignment->id ) {
			throw new Exception( 'Could not find consignment' );
		}
		$pdf = new Dropp_PDF( $consignment, $barcode );
		header( 'Content-type: application/pdf' );
		echo $pdf->get_content();
	}

	/**
	 * Dropp pdf single
	 *
	 * Renders a single pdf and kills further execuion.
	 *
	 * @param string|int $consignment_id Consignment ID.
	 *
	 * @throws Exception
	 */
	protected static function dropp_pdf_consignment( $consignment_id ): void {
		$collection = Dropp_PDF_Collection::from_consignment( $consignment_id );
		try {
			$content = $collection->get_content();
		} catch ( Exception $e ) {
			wp_send_json(
				[
					'status'  => 'error',
					'message' => $e->getMessage(),
					'errors'  => [],
				]
			);
			die;
		}
		header( 'Content-type: application/pdf' );
		echo $content;
		die;
	}

	/**
	 * Dropp pdf merge
	 *
	 * Renders merged result of multiple consignment ID's
	 *
	 * @throws Exception Exception.
	 */
	public static function dropp_pdf_merge() {
		self::admin_verification( 'get' );
		$consignment_ids = filter_input( INPUT_GET, 'consignment_ids', FILTER_DEFAULT );
		$consignment_ids = explode( ',', $consignment_ids );
		$consignment_ids = array_map( 'trim', $consignment_ids );

		if ( empty( $consignment_ids ) ) {
			wp_send_json(
				[
					'status'  => 'error',
					'message' => 'Missing consignment ids.',
				]
			);
			die;
		}

		$uploads_dir = Dropp_PDF::get_dir();
		if ( $uploads_dir['error'] ) {
			wp_send_json(
				[
					'status'  => 'error',
					'message' => $uploads_dir['error'],
				]
			);
			die;
		}

		$consignment_ids = array_unique( $consignment_ids );
		if ( 1 === count( $consignment_ids ) ) {
			// No need to merge 1 pdf.
			self::dropp_pdf_consignment( reset( $consignment_ids ) );
			return;
		}

		// Grab pdf's and save them.
		$collection = new Dropp_PDF_Collection();
		try {
			foreach ( $consignment_ids as $consignment_id ) {
				$consignment = Dropp_Consignment::find( $consignment_id );
				if ( null === $consignment->dropp_order_id ) {
					throw new Exception( __( 'Could not find consignment:', 'dropp-for-woocommerce' ) . ' ' . $consignment_id );
				}
				if ( in_array( $consignment->status, ['cancelled', 'error', 'ready'] ) ) {
					continue;
				}
				$collection->merge( Dropp_PDF_Collection::from_consignment( $consignment ) );
			}

			$content = $collection->get_content();
		} catch ( Exception $e ) {
			wp_send_json(
				[
					'status'  => 'error',
					'message' => $e->getMessage(),
				]
			);
			die;
		}
		header( 'Content-type: application/pdf' );
		echo $content;
		die;
	}

	/**
	 * Dropp get pdf list
	 */
	public static function dropp_get_pdf_list() {
		self::admin_verification( 'get' );
		$consignment_id = filter_input( INPUT_GET, 'consignment_id', FILTER_DEFAULT );
		self::json_pdf_list( $consignment_id, 'list' );
	}

	/**
	 * Dropp add extra pdf
	 */
	public static function dropp_add_extra_pdf() {
		self::admin_verification( 'get' );
		$consignment_id = filter_input( INPUT_GET, 'consignment_id', FILTER_DEFAULT );
		self::json_pdf_list( $consignment_id, 'add_extra' );
	}

	/**
	 * Dropp delete extra pdf
	 */
	public static function dropp_delete_extra_pdf() {
		self::admin_verification( 'get' );
		$consignment_id = filter_input( INPUT_GET, 'consignment_id', FILTER_DEFAULT );
		$barcode        = filter_input( INPUT_GET, 'barcode', FILTER_DEFAULT );
		self::json_pdf_list( $consignment_id, 'delete_extra', $barcode );
	}

	public static function dropp_get_instance_prices(): void
	{
		self::admin_verification( 'get' );
		$instance_id = filter_input( INPUT_GET, 'instance_id', FILTER_DEFAULT );
		$shipping_instance = (new Get_Shipping_Instance_Data_Action)($instance_id);

		Price_Info_Data::flush_cache();
		$prices          = Price_Info_Data::get_instance()->get($shipping_instance->shipping_method->get_code());
		wp_send_json_success($prices);
	}

	public static function dropp_dismiss_admin_notice(): void
	{
		self::admin_verification();
		$notice_code = filter_input( INPUT_POST, 'notice_code', FILTER_DEFAULT );
		if (is_null($notice_code)) {
			wp_die(
				'Notice code is required',
				'Notice code is required',
				['response' => 400]
			);
		}
		Admin_Notice_Utility::get($notice_code)->dismiss();
		Admin_Notice_Utility::update();
	}

	/**
	 * JSON PDF List
	 *
	 * @param integer $consignment_id Consignment ID.
	 * @param string $method Dropp_PDF method.
	 * @param boolean|string $barcode (optional) Barcode to delete.
	 *
	 * @throws Exception
	 */
	protected static function json_pdf_list( int $consignment_id, string $method, $barcode = false ) {
		$consignment = Dropp_Consignment::find( $consignment_id );
		$api         = new API( $consignment->get_shipping_method() );
		$api->test   = $consignment->test;

		$endpoint = "orders/extrabyorder/{$consignment->dropp_order_id}/";
		if ( 'add_extra' == $method ) {
			$endpoint = "orders/addextra/{$consignment->dropp_order_id}/";
		}
		if ( 'delete_extra' == $method ) {
			$endpoint = "orders/deleteextraorder/{$consignment->dropp_order_id}/{$barcode}/";
		}

		$result = $api->get( $endpoint );
		$list   = $result['extraOrders'];
		$pdfs   = [];
		foreach ( $list as $extra_pdf ) {
			$pdfs[] = [
				'label' => $extra_pdf['barcode'] . '.pdf',
				'barcode' => $extra_pdf['barcode'],
			];
		}
		wp_send_json(
			array_merge(
				[
					[
						'label' => "{$consignment->barcode}.pdf",
					],
				],
				$pdfs
			)
		);
	}
}
