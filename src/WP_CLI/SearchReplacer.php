<?php

namespace WP_CLI;

use ArrayObject;
use Exception;

class SearchReplacer {

	/**
	 * @var string
	 */
	private $from;

	/**
	 * @var string
	 */
	private $to;

	/**
	 * @var string
	 */
	private $from_json;

	/**
	 * @var string
	 */
	private $to_json;

	/**
	 * @var bool
	 */
	private $recurse_objects;

	/**
	 * @var bool
	 */
	private $regex;

	/**
	 * @var string
	 */
	private $regex_flags;

	/**
	 * @var string
	 */
	private $regex_delimiter;

	/**
	 * @var int
	 */
	private $regex_limit;

	/**
	 * @var bool
	 */
	private $logging;

	/**
	 * @var string[]
	 */
	private $log_data = [];

	/**
	 * @var string[]
	 */
	private $log_new_data = [];

	/**
	 * @var int
	 */
	private $max_recursion;

	/**
	 * @var callable|string|false Callback function or method to be invoked during search/replace operations.
	 * If set to a callable or a string (function name), this will be called for each replacement.
	 * If false, no callback is used.
	 */
	private $callback;

	/**
	 * Throwable thrown by the callback during the current run(), so it is not
	 * swallowed as a serialization error while unwinding run_recursively().
	 *
	 * @var \Throwable|null
	 */
	private $callback_throwable = null;

	/**
	 * @var array{allowed_classes?: array<string>|bool}
	 */
	private $unserialize_options;

	/**
	 * @param string  $from            String we're looking to replace.
	 * @param string  $to              What we want it to be replaced with.
	 * @param bool    $recurse_objects Should objects be recursively replaced?
	 * @param bool    $regex           Whether `$from` is a regular expression.
	 * @param string  $regex_flags     Flags for regular expression.
	 * @param string  $regex_delimiter Delimiter for regular expression.
	 * @param bool    $logging         Whether logging.
	 * @param integer $regex_limit     The maximum possible replacements for each pattern in each subject string.
	 * @param callable|string|false $callback The callback function to invoke.
	 */
	public function __construct( $from, $to, $recurse_objects = false, $regex = false, $regex_flags = '', $regex_delimiter = '/', $logging = false, $regex_limit = -1, $callback = false ) {
		$this->from            = $from;
		$this->to              = $to;
		$this->recurse_objects = $recurse_objects;
		$this->regex           = $regex;
		$this->regex_flags     = $regex_flags;
		$this->regex_delimiter = $regex_delimiter;
		$this->regex_limit     = $regex_limit;
		$this->logging         = $logging;
		$this->callback        = $callback;
		if ( $this->regex && $this->callback && (int) $this->regex_limit >= 0 ) {
			\WP_CLI::error( 'You cannot supply a finite --regex-limit together with --callback.' );
		}
		$this->clear_log_data();

		// Compute JSON-encoded versions (stripping outer quotes) for handling raw JSON values in the database.
		$this->from_json = \Search_Replace_Command::json_encode_strip_quotes( $from );
		$this->to_json   = \Search_Replace_Command::json_encode_strip_quotes( $to );

		// Get the XDebug nesting level. Will be zero (no limit) if no value is set
		$this->max_recursion = intval( ini_get( 'xdebug.max_nesting_level' ) );

		/**
		 * Filter the options passed to unserialize() during search-replace.
		 *
		 * Defaults to `[ 'allowed_classes' => [ 'stdClass' ] ]` to allow the
		 * built-in stdClass (used extensively by WordPress, e.g. theme mods)
		 * while blocking arbitrary user-defined class instantiation. Use this
		 * hook to allow additional classes when needed.
		 *
		 * @param array{allowed_classes?: array<string>|bool} $options Options array for unserialize().
		 */
		$this->unserialize_options = \WP_CLI::do_hook( 'search_replace_unserialize_options', [ 'allowed_classes' => [ 'stdClass' ] ] );
	}

