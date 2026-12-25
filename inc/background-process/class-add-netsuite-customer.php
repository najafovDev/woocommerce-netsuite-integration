<?php
/**
 * Customer profile sync background queue (WooCommerce → NetSuite).
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Syncs one WordPress user to NetSuite on the queue worker.
 */
class Add_Netsuite_Customer extends WP_Background_Process {

	protected $action = 'tm_ns_process_customers';

	/**
	 * Max seconds per queue item (prevents PHP-FPM workers stuck on NetSuite SOAP).
	 *
	 * @var int
	 */
	private const TASK_TIME_BUDGET_SECONDS = 25;

	/**
	 * Sync one WordPress user from the queue to NetSuite.
	 *
	 * @param int|string $customer_id WordPress user ID.
	 * @return bool Always false (do not re-queue on failure).
	 */
	protected function task( $customer_id ) {
		if ( method_exists( $this, 'time_exceeded' ) && $this->time_exceeded() ) {
			return false;
		}

		$customer_id = (int) $customer_id;
		if ( $customer_id <= 0 ) {
			return false;
		}

		$started = microtime( true );
		$budget  = (int) apply_filters( 'tmwni_customer_push_task_time_budget', self::TASK_TIME_BUDGET_SECONDS, $customer_id );

		try {
			if ( ! class_exists( 'TMWNI_Loader' ) ) {
				require_once TMWNI_DIR . 'inc/loader.php';
			}

			$loader = TMWNI_Loader::getInstance();
			$loader->addUpdateNetsuiteCustomer( $customer_id );

			if ( ( microtime( true ) - $started ) > $budget ) {
				$this->log_task_budget_exceeded( 'customer_push', $customer_id, $budget );
			}
		} catch ( \Throwable $e ) {
			$this->log_task_exception( 'customer_push', $customer_id, $e );
		}

		return false;
	}

	/**
	 * Log background task failure without rethrowing (avoids retry storms).
	 *
	 * @param string         $context     Task label.
	 * @param int            $object_id   User or batch id.
	 * @param \Throwable     $exception   Caught error.
	 * @return void
	 */
	private function log_task_exception( $context, $object_id, \Throwable $exception ) {
		$message = sprintf(
			'[TMWNI] %1$s failed for id %2$d: %3$s',
			$context,
			(int) $object_id,
			$exception->getMessage()
		);

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'netsuite-integration' ) );
		} else {
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
		}
	}

	/**
	 * Log when a queue item exceeds the per-batch time budget.
	 *
	 * @param string $context   Task label.
	 * @param int    $object_id User or batch id.
	 * @param int    $budget    Seconds allowed.
	 * @return void
	 */
	private function log_task_budget_exceeded( $context, $object_id, $budget ) {
		$message = sprintf(
			'[TMWNI] %1$s time budget exceeded (%2$ds) for id %3$d',
			$context,
			(int) $budget,
			(int) $object_id
		);

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'netsuite-integration' ) );
		} else {
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
		}
	}
}
