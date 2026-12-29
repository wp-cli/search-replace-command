<?php

use cli\Colors;
use cli\Table;
use WP_CLI\Iterators;
use WP_CLI\SearchReplacer;
use WP_CLI\Utils;
use function cli\safe_substr;

class Search_Replace_Command extends WP_CLI_Command {

	/**
	 * @var bool
	 */
	private $dry_run;

	/**
	 * @var false|resource
	 */
	private $export_handle = false;

	/**
	 * Tracks table/column combinations that have encountered update errors,
	 * so we can avoid repeated failing updates and noisy per-row warnings.
	 *
	 * @var array<string, array<string, bool>>
	 */
	private $update_error_columns = array();

	/**
	 * @var int
	 */
	private $export_insert_size;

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
	private $regex_limit = -1;

	/**
	 * @var string[]
	 */
	private $skip_tables;

	/**
	 * @var string[]
	 */
	private $skip_columns;

	/**
	 * @var string[]
	 */
	private $include_columns;

	/**
	 * @var string
	 */
	private $format;

	/**
	 * @var bool
	 */
	private $report;

	/**
	 * @var bool
	 */
	private $verbose;

	/**
	 * @var bool
	 */
	private $report_changed_only;

	/**
	 * @var resource|false|null
	 */
	private $log_handle = null;

	/**
	 * @var int
	 */
	private $log_before_context = 40;

	/**
	 * @var int
	 */
	private $log_after_context = 40;

	/**
	 * @var array{0: string, 1: string}
	 */
	private $log_prefixes = array( '< ', '> ' );

	/**
	 * @var array<string, array{0: string, 1: string}>
	 */
	private $log_colors;

	/**
	 * @var string|false
	 */
	private $log_encoding;

	/**
	 * @var float
	 */
	private $start_time;