	/**
	 * Take a serialised array and unserialise it replacing elements as needed and
	 * unserialising any subordinate arrays and performing the replace on those too.
	 * Ignores any serialized objects unless $recurse_objects is set to true.
	 *
	 * @param array<mixed>|string  $data       The data to operate on.
	 * @param bool                 $serialised Does the value of $data need to be unserialized?
	 * @param array<string, mixed> $opts       Additional options passed through to the callback,
	 *                                         like ['table' => $table, 'col' => $col, 'key' => $primary_key_values].
	 *
	 * @return mixed The original data with all elements replaced as needed.
	 */
	public function run( $data, $serialised = false, $opts = [] ) {
		$this->callback_throwable = null;
		try {
			return $this->run_recursively( $data, $serialised, 0, [], $opts );
		} finally {
			$this->callback_throwable = null;
		}
	}

	/**
	 * @param mixed                $data            The data to operate on.
	 * @param bool                 $serialised      Does the value of $data need to be unserialized?
	 * @param int                  $recursion_level Current recursion depth within the original data.
	 * @param array<mixed>         $visited_data    Data that has been seen in previous recursion iterations.
	 * @param array<string, mixed> $opts            Options for the callback.
	 * @return mixed The data with all elements replaced as needed.
	 */
	private function run_recursively( $data, $serialised, $recursion_level = 0, $visited_data = array(), $opts = [] ) {

		// some unseriliased data cannot be re-serialised eg. SimpleXMLElements
		try {

			if ( $this->recurse_objects ) {

				// If we've reached the maximum recursion level, short circuit
				if ( 0 !== $this->max_recursion && $recursion_level >= $this->max_recursion ) {
					return $data;
				}

				if ( is_array( $data ) || is_object( $data ) ) {
					// If we've seen this exact object or array before, short circuit
					if ( in_array( $data, $visited_data, true ) ) {
						return $data; // Avoid infinite loops when there's a cycle
					}
					// Add this data to the list of
					$visited_data[] = $data;
				}
			}

			try {
				// The error suppression operator is not enough in some cases, so we disable
				// reporting of notices and warnings as well.
				$error_reporting = error_reporting();
				error_reporting( $error_reporting & ~E_NOTICE & ~E_WARNING );
				$unserialized = is_string( $data ) ? @unserialize( $data, $this->unserialize_options ) : false;
				error_reporting( $error_reporting );

			} catch ( \TypeError $exception ) { // phpcs:ignore PHPCompatibility.Classes.NewClasses.typeerrorFound
				// This type error is thrown when trying to unserialize a string that does not fit the
				// type declarations of the properties it is supposed to fill.
				// This type checking was introduced with PHP 8.1.
				// See https://github.com/wp-cli/search-replace-command/issues/191
				\WP_CLI::warning(
					sprintf(
						'Skipping an inconvertible serialized object: "%s", replacements might not be complete. Reason: %s.',
						$data,
						$exception->getMessage()
					)
				);

				throw new Exception( $exception->getMessage(), $exception->getCode(), $exception );
			}

			if ( false !== $unserialized ) {
				$data = $this->run_recursively( $unserialized, true, $recursion_level + 1, $visited_data, $opts );
			} elseif ( is_array( $data ) ) {
				$keys = array_keys( $data );
				foreach ( $keys as $key ) {
					$data[ $key ] = $this->run_recursively( $data[ $key ], false, $recursion_level + 1, $visited_data, $opts );
				}
			} elseif ( $this->recurse_objects && is_object( $data ) ) {
				if ( $data instanceof \__PHP_Incomplete_Class ) {
					$array = new ArrayObject( $data );
					\WP_CLI::warning(
						sprintf(
							'Skipping an uninitialized class "%s", replacements might not be complete.',
							$array['__PHP_Incomplete_Class_Name']
						)
					);
				} else {
					try {
						$is_array_access = $data instanceof \ArrayAccess;
						// @phpstan-ignore foreach.nonIterable (Iterating visible properties of arbitrary unserialized objects, or Traversable.)
						foreach ( $data as $key => $value ) {
							$value = $this->run_recursively( $value, false, $recursion_level + 1, $visited_data, $opts );
							if ( $is_array_access ) {
								$data[ $key ] = $value;
							} else {
								$data->$key = $value;
							}
						}
					} catch ( \Error $exception ) { // phpcs:ignore PHPCompatibility.Classes.NewClasses.errorFound
						if ( $exception === $this->callback_throwable ) {
							throw $exception;
						}
						// This error is thrown when the object that was unserialized cannot be iterated upon.
						// The most notable reason is an empty `mysqli_result` object which is then considered to be "already closed".
						// See https://github.com/wp-cli/search-replace-command/pull/192#discussion_r1412310179
						\WP_CLI::warning(
							sprintf(
								'Skipping an inconvertible serialized object of type "%s", replacements might not be complete. Reason: %s.',
								get_class( $data ),
								$exception->getMessage()
							)
						);

						throw new Exception( $exception->getMessage(), $exception->getCode(), $exception );
					}
				}
			} elseif ( is_string( $data ) ) {
				if ( $this->logging ) {
					$old_data = $data;
				}
				if ( $this->regex ) {
					$search_regex  = $this->regex_delimiter;
					$search_regex .= $this->from;
					$search_regex .= $this->regex_delimiter;
					$search_regex .= $this->regex_flags;

					if ( $this->callback ) {
						// Only call the callback for strings that match, like without --regex.
						$matched     = preg_match( $search_regex, $data );
						$error       = preg_last_error();
						$pcre_failed = false === $matched || PREG_NO_ERROR !== $error;
						$result      = ( ! $pcre_failed && $matched ) ? $this->invoke_callback( $data, $search_regex, $opts ) : $data;
					} else {
						$result      = preg_replace( $search_regex, $this->to, $data, $this->regex_limit );
						$error       = preg_last_error();
						$pcre_failed = null === $result || PREG_NO_ERROR !== $error;
					}
					if ( $pcre_failed ) {
						$error_name = $this->preg_error_message( $error );
						\WP_CLI::warning(
							sprintf(
								'The provided regular expression threw a PCRE error - %s (%s)',
								$error_name,
								$this->preg_error_description( $error )
							)
						);
						$result = $data;
					}
				} elseif ( $this->callback ) {
					$matched = false !== strpos( $data, $this->from )
						|| ( $this->from_json !== $this->from && false !== strpos( $data, $this->from_json ) );
					if ( $matched ) {
						$result = $this->invoke_callback( $data, null, $opts );
					} else {
						// We can skip calling the function here. It must still be set so we don't remove text.
						$result = $data;
					}
				} else {
					$result = str_replace( $this->from, $this->to, $data );
					if ( $this->from_json !== $this->from ) {
						$result = str_replace( $this->from_json, $this->to_json, $result );
					}
				}

				$data = $result;
				if ( $this->logging && $old_data !== $data ) {
					$this->log_data[]     = $old_data;
					$this->log_new_data[] = $data;
				}
			}

			if ( $serialised ) {
				return serialize( $data );
			}
		} catch ( ExitException $exception ) {
			throw $exception;
		} catch ( Exception $exception ) {
			if ( $exception === $this->callback_throwable ) {
				throw $exception;
			}
			// $data is the unserialized form here, so returning it would drop the serialization
			// the caller expects. Let the caller keep its original serialized value instead.
			if ( $serialised && $recursion_level > 0 ) {
				throw $exception;
			}
		}

		return $data;
	}

