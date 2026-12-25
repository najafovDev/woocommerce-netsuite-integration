<?php
/**
 * Customer import background queue (NetSuite → WooCommerce).
 *
 * @package NetSuite_Integration_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Processes one queued batch of customer rows from NetSuite.
 */
class TMWNI_Customer_Sync_Process extends WP_Background_Process {

	protected $action = 'tm_ns_process_customer_sync';

	/**
	 * Max seconds per import batch (prevents runaway queue retries).
	 *
	 * @var int
	 */
	private const TASK_TIME_BUDGET_SECONDS = 25;

	/**
	 * Process one queued customer import batch.
	 *
	 * @param array $data Queue item: `items` => merged customer rows.
	 * @return bool Always false (do not re-queue on failure).
	 */
	protected function task( $data ) {
		if ( method_exists( $this, 'time_exceeded' ) && $this->time_exceeded() ) {
			return false;
		}

		if ( empty( $data['items'] ) || ! is_array( $data['items'] ) ) {
			return false;
		}

		$started = microtime( true );
		$budget  = (int) apply_filters( 'tmwni_customer_import_task_time_budget', self::TASK_TIME_BUDGET_SECONDS, $data );

		try {
			if ( ! class_exists( 'TMWNI_Customer_Import' ) ) {
				require_once TMWNI_DIR . 'inc/customer_import.php';
			}

			$sync = new TMWNI_Customer_Import();
			$sync->dispatch_customer_sync_process( $data['items'] );

			if ( ( microtime( true ) - $started ) > $budget ) {
				$this->log_task_budget_exceeded( count( $data['items'] ), $budget );
			}
		} catch ( \Throwable $e ) {
			$this->log_task_exception( count( $data['items'] ), $e );
		}

		return false;
	}

	/**
	 * Log import batch failure without rethrowing.
	 *
	 * @param int        $batch_size Number of rows in batch.
	 * @param \Throwable $exception  Caught error.
	 * @return void
	 */
	private function log_task_exception( $batch_size, \Throwable $exception ) {
		$message = sprintf(
			'[TMWNI] customer_import batch failed (%1$d rows): %2$s',
			(int) $batch_size,
			$exception->getMessage()
		);

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->error( $message, array( 'source' => 'netsuite-integration' ) );
		} else {
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
		}
	}

	/**
	 * Log when an import batch exceeds the time budget.
	 *
	 * @param int $batch_size Number of rows.
	 * @param int $budget     Seconds allowed.
	 * @return void
	 */
	private function log_task_budget_exceeded( $batch_size, $budget ) {
		$message = sprintf(
			'[TMWNI] customer_import batch exceeded time budget (%1$ds, %2$d rows)',
			(int) $budget,
			(int) $batch_size
		);

		if ( function_exists( 'wc_get_logger' ) ) {
			wc_get_logger()->warning( $message, array( 'source' => 'netsuite-integration' ) );
		} else {
			error_log( $message ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log, QITStandard.PHP.DebugCode.DebugFunctionFound
		}
	}
}
