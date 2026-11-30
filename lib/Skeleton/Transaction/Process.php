<?php

declare(strict_types=1);

/**
 * Transaction Process
 *
 * This library fetches the runnable transaction and runs them
 */

namespace Skeleton\Transaction;

class Process {
	/**
	 * Running
	 *
	 * @access private
	 */
	private bool $running;

	/**
	 * Transaction
	 *
	 * @access private
	 */
	private ?\Skeleton\Transaction\Transaction $transaction = null;

	/**
	 * PID
	 *
	 * @access private
	 */
	private ?int $pid = null;

	/**
	 * When the current child was forked, in microseconds
	 *
	 * @access private
	 */
	private float $started_at = 0.0;

	/**
	 * Constructor
	 *
	 * @access public
	 */
	public function __construct() {
		$this->running = false;
	}

	/**
	 * Handle stop
	 *
	 * @access public
	 * @param int $signal
	 */
	public function handle_stop(int $signal): void {
		if ($this->transaction !== null) {
			Logger::aborted(getmypid(), 'received ' . Logger::describe_signal($signal));
		}

		exit(128 + $signal);
	}

	/**
	 * Load a transaction
	 *
	 * @access public
	 * @param \Skeleton\Transaction $transaction
	 */
	public function load_transaction(\Skeleton\Transaction\Transaction $transaction): void {
		$this->transaction = $transaction;
		$this->transaction->lock();
	}

	/**
	 * Get the current pool we are running a transaction for
	 *
	 * @access public
	 */
	public function get_pool(): ?string {
		if ($this->is_running() && $this->transaction !== null) {
			return $this->transaction->get_pool();
		}

		return null;
	}

	/**
	 * Check if the process is running
	 *
	 * @access public
	 * @return bool $is_running
	 */
	public function is_running(): bool {
		if ($this->pid === null) {
			return $this->running;
		}

		$status = 0;
		$exited_child_pid = pcntl_waitpid($this->pid, $status, WNOHANG);

		if ($exited_child_pid === $this->pid) {
			$this->report_exit($status);
			$this->reset();
		}

		return $this->running;
	}

	/**
	 * Run the transaction
	 *
	 * @access public
	 */
	public function run(): void {
		if ($this->transaction === null) {
			throw new \Exception('No transaction loaded');
		}

		\Skeleton\Database\Database::reset();
		$pid = pcntl_fork();

		if ($pid === -1) {
			Logger::warning(Logger::describe_transaction($this->transaction) . ' could not be forked, releasing its lock');

			try {
				$this->transaction->release();
			} catch (\Throwable $e) {
				Logger::warning(Logger::describe_transaction($this->transaction) . ' lock could not be released after a failed fork: ' . get_class($e) . ': ' . $e->getMessage());
			}

			$this->reset();

			throw new \Exception('Process cannot be spawned');
		}

		if ($pid) {
			// parent process
			$this->pid = $pid;
			$this->running = true;
			$this->started_at = microtime(true);

			Logger::forked($pid, $this->transaction);

			return;
		}

		// child process
		posix_setsid();
		$this->install_signal_handlers();

		$pool = '';

		if ($this->transaction->pool !== null) {
			$pool = ' pool: ' . $this->transaction->pool;
		}

		cli_set_process_title(strtolower($this->transaction->classname) . ' (' . $this->transaction->id . ')' . $pool);
		$runner = new Runner();

		$runner->run_transaction($this->transaction);

		try {
			$this->transaction->unlock();
		} catch (\Throwable $e) {
			Logger::left_locked(getmypid(), 'could not release its lock: ' . get_class($e) . ': ' . $e->getMessage());
		}

		exit;
	}

	/**
	 * Report how the child ended
	 *
	 * The wait status is what survives a child killed by SIGKILL.
	 *
	 * @access private
	 * @param int $status
	 */
	private function report_exit(int $status): void {
		if ($this->transaction === null || $this->pid === null) {
			return;
		}

		$pid = $this->pid;

		Logger::reaped($pid, Logger::describe_wait_status($status) . ' after ' . Logger::elapsed($this->started_at));

		// This runs in the daemon's main loop, it may never break the daemon.
		try {
			if ($this->transaction->is_locked() === true) {
				Logger::left_locked($pid, 'ended without recording a result');
			}
		} catch (\Throwable $e) {
			Logger::warning(Logger::describe_transaction($this->transaction) . ' lock state could not be read: ' . get_class($e) . ': ' . $e->getMessage());
		}
	}

	/**
	 * Install the signal handlers of the child
	 *
	 * @access private
	 */
	private function install_signal_handlers(): void {
		pcntl_async_signals(true);

		pcntl_signal(SIGTERM, [$this, 'handle_stop']);
		pcntl_signal(SIGINT, [$this, 'handle_stop']);
	}

	/**
	 * Reset the process
	 *
	 * @access private
	 */
	private function reset(): void {
		$this->running = false;
		$this->transaction = null;
		$this->pid = null;
		$this->started_at = 0.0;
	}
}