	/**
	 * Searches/replaces strings in the database.
	 *
	 * Searches through all rows in a selection of tables and replaces
	 * appearances of the first string with the second string.
	 *
	 * By default, the command uses tables registered to the `$wpdb` object. On
	 * multisite, this will just be the tables for the current site unless
	 * `--network` is specified.
	 *
	 * Search/replace intelligently handles PHP serialized data, and does not
	 * change primary key values.
	 *
	 * The JSON-encoded form of the search string is replaced as well, so a
	 * search for `https://example.com` also matches `https:\/\/example.com`
	 * in JSON stored in the database. This does not apply with `--regex`,
	 * where the pattern itself has to account for escaped slashes.
	 *
	 * Tables without a primary key are skipped. To check whether a table has a
	 * primary key, run `wp db query 'DESCRIBE <table>'` and look for 'PRI' in
	 * the Key column.
	 *
	 * ## OPTIONS
	 *
	 * [<old>]
	 * : A string to search for within the database.
	 *
	 * [<new>]
	 * : Replace instances of the first string with this new string.
	 *
	 * [<table>...]
	 * : List of database tables to restrict the replacement to. Wildcards are
	 * supported, e.g. `'wp_*options'` or `'wp_post*'`.
	 *
	 * [--old=<value>]
	 * : An alternative way to specify the search string. Use this when the
	 * search string starts with '--' (e.g., --old='--some-text').
	 *
	 * [--new=<value>]
	 * : An alternative way to specify the replacement string. Use this when the
	 * replacement string starts with '--' (e.g., --new='--other-text') or is
	 * empty.
	 *
	 * [--dry-run]
	 * : Run the entire search/replace operation and show report, but don't save
	 * changes to the database.
	 *
	 * [--network]
	 * : Search/replace through all the tables registered to $wpdb in a
	 * multisite install.
	 *
	 * [--all-tables-with-prefix]
	 * : Enable replacement on any tables that match the table prefix even if
	 * not registered on $wpdb.
	 *
	 * [--all-tables]
	 * : Enable replacement on ALL tables in the database, regardless of the
	 * prefix, and even if not registered on $wpdb. Overrides --network
	 * and --all-tables-with-prefix.
	 *
	 * [--export[=<file>]]
	 * : Write transformed data as SQL file instead of saving replacements to
	 * the database. If <file> is not supplied, will output to STDOUT.
	 *
	 * [--export_insert_size=<rows>]
	 * : Define number of rows in single INSERT statement when doing SQL export.
	 * You might want to change this depending on your database configuration
	 * (e.g. if you need to do fewer queries). Default: 50
	 *
	 * [--skip-tables=<tables>]
	 * : Do not perform the replacement on specific tables. Use commas to
	 * specify multiple tables. Wildcards are supported, e.g. `'wp_*options'` or `'wp_post*'`.
	 *
	 * [--skip-columns=<columns>]
	 * : Do not perform the replacement on specific columns. Use commas to
	 * specify multiple columns. Table-qualified column names ("table.column")
	 * are supported to apply the skip to a specific table only.
	 *
	 * [--include-columns=<columns>]
	 * : Perform the replacement on specific columns. Use commas to
	 * specify multiple columns. Table-qualified column names ("table.column")
	 * are supported to apply the inclusion to a specific table only.
	 *
	 * [--precise]
	 * : Force the use of PHP (instead of SQL) for all columns. By default, the command
	 * uses fast SQL queries, but automatically switches to PHP for columns containing
	 * serialized data. Use this flag to ensure PHP processes all columns, which is
	 * slower but handles complex serialized data structures more reliably.
	 *
	 * [--recurse-objects]
	 * : Enable recursing into objects to replace strings. Defaults to true;
	 * pass --no-recurse-objects to disable.
	 *
	 * [--verbose]
	 * : Prints rows to the console as they're updated.
	 *
	 * [--regex]
	 * : Runs the search using a regular expression (without delimiters).
	 * Warning: search-replace will take about 15-20x longer when using --regex.
	 *
	 * [--regex-flags=<regex-flags>]
	 * : Pass PCRE modifiers to regex search-replace (e.g. 'i' for case-insensitivity).
	 *
	 * [--regex-delimiter=<regex-delimiter>]
	 * : The delimiter to use for the regex. It must be escaped if it appears in the search string. The default value is the result of `chr(1)`.
	 *
	 * [--regex-limit=<regex-limit>]
	 * : The maximum possible replacements for the regex per row (or per unserialized data bit per row). Defaults to -1 (no limit).
	 *
	 * [--format=<format>]
	 * : Render output in a particular format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - count
	 * ---
	 *
	 * [--report]
	 * : Produce report. Defaults to true.
	 *
	 * [--report-changed-only]
	 * : Report changed fields only. Defaults to false, unless logging, when it defaults to true.
	 *
	 * [--log[=<file>]]
	 * : Log the items changed. If <file> is not supplied or is "-", will output to STDOUT.
	 * Warning: causes a significant slow down, similar or worse to enabling --precise or --regex.
	 *
	 * [--before_context=<num>]
	 * : For logging, number of characters to display before the old match and the new replacement. Default 40. Ignored if not logging.
	 *
	 * [--after_context=<num>]
	 * : For logging, number of characters to display after the old match and the new replacement. Default 40. Ignored if not logging.
	 *
	 * ## EXAMPLES
	 *
	 *     # Search and replace but skip one column
	 *     $ wp search-replace 'http://example.test' 'http://example.com' --skip-columns=guid
	 *
	 *     # Run search/replace operation but dont save in database
	 *     $ wp search-replace 'foo' 'bar' wp_posts wp_postmeta wp_terms --dry-run
	 *
	 *     # Run case-insensitive regex search/replace operation (slow)
	 *     $ wp search-replace '\[foo id="([0-9]+)"' '[bar id="\1"' --regex --regex-flags='i'
	 *
	 *     # Turn your production multisite database into a local dev database
	 *     $ wp search-replace --url=example.com example.com example.test 'wp_*options' wp_blogs wp_site --network
	 *
	 *     # Search/replace to a SQL file without transforming the database
	 *     $ wp search-replace foo bar --export=database.sql
	 *
	 *     # Search/replace string containing hyphens
	 *     $ wp search-replace --old='--old-string' --new='new-string'
	 *
	 *     # Remove a string by replacing it with an empty value
	 *     $ wp search-replace --old='remove-me' --new=''
	 *
	 *     # Use precise mode for complex serialized data
	 *     $ wp search-replace 'oldurl.com' 'newurl.com' --precise
	 *
	 *     # Bash script: Search/replace production to development url (multisite compatible)
	 *     #!/bin/bash
	 *     if $(wp --url=http://example.com core is-installed --network); then
	 *         wp search-replace --url=http://example.com 'http://example.com' 'http://example.test' --recurse-objects --network --skip-columns=guid --skip-tables=wp_users
	 *     else
	 *         wp search-replace 'http://example.com' 'http://example.test' --recurse-objects --skip-columns=guid --skip-tables=wp_users
	 *     fi
	 *
	 * @param array<string> $args Positional arguments.
	 * @param array{'old'?: string, 'new'?: string, 'dry-run'?: bool, 'network'?: bool, 'all-tables-with-prefix'?: bool, 'all-tables'?: bool, 'export'?: bool|string, 'export_insert_size'?: string, 'skip-tables'?: string, 'skip-columns'?: string, 'include-columns'?: string, 'precise'?: bool, 'recurse-objects'?: bool, 'verbose'?: bool, 'regex'?: bool, 'regex-flags'?: string, 'regex-delimiter'?: string, 'regex-limit'?: string, 'format': string, 'report'?: bool, 'report-changed-only'?: bool, 'log'?: bool|string, 'before_context'?: string, 'after_context'?: string} $assoc_args Associative arguments.
	 * @return void
	 */
	public function __invoke( $args, $assoc_args ) {
		global $wpdb;

		// Support --old and --new flags as an alternative to positional arguments.
		// This allows users to search/replace strings that start with '--'.
		$old_flag = Utils\get_flag_value( $assoc_args, 'old' );
		$new_flag = Utils\get_flag_value( $assoc_args, 'new' );

		// Check if both flags and positional arguments are provided.
		$both_flags_provided = null !== $old_flag && null !== $new_flag;
		$has_positional_args = ! empty( $args );
		if ( $both_flags_provided && $has_positional_args ) {
			WP_CLI::error( 'Cannot use both positional arguments and --old/--new flags. Please use one method or the other.' );
		}

		// Determine old and new values.
		$old = null !== $old_flag ? $old_flag : array_shift( $args );
		$new = null !== $new_flag ? $new_flag : array_shift( $args );

		// Validate that both old and new values are provided and not empty.
		$flag_note = "\n\nNote: If your search or replacement string starts with '--', use the flag syntax instead:"
			. "\n  wp search-replace --old='--text' --new='replacement'";
		if ( null === $old || '' === $old ) {
			// new value is allowed to be empty.
			$error_msg = null === $new
				? 'Please provide both <old> and <new> arguments.'
				: 'Please provide the <old> argument.';
			WP_CLI::error( $error_msg . $flag_note );
		}
		if ( null === $new ) {
			WP_CLI::error( 'Please provide the <new> argument.' . $flag_note );
		}

		$total                 = 0;
		$report                = array();
		$this->dry_run         = Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$php_only              = Utils\get_flag_value( $assoc_args, 'precise', false );
		$this->recurse_objects = Utils\get_flag_value( $assoc_args, 'recurse-objects', true );
		$this->verbose         = Utils\get_flag_value( $assoc_args, 'verbose', false );
		$this->format          = Utils\get_flag_value( $assoc_args, 'format' );
		$this->regex           = Utils\get_flag_value( $assoc_args, 'regex', false );

		$default_regex_delimiter = false;

		if ( null !== $this->regex ) {
			$this->regex_flags     = Utils\get_flag_value( $assoc_args, 'regex-flags', '' );
			$this->regex_delimiter = Utils\get_flag_value( $assoc_args, 'regex-delimiter', '' );
			if ( '' === $this->regex_delimiter ) {
				$this->regex_delimiter   = chr( 1 );
				$default_regex_delimiter = true;
			}
		}

		$regex_limit = Utils\get_flag_value( $assoc_args, 'regex-limit' );
		if ( null !== $regex_limit ) {
			if ( ! preg_match( '/^(?:[0-9]+|-1)$/', $regex_limit ) || 0 === (int) $regex_limit ) {
				WP_CLI::error( '`--regex-limit` expects a non-zero positive integer or -1.' );
			}
			$this->regex_limit = (int) $regex_limit;
		}

		if ( ! empty( $this->regex ) ) {
			if ( '' === $this->regex_delimiter ) {
				$this->regex_delimiter = chr( 1 );
			}
			$search_regex  = $this->regex_delimiter;
			$search_regex .= $old;
			$search_regex .= $this->regex_delimiter;
			$search_regex .= $this->regex_flags;

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Preventing a warning when testing the regex.
			if ( false === @preg_match( $search_regex, '' ) ) {
				$error              = error_get_last();
				$preg_error_message = ! empty( $error ) ? "\n{$error['message']}." : '';
				if ( $default_regex_delimiter ) {
					$flags_msg = $this->regex_flags ? "flags '$this->regex_flags'" : 'no flags';
					$msg       = "The regex pattern '$old' with default delimiter 'chr(1)' and {$flags_msg} fails.";
				} else {
					$msg = "The regex '$search_regex' fails.";
				}
				WP_CLI::error( $msg . $preg_error_message );
			}
		}

		$this->skip_columns    = explode( ',', Utils\get_flag_value( $assoc_args, 'skip-columns', '' ) );
		$this->skip_tables     = explode( ',', Utils\get_flag_value( $assoc_args, 'skip-tables', '' ) );
		$this->include_columns = array_filter( explode( ',', Utils\get_flag_value( $assoc_args, 'include-columns', '' ) ) );

		if ( $old === $new && ! $this->regex ) {
			WP_CLI::warning( "Replacement value '{$old}' is identical to search value '{$new}'. Skipping operation." );
			WP_CLI::halt( 0 );
		}

		$resolve_stream = [ \WP_CLI\Loggers\Base::class, 'resolve_stream' ];
		/** @var resource $stdout_handle */
		$stdout_handle = is_callable( $resolve_stream )
			? call_user_func( $resolve_stream, STDOUT )
			: STDOUT;

		$export = Utils\get_flag_value( $assoc_args, 'export' );
		if ( null !== $export && false !== $export ) {
			if ( $this->dry_run ) {
				WP_CLI::error( 'You cannot supply --dry-run and --export at the same time.' );
			}
			$export_insert_size = Utils\get_flag_value( $assoc_args, 'export_insert_size', 50 );
			// phpcs:ignore Universal.Operators.StrictComparisons.LooseEqual -- See the code, this is deliberate.
			if ( ! ( (int) $export_insert_size == $export_insert_size && $export_insert_size > 0 ) ) {
				WP_CLI::error( '`--export_insert_size` expects a positive integer.' );
			}
			$this->export_insert_size = (int) $export_insert_size;
			if ( true === $export ) {
				$this->export_handle = $stdout_handle;
				$this->verbose       = false;
			} else {
				$this->export_handle = @fopen( $export, 'w' );
				if ( false === $this->export_handle ) {
					$error = error_get_last();
					WP_CLI::error( sprintf( 'Unable to open export file "%s" for writing: %s.', $export, $error['message'] ?? '(unknown error)' ) );
				}
			}
			$php_only = true;
		}

		$log = Utils\get_flag_value( $assoc_args, 'log' );
		if ( null !== $log && false !== $log ) {
			if ( true === $log || '-' === $log ) {
				$this->log_handle = $stdout_handle;
			} else {
				$this->log_handle = @fopen( $log, 'w' );
				if ( false === $this->log_handle ) {
					$error = error_get_last();
					WP_CLI::error( sprintf( 'Unable to open log file "%s" for writing: %s.', $log, $error['message'] ?? '(unknown error)' ) );
				}
			}

			$before_context = Utils\get_flag_value( $assoc_args, 'before_context' );
			if ( null !== $before_context && preg_match( '/^[0-9]+$/', $before_context ) ) {
				$this->log_before_context = (int) $before_context;
			}

			$after_context = Utils\get_flag_value( $assoc_args, 'after_context' );
			if ( null !== $after_context && preg_match( '/^[0-9]+$/', $after_context ) ) {
				$this->log_after_context = (int) $after_context;
			}

			$log_prefixes = getenv( 'WP_CLI_SEARCH_REPLACE_LOG_PREFIXES' );
			if ( false !== $log_prefixes && preg_match( '/^([^,]*),([^,]*)$/', $log_prefixes, $matches ) ) {
				$this->log_prefixes = array( $matches[1], $matches[2] );
			}

			if ( $stdout_handle === $this->log_handle ) {
				$default_log_colors = array(
					'log_table_column_id' => '%B',
					'log_old'             => '%R',
					'log_new'             => '%G',
				);
			} else {
				$default_log_colors = array(
					'log_table_column_id' => '',
					'log_old'             => '',
					'log_new'             => '',
				);
			}

			$log_colors = getenv( 'WP_CLI_SEARCH_REPLACE_LOG_COLORS' );
			if ( false !== $log_colors && preg_match( '/^([^,]*),([^,]*),([^,]*)$/', $log_colors, $matches ) ) {
				$default_log_colors = array(
					'log_table_column_id' => $matches[1],
					'log_old'             => $matches[2],
					'log_new'             => $matches[3],
				);
			}

			$this->log_colors   = $this->get_colors( $assoc_args, $default_log_colors );
			$this->log_encoding = 0 === strpos( $wpdb->charset, 'utf8' ) ? 'UTF-8' : false;
		}

		$this->report = Utils\get_flag_value( $assoc_args, 'report', true );
		// Defaults to true if logging, else defaults to false.
		$this->report_changed_only = Utils\get_flag_value( $assoc_args, 'report-changed-only', null !== $this->log_handle );

		if ( $this->regex_flags ) {
			$php_only = true;
		}

		// never mess with hashed passwords
		$this->skip_columns[] = 'user_pass';

		// Get table names based on leftover $args or supplied $assoc_args
		$tables = Utils\wp_get_table_names( $args, $assoc_args );

		// Identify views so they can be skipped; views are dynamic and cannot be directly modified.
		// The SQLite integration drop-in does not support SHOW FULL TABLES and WordPress
		// on SQLite does not use views, so skip the views query entirely.
		if ( 'sqlite' === Utils\get_db_type() ) {
			$view_set = array();
		} else {
			$views_args               = $assoc_args;
			$views_args['views-only'] = true;
			$views                    = Utils\wp_get_table_names( [], $views_args );
			$view_set                 = array_flip( array_intersect( $views, $tables ) );
		}

		foreach ( $tables as $table ) {
			foreach ( $this->skip_tables as $skip_table ) {
				if ( fnmatch( $skip_table, $table ) ) {
					continue 2;
				}
			}

			if ( isset( $view_set[ $table ] ) ) {
				if ( $this->report && ! $this->report_changed_only ) {
					$report[] = array( $table, '', 'skipped (view)', '' );
				}
				continue;
			}

			$table_sql = self::esc_sql_ident( $table );

			if ( $this->export_handle ) {
				fwrite( $this->export_handle, "\nDROP TABLE IF EXISTS $table_sql;\n" );

				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- escaped through self::esc_sql_ident
				$row = $wpdb->get_row( "SHOW CREATE TABLE $table_sql", ARRAY_N );

				fwrite( $this->export_handle, $row[1] . ";\n" );
				list( $table_report, $total_rows ) = $this->php_export_table( $table, $old, $new );
				if ( $this->report ) {
					$report = array_merge( $report, $table_report );
				}
				$total += $total_rows;
				// Don't perform replacements on the actual database
				continue;
			}

			list( $primary_keys, $columns, $all_columns, $enum_set_primary_keys ) = self::get_columns( $table );

			// since we'll be updating one row at a time,
			// we need a primary key to identify the row
			if ( empty( $primary_keys ) ) {

				// wasn't updated, so skip to the next table
				if ( $this->report_changed_only ) {
					continue;
				}
				if ( $this->report ) {
					$report[] = array( $table, '', 'skipped', '' );
				} else {
					WP_CLI::warning( $all_columns ? "No primary keys for table '$table'." : "No such table '$table'." );
				}
				continue;
			}

			$columns = array_values(
				array_filter(
					$columns,
					function ( $col ) use ( $table ) {
						return $this->is_column_searched( $table, $col );
					}
				)
			);

			// Gather what the per-column handling needs for all columns in a single table scan,
			// instead of scanning the table several times for every column.
			$column_stats = null;
			if ( ! $this->regex && ! $this->verbose ) {
				$column_stats = self::get_column_stats( $table, $columns, $old );
			}

			$stats_outdated = false;
			$has_triggers   = null;

			foreach ( $columns as $i => $col ) {

				if ( $this->verbose && 'count' !== $this->format ) {
					$this->start_time = microtime( true );
					WP_CLI::log( sprintf( 'Checking: %s.%s', $table, $col ) );
				}

				// A write to one column can change others in the same table, through a trigger.
				// Only re-scan the remaining columns when the table actually has triggers.
				if ( $stats_outdated && null !== $column_stats ) {
					if ( null === $has_triggers ) {
						$has_triggers = self::table_has_triggers( $table );
					}
					if ( $has_triggers ) {
						$column_stats = self::get_column_stats( $table, array_slice( $columns, $i ), $old );
					}
					$stats_outdated = false;
				}

				$serial_row = false;
				$stats      = null !== $column_stats && isset( $column_stats[ $col ] ) ? $column_stats[ $col ] : null;

				if ( null !== $stats ) {
					if ( ! $php_only && ! $this->regex && $stats['serialized'] ) {
						$serial_row = true;
					} elseif ( ! $php_only && ! $this->regex ) {
						$serial_row = null;
					}
				} elseif ( ! $php_only && ! $this->regex ) {
					$col_sql          = self::esc_sql_ident( $col );
					$wpdb->last_error = '';

					// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- escaped through self::esc_sql_ident
					$serial_row = $wpdb->get_row( "SELECT * FROM $table_sql WHERE $col_sql REGEXP '^[aiOs]:[1-9]' LIMIT 1" );

					// When the regex triggers an error, we should fall back to PHP
					if ( false !== strpos( $wpdb->last_error, 'ERROR 1139' ) ) {
						$serial_row = true;
					}
				}

				if ( $php_only || $this->regex || null !== $serial_row ) {
					$type = 'PHP';
					// Nothing to replace in a column without matches.
					$count = null !== $stats && 0 === $stats['matches'] ? 0 : $this->php_handle_col( $col, $primary_keys, $table, $old, $new, $enum_set_primary_keys );
				} else {
					$type = 'SQL';
					if ( null !== $stats && ( 0 === $stats['matches'] || ( $this->dry_run && ! $this->log_handle ) ) ) {
						// The dry run count is the number of matching rows, which is already known.
						$count = $stats['matches'];
					} else {
						$count = $this->sql_handle_col( $col, $primary_keys, $table, $old, $new, $stats['matches'] ?? null );
					}
				}

				if ( $count && ! $this->dry_run ) {
					$stats_outdated = true;
				}

				if ( $this->report && ( $count || ! $this->report_changed_only ) ) {
					$report[] = array( $table, $col, (string) $count, $type );
				}

				$total += $count;
			}
		}

		if ( $this->export_handle && $stdout_handle !== $this->export_handle ) {
			fclose( $this->export_handle );
		}

		// Only informational output after this point
		if ( WP_CLI::get_config( 'quiet' ) || $stdout_handle === $this->export_handle ) {
			return;
		}

		if ( 'count' === $this->format ) {
			WP_CLI::line( (string) $total );
			return;
		}

		if ( $this->report && ! empty( $report ) ) {
			$table = new Table();
			$table->setHeaders( array( 'Table', 'Column', 'Replacements', 'Type' ) );
			$table->setRows( $report );
			$table->display();
		}

		if ( ! $this->dry_run ) {
			if ( ! empty( $assoc_args['export'] ) ) {
				$success_message = 1 === $total ? "Made 1 replacement and exported to {$assoc_args['export']}." : "Made {$total} replacements and exported to {$assoc_args['export']}.";
			} else {
				$success_message = 1 === $total ? 'Made 1 replacement.' : "Made $total replacements.";
				if ( $total && 'Default' !== Utils\wp_get_cache_type() ) {
					$success_message .= ' Please remember to flush your persistent object cache with `wp cache flush`.';
				}
			}
			WP_CLI::success( $success_message );
		} else {
			$success_message = ( 1 === $total ) ? '%d replacement to be made.' : '%d replacements to be made.';
			WP_CLI::success( sprintf( $success_message, $total ) );
		}
	}

