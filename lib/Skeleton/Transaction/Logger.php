<?php

declare(strict_types=1);

/**
 * Logger
 *
 * Writes the execution trace of the transaction daemon to Config::$log_file.
 *
 * Every line has the same shape so concurrent children stay readable:
 *
 *     2026-11-30 15:12:47.104  FORK   pid 2976810  Order_Invoice  tx 4211  pool=none weight=10
 *     2026-11-30 15:12:47.108  BEGIN  pid 2976810  Order_Invoice  tx 4211  pool=none weight=10
 *     2026-11-30 15:12:47.112  OUT    pid 2976810  invoice 991 generated
 *     2026-11-30 15:12:47.412  DONE   pid 2976810  completed after 0.304s, peak 20MB of 512M
 *     2026-11-30 15:12:47.420  REAP   pid 2976810  exited normally after 0.316s
 *
 * The event names when, and the child pid groups one execution together: the
 * transaction states its identity at FORK and BEGIN only. Every line is its own
 * locked append and nothing is buffered until the end of an execution, so a
 * child that is killed halfway still leaves its trace.
 *
 */

namespace Skeleton\Transaction;

class Logger {
	/**
	 * Width of the event column, one wider than its longest name
	 *
	 * @access private
	 */
	private const EVENT_WIDTH = 7;

	/**
	 * Width of the pid column
	 *
	 * @access private
	 */
	private const PID_WIDTH = 12;

	/**
	 * Map of signal numbers to their names, used to report how a child ended
	 *
	 * @var array<int, string>
	 */
	private static array $signal_names = [
		SIGHUP => 'SIGHUP',
		SIGINT => 'SIGINT',
		SIGQUIT => 'SIGQUIT',
		SIGILL => 'SIGILL',
		SIGTRAP => 'SIGTRAP',
		SIGABRT => 'SIGABRT',
		SIGBUS => 'SIGBUS',
		SIGFPE => 'SIGFPE',
		SIGKILL => 'SIGKILL',
		SIGSEGV => 'SIGSEGV',
		SIGUSR1 => 'SIGUSR1',
		SIGUSR2 => 'SIGUSR2',
		SIGPIPE => 'SIGPIPE',
		SIGALRM => 'SIGALRM',
		SIGTERM => 'SIGTERM',
		SIGXCPU => 'SIGXCPU',
		SIGXFSZ => 'SIGXFSZ',
		SIGVTALRM => 'SIGVTALRM',
		SIGPROF => 'SIGPROF',
		SIGWINCH => 'SIGWINCH',
	];

	/**
	 * Errors that end the script and therefore never reach a catch block
	 *
	 * @var array<int>
	 */
	private static array $fatal_error_levels = [
		E_ERROR,
		E_CORE_ERROR,
		E_COMPILE_ERROR,
		E_USER_ERROR,
		E_RECOVERABLE_ERROR,
	];

	/**
	 * Buffer for the tail of a streamed chunk that did not end on a newline
	 *
	 * @access private
	 */
	private static string $stream_buffer = '';

	/**
	 * Log that the daemon forked a child for this transaction
	 *
	 * @access public
	 * @param int $pid
	 * @param Transaction $transaction
	 * @return void
	 */
	public static function forked(int $pid, Transaction $transaction): void {
		self::event('FORK', $pid, self::describe_transaction($transaction));
	}

	/**
	 * Log that a child reached the runner, written by the child itself
	 *
	 * @access public
	 * @param int $pid
	 * @param Transaction $transaction
	 * @return void
	 */
	public static function began(int $pid, Transaction $transaction): void {
		self::event('BEGIN', $pid, self::describe_transaction($transaction));
	}

	/**
	 * Log the result of a run, written by the child
	 *
	 * @access public
	 * @param int $pid
	 * @param string $result
	 * @return void
	 */
	public static function done(int $pid, string $result): void {
		self::event('DONE', $pid, $result);
	}

