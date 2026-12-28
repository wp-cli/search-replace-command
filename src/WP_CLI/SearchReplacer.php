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
	private $recurse_keys;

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
	 * Count of accepted string replacements made by this instance.
	 *
	 * Used by replace_key() to keep the original bytes of a serialized key
	 * when recursive traversal makes no replacement.
	 *
	 * @var int
	 */
	private $replacements = 0;

	/**
	 * References to ancestor array elements currently being traversed by
	 * replace_array_keys(), used to break reference cycles without comparing
	 * distinct cyclic arrays with `===`.
	 *
	 * @var array<int, array<mixed>>
	 */
	private $active_array_refs = array();

	/**
	 * Unique sentinel object used by is_active_array_ref().
	 *
	 * @var \stdClass|null
	 */
	private $cycle_marker = null;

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
	 * @param bool    $recurse_keys    Should array keys and stdClass property names be recursively replaced?
	 */
	public function __construct( $from, $to, $recurse_objects = false, $regex = false, $regex_flags = '', $regex_delimiter = '/', $logging = false, $regex_limit = -1, $recurse_keys = false ) {
		$this->from            = $from;
		$this->to              = $to;
		$this->recurse_objects = $recurse_objects;
		$this->recurse_keys    = $recurse_keys;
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
		return $this->run_recursively( $data, $serialised );
	}

	/**
	 * @param mixed        $data            The data to operate on.
	 * @param bool         $serialised      Does the value of $data need to be unserialized?
	 * @param int          $recursion_level Current recursion depth within the original data.
	 * @param array<mixed> $visited_data    Data that has been seen in previous recursion iterations.
	 * @return mixed The data with all elements replaced as needed.
	 */
	private function run_recursively( $data, $serialised, $recursion_level = 0, $visited_data = array() ) {

		// some unseriliased data cannot be re-serialised eg. SimpleXMLElements
		try {

			if ( $this->recurse_objects || $this->recurse_keys ) {

				// If we've reached the maximum recursion level, short circuit
				if ( 0 !== $this->max_recursion && $recursion_level >= $this->max_recursion ) {
					return $data;
				}

				// With --recurse-keys, array cycles are detected by reference identity in
				// replace_array_keys() so mutually cyclic arrays do not trigger PHP's
				// recursive comparison error in strict in_array().
				if ( is_object( $data ) || ( ! $this->recurse_keys && is_array( $data ) ) ) {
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
				$data = $this->run_recursively( $unserialized, true, $recursion_level + 1 );
			} elseif ( is_array( $data ) ) {
				if ( $this->recurse_keys ) {
					$data = $this->replace_array_keys( $data, $recursion_level, $visited_data );
				} else {
					$keys = array_keys( $data );
					foreach ( $keys as $key ) {
						$data[ $key ] = $this->run_recursively( $data[ $key ], false, $recursion_level + 1, $visited_data );
					}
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
						if ( $this->recurse_keys && \stdClass::class === get_class( $data ) ) {
							/** @var \stdClass $data */
							$data = $this->replace_stdclass_property_names( $data, $recursion_level, $visited_data );
						} else {
							if ( $this->recurse_keys ) {
								\WP_CLI::warning(
									sprintf(
										'Skipping key replacement for an object of class "%s": only arrays and stdClass are supported.',
										get_class( $data )
									)
								);
							}
							$is_array_access = $data instanceof \ArrayAccess;
							// @phpstan-ignore foreach.nonIterable (Iterating visible properties of arbitrary unserialized objects, or Traversable.)
							foreach ( $data as $key => $value ) {
								$value = $this->run_recursively( $value, false, $recursion_level + 1, $visited_data );
								if ( $is_array_access ) {
									$data[ $key ] = $value;
								} else {
									$data->$key = $value;
								}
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
				$data = $this->replace_string( $data );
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
	 * Replace occurrences of the search string within a single string.
	 *
	 * Used for values as well as array keys and stdClass property names when
	 * key recursion is enabled.
	 *
	 * @param string $data The string to operate on.
	 * @return string The string with all replacements made as needed.
	 */
	private function replace_string( $data ) {
		$old_data = $data;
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
		if ( $old_data !== $data ) {
			++$this->replacements;
			if ( $this->logging ) {
				$this->log_data[] = $old_data;
			}
		}

		return $data;
	}

	/**
	 * Replace occurrences of the search string within an array key or property name.
	 *
	 * Integer keys are returned unchanged. String keys whose entire contents are
	 * a single serialized PHP value are routed through run_recursively() so that
	 * nested lengths stay valid and disallowed classes are skipped, just like
	 * values; if traversal makes no replacement, the original bytes are kept.
	 * Other string keys (including serialized prefixes with trailing bytes) are
	 * replaced as plain strings. If the replacement fails (for example a PCRE
	 * error in regex mode) or does not yield a string, the original key is kept.
	 *
	 * @param int|string $key             The key or property name.
	 * @param int        $recursion_level Current recursion depth.
	 * @return int|string The replaced key, or the original key.
	 */
	private function replace_key( $key, $recursion_level ) {
		if ( ! is_string( $key ) ) {
			return $key;
		}
		if ( ! self::is_complete_serialized( $key ) ) {
			return $this->replace_string( $key );
		}
		$replacements_before = $this->replacements;
		$new_key             = $this->run_recursively( $key, false, $recursion_level + 1 );
		if ( ! is_string( $new_key ) || $this->replacements === $replacements_before ) {
			return $key;
		}
		return $new_key;
	}

	/**
	 * Check whether an entire string forms a single serialized PHP value with no trailing bytes.
	 *
	 * PHP's unserialize() accepts a valid serialized prefix followed by extra
	 * bytes and discards the suffix on re-serialization, so keys must be
	 * checked to span the full string before recursing into them.
	 *
	 * @param string $data The candidate string.
	 * @return bool Whether the whole string spans a single serialized value.
	 */
	private static function is_complete_serialized( $data ) {
		$length = strlen( $data );
		if ( $length < 2 ) {
			return false;
		}
		if ( 'N;' === $data ) {
			return true;
		}
		if ( ':' !== $data[1] ) {
			return false;
		}

		// Stack of remaining element counts for open `a:` and `O:` containers.
		$stack  = array();
		$offset = 0;
		while ( true ) {
			if ( $offset + 1 >= $length ) {
				return false;
			}
			$type = $data[ $offset ];
			if ( 'N' === $type ) {
				if ( ';' !== $data[ $offset + 1 ] ) {
					return false;
				}
				$offset += 2;
			} elseif ( ':' !== $data[ $offset + 1 ] ) {
				return false;
			} elseif ( 'b' === $type || 'i' === $type || 'd' === $type || 'r' === $type || 'R' === $type ) {
				$semi = strpos( $data, ';', $offset + 2 );
				if ( false === $semi || $semi === $offset + 2 ) {
					return false;
				}
				$offset = $semi + 1;
			} elseif ( 's' === $type || 'E' === $type ) {
				if ( 1 !== preg_match( '/\G([0-9]+):"/', $data, $matches, 0, $offset + 2 ) ) {
					return false;
				}
				$str_len = (int) $matches[1];
				$start   = $offset + 2 + strlen( $matches[0] );
				if ( $str_len > $length - $start - 2 ) {
					return false;
				}
				$end = $start + $str_len;
				if ( '"' !== $data[ $end ] || ';' !== $data[ $end + 1 ] ) {
					return false;
				}
				$offset = $end + 2;
			} elseif ( 'S' === $type ) {
				if ( 1 !== preg_match( '/\G([0-9]+):"/', $data, $matches, 0, $offset + 2 ) ) {
					return false;
				}
				$str_len = (int) $matches[1];
				$pos     = $offset + 2 + strlen( $matches[0] );
				if ( $str_len > $length - $pos - 2 ) {
					return false;
				}
				for ( $i = 0; $i < $str_len; $i++ ) {
					if ( $pos >= $length ) {
						return false;
					}
					if ( '\\' === $data[ $pos ] ) {
						if ( $pos + 2 >= $length || 1 !== preg_match( '/\G[0-9a-fA-F]{2}/', $data, $hex_match, 0, $pos + 1 ) ) {
							return false;
						}
						$pos += 3;
					} else {
						++$pos;
					}
				}
				if ( $pos + 1 >= $length || '"' !== $data[ $pos ] || ';' !== $data[ $pos + 1 ] ) {
					return false;
				}
				$offset = $pos + 2;
			} elseif ( 'a' === $type ) {
				if ( 1 !== preg_match( '/\G([0-9]+):\{/', $data, $matches, 0, $offset + 2 ) ) {
					return false;
				}
				$count  = (int) $matches[1];
				$offset = $offset + 2 + strlen( $matches[0] );
				if ( $count > 0 ) {
					if ( $count > intdiv( $length - $offset, 4 ) ) {
						return false;
					}
					$stack[] = $count * 2;
					continue;
				}
				if ( $offset >= $length || '}' !== $data[ $offset ] ) {
					return false;
				}
				++$offset;
			} elseif ( 'O' === $type || 'C' === $type ) {
				if ( 1 !== preg_match( '/\G([0-9]+):"/', $data, $matches, 0, $offset + 2 ) ) {
					return false;
				}
				$class_len = (int) $matches[1];
				$start     = $offset + 2 + strlen( $matches[0] );
				if ( $class_len > $length - $start - 2 ) {
					return false;
				}
				$after = $start + $class_len;
				if ( '"' !== $data[ $after ] || ':' !== $data[ $after + 1 ] ) {
					return false;
				}
				if ( 1 !== preg_match( '/\G([0-9]+):\{/', $data, $matches, 0, $after + 2 ) ) {
					return false;
				}
				$count  = (int) $matches[1];
				$offset = $after + 2 + strlen( $matches[0] );
				if ( 'C' === $type ) {
					if ( $count > $length - $offset - 1 ) {
						return false;
					}
					$end = $offset + $count;
					if ( '}' !== $data[ $end ] ) {
						return false;
					}
					$offset = $end + 1;
				} elseif ( $count > 0 ) {
					if ( $count > intdiv( $length - $offset, 4 ) ) {
						return false;
					}
					$stack[] = $count * 2;
					continue;
				} else {
					if ( $offset >= $length || '}' !== $data[ $offset ] ) {
						return false;
					}
					++$offset;
				}
			} else {
				return false;
			}

			while ( $stack ) {
				$top = count( $stack ) - 1;
				if ( --$stack[ $top ] > 0 ) {
					break;
				}
				array_pop( $stack );
				if ( $offset >= $length || '}' !== $data[ $offset ] ) {
					return false;
				}
				++$offset;
			}
			if ( ! $stack ) {
				return $offset === $length;
			}
		}
	}

	/**
	 * Work out the replacement for each key of a container.
	 *
	 * Log entries and replacement counts produced while replacing the keys are
	 * kept apart from the value log, so that they can be committed only once
	 * the container accepts the renames (see commit_key_logs()).
	 *
	 * @param array<int|string> $keys            The keys or property names.
	 * @param int               $recursion_level Current recursion depth.
	 * @return array{0: array<int|string, int|string>, 1: array<int|string, string[]>} Map of original key to
	 *                                destination key, and the pending log entries for each key.
	 */
	private function plan_key_renames( $keys, $recursion_level ) {
		$renames  = array();
		$key_logs = array();
		foreach ( $keys as $key ) {
			$mark              = count( $this->log_data );
			$replacements_mark = $this->replacements;
			$renames[ $key ]   = $this->replace_key( $key, $recursion_level );
			// Only count key replacements once the container accepts them.
			$this->replacements = $replacements_mark;
			// Move only the entries appended for this key out of the value log,
			// instead of rebuilding the whole log for every key.
			$pending  = array();
			$appended = count( $this->log_data ) - $mark;
			for ( $i = 0; $i < $appended; $i++ ) {
				$entry = array_pop( $this->log_data );
				if ( null !== $entry ) {
					$pending[] = $entry;
				}
			}
			$key_logs[ $key ] = array_reverse( $pending );
		}
		return array( $renames, $key_logs );
	}

	/**
	 * Record accepted key renames and append their log entries.
	 *
	 * Called once the container has accepted its renames and before recursing
	 * into its values, so entries stay in order without splicing and copying
	 * earlier entries in the shared log.
	 *
	 * @param array<int|string, int|string> $renames  Map of original key to destination key.
	 * @param array<int|string, string[]>   $key_logs Pending log entries for each key.
	 * @return void
	 */
	private function commit_key_logs( $renames, $key_logs ) {
		foreach ( $renames as $key => $new_key ) {
			if ( $new_key !== $key ) {
				++$this->replacements;
				if ( $this->logging ) {
					foreach ( $key_logs[ $key ] as $entry ) {
						$this->log_data[] = $entry;
					}
				}
			}
		}
	}

	/**
	 * Recurse into an array, replacing string keys as well as values.
	 *
	 * Renamed keys keep their original position. Shared references between
	 * elements are preserved by iterating by reference. When two keys would
	 * map onto the same key, the keys are left unchanged (values are still
	 * replaced) and a warning is emitted instead of silently discarding a value.
	 *
	 * @param array<mixed> $data            The array to process.
	 * @param int          $recursion_level Current recursion depth.
	 * @param array<mixed> $visited_data    Previously seen arrays and objects.
	 * @return array<mixed> The processed array.
	 */
	private function replace_array_keys( $data, $recursion_level, $visited_data ) {
		list( $renames, $key_logs ) = $this->plan_key_renames( array_keys( $data ), $recursion_level );
		if ( $this->has_destination_collision( $renames ) ) {
			\WP_CLI::warning( 'Skipping key replacement for an array: two keys would map onto the same key and a value would be lost.' );
			$renames = array_combine( array_keys( $renames ), array_keys( $renames ) );
		}
		$this->commit_key_logs( $renames, $key_logs );
		$replaced = array();
		foreach ( $data as $key => &$value ) {
			if ( is_array( $value ) ) {
				if ( ! $this->is_active_array_ref( $value ) ) {
					$this->active_array_refs[] =& $value;
					try {
						$value = $this->run_recursively( $value, false, $recursion_level + 1, $visited_data );
					} finally {
						array_pop( $this->active_array_refs );
					}
				}
			} else {
				$value = $this->run_recursively( $value, false, $recursion_level + 1, $visited_data );
			}
			$replaced[ $renames[ $key ] ] =& $value;
		}
		unset( $value );
		return $replaced;
	}

	/**
	 * Check whether an array element aliases an ancestor array currently being traversed.
	 *
	 * Temporarily swaps the element with a single-element array holding a unique
	 * object marker, then checks whether any active ancestor reference observes
	 * that marker. Wrapping the marker in an array stays compatible with PHP 7.4+
	 * typed `array` properties, and comparing only the marker object avoids PHP's
	 * recursive array comparison error on mutually cyclic arrays.
	 *
	 * @param array<mixed> $value The array element to test, by reference.
	 * @return bool Whether $value aliases an active ancestor array.
	 */
	private function is_active_array_ref( &$value ) {
		if ( ! $this->active_array_refs ) {
			return false;
		}
		if ( null === $this->cycle_marker ) {
			$this->cycle_marker = new \stdClass();
		}
		$marker = $this->cycle_marker;
		$saved  = $value;
		$value  = array( $marker );
		$active = false;
		foreach ( $this->active_array_refs as &$ancestor ) {
			if ( is_array( $ancestor ) && 1 === count( $ancestor ) && isset( $ancestor[0] ) && $ancestor[0] === $marker ) {
				$active = true;
				break;
			}
		}
		unset( $ancestor );
		$value = $saved;
		return $active;
	}

	/**
	 * Recurse into a stdClass object, replacing string property names as well as values.
	 *
	 * All values are read and processed before the object is modified, so a
	 * renamed property can never overwrite a source property that has not
	 * been read yet. When two property names would map onto the same name,
	 * or a renamed property name would start with a null byte, the property
	 * names are left unchanged (values are still replaced) and a warning is
	 * emitted instead of silently discarding a value. Properties that share
	 * a PHP reference keep sharing it after a rename.
	 *
	 * @param \stdClass    $data            The object to process.
	 * @param int          $recursion_level Current recursion depth.
	 * @param array<mixed> $visited_data    Previously seen arrays and objects.
	 * @return \stdClass The processed object.
	 */
	private function replace_stdclass_property_names( $data, $recursion_level, $visited_data ) {
		$keys = array();
		// @phpstan-ignore foreach.nonIterable (Iterating dynamic properties of stdClass.)
		foreach ( $data as $key => $value ) {
			$keys[] = $key;
		}
		list( $renames, $key_logs ) = $this->plan_key_renames( $keys, $recursion_level );

		// Property names are always strings, but as keys of $renames numeric
		// names such as "8" become integers. Compare them as strings, so that
		// an unchanged numeric property name is not treated as renamed.
		foreach ( $renames as $key => $new_key ) {
			if ( (string) $new_key === (string) $key ) {
				$renames[ $key ] = $key;
			}
		}

		$renamed = false;
		foreach ( $renames as $key => $new_key ) {
			if ( $new_key !== $key ) {
				$renamed = true;
				break;
			}
		}

		if ( $renamed ) {
			if ( $this->has_destination_collision( $renames ) ) {
				\WP_CLI::warning( 'Skipping key replacement for an object: two property names would map onto the same name and a value would be lost.' );
				$renamed = false;
			} else {
				foreach ( $renames as $key => $new_key ) {
					if ( $new_key !== $key && 0 === strpos( (string) $new_key, "\0" ) ) {
						\WP_CLI::warning( 'Skipping key replacement for an object: a property name cannot start with a null byte.' );
						$renamed = false;
						break;
					}
				}
			}
		}

		if ( ! $renamed ) {
			// @phpstan-ignore foreach.nonIterable (Iterating dynamic properties of stdClass.)
			foreach ( $data as $key => $value ) {
				$data->$key = $this->run_recursively( $value, false, $recursion_level + 1, $visited_data );
			}
			return $data;
		}

		// Take a reference to each property that is renamed, so that it keeps
		// any reference it shares with other properties.
		$refs      = array();
		$originals = array();
		foreach ( $renames as $key => $new_key ) {
			if ( $new_key !== $key ) {
				$refs[ $key ]      = &$data->$key;
				$originals[ $key ] = $refs[ $key ];
			} else {
				$originals[ $key ] = $data->$key;
			}
		}

		// Stage all processed values before touching the object.
		$this->commit_key_logs( $renames, $key_logs );
		$values = array();
		foreach ( $renames as $key => $new_key ) {
			$values[ $key ] = $this->run_recursively( $originals[ $key ], false, $recursion_level + 1, $visited_data );
		}

		foreach ( $renames as $key => $new_key ) {
			if ( $new_key !== $key ) {
				unset( $data->$key );
			}
		}
		foreach ( $renames as $key => $new_key ) {
			if ( $new_key !== $key ) {
				$data->$new_key = &$refs[ $key ];
				$refs[ $key ]   = $values[ $key ];
			} else {
				$data->$key = $values[ $key ];
			}
		}

		return $data;
	}

	/**
	 * Check whether two renamed keys would end up as the same stored key.
	 *
	 * Destination keys are compared by how PHP actually stores them as array
	 * keys (so `8` and `'08'` stay distinct, while `'8'` and `8` collide).
	 *
	 * @param array<int|string, int|string> $renames Map of original key to destination key.
	 * @return bool Whether at least two destination keys collide.
	 */
	private function has_destination_collision( $renames ) {
		$seen = array();
		foreach ( $renames as $new_key ) {
			if ( isset( $seen[ $new_key ] ) ) {
				return true;
			}
			$seen[ $new_key ] = true;
		}
		return false;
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