	/**
	 * @param string $table Table name.
	 * @param string $old   Old value to match.
	 * @param string $new   New value to replace the old value with.
	 * @return array{0: list<array{0: string, 1: string, 2: string, 3: string}>, 1: int}
	 */
	private function php_export_table( $table, $old, $new ) {
		list( $primary_keys, , $all_columns ) = self::get_columns( $table );

		$chunk_size = getenv( 'BEHAT_RUN' ) ? 10 : 1000;
		$args       = array(
			'table'      => $table,
			'fields'     => $all_columns,
			'chunk_size' => $chunk_size,
		);

		$replacer   = new SearchReplacer( $old, $new, $this->recurse_objects, $this->regex, $this->regex_flags, $this->regex_delimiter, false, $this->regex_limit );
		$col_counts = array_fill_keys( $all_columns, 0 );
		if ( $this->verbose && 'table' === $this->format ) {
			$this->start_time = microtime( true );
			WP_CLI::log( sprintf( 'Checking: %s', $table ) );
		}

		$rows = array();
		foreach ( new Iterators\Table( $args ) as $row ) {
			$row_fields = array();
			foreach ( $all_columns as $col ) {
				$value = $row->$col;
				if ( $value
					&& ! in_array( $col, $primary_keys, true )
					&& ! in_array( $col, $this->skip_columns, true )
					&& ! in_array( $table . '.' . $col, $this->skip_columns, true )
					&& ( empty( $this->include_columns ) || in_array( $col, $this->include_columns, true ) || in_array( $table . '.' . $col, $this->include_columns, true ) )
				) {
					$new_value = $replacer->run( $value );
					if ( $new_value !== $value ) {
						++$col_counts[ $col ];
						$value = $new_value;
					}
				}
				$row_fields[ $col ] = $value;
			}
			$rows[] = $row_fields;
		}
		$this->write_sql_row_fields( $table, $rows );

		$table_report = array();
		$total_rows   = 0;
		$total_cols   = 0;
		foreach ( $col_counts as $col => $col_count ) {
			if ( $this->report && ( $col_count || ! $this->report_changed_only ) ) {
				$table_report[] = array( $table, $col, (string) $col_count, 'PHP' );
			}
			if ( $col_count ) {
				++$total_cols;
				$total_rows += $col_count;
			}
		}

		if ( $this->verbose && 'table' === $this->format ) {
			$time = round( microtime( true ) - $this->start_time, 3 );
			WP_CLI::log( sprintf( '%d columns and %d total rows affected using PHP (in %ss).', $total_cols, $total_rows, $time ) );
		}

		return array( $table_report, $total_rows );
	}