	/**
	 * Log that a child ended without recording a result
	 *
	 * @access public
	 * @param int $pid
	 * @param string $reason
	 * @return void
	 */
	public static function aborted(int $pid, string $reason): void {
		self::event('ABORT', $pid, $reason);
	}

	/**
	 * Log how the daemon reaped a child
	 *
	 * @access public
	 * @param int $pid
	 * @param string $status
	 * @return void
	 */
	public static function reaped(int $pid, string $status): void {
		self::event('REAP', $pid, $status);
	}

	/**
	 * Log that a transaction is still locked although its child is gone
	 *
	 * @access public
	 * @param int $pid
	 * @param string $reason
	 * @return void
	 */
	public static function left_locked(int $pid, string $reason): void {
		self::event('LOCK', $pid, $reason . ', transaction left locked');
	}

	/**
	 * Log a message about the daemon itself
	 *
	 * @access public
	 * @param string $message
	 * @return void
	 */
	public static function daemon(string $message): void {
		self::event('DAEMON', getmypid(), $message);
	}

	/**
	 * Log a message that belongs to no single child
	 *
	 * @access public
	 * @param string $message
	 * @return void
	 */
	public static function warning(string $message): void {
		self::event('WARN', null, $message);
	}

	/**
	 * Append output of a transaction to the log, one line per entry
	 *
	 * @access public
	 * @param int $pid
	 * @param string $chunk
	 * @return void
	 */
	public static function stream(int $pid, string $chunk): void {
		if ($chunk === '') {
			return;
		}

		self::$stream_buffer .= $chunk;

		$newline = strpos(self::$stream_buffer, "\n");

		while ($newline !== false) {
			$line = substr(self::$stream_buffer, 0, $newline);
			self::$stream_buffer = substr(self::$stream_buffer, $newline + 1);

			self::out($pid, $line);

			$newline = strpos(self::$stream_buffer, "\n");
		}
	}

	/**
	 * Write whatever the stream still holds without a closing newline
	 *
	 * @access public
	 * @param int $pid
	 * @return void
	 */
	public static function flush_stream(int $pid): void {
		if (self::$stream_buffer === '') {
			return;
		}

		$line = self::$stream_buffer;
		self::$stream_buffer = '';

		self::out($pid, $line);
	}

	/**
	 * Describe the wait status of a child as returned by pcntl_waitpid()
	 *
	 * @access public
	 * @param int $status
	 * @return string
	 */
	public static function describe_wait_status(int $status): string {
		if (pcntl_wifstopped($status) === true) {
			return 'stopped by ' . self::describe_signal(pcntl_wstopsig($status));
		}

		if (pcntl_wifsignaled($status) === true) {
			return 'killed by ' . self::describe_signal(pcntl_wtermsig($status));
		}

		if (pcntl_wifexited($status) === true) {
			$exit_status = pcntl_wexitstatus($status);

			if ($exit_status === 0) {
				return 'exited normally';
			}

			if ($exit_status === 255) {
				return 'exited with status 255 (PHP fatal error)';
			}

			return 'exited with status ' . $exit_status;
		}

		return 'ended with unrecognised wait status ' . $status;
	}

	/**
	 * Name a signal
	 *
	 * @access public
	 * @param int $signal
	 * @return string
	 */
	public static function describe_signal(int $signal): string {
		if (isset(self::$signal_names[$signal]) === true) {
			return 'signal ' . $signal . ' (' . self::$signal_names[$signal] . ')';
		}

		return 'signal ' . $signal;
	}

	/**
	 * Describe the memory the calling process used
	 *
	 * @access public
	 * @return string
	 */
	public static function describe_memory(): string {
		$limit = ini_get('memory_limit');

		if ($limit === false || $limit === '' || $limit === '-1') {
			$limit = 'unlimited';
		}

		return 'peak ' . round(memory_get_peak_usage(true) / 1048576, 1) . 'MB of ' . $limit;
	}

