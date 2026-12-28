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
	 * @var int
	 */
	private $max_recursion;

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
	 */
	public function __construct( $from, $to, $recurse_objects = false, $regex = false, $regex_flags = '', $regex_delimiter = '/', $logging = false, $regex_limit = -1 ) {
		$this->from            = $from;
		$this->to              = $to;
		$this->recurse_objects = $recurse_objects;
		$this->regex           = $regex;
		$this->regex_flags     = $regex_flags;
		$this->regex_delimiter = $regex_delimiter;
		$this->regex_limit     = $regex_limit;
		$this->logging         = $logging;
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
	 * @param array<mixed>|string $data       The data to operate on.
	 * @param bool                $serialised Does the value of $data need to be unserialized?
	 *
	 * @return mixed The original data with all elements replaced as needed.
	 */
	public function run( $data, $serialised = false ) {
		return $this->run_recursively( $data, $serialised, new \SplObjectStorage() );
	}

	/**
	 * @param mixed                            $data            The data to operate on.
	 * @param bool                             $serialised      Does the value of $data need to be unserialized?
	 * @param \SplObjectStorage<object, mixed> $visited_objects Objects that have already been processed during this run.
	 * @param int                              $recursion_level Current recursion depth within the original data.
	 * @param array<mixed>                     $visited_data    Arrays that have been seen in previous recursion iterations.
	 * @return mixed The data with all elements replaced as needed.
	 */
	private function run_recursively( $data, $serialised, $visited_objects, $recursion_level = 0, $visited_data = array() ) {

		// some unseriliased data cannot be re-serialised eg. SimpleXMLElements
		try {

			if ( $this->recurse_objects ) {

				// If we've reached the maximum recursion level, short circuit
				if ( 0 !== $this->max_recursion && $recursion_level >= $this->max_recursion ) {
					return $data;
				}

				if ( is_object( $data ) ) {
					// Objects are modified in place, and the same object can be used in several places.
					// Processing it again would repeat the replacement on values that were already replaced.
					if ( isset( $visited_objects[ $data ] ) ) {
						return $data;
					}
					$visited_objects[ $data ] = true;
				} elseif ( is_array( $data ) ) {
					// If we've seen this exact array before, short circuit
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
				$data = $this->run_recursively( $unserialized, true, $visited_objects, $recursion_level + 1 );
			} elseif ( is_array( $data ) ) {
				$keys = array_keys( $data );
				foreach ( $keys as $key ) {
					$data[ $key ] = $this->run_recursively( $data[ $key ], false, $visited_objects, $recursion_level + 1, $visited_data );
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
							$value = $this->run_recursively( $value, false, $visited_objects, $recursion_level + 1, $visited_data );
							if ( $is_array_access ) {
								$data[ $key ] = $value;
							} else {
								$data->$key = $value;
							}
						}
					} catch ( \Error $exception ) { // phpcs:ignore PHPCompatibility.Classes.NewClasses.errorFound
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

					$result = preg_replace( $search_regex, $this->to, $data, $this->regex_limit );
					$error  = preg_last_error();
					if ( null === $result || PREG_NO_ERROR !== $error ) {
						$error_name = $this->preg_error_message( $error );
						\WP_CLI::warning(
							sprintf(
								'The provided regular expression threw a PCRE error - %s (%s)',
								$error_name,
								$this->preg_error_description( $error )
							)
						);
					} else {
						$data = $result;
					}
				} else {
					$data = str_replace( $this->from, $this->to, $data );
					if ( $this->from_json !== $this->from ) {
						$data = str_replace( $this->from_json, $this->to_json, $data );
					}
				}
				if ( $this->logging && $old_data !== $data ) {
					$this->log_data[] = $old_data;
				}
			}

			if ( $serialised ) {
				return serialize( $data );
			}
		} catch ( Exception $exception ) {
			// $data is the unserialized form here, so returning it would drop the serialization
			// the caller expects. Let the caller keep its original serialized value instead.
			if ( $serialised && $recursion_level > 0 ) {
				throw $exception;
			}
		}

		return $data;
	}

	/**
	 * Gets existing data saved for this run when logging.
	 * @return string[] Array of data strings, prior to replacements.
	 */
	public function get_log_data() {
		return $this->log_data;
	}

	/**
	 * Clears data stored for logging.
	 *
	 * @return void
	 */
	public function clear_log_data() {
		$this->log_data = array();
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