	/**
	 * @param string       $col          Column name.
	 * @param list<string> $primary_keys Primary key column names.
	 * @param string       $table        Table name.
	 * @param string       $old          Old value to match.
	 * @param string       $new          New value to replace the old value with.
	 * @param int|null     $match_count  Optional precomputed count of matching rows.
	 * @return int Number of affected rows.
	 */
	private function sql_handle_col( $col, $primary_keys, $table, $old, $new, $match_count = null ) {
		global $wpdb;

		$table_sql = self::esc_sql_ident( $table );
		$col_sql   = self::esc_sql_ident( $col );
		$old_json  = self::json_encode_strip_quotes( $old );
		$new_json  = self::json_encode_strip_quotes( $new );
		$has_json  = $old_json !== $old;

		$count = 0;
		if ( $this->log_handle ) {
			$count = $this->log_sql_diff( $col, $primary_keys, $table, $old, $new );
			if ( $has_json ) {
				$this->log_sql_diff( $col, $primary_keys, $table, $old_json, $new_json );
			}
		}

		if ( $this->dry_run ) {
			if ( null !== $match_count ) {
				$count = $match_count;
			} elseif ( $has_json ) {
				// Single query with OR to avoid counting rows that match both forms twice.
				$sql = "SELECT COUNT($col_sql) FROM $table_sql WHERE $col_sql"
					. $wpdb->prepare( ' LIKE BINARY %s', '%' . self::esc_like( $old ) . '%' )
					. " OR $col_sql"
					. $wpdb->prepare( ' LIKE BINARY %s;', '%' . self::esc_like( $old_json ) . '%' );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers escaped through self::esc_sql_ident, values prepared above
				$count = (int) $wpdb->get_var( $sql );
			} elseif ( ! $this->log_handle ) {
				$sql = "SELECT COUNT($col_sql) FROM $table_sql WHERE $col_sql"
					. $wpdb->prepare( ' LIKE BINARY %s;', '%' . self::esc_like( $old ) . '%' );
				// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers escaped through self::esc_sql_ident, value prepared above
				$count = (int) $wpdb->get_var( $sql );
			}
		} else {
			$new_value_sql = "REPLACE($col_sql" . $wpdb->prepare( ', %s, %s)', $old, $new );
			if ( $has_json ) {
				// Single nested REPLACE handles both plain and JSON-encoded forms in one pass.
				$new_value_sql = "REPLACE($new_value_sql" . $wpdb->prepare( ', %s, %s)', $old_json, $new_json );
			}

			// WordPress disables the strict SQL mode, so MySQL would cut off values that no longer fit.
			$too_long_sql = '';
			$too_long     = 0;
			if ( strlen( $new ) > strlen( $old ) || strlen( $new_json ) > strlen( $old_json ) ) {
				$too_long_sql = self::get_too_long_condition( $table, $col, $new_value_sql );
			}
			if ( '' !== $too_long_sql ) {
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- identifiers escaped through self::esc_sql_ident, values prepared above
				$too_long = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $table_sql WHERE $too_long_sql" );
			}

			$sql = "UPDATE $table_sql SET $col_sql = $new_value_sql";
			if ( $too_long > 0 ) {
				$sql .= " WHERE NOT ( $too_long_sql )";
			}
			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers escaped through self::esc_sql_ident, values prepared above
			$count = (int) $wpdb->query( $sql );
			if ( $wpdb->last_error ) {
				WP_CLI::warning( sprintf( "Error updating column '%s' in table '%s': %s", $col, $table, $wpdb->last_error ) );
			} elseif ( $too_long > 0 ) {
				WP_CLI::warning(
					sprintf(
						1 === $too_long
							? "Skipped %d row in column '%s' of table '%s', as the new value is too long for the column."
							: "Skipped %d rows in column '%s' of table '%s', as the new values are too long for the column.",
						$too_long,
						$col,
						$table
					)
				);
			}
		}

		if ( $this->verbose && 'table' === $this->format ) {
			$time = round( microtime( true ) - $this->start_time, 3 );
			WP_CLI::log( sprintf( '%d rows affected using SQL (in %ss).', $count, $time ) );
		}
		return $count;
	}

	/**
	 * Builds an SQL condition for the rows whose new value does not fit in the column.
	 *
	 * @param string $table         Table name.
	 * @param string $col           Column name.
	 * @param string $new_value_sql SQL expression for the new value.
	 * @return string The condition, or an empty string if there is no limit to check.
	 */
	private static function get_too_long_condition( $table, $col, $new_value_sql ) {
		global $wpdb;

		$max_length = $wpdb->get_col_length( $table, $col );

		// LONGTEXT columns are as good as unlimited, and often large, so don't scan them.
		if ( ! is_array( $max_length ) || ! is_int( $max_length['length'] ) || $max_length['length'] >= 4294967295 ) {
			return '';
		}

		$length_function = 'char' === $max_length['type'] ? 'CHAR_LENGTH' : 'LENGTH';

		return "$length_function($new_value_sql) > " . $max_length['length'];
	}

	/**
	 * @param string       $col                   Column name.
	 * @param list<string> $primary_keys          Primary key column names.
	 * @param string       $table                 Table name.
	 * @param string       $old                   Old value to match.
	 * @param string       $new                   New value to replace the old value with.
	 * @param list<string> $enum_set_primary_keys Primary key column names of type ENUM or SET.
	 * @return int Number of affected rows.
	 */
	private function php_handle_col( $col, $primary_keys, $table, $old, $new, $enum_set_primary_keys = array() ) {
		global $wpdb;

		$count    = 0;
		$replacer = new SearchReplacer( $old, $new, $this->recurse_objects, $this->regex, $this->regex_flags, $this->regex_delimiter, null !== $this->log_handle, $this->regex_limit );

		$table_sql = self::esc_sql_ident( $table );
		$col_sql   = self::esc_sql_ident( $col );

		$base_key_condition = '';
		$where_key          = '';
		if ( ! $this->regex ) {
			$old_json           = self::json_encode_strip_quotes( $old );
			$base_key_condition = "$col_sql" . $wpdb->prepare( ' LIKE BINARY %s', '%' . self::esc_like( $old ) . '%' );
			if ( $old_json !== $old ) {
				$base_key_condition = "( $base_key_condition OR $col_sql" . $wpdb->prepare( ' LIKE BINARY %s', '%' . self::esc_like( $old_json ) . '%' ) . ' )';
			}
			$where_key = "WHERE $base_key_condition";
		}

		// Use CONCAT() for ENUM/SET primary keys so ORDER BY and cursor comparisons
		// both use string order rather than mixing declaration-index order with string comparison.
		$enum_set_primary_keys = array_flip( $enum_set_primary_keys );
		$escaped_primary_keys  = self::esc_sql_ident( $primary_keys );
		$primary_keys_sql      = implode( ',', $escaped_primary_keys );
		$order_by_keys         = array_map(
			static function ( $key, $escaped_key ) use ( $enum_set_primary_keys ) {
				if ( isset( $enum_set_primary_keys[ $key ] ) ) {
					return "CONCAT({$escaped_key}) ASC";
				}
				return "{$escaped_key} ASC";
			},
			$primary_keys,
			$escaped_primary_keys
		);
		$order_by_sql          = 'ORDER BY ' . implode( ',', $order_by_keys );
		$limit                 = 500;
		$inline_max_bytes      = 16384; // 16 KiB inline fetch threshold to avoid N+1 SELECT queries while bounding memory.
		$tx_max_row_bytes      = 262144; // 256 KiB single-row cap for batched transaction writes.
		$tx_max_batch_bytes    = 2097152; // 2 MiB cumulative writeset cap per transaction batch.
		$can_use_tx            = ! $this->dry_run && self::can_start_transaction();
		$pk_count              = count( $primary_keys );
		$inline_select_cols    = "{$primary_keys_sql}, CASE WHEN LENGTH({$col_sql}) <= {$inline_max_bytes} THEN {$col_sql} ELSE NULL END, LENGTH({$col_sql})";

		// 2 errors:
		// - WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- escaped through self::esc_sql_ident
		// - WordPress.CodeAnalysis.AssignmentInCondition -- no reason to do copy-paste for a single valid assignment in while
		// phpcs:ignore
		while ( $rows = $wpdb->get_results( "SELECT {$inline_select_cols} FROM {$table_sql} {$where_key} {$order_by_sql} LIMIT {$limit}", ARRAY_N ) ) {
			$in_transaction = false;
			$tx_thread_id   = 0;
			$tx_batch       = array();
			$tx_bytes       = 0;

			try {
				foreach ( $rows as $row ) {
					$keys = new \stdClass();
					foreach ( $primary_keys as $pk_idx => $pk ) {
						$keys->{ $pk } = $row[ $pk_idx ];
					}

					$col_len = $row[ $pk_count + 1 ];
					if ( null === $col_len ) {
						$col_value = null;
					} elseif ( (int) $col_len <= $inline_max_bytes ) {
						$col_value = $row[ $pk_count ];
					} else {
						$where_sql = '';
						/** @var array<string, string> $key_pairs */
						$key_pairs = (array) $keys;
						foreach ( $key_pairs as $k => $v ) {
							if ( '' !== $where_sql ) {
								$where_sql .= ' AND ';
							}
							$where_sql .= self::esc_sql_ident( $k ) . ' = ' . self::esc_sql_value( $v );
						}

						// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- escaped through self::esc_sql_ident
						$col_value = $wpdb->get_var( "SELECT {$col_sql} FROM {$table_sql} WHERE {$where_sql}" );
					}

					if ( '' === $col_value || null === $col_value ) {
						continue;
					}

					$value = $replacer->run( $col_value );

					if ( $value === $col_value ) {
						continue;
					}

					// In case a needed re-serialization was unsuccessful, we should not update the value,
					// as this implies we hit an exception while processing.
					if ( gettype( $value ) !== gettype( $col_value ) ) {
						continue;
					}

					if ( $this->log_handle ) {
						$this->log_php_diff( $col, $keys, $table, $old, $new, $replacer->get_log_data() );
						$replacer->clear_log_data();
					}

					// If we've already seen an update error for this table/column and are not in dry-run,
					// skip further attempts to avoid repeated failures and noisy warnings.
					if ( ! $this->dry_run && ! empty( $this->update_error_columns[ $table ][ $col ] ) ) {
						continue;
					}

					if ( $this->dry_run ) {
						// In dry-run mode, count replacements once a change has been detected.
						++$count;
					} else {
						$update_where = array();
						foreach ( (array) $keys as $k => $v ) {
							$update_where[ $k ] = $v;
						}
						$update_where_format = self::build_where_format( $update_where );

						$val_bytes = is_string( $value ) ? strlen( $value ) : 0;

						// Keep transaction writesets bounded: flush before an oversized row or when the byte cap is reached.
						if ( $in_transaction && ( $val_bytes > $tx_max_row_bytes || ( $tx_bytes + $val_bytes ) > $tx_max_batch_bytes ) ) {
							$count         += $this->commit_or_replay_batch( $table, $col, $tx_batch, $tx_thread_id );
							$in_transaction = false;
							$tx_thread_id   = 0;
							$tx_batch       = array();
							$tx_bytes       = 0;
							if ( ! empty( $this->update_error_columns[ $table ][ $col ] ) ) {
								continue;
							}
						}

						if ( $can_use_tx && $val_bytes <= $tx_max_row_bytes && ! $in_transaction ) {
							if ( false !== $wpdb->query( 'START TRANSACTION' ) ) {
								$tx_thread_id = self::get_mysqli_thread_id();
								if ( 0 !== $tx_thread_id ) {
									$in_transaction = true;
								} else {
									$wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
								}
							}
						}

						$result = $wpdb->update( $table, array( $col => $value ), $update_where, null, $update_where_format );

						if ( $in_transaction ) {
							$current_thread_id = self::get_mysqli_thread_id();
							$reconnected       = ( 0 !== $tx_thread_id && $current_thread_id !== $tx_thread_id );

							if ( false === $result || $reconnected ) {
								// A deadlock (1213), error, or reconnect (2006) may have rolled back earlier rows
								// in the open transaction. Roll back on the current session if intact, then replay
								// the uncommitted batch row-by-row in autocommit mode so writes and counts stay exact.
								if ( ! $reconnected ) {
									$wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
								}
								$in_transaction = false;
								$tx_thread_id   = 0;

								$replay = $tx_batch;
								if ( false === $result ) {
									$replay[] = array( $update_where, $value, $col_value );
								} else {
									// Reconnected: server rolled back $tx_batch, while the current update already
									// succeeded in autocommit on the fresh connection.
									++$count;
								}
								$tx_batch = array();
								$tx_bytes = 0;

								$count += $this->replay_updates_autocommit( $table, $col, $replay );
								continue;
							}

							$tx_batch[] = array( $update_where, $value, $col_value );
							$tx_bytes  += $val_bytes;
						} else {
							if ( false === $result ) {
								$this->record_update_error( $table, $col );
								continue;
							}

							++$count;
						}
					}
				}

				if ( $in_transaction ) {
					$count += $this->commit_or_replay_batch( $table, $col, $tx_batch, $tx_thread_id );
				}
			} catch ( \Throwable $e ) {
				if ( $in_transaction ) {
					$wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
				}
				throw $e;
			}

			if ( count( $rows ) < $limit ) {
				break;
			}

			// Because we are ordering by primary keys from least to greatest,
			// we can exclude previous chunks from consideration by adding greater-than conditions
			// to insist the next chunk's keys must be greater than the last of this chunk's keys.
			$last_row            = end( $rows );
			$next_key_conditions = array();

			// NOTE: For a composite key (X, Y, Z), selecting the next rows requires the following conditions:
			// ( X = lastX AND Y = lastY AND Z > lastZ ) OR
			// ( X = lastX AND Y > lastY ) OR
			// ( X > lastX )
			for ( $last_key_index = count( $primary_keys ) - 1; $last_key_index >= 0; $last_key_index-- ) {
				$next_key_subconditions = array();

				for ( $i = 0; $i <= $last_key_index; $i++ ) {
					$k = $primary_keys[ $i ];
					/** @var string $v */
					$v = $last_row[ $i ];

					$key_expr  = self::esc_sql_ident( $k );
					$key_value = self::esc_sql_value( $v );
					if ( isset( $enum_set_primary_keys[ $k ] ) ) {
						$key_expr = 'CONCAT(' . $key_expr . ')';
					}

					if ( $i < $last_key_index ) {
						$next_key_subconditions[] = $key_expr . ' = ' . $key_value;
					} else {
						$next_key_subconditions[] = $key_expr . ' > ' . $key_value;
					}
				}

				$next_key_conditions[] = '( ' . implode( ' AND ', $next_key_subconditions ) . ' )';
			}

			$where_key_conditions = array();
			if ( $base_key_condition ) {
				$where_key_conditions[] = $base_key_condition;
			}
			$where_key_conditions[] = '( ' . implode( ' OR ', $next_key_conditions ) . ' )';

			$where_key = 'WHERE ' . implode( ' AND ', $where_key_conditions );
		}

		if ( $this->verbose && 'table' === $this->format ) {
			$time = round( microtime( true ) - $this->start_time, 3 );
			WP_CLI::log( sprintf( '%d rows affected using PHP (in %ss).', $count, $time ) );
		}

		return $count;
	}