	/**
	 * Describe the last error, when it is one that killed the script
	 *
	 * @access public
	 * @return string
	 */
	public static function describe_fatal_error(): string {
		$error = error_get_last();

		if ($error === null) {
			return 'no PHP error recorded';
		}

		if (in_array($error['type'], self::$fatal_error_levels) === false) {
			return 'no fatal PHP error (last was ' . self::describe_error_level($error['type']) . ': ' . $error['message'] . ')';
		}

		return self::describe_error_level($error['type']) . ': ' . $error['message'] . ' in ' . $error['file'] . ':' . $error['line'];
	}

	/**
	 * Format the time passed since a moment in microseconds
	 *
	 * @access public
	 * @param float $started_at
	 * @return string
	 */
	public static function elapsed(float $started_at): string {
		return number_format(microtime(true) - $started_at, 3, '.', '') . 's';
	}

	/**
	 * Append one line of transaction output
	 *
	 * @access private
	 * @param int $pid
	 * @param string $line
	 * @return void
	 */
	private static function out(int $pid, string $line): void {
		self::event('OUT', $pid, $line);
	}

	/**
	 * Describe a transaction, for the lines that state which one it is about
	 *
	 * @access public
	 * @param Transaction $transaction
	 * @return string
	 */
	public static function describe_transaction(Transaction $transaction): string {
		$pool = $transaction->get_pool();

		if ($pool === null) {
			$pool = 'none';
		}

		return $transaction->classname . '  tx ' . $transaction->id . '  pool=' . $pool . ' weight=' . $transaction->weight;
	}

	/**
	 * Name an error level
	 *
	 * @access private
	 * @param int $level
	 * @return string
	 */
	private static function describe_error_level(int $level): string {
		$levels = [
			E_ERROR => 'E_ERROR',
			E_WARNING => 'E_WARNING',
			E_PARSE => 'E_PARSE',
			E_NOTICE => 'E_NOTICE',
			E_CORE_ERROR => 'E_CORE_ERROR',
			E_COMPILE_ERROR => 'E_COMPILE_ERROR',
			E_USER_ERROR => 'E_USER_ERROR',
			E_RECOVERABLE_ERROR => 'E_RECOVERABLE_ERROR',
		];

		if (isset($levels[$level]) === true) {
			return $levels[$level];
		}

		return 'error level ' . $level;
	}

	/**
	 * Append a line in the log's column layout
	 *
	 * @access private
	 * @param string $event
	 * @param ?int $pid
	 * @param string $detail
	 * @return void
	 */
	private static function event(string $event, ?int $pid, string $detail): void {
		$line = self::stamp() . '  ' . str_pad($event, self::EVENT_WIDTH);

		if ($pid !== null) {
			$line .= str_pad('pid ' . $pid, self::PID_WIDTH);
		} else {
			$line .= str_repeat(' ', self::PID_WIDTH);
		}

		self::write(rtrim($line . '  ' . $detail));
	}

	/**
	 * Timestamp of this moment, to the millisecond
	 *
	 * A DateTime rather than date(): on PHP 8.2 the date() call reports zero
	 * for its millisecond and microsecond formats, while the object formats
	 * them properly.
	 *
	 * @access private
	 * @return string
	 */
	private static function stamp(): string {
		return (new \DateTime())->format('Y-m-d H:i:s.v');
	}

	/**
	 * Append text to the log file, falling back to the error log
	 *
	 * @access private
	 * @param string $text
	 * @return void
	 */
	private static function write(string $text): void {
		if (Config::$log_file === null) {
			return;
		}

		$written = @file_put_contents(Config::$log_file, $text . "\n", FILE_APPEND | LOCK_EX);

		if ($written === false) {
			error_log('skeleton-transaction: could not write to ' . Config::$log_file);
		}
	}
}