	/**
	 * Invokes the configured callback and validates that it returns a string.
	 *
	 * Records any throwable thrown by the callback so that run_recursively()
	 * lets it propagate instead of treating it as a serialization error.
	 *
	 * @param string               $data         The matching string.
	 * @param string|null          $search_regex The regex pattern, or null without --regex.
	 * @param array<string, mixed> $opts         Context options passed to the callback.
	 * @return string The replacement string returned by the callback.
	 *
	 * @throws \Throwable When the callback throws.
	 */
	private function invoke_callback( $data, $search_regex, $opts ) {
		/** @var callable $callback */
		$callback = $this->callback;
		try {
			$result = \call_user_func( $callback, $data, $this->to, $search_regex, $opts );
		} catch ( \Throwable $throwable ) {
			$this->callback_throwable = $throwable;
			throw $throwable;
		}

		if ( false === $result ) {
			\WP_CLI::error( 'The callback function returned false. Stopping operation.' );
		} elseif ( is_wp_error( $result ) ) {
			$message = $result->get_error_message();
			\WP_CLI::error( 'The callback function threw an error. Stopping operation. ' . $message );
		} elseif ( ! is_string( $result ) ) {
			\WP_CLI::error( 'The callback function did not return a string. Stopping operation.' );
		}

		return $result;
	}