	/**
	 * @param string                     $table Table name.
	 * @param list<array<string, mixed>> $rows  Rows to write as SQL INSERT statements.
	 * @return void
	 */
	private function write_sql_row_fields( $table, $rows ) {
		global $wpdb;

		if ( empty( $rows ) || ! $this->export_handle ) {
			return;
		}

		$table_sql = self::esc_sql_ident( $table );

		$insert  = "INSERT INTO $table_sql (";
		$insert .= join( ', ', self::esc_sql_ident( array_keys( $rows[0] ) ) );
		$insert .= ') VALUES ';
		$insert .= "\n";

		$sql    = '';
		$values = array();

		$index              = 1;
		$count              = count( $rows );
		$export_insert_size = $this->export_insert_size;

		foreach ( $rows as $row_fields ) {
			$subs = array();

			foreach ( $row_fields as $field_value ) {
				if ( null === $field_value ) {
					$subs[] = 'NULL';
				} else {
					$subs[]   = '%s';
					$values[] = $field_value;
				}
			}

			$sql .= '(' . join( ', ', $subs ) . ')';

			// Add new insert statement if needed. Before this we close the previous with semicolon and write statement to sql-file.
			// "Statement break" is needed:
			//      1. When the loop is running every nth time (where n is insert statement size, $export_insert_size).
			//          $index % $export_insert_size == 0
			//      2. Or when the loop is running last time
			//          $index == $count
			if ( 0 === $index % $export_insert_size || $index === $count ) {
				$sql .= ";\n";

				if ( ! empty( $values ) ) {
					$sql = $wpdb->remove_placeholder_escape( $wpdb->prepare( $sql, $values ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- verified inputs above
				}

				fwrite( $this->export_handle, $insert . $sql );

				// If there is still rows to loop, reset $sql and $values variables.
				if ( $count > $index ) {
					$sql    = '';
					$values = array();
				}
			} else { // Otherwise just add comma and new line
				$sql .= ",\n";
			}

			++$index;
		}
	}

	/**
	 * @param string $table Table name.
	 * @return array{0: list<string>, 1: list<string>, 2: list<string>, 3: list<string>}
	 */
	private static function get_columns( $table ) {
		global $wpdb;

		$table_sql             = self::esc_sql_ident( $table );
		$primary_keys          = array();
		$text_columns          = array();
		$all_columns           = array();
		$enum_set_primary_keys = array();
		$suppress_errors       = $wpdb->suppress_errors();

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- escaped through self::esc_sql_ident
		$results = $wpdb->get_results( "DESCRIBE $table_sql" );

		if ( ! empty( $results ) ) {
			foreach ( $results as $col ) {
				if ( 'PRI' === $col->Key ) {
					$primary_keys[] = $col->Field;
					if ( preg_match( '/^(?:enum|set)\(/i', $col->Type ) ) {
						$enum_set_primary_keys[] = $col->Field;
					}
				}
				if ( self::is_text_col( $col->Type ) ) {
					$text_columns[] = $col->Field;
				}
				$all_columns[] = $col->Field;
			}
		}
		$wpdb->suppress_errors( $suppress_errors );
		return array( $primary_keys, $text_columns, $all_columns, $enum_set_primary_keys );
	}

	/**
	 * Whether a column is searched, given the --include-columns and --skip-columns options.
	 *
	 * @param string $table Table name.
	 * @param string $col   Column name.
	 * @return bool
	 */
	private function is_column_searched( $table, $col ) {
		if ( ! empty( $this->include_columns ) && ! in_array( $col, $this->include_columns, true ) && ! in_array( $table . '.' . $col, $this->include_columns, true ) ) {
			return false;
		}

		return ! in_array( $col, $this->skip_columns, true ) && ! in_array( $table . '.' . $col, $this->skip_columns, true );
	}

	/**
	 * Count the rows matching the search string and detect serialized data, for all given columns at once.
	 *
	 * The cost of these checks is dominated by reading the table, so doing them in one
	 * query rather than one or two queries per column makes large tables much faster.
	 *
	 * @param string       $table   Table name.
	 * @param list<string> $columns Column names.
	 * @param string       $old     Search string.
	 * @return array<string, array{matches: int, serialized: bool}>|null Stats per column, or null if they could not be determined.
	 */
	private static function get_column_stats( $table, $columns, $old ) {
		global $wpdb;

		if ( empty( $columns ) ) {
			return array();
		}

		$old_json = self::json_encode_strip_quotes( $old );
		$selects  = array();
		foreach ( $columns as $col ) {
			$col_sql = self::esc_sql_ident( $col );
			$match   = $col_sql . $wpdb->prepare( ' LIKE BINARY %s', '%' . self::esc_like( $old ) . '%' );
			if ( $old_json !== $old ) {
				$match = "( $match OR $col_sql" . $wpdb->prepare( ' LIKE BINARY %s', '%' . self::esc_like( $old_json ) . '%' ) . ' )';
			}
			$selects[] = "SUM( $match )";
			$selects[] = "MAX( $col_sql REGEXP '^[aiOs]:[1-9]' )";
		}

		$table_sql        = self::esc_sql_ident( $table );
		$wpdb->last_error = '';
		$suppress_errors  = $wpdb->suppress_errors();
		$sql              = 'SELECT ' . implode( ', ', $selects ) . " FROM $table_sql";
		/** @var list<int|string|null>|null $row */
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers escaped through self::esc_sql_ident, values prepared above
		$row = $wpdb->get_row( $sql, ARRAY_N );
		$wpdb->suppress_errors( $suppress_errors );

		// @phpstan-ignore booleanOr.leftAlwaysFalse (wpdb::get_row() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
		if ( $wpdb->last_error || ! is_array( $row ) ) {
			// E.g. the regex fails for some column; fall back to checking the columns one by one.
			$wpdb->last_error = '';
			return null;
		}

		$stats = array();
		foreach ( $columns as $i => $col ) {
			$stats[ $col ] = array(
				'matches'    => (int) $row[ 2 * $i ],
				'serialized' => (bool) $row[ 2 * $i + 1 ],
			);
		}

		return $stats;
	}

	/**
	 * @param string $type Column type from DESCRIBE.
	 * @return bool
	 */
	private static function is_text_col( $type ) {
		foreach ( array( 'text', 'varchar' ) as $token ) {
			if ( false !== stripos( $type, $token ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * @param string $old Text to escape for use in a LIKE clause.
	 * @return string
	 */
	private static function esc_like( $old ) {
		global $wpdb;

		return $wpdb->esc_like( $old );
	}

	/**
	 * Returns the JSON-encoded representation of a string with the surrounding quotes stripped.
	 * This is used to also handle values stored as raw JSON in the database (e.g. WordPress font data).
	 * Returns the original string unchanged if JSON encoding fails (e.g. invalid UTF-8).
	 *
	 * @param string $str The string to encode.
	 * @return string The JSON-encoded string without surrounding quotes, or the original string on failure.
	 */
	public static function json_encode_strip_quotes( $str ) {
		$encoded = json_encode( $str ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode
		return false !== $encoded ? substr( $encoded, 1, -1 ) : $str;
	}

	/**
	 * Records a single update error warning per table/column.
	 *
	 * @param string $table Table name.
	 * @param string $col   Column name.
	 * @return void
	 */
	private function record_update_error( $table, $col ) {
		global $wpdb;

		if ( empty( $this->update_error_columns[ $table ][ $col ] ) ) {
			$this->update_error_columns[ $table ][ $col ] = true;
			if ( $wpdb->last_error ) {
				WP_CLI::warning( sprintf( "Error updating column '%s' in table '%s': %s", $col, $table, $wpdb->last_error ) );
			} else {
				WP_CLI::warning( sprintf( "Error updating column '%s' in table '%s'.", $col, $table ) );
			}
		}
	}

	/**
	 * Returns the active mysqli connection thread ID, or 0 if unavailable.
	 *
	 * @return int
	 */
	private static function get_mysqli_thread_id() {
		global $wpdb;

		if ( ! isset( $wpdb->dbh ) || ! ( $wpdb->dbh instanceof \mysqli ) ) {
			return 0;
		}

		return $wpdb->dbh->thread_id;
	}

	/**
	 * Builds a position-aligned `$where_format` array forcing `%s` for every column.
	 *
	 * WordPress defaults columns such as `ID` to `%d` in `$wpdb->field_types`, which makes
	 * MySQL compare text primary keys numerically (so `ID = 1` matches `'001'` and `'1abc'`)
	 * and ENUM/SET values by numeric index instead of string label.
	 *
	 * @param array<string, mixed> $where WHERE column/value pairs.
	 * @return array<int, string> Format list.
	 */
	private static function build_where_format( array $where ) {
		return array_fill( 0, count( $where ), '%s' );
	}

	/**
	 * Replays a batch of updates row-by-row in autocommit mode after a transaction rollback or reconnect.
	 *
	 * @param string                                                          $table     Table name.
	 * @param string                                                          $col       Column name.
	 * @param array<int, array{0: array<string, string>, 1: mixed, 2: mixed}> $batch     Pending updates `[ $where, $new_val, $old_val ]`.
	 * @param bool                                                            $match_old When true, restrict each UPDATE with `AND col = $old_val` (CAS) so already-committed rows are not rewritten.
	 * @return int Number of successfully applied updates.
	 */
	private function replay_updates_autocommit( $table, $col, array $batch, $match_old = false ) {
		global $wpdb;

		$applied = 0;
		foreach ( $batch as $item ) {
			if ( ! empty( $this->update_error_columns[ $table ][ $col ] ) ) {
				break;
			}
			$where = $item[0];
			if ( $match_old ) {
				$where[ $col ] = $item[2];
			}
			$where_format = self::build_where_format( $where );
			$res          = $wpdb->update( $table, array( $col => $item[1] ), $where, null, $where_format );
			if ( false === $res ) {
				$this->record_update_error( $table, $col );
				continue;
			}
			if ( $match_old && 0 === $res ) {
				// Row did not match the old value: count it only if the server had already committed `$new_val`.
				$where_sql = '';
				foreach ( $item[0] as $k => $v ) {
					if ( '' !== $where_sql ) {
						$where_sql .= ' AND ';
					}
					$where_sql .= self::esc_sql_ident( $k ) . ' = ' . self::esc_sql_value( $v );
				}
				$table_sql = self::esc_sql_ident( $table );
				$col_sql   = self::esc_sql_ident( $col );
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- escaped through self::esc_sql_ident/esc_sql_value
				$current = $wpdb->get_var( "SELECT {$col_sql} FROM {$table_sql} WHERE {$where_sql}" );
				if ( $current === $item[1] ) {
					++$applied;
				}
				continue;
			}
			++$applied;
		}

		return $applied;
	}

	/**
	 * Commits an open transaction batch if the mysqli session is intact, or replays in autocommit mode on failure.
	 *
	 * @param string                                                          $table        Table name.
	 * @param string                                                          $col          Column name.
	 * @param array<int, array{0: array<string, string>, 1: mixed, 2: mixed}> $batch        Pending updates `[ $where, $new_val, $old_val ]`.
	 * @param int                                                             $tx_thread_id Expected mysqli thread ID.
	 * @return int Number of committed updates.
	 */
	private function commit_or_replay_batch( $table, $col, array $batch, $tx_thread_id ) {
		global $wpdb;

		if ( empty( $batch ) ) {
			$wpdb->query( 'COMMIT AND NO CHAIN NO RELEASE' );
			return 0;
		}

		$current_thread_id = self::get_mysqli_thread_id();
		if ( 0 !== $tx_thread_id && $current_thread_id !== $tx_thread_id ) {
			// Reconnected BEFORE COMMIT was issued: server definitely rolled back the old transaction.
			return $this->replay_updates_autocommit( $table, $col, $batch );
		}

		$wpdb->last_error = '';
		$committed        = $wpdb->query( 'COMMIT AND NO CHAIN NO RELEASE' );
		$commit_errno     = ( isset( $wpdb->dbh ) && $wpdb->dbh instanceof \mysqli ) ? $wpdb->dbh->errno : 0;
		$reconnected      = ( 0 !== $tx_thread_id && self::get_mysqli_thread_id() !== $tx_thread_id );
		$ambiguous        = $reconnected || in_array( $commit_errno, array( 2006, 2013 ), true );

		if ( $ambiguous ) {
			// Connection dropped during COMMIT: the server may have applied the batch before disconnecting.
			// On tables that may have triggers, do not replay blindly to avoid firing triggers twice.
			if ( self::table_has_triggers( $table ) ) {
				// @phpstan-ignore ternary.alwaysFalse (wpdb::query() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
				$wpdb->last_error = $wpdb->last_error ?: 'Lost connection during COMMIT; batch outcome is unknown on a table that may have triggers.';
				$this->record_update_error( $table, $col );
				return 0;
			}
			// Verified trigger-free table: replay with CAS (`AND col = old_val`) so already-committed rows are untouched.
			return $this->replay_updates_autocommit( $table, $col, $batch, true );
		}

		// @phpstan-ignore notIdentical.alwaysFalse (wpdb::query() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
		if ( false === $committed || '' !== $wpdb->last_error ) {
			$wpdb->query( 'ROLLBACK AND NO CHAIN NO RELEASE' );
			return $this->replay_updates_autocommit( $table, $col, $batch );
		}

		return count( $batch );
	}

	/**
	 * Checks whether it is safe to start a MySQL transaction for chunked updates
	 * (mysqli driver active, standard autocommit mode, and no transaction currently active).
	 *
	 * @return bool
	 */
	private static function can_start_transaction() {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( ! isset( $wpdb->dbh ) || ! ( $wpdb->dbh instanceof \mysqli ) ) {
			return false;
		}

		$prev_suppress    = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$autocommit       = $wpdb->get_var( 'SELECT @@autocommit' );
		// @phpstan-ignore notIdentical.alwaysFalse (wpdb::get_var() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
		if ( '' !== $wpdb->last_error || '1' !== (string) $autocommit ) {
			$wpdb->last_error = '';
			$wpdb->suppress_errors( $prev_suppress );
			return false;
		}

		// Probe actual transaction state without implicitly committing: `SET TRANSACTION READ WRITE`
		// fails with MySQL/MariaDB error 1568 when a transaction is already active, while leaving
		// any caller-owned active transaction intact and uncommitted.
		$wpdb->last_error = '';
		$probe_ok         = ( false !== $wpdb->query( 'SET TRANSACTION READ WRITE' ) && '' === $wpdb->last_error ); // @phpstan-ignore identical.alwaysTrue (wpdb::query() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
		$wpdb->last_error = '';
		$wpdb->suppress_errors( $prev_suppress );

		return $probe_ok;
	}

	/**
	 * Checks whether a MySQL GRANT line grants ALL PRIVILEGES or TRIGGER on `*.*` or the target database.
	 *
	 * @param string $grant   Raw grant line from `SHOW GRANTS FOR CURRENT_USER()`.
	 * @param string $db_name Active WordPress database name.
	 * @return bool
	 */
	private static function grant_allows_trigger_visibility( $grant, $db_name ) {
		if ( ! preg_match( '/^\s*GRANT\s+(.+?)\s+ON\s+(.+?)\s+TO\s+/i', $grant, $matches ) ) {
			return false;
		}

		$has_priv = false;
		foreach ( explode( ',', $matches[1] ) as $priv ) {
			$priv = strtoupper( trim( $priv ) );
			if ( 'ALL PRIVILEGES' === $priv || 'TRIGGER' === $priv ) {
				$has_priv = true;
				break;
			}
		}

		if ( ! $has_priv ) {
			return false;
		}

		$target = trim( $matches[2] );
		if ( ! preg_match( '/^(?:`([^`]+)`|([^\s.`]+))\.(?:`([^`]+)`|([^\s.`]+))$/', $target, $target_matches ) ) {
			return false;
		}

		$grant_db  = isset( $target_matches[1] ) && '' !== $target_matches[1] ? $target_matches[1] : ( $target_matches[2] ?? '' );
		$grant_tbl = isset( $target_matches[3] ) && '' !== $target_matches[3] ? $target_matches[3] : ( $target_matches[4] ?? '' );

		if ( '*' !== $grant_tbl ) {
			return false;
		}

		if ( '*' === $grant_db ) {
			return true;
		}

		if ( '' === $db_name ) {
			return false;
		}

		// Convert MySQL DB-level grant wildcards (% and _, respecting \_ and \% escapes) to a regex.
		$regex = '/^';
		$len   = strlen( $grant_db );
		for ( $i = 0; $i < $len; $i++ ) {
			$ch = $grant_db[ $i ];
			if ( '\\' === $ch && ( $i + 1 ) < $len ) {
				++$i;
				$regex .= preg_quote( $grant_db[ $i ], '/' );
			} elseif ( '%' === $ch ) {
				$regex .= '.*';
			} elseif ( '_' === $ch ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $ch, '/' );
			}
		}
		$regex .= '$/i';

		return 1 === preg_match( $regex, $db_name );
	}

	/**
	 * Checks whether the given table has any database triggers defined.
	 *
	 * Verifies that the current DB user has `TRIGGER` or `ALL PRIVILEGES` on `*.*` or the active
	 * WordPress database before trusting an empty `SHOW TRIGGERS` result; otherwise falls back conservatively to true.
	 *
	 * @param string $table Table name.
	 * @return bool
	 */
	private static function table_has_triggers( $table ) {
		/** @var \wpdb $wpdb */
		global $wpdb;

		if ( ! isset( $wpdb->dbh ) || ! ( $wpdb->dbh instanceof \mysqli ) ) {
			return true;
		}

		$db_name = defined( 'DB_NAME' ) ? (string) DB_NAME : '';

		static $can_see_triggers_by_db = array();
		if ( ! array_key_exists( $db_name, $can_see_triggers_by_db ) ) {
			$can_see          = false;
			$prev_suppress    = $wpdb->suppress_errors( true );
			$wpdb->last_error = '';
			$partial_revokes  = $wpdb->get_var( 'SELECT @@partial_revokes' );
			$has_partial_rev  = ( '' === $wpdb->last_error && ( '1' === (string) $partial_revokes || 'ON' === strtoupper( (string) $partial_revokes ) ) ); // @phpstan-ignore identical.alwaysTrue (wpdb::get_var() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
			$wpdb->last_error = '';
			$grants           = $has_partial_rev ? array() : $wpdb->get_col( 'SHOW GRANTS FOR CURRENT_USER()' );
			$grants_error     = $wpdb->last_error;
			$wpdb->last_error = '';
			$wpdb->suppress_errors( $prev_suppress );

			// Conservatively retain rescans whenever `partial_revokes` is enabled or any REVOKE row appears.
			// @phpstan-ignore identical.alwaysTrue (wpdb::get_col() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
			if ( ! $has_partial_rev && '' === $grants_error && is_array( $grants ) ) {
				foreach ( $grants as $grant ) {
					if ( ! is_string( $grant ) ) {
						continue;
					}
					if ( 0 === stripos( ltrim( $grant ), 'REVOKE ' ) ) {
						$can_see = false;
						break;
					}
					if ( self::grant_allows_trigger_visibility( $grant, $db_name ) ) {
						$can_see = true;
					}
				}
			}
			$can_see_triggers_by_db[ $db_name ] = $can_see;
		}

		if ( ! $can_see_triggers_by_db[ $db_name ] ) {
			return true;
		}

		$prev_suppress    = $wpdb->suppress_errors( true );
		$wpdb->last_error = '';
		$triggers         = $wpdb->get_results( $wpdb->prepare( 'SHOW TRIGGERS LIKE %s', self::esc_like( $table ) ) );
		$wpdb->suppress_errors( $prev_suppress );

		// @phpstan-ignore notIdentical.alwaysFalse (wpdb::get_results() mutates $wpdb->last_error; not marked @phpstan-impure in stubs.)
		if ( '' !== $wpdb->last_error || ! is_array( $triggers ) ) {
			return true;
		}

		return ! empty( $triggers );
	}

	/**
	 * Escapes (backticks) MySQL identifiers (aka schema object names) - i.e. column names, table names, and database/index/alias/view etc names.
	 * See https://dev.mysql.com/doc/refman/5.5/en/identifiers.html
	 *
	 * @param string|string[] $idents A single identifier or an array of identifiers.
	 * @return string|string[] An escaped string if given a string, or an array of escaped strings if given an array of strings.
	 * @phpstan-return ($idents is string ? string : string[])
	 */
	private static function esc_sql_ident( $idents ) {
		$backtick = static function ( $v ) {
			// Escape any backticks in the identifier by doubling.
			return '`' . str_replace( '`', '``', $v ) . '`';
		};
		if ( is_string( $idents ) ) {
			return $backtick( $idents );
		}
		return array_map( $backtick, $idents );
	}

	/**
	 * Puts MySQL values in single quotes, to avoid them being interpreted as column names.
	 *
	 * Integer-looking values are quoted too: for a text column, an unquoted `1` would also match `'001'` or `'1abc'`,
	 * and for an ENUM/SET column it would match by numeric index instead of string label.
	 * MySQL converts a quoted value to the column type when comparing it against a numeric column.
	 *
	 * @param string|string[] $values A single value or an array of values.
	 * @return string|string[] A quoted string if given a string, or an array of quoted strings if given an array of strings.
	 * @phpstan-return ($values is string ? string : string[])
	 */
	private static function esc_sql_value( $values ) {
		$quote = static function ( $v ) {
			/** @var string $v */
			return "'" . esc_sql( $v ) . "'";
		};

		if ( is_array( $values ) ) {
			return array_map( $quote, $values );
		}

		return $quote( $values );
	}

	/**
	 * Gets the color codes from the options if any, and returns the passed in array colorized with 2 elements per entry, a color code (or '') and a reset (or '').
	 *
	 * @param array<string, bool|string> $assoc_args The associative argument array passed to the command.
	 * @param array<string, string>      $colors     Array of default percent color code strings keyed by the color contexts.
	 * @return array<string, array{0: string, 1: string}> Array containing 2-element arrays keyed to the input $colors array.
	 */
	private function get_colors( $assoc_args, $colors ) {
		$color_reset = WP_CLI::colorize( '%n' );

		$color_code_callback = static function ( $v ) {
			return substr( $v, 1 );
		};

		$color_codes = array_keys( Colors::getColors() );
		$color_codes = array_map( $color_code_callback, $color_codes );
		$color_codes = implode( '', $color_codes );

		$color_codes_regex = '/^(?:%[' . $color_codes . '])*$/';

		$colorized = array();
		foreach ( $colors as $color_col => $color ) {
			$col_color_flag = Utils\get_flag_value( $assoc_args, $color_col . '_color' );
			if ( null !== $col_color_flag ) {
				$col_color_flag = (string) $col_color_flag;
				if ( ! preg_match( $color_codes_regex, $col_color_flag, $matches ) ) {
					WP_CLI::warning( "Unrecognized percent color code '$col_color_flag' for '{$color_col}_color'." );
				} else {
					$color = $matches[0];
				}
			}
			$colorized[ $color_col ] = $color ? array( WP_CLI::colorize( $color ), $color_reset ) : array( '', '' );
		}

		return $colorized;
	}

	/**
	 * Logs the difference between old match and new replacement for SQL replacement.
	 *
	 * @param string       $col          Column being processed.
	 * @param list<string> $primary_keys Primary keys for table.
	 * @param string       $table        Table being processed.
	 * @param string       $old          Old value to match.
	 * @param string       $new          New value to replace the old value with.
	 * @return int Count of changed rows.
	 */
	private function log_sql_diff( $col, $primary_keys, $table, $old, $new ) {
		global $wpdb;
		if ( $primary_keys ) {
			$esc_primary_keys = implode( ', ', self::esc_sql_ident( $primary_keys ) );
			$primary_keys_sql = count( $primary_keys ) > 1 ? "CONCAT_WS(',', {$esc_primary_keys}), " : "{$esc_primary_keys}, ";
		} else {
			$primary_keys_sql = '';
		}

		$table_sql = self::esc_sql_ident( $table );
		$col_sql   = self::esc_sql_ident( $col );
		$sql       = "SELECT {$primary_keys_sql}{$col_sql} FROM {$table_sql} WHERE {$col_sql}"
			. $wpdb->prepare( ' LIKE BINARY %s', '%' . self::esc_like( $old ) . '%' );

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- identifiers escaped through self::esc_sql_ident, value prepared above
		$results = $wpdb->get_results( $sql, ARRAY_N );

		if ( empty( $results ) ) {
			return 0;
		}

		$search_regex = '/' . preg_quote( $old, '/' ) . '/';

		foreach ( $results as $result ) {
			list( $keys, $data ) = $primary_keys ? array( $result[0], $result[1] ) : array( null, $result[0] );
			if ( preg_match_all( $search_regex, $data, $matches, PREG_OFFSET_CAPTURE ) ) {
				list( $old_bits, $new_bits ) = $this->log_bits( $search_regex, $data, $matches, $new );
				$this->log_write( $col, $keys, $table, $old_bits, $new_bits );
			}
		}
		return count( $results );
	}

	/**
	 * Logs the difference between old matches and new replacements at the end of a PHP (regex) replacement of a database row.
	 *
	 * @param string                      $col      Column being processed.
	 * @param array<string, mixed>|object $keys     Associative array (or object) of primary key names and their values for the row being processed.
	 * @param string                      $table    Table being processed.
	 * @param string                      $old      Old value to match.
	 * @param string                      $new      New value to replace the old value with.
	 * @param string[]                    $log_data Array of data strings before replacements.
	 * @return void
	 */
	private function log_php_diff( $col, $keys, $table, $old, $new, $log_data ) {
		if ( $this->regex ) {
			$search_regex = $this->regex_delimiter . $old . $this->regex_delimiter . $this->regex_flags;
		} else {
			$search_regex = '/' . preg_quote( $old, '/' ) . '/';
		}

		$old_bits = array();
		$new_bits = array();
		foreach ( $log_data as $data ) {
			if ( preg_match_all( $search_regex, $data, $matches, PREG_OFFSET_CAPTURE ) ) {
				$bits     = $this->log_bits( $search_regex, $data, $matches, $new );
				$old_bits = array_merge( $old_bits, $bits[0] );
				$new_bits = array_merge( $new_bits, $bits[1] );
			}
		}
		if ( $old_bits ) {
			$this->log_write( $col, $keys, $table, $old_bits, $new_bits );
		}
	}

	/**
	 * Returns the arrays of old matches and new replacements based on the passed-in matches, with context.
	 *
	 * @param string                                      $search_regex The search regular expression.
	 * @param string                                      $old_data     Existing data being processed.
	 * @param array<int|string, list<array{string, int}>> $old_matches  Old matches array returned by `preg_match_all()`.
	 * @param string                                      $new          New value to replace the old value with.
	 * @return array{0: array<int, string>, 1: array<int, string>} Two element array containing the array of old match log strings and the array of new replacement log strings with before/after contexts.
	 */
	private function log_bits( $search_regex, $old_data, $old_matches, $new ) {
		$encoding = $this->log_encoding;
		if ( ! $encoding && ( $this->log_before_context || $this->log_after_context ) && function_exists( 'mb_detect_encoding' ) ) {
			$encoding = mb_detect_encoding( $old_data, null, true /*strict*/ );
		}

		// Generate a new data matches analog of the old data matches by simulating a `preg_replace()`.
		$is_regex    = $this->regex;
		$i           = 0;
		$diff        = 0;
		$new_matches = array();
		$new_data    = (string) preg_replace_callback(
			$search_regex,
			static function ( $matches ) use ( $old_matches, $new, $is_regex, &$new_matches, &$i, &$diff ) {
				if ( $is_regex ) {
					// Sub in any back references, "$1", "\2" etc, in the replacement string.
					$new = (string) preg_replace_callback(
						'/(?<!\\\\)(?:\\\\\\\\)*((?:\\\\|\\$)[0-9]{1,2}|\\${[0-9]{1,2}\\})/',
						static function ( $m ) use ( $matches ) {
							$idx = (int) str_replace( array( '\\', '$', '{', '}' ), '', $m[0] );
							return isset( $matches[ $idx ] ) ? $matches[ $idx ] : '';
						},
						$new
					);
					$new = str_replace( '\\\\', '\\', $new ); // Unescape any backslashed backslashes.
				}

				$new_matches[0][ $i ][0] = $new;
				$new_matches[0][ $i ][1] = $old_matches[0][ $i ][1] + $diff;

				$diff += strlen( $new ) - strlen( $old_matches[0][ $i ][0] );
				$i++;
				return $new;
			},
			$old_data,
			$this->regex_limit,
			$match_cnt
		);

		$old_bits        = array();
		$new_bits        = array();
		$append_next     = false;
		$last_old_offset = 0;
		$last_new_offset = 0;
		for ( $i = 0; $i < $match_cnt; $i++ ) {
			$old_match  = $old_matches[0][ $i ][0];
			$old_offset = $old_matches[0][ $i ][1];
			$new_match  = $new_matches[0][ $i ][0];
			$new_offset = $new_matches[0][ $i ][1];

			$old_log = $this->log_colors['log_old'][0] . $old_match . $this->log_colors['log_old'][1];
			$new_log = $this->log_colors['log_new'][0] . $new_match . $this->log_colors['log_new'][1];

			$old_before      = '';
			$old_after       = '';
			$new_before      = '';
			$new_after       = '';
			$after_shortened = false;

			// Offsets are in bytes, so need to use `strlen()` and `substr()` before using `safe_substr()`.
			if ( $this->log_before_context && $old_offset && ! $append_next ) {
				$old_before = safe_substr( substr( $old_data, $last_old_offset, $old_offset - $last_old_offset ), -$this->log_before_context, null /*length*/, false /*is_width*/, $encoding );
				$new_before = safe_substr( substr( $new_data, $last_new_offset, $new_offset - $last_new_offset ), -$this->log_before_context, null /*length*/, false /*is_width*/, $encoding );
			}
			if ( $this->log_after_context ) {
				$old_end_offset = $old_offset + strlen( $old_match );
				$new_end_offset = $new_offset + strlen( $new_match );
				$old_after      = (string) safe_substr( substr( $old_data, $old_end_offset ), 0, $this->log_after_context, false /*is_width*/, $encoding );
				$new_after      = (string) safe_substr( substr( $new_data, $new_end_offset ), 0, $this->log_after_context, false /*is_width*/, $encoding );
				// To lessen context duplication in output, shorten the after context if it overlaps with the next match.
				if ( $i + 1 < $match_cnt && $old_end_offset + strlen( $old_after ) > $old_matches[0][ $i + 1 ][1] ) {
					$old_after       = substr( $old_after, 0, $old_matches[0][ $i + 1 ][1] - $old_end_offset );
					$new_after       = substr( $new_after, 0, $new_matches[0][ $i + 1 ][1] - $new_end_offset );
					$after_shortened = true;
					// On the next iteration, will append with no before context.
				}
			}

			if ( $append_next ) {
				$cnt                   = count( $old_bits );
				$old_bits[ $cnt - 1 ] .= $old_log . $old_after;
				$new_bits[ $cnt - 1 ] .= $new_log . $new_after;
			} else {
				$old_bits[] = $old_before . $old_log . $old_after;
				$new_bits[] = $new_before . $new_log . $new_after;
			}
			$append_next     = $after_shortened;
			$last_old_offset = $old_offset;
			$last_new_offset = $new_offset;
		}

		return array( $old_bits, $new_bits );
	}

	/**
	 * Outputs the log strings.
	 *
	 * @param string                                  $col      Column being processed.
	 * @param array<string, mixed>|object|string|null $keys     Associative array (or object) of primary key names and their values for the row being processed, or a formatted key string.
	 * @param string                                  $table    Table being processed.
	 * @param string[]                                $old_bits Array of old match log strings.
	 * @param string[]                                $new_bits Array of new replacement log strings.
	 * @return void
	 */
	private function log_write( $col, $keys, $table, $old_bits, $new_bits ) {
		if ( ! $this->log_handle ) {
			return;
		}

		$id_log              = $keys ? ( ':' . implode( ',', (array) $keys ) ) : '';
		$table_column_id_log = $this->log_colors['log_table_column_id'][0] . $table . '.' . $col . $id_log . $this->log_colors['log_table_column_id'][1];

		$old_log = str_replace( array( "\r\n", "\n" ), ' ', implode( ' [...] ', $old_bits ) );
		$new_log = str_replace( array( "\r\n", "\n" ), ' ', implode( ' [...] ', $new_bits ) );

		if ( $this->log_prefixes[0] ) {
			$old_log = $this->log_colors['log_old'][0] . $this->log_prefixes[0] . $this->log_colors['log_old'][1] . $old_log;
		}
		if ( $this->log_prefixes[1] ) {
			$new_log = $this->log_colors['log_new'][0] . $this->log_prefixes[1] . $this->log_colors['log_new'][1] . $new_log;
		}

		fwrite( $this->log_handle, "{$table_column_id_log}\n{$old_log}\n{$new_log}\n" );
	}
}
