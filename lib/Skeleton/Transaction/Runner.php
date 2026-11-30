<?php

declare(strict_types=1);

/**
 * Transaction Runner
 *
 * This library fetches the runnable transaction and runs them
 */

namespace Skeleton\Transaction;

class Runner {
	/**
	 * Maximum amount of output kept for the transaction_log row
	 *
	 * @access private
	 */
	private const MAX_STORED_OUTPUT = 16777215;

	/**
	 * Constructor
	 *
	 * @access public
	 */
	public function __construct() {
	}

	/**
	 * Run transaction, acquire one if none set
	 *
	 * @access private
	 * @param Transaction
	 */
	public static function run_transaction(Transaction $transaction): void {
		$pid = getmypid();
		$started_at = microtime(true);

		$reported = false;

		register_shutdown_function(function () use ($pid, $started_at, &$reported): void {
			if ($reported === true) {
				return;
			}

			$reported = true;

			Logger::flush_stream($pid);
			Logger::aborted($pid, 'ended without recording a result, ' . Logger::describe_fatal_error() . ', ' . Logger::describe_memory());
		});

		Logger::began($pid, $transaction);

		// The bookkeeping lines belong to the transaction_log row, the file has DONE and REAP
		$output = date('[r] ') . 'Running ' . $transaction->classname . ' - ' . $transaction->id . "\n";

		ob_start(function (string $chunk) use (&$output, $pid): string {
			if (strlen($output) < self::MAX_STORED_OUTPUT) {
				$output .= $chunk;
			}

			Logger::stream($pid, $chunk);

			return '';
		}, 1, PHP_OUTPUT_HANDLER_STDFLAGS);

		$failed = false;
		$exception = null;

		try {
			$transaction->run();
		} catch (\Throwable $e) {
			$failed = true;
			$exception = $e;
		}

		ob_end_clean();
		Logger::flush_stream($pid);

		$output .= date('[r] ') . 'Finished ' . $transaction->classname . ' - ' . $transaction->id . "\n";

		if ($failed === true) {
			$summary = 'failed after ' . Logger::elapsed($started_at) . ': ' . get_class($exception) . ': ' . $exception->getMessage() . ', ' . Logger::describe_memory();
		} else {
			$summary = 'completed after ' . Logger::elapsed($started_at) . ', ' . Logger::describe_memory();
		}

		try {
			if ($failed === true) {
				$transaction->mark_failed(substr($output, 0, self::MAX_STORED_OUTPUT), $exception);
			} else {
				$transaction->mark_completed(substr($output, 0, self::MAX_STORED_OUTPUT));
			}

			$reported = true;
		} catch (\Throwable $e) {
			$reported = true;

			Logger::aborted($pid, 'could not record its result: ' . get_class($e) . ': ' . $e->getMessage() . ', ' . Logger::describe_memory());

			// The transaction_log row that would have carried the trace could
			// not be written, so the log file is the only place left for it.
			self::trace($pid, $exception);

			return;
		}

		Logger::done($pid, $summary);
	}

	/**
	 * Append the trace of the failure of a run to the log
	 *
	 * @access private
	 * @param int $pid
	 * @param ?\Throwable $exception
	 * @return void
	 */
	private static function trace(int $pid, ?\Throwable $exception): void {
		if ($exception === null) {
			return;
		}

		Logger::stream($pid, $exception->getTraceAsString());
		Logger::flush_stream($pid);
	}
}