	/**
	 * Gets existing data saved for this run when logging.
	 * @return string[] Array of data strings, prior to replacements.
	 */
	public function get_log_data() {
		return $this->log_data;
	}

	/**
	 * Gets the data strings after replacements saved for this run when logging,
	 * in the same order as get_log_data().
	 * @return string[] Array of data strings, after replacements.
	 */
	public function get_log_new_data() {
		return $this->log_new_data;
	}

	/**
	 * Clears data stored for logging.
	 *
	 * @return void
	 */
	public function clear_log_data() {
		$this->log_data     = array();
		$this->log_new_data = array();
	}

	/**
	 * Get the PCRE error constant name from an error value.
	 *
	 * @param  integer $error Error code.
	 * @return string         Error constant name.
	 */
	private function preg_error_message( $error ) {
		static $error_names = null;

		if ( null === $error_names ) {
			$definitions    = get_defined_constants( true );
			$pcre_constants = array_key_exists( 'pcre', $definitions )
				? $definitions['pcre']
				: array();
			$error_names    = array_flip(
				array_filter(
					$pcre_constants,
					static function ( $value ) {
						return is_int( $value ) || is_string( $value );
					}
				)
			);
		}

		return isset( $error_names[ $error ] )
			? $error_names[ $error ]
			: '<unknown error>';
	}

	/**
	 * Get the human-readable message for a PCRE error code.
	 *
	 * Mirrors preg_last_error_msg(), which only exists on PHP 8.0+.
	 *
	 * @param  integer $error Error code.
	 * @return string         Error message.
	 */
	private function preg_error_description( $error ) {
		$messages = array(
			PREG_NO_ERROR              => 'No error',
			PREG_INTERNAL_ERROR        => 'Internal error',
			PREG_BACKTRACK_LIMIT_ERROR => 'Backtrack limit exhausted',
			PREG_RECURSION_LIMIT_ERROR => 'Recursion limit exhausted',
			PREG_BAD_UTF8_ERROR        => 'Malformed UTF-8 characters, possibly incorrectly encoded',
			PREG_BAD_UTF8_OFFSET_ERROR => 'The offset did not correspond to the beginning of a valid UTF-8 code point',
			PREG_JIT_STACKLIMIT_ERROR  => 'JIT stack limit exhausted',
		);

		$fallback = isset( $messages[ $error ] ) ? $messages[ $error ] : 'Unknown error';

		return function_exists( 'preg_last_error_msg' )
			? preg_last_error_msg() // phpcs:ignore PHPCompatibility.FunctionUse.NewFunctions.preg_last_error_msgFound -- Guarded with function_exists() for PHP < 8.0.
			: $fallback;
	}
}
