Feature: Test search-replace --callback option

  @require-mysql
  Scenario: Search replace with callback function
    Given a WP install
    And a callback-function.php file:
      """
      <?php
      function test_callback( $data, $replacement, $search_regex ) {
        // Assert that search_regex is null when not using --regex
        if ( $search_regex !== null ) {
          throw new Exception( 'Expected $search_regex to be null without --regex, got: ' . var_export( $search_regex, true ) );
        }
        return str_replace( 'foo', strtoupper( $replacement ), $data );
      }
      """
    And I run `wp post create --post_title='foo bar' --post_content='foo content' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'baz' wp_posts --callback='test_callback' --precise --require=callback-function.php`
    Then STDOUT should contain:
      """
      Success: Made 2 replacements.
      """
    And STDOUT should be a table containing rows:
      | Table    | Column       | Replacements | Type |
      | wp_posts | post_title   | 1            | PHP  |
      | wp_posts | post_content | 1            | PHP  |

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      BAZ bar
      """

    When I run `wp post get {POST_ID} --field=content`
    Then STDOUT should be:
      """
      BAZ content
      """

  @require-mysql
  Scenario: Search replace with callback function and regex
    Given a WP install
    And a callback-regex.php file:
      """
      <?php
      function regex_callback( $data, $replacement, $search_regex ) {
        // Assert that search_regex is provided when using --regex
        if ( $search_regex === null ) {
          throw new Exception( 'Expected $search_regex to be set with --regex, got null' );
        }
        if ( !is_string( $search_regex ) ) {
          throw new Exception( 'Expected $search_regex to be a string, got: ' . gettype( $search_regex ) );
        }
        // Verify it's a valid regex pattern
        if ( @preg_match( $search_regex, '' ) === false ) {
          throw new Exception( '$search_regex is not a valid regex pattern: ' . $search_regex );
        }
        // Replace matched digits with their square
        return preg_replace_callback( $search_regex, function( $matches ) {
          $num = (int)$matches[1];
          return $num * $num;
        }, $data );
      }
      """
    And I run `wp post create --post_title='Number 5 test' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'Number ([0-9]+)' 'ignored' --regex --callback='regex_callback' --precise --require=callback-regex.php`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      25 test
      """

  @require-mysql
  Scenario: Search replace with callback function that doesn't exist
    Given a WP install

    When I try `wp search-replace 'foo' 'bar' --callback='nonexistent_function' --precise`
    Then STDERR should be:
      """
      Error: The callback function does not exist. Skipping operation.
      """
    And the return code should be 1

  @require-mysql
  Scenario: Empty or falsy callback values fail instead of running a literal replacement
    Given a WP install
    And I run `wp post create --post_title='foo bar' --porcelain`
    And save STDOUT as {POST_ID}

    When I try `wp search-replace 'foo' 'ignored' wp_posts --callback=''`
    Then STDERR should be:
      """
      Error: The callback function does not exist. Skipping operation.
      """
    And the return code should be 1

    When I try `wp search-replace 'foo' 'ignored' wp_posts --callback='0'`
    Then STDERR should be:
      """
      Error: The callback function does not exist. Skipping operation.
      """
    And the return code should be 1

    When I try `wp search-replace 'foo' 'foo' wp_posts --callback=''`
    Then STDERR should be:
      """
      Error: The callback function does not exist. Skipping operation.
      """
    And the return code should be 1

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      foo bar
      """

  @require-mysql
  Scenario: Search replace with callback requires precise mode
    Given a WP install
    And a callback-function.php file:
      """
      <?php
      function test_callback( $data, $replacement ) {
        return str_replace( 'foo', strtoupper( $replacement ), $data );
      }
      """

    When I try `wp search-replace 'foo' 'bar' --callback='test_callback' --no-precise --require=callback-function.php`
    Then STDERR should be:
      """
      Error: PHP is required to execute a callback function. --no-precise cannot be set.
      """
    And the return code should be 1

  @require-mysql
  Scenario: Callback function with regex search parameter
    Given a WP install
    And a regex-aware-callback.php file:
      """
      <?php
      function regex_aware_callback( $data, $replacement, $search_regex ) {
        // If regex is provided, use preg_replace, otherwise use str_replace
        if ( !empty( $search_regex ) ) {
          return preg_replace( $search_regex, $replacement . '_regex', $data );
        }
        return str_replace( 'foo', $replacement, $data );
      }
      """
    And I run `wp post create --post_title='foo title' --post_content='foo content' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'bar' wp_posts --callback='regex_aware_callback' --precise --require=regex-aware-callback.php`
    Then STDOUT should contain:
      """
      Success: Made 2 replacements.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      bar title
      """

    When I run `wp post get {POST_ID} --field=content`
    Then STDOUT should be:
      """
      bar content
      """

  @require-mysql
  Scenario: Callback function receives opts parameter with table and column context
    Given a WP install
    And a callback-opts.php file:
      """
      <?php
      function opts_callback( $data, $replacement, $search_regex, $opts ) {
        if ( empty( $opts['table'] ) || empty( $opts['col'] ) || empty( $opts['key']['ID'] ) ) {
          throw new Exception( 'Expected $opts to have the table, the column and the primary key values, got: ' . var_export( $opts, true ) );
        }
        // Only verify opts when we have a match for content columns
        if ( strpos( $data, 'foo' ) !== false && isset( $opts['col'] ) && $opts['col'] === 'post_content' ) {
          // Verify opts parameter exists and has expected structure
          if ( !is_array( $opts ) ) {
            throw new Exception( 'Expected $opts to be an array, got: ' . gettype( $opts ) );
          }
          if ( !isset( $opts['table'] ) ) {
            throw new Exception( 'Expected $opts["table"] to be set' );
          }
          // Verify we're processing wp_posts table
          if ( strpos( $opts['table'], 'posts' ) === false ) {
            throw new Exception( 'Expected table to contain "posts", got: ' . $opts['table'] );
          }
          return str_replace( 'foo', $replacement, $data );
        } elseif ( strpos( $data, 'foo' ) !== false ) {
          // For other columns, just do the replacement without assertions
          return str_replace( 'foo', $replacement, $data );
        }
        return $data;
      }
      """
    And I run `wp post create --post_title='foo title' --post_content='foo content here' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'verified' wp_posts --include-columns=post_content --callback='opts_callback' --precise --require=callback-opts.php`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp post get {POST_ID} --field=content`
    Then STDOUT should be:
      """
      verified content here
      """

  @require-mysql
  Scenario: Callback infers --precise when it is not passed
    Given a WP install
    And a callback-function.php file:
      """
      <?php
      function test_callback( $data, $replacement ) {
        return str_replace( 'foo', strtoupper( $replacement ), $data );
      }
      """
    And I run `wp post create --post_title='foo bar' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'baz' wp_posts --include-columns=post_title --callback='test_callback' --require=callback-function.php`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      BAZ bar
      """

  @require-mysql
  Scenario: Callback runs even when the search and replacement values are identical
    Given a WP install
    And a callback-upper.php file:
      """
      <?php
      function upper_callback( $data, $replacement ) {
        return str_replace( 'foo', strtoupper( $replacement ), $data );
      }
      """
    And I run `wp post create --post_title='foo bar' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'foo' wp_posts --include-columns=post_title --callback='upper_callback' --require=callback-upper.php`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """
    And STDERR should be empty

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      FOO bar
      """

  @require-mysql
  Scenario: Callback is applied to an export
    Given a WP install
    And a callback-function.php file:
      """
      <?php
      function test_callback( $data, $replacement ) {
        return str_replace( 'foo', strtoupper( $replacement ), $data );
      }
      """
    And I run `wp post create --post_title='foo bar' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'baz' wp_posts --include-columns=post_title --callback='test_callback' --require=callback-function.php --export`
    Then STDOUT should contain:
      """
      'BAZ bar'
      """
    And STDOUT should not contain:
      """
      'baz bar'
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      foo bar
      """

  @require-mysql
  Scenario: Callback is applied to a value of 0 in an export
    Given a WP install
    And a callback-zero.php file:
      """
      <?php
      function zero_callback( $data, $replacement ) {
        return '0' === $data ? 'ZERO' : $data;
      }
      """
    And I run `wp option add zero_test_option 0`

    When I run `wp search-replace '0' 'ignored' wp_options --include-columns=option_value --callback='zero_callback' --require=callback-zero.php --export`
    Then STDOUT should contain:
      """
      'zero_test_option', 'ZERO'
      """

    When I run `wp option get zero_test_option`
    Then STDOUT should be:
      """
      0
      """

  @require-mysql
  Scenario: Log shows the value the callback returned
    Given a WP install
    And a callback-function.php file:
      """
      <?php
      function test_callback( $data, $replacement ) {
        return str_replace( 'foo', strtoupper( $replacement ), $data );
      }
      """
    And I run `wp post create --post_title='foo bar' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'baz' wp_posts --include-columns=post_title --callback='test_callback' --require=callback-function.php --dry-run --log`
    Then STDOUT should contain:
      """
      Success: 1 replacement to be made.
      """
    And STDOUT should contain:
      """
      wp_posts.post_title:{POST_ID}
      < foo bar
      > BAZ bar
      """

    When I run `wp search-replace 'foo' 'baz' wp_posts --include-columns=post_title --callback='test_callback' --require=callback-function.php --log=- --before_context=2 --after_context=2`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """
    And STDOUT should contain:
      """
      wp_posts.post_title:{POST_ID}
      < foo b
      > BAZ b
      """

  @require-mysql
  Scenario: Callback does not run inside an internal batch transaction
    Given a WP install
    And a wp-content/mu-plugins/track-tx.php file:
      """
      <?php
      add_filter(
        'query',
        function ( $query ) {
          if ( 0 === stripos( ltrim( $query ), 'START TRANSACTION' ) ) {
            file_put_contents( ABSPATH . 'tx-started.log', $query . "\n", FILE_APPEND );
          }
          return $query;
        }
      );
      """
    And a callback-tx.php file:
      """
      <?php
      function tx_callback( $data, $replacement, $search_regex, $opts ) {
        global $wpdb;
        if ( 'foo1' === $data ) {
          return 'bar1';
        }
        if ( 'foo2' === $data ) {
          // Runs after row 1 was updated, where a batch transaction would already be open.
          $wpdb->query( 'INSERT INTO wp_cb_side_effects VALUES (2)' );
          return 'dup';
        }
        // Row 3 collides with row 2's UNIQUE value and fails the UPDATE.
        return 'dup';
      }
      """
    And I run `wp db query "CREATE TABLE wp_cb_tx ( id INT NOT NULL PRIMARY KEY, val VARCHAR(50) NOT NULL UNIQUE ) ENGINE=InnoDB"`
    And I run `wp db query "CREATE TABLE wp_cb_side_effects ( id INT NOT NULL PRIMARY KEY ) ENGINE=InnoDB"`
    And I run `wp db query "INSERT INTO wp_cb_tx VALUES (1, 'foo1'), (2, 'foo2'), (3, 'foo3')"`

    When I try `wp search-replace 'foo' 'ignored' wp_cb_tx --all-tables --include-columns=val --callback='tx_callback' --require=callback-tx.php`
    Then the return code should be 0
    And STDERR should contain:
      """
      Error updating column 'val' in table 'wp_cb_tx'
      """
    And the tx-started.log file should not exist

    When I run `wp db query "SELECT CONCAT_WS('|', id, val) FROM wp_cb_tx ORDER BY id" --skip-column-names`
    Then STDOUT should be:
      """
      1|bar1
      2|dup
      3|foo3
      """

    When I run `wp db query "SELECT id FROM wp_cb_side_effects" --skip-column-names`
    Then STDOUT should be:
      """
      2
      """

  @require-mysql
  Scenario: Invalid callback return values stop in-process WP_CLI::runcommand()
    Given a WP install
    And a callback-in-process.php file:
      """
      <?php
      global $wpdb, $cb_mode;
      function stop_callback( $data ) {
        global $cb_mode;
        if ( 'cbtok 1' === $data ) {
          return 'DONE 1';
        }
        if ( 'false' === $cb_mode ) {
          return false;
        }
        if ( 'wp_error' === $cb_mode ) {
          return new WP_Error( 'cb_fail', 'bad value' );
        }
        return 123;
      }

      update_option( 'cb_stop_a', array( 'cbtok 1', 'cbtok 2' ), false );
      update_option( 'cb_stop_b', 'cbtok 3', false );

      foreach ( array( 'false', 'wp_error', 'int' ) as $cb_mode ) {
        $result = WP_CLI::runcommand(
          "search-replace 'cbtok' 'ignored' wp_options --include-columns=option_value --callback='stop_callback'",
          array(
            'launch'     => false,
            'exit_error' => false,
            'return'     => 'all',
          )
        );
        echo $cb_mode, '|', $result->return_code, '|', $result->stderr, "\n";
      }

      echo $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cb_stop_a'" ), "\n";
      echo $wpdb->get_var( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'cb_stop_b'" ), "\n";
      """

    When I run `wp eval-file callback-in-process.php`
    Then STDOUT should be:
      """
      false|1|Error: The callback function returned false. Stopping operation.
      wp_error|1|Error: The callback function threw an error. Stopping operation. bad value
      int|1|Error: The callback function did not return a string. Stopping operation.
      a:2:{i:0;s:7:"cbtok 1";i:1;s:7:"cbtok 2";}
      cbtok 3
      """

  @require-mysql
  Scenario: Exceptions and Errors thrown by the callback abort instead of being swallowed
    Given a WP install
    And a callback-throw.php file:
      """
      <?php
      function throwing_exception_callback( $data ) {
        if ( 'cbtok 2' === $data ) {
          throw new Exception( 'callback boom' );
        }
        return 'DONE';
      }
      function throwing_error_callback( $data ) {
        if ( 'cbtok 2' === $data ) {
          throw new TypeError( 'callback type error' );
        }
        return 'DONE';
      }
      """
    And a setup-callback-throw.php file:
      """
      <?php
      update_option( 'cb_throw_arr', array( 'cbtok 1', 'cbtok 2' ), false );
      update_option( 'cb_throw_obj', (object) array( 'first' => 'cbtok 1', 'second' => 'cbtok 2' ), false );
      update_option( 'cb_throw_plain', 'cbtok 3', false );
      """
    And a check-callback-throw.php file:
      """
      <?php
      global $wpdb;
      foreach ( array( 'cb_throw_arr', 'cb_throw_obj', 'cb_throw_plain' ) as $name ) {
        echo $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ), "\n";
      }
      """
    And I run `wp eval-file setup-callback-throw.php`

    When I try `wp search-replace 'cbtok' 'ignored' wp_options --include-columns=option_value --callback='throwing_exception_callback' --require=callback-throw.php`
    Then the return code should not be 0
    And STDOUT should not contain:
      """
      Success:
      """

    When I try `wp search-replace 'cbtok' 'ignored' wp_options --include-columns=option_value --where="options:option_value:option_name='cb_throw_obj'" --callback='throwing_error_callback' --require=callback-throw.php`
    Then the return code should not be 0
    And STDERR should not contain:
      """
      Skipping an inconvertible serialized object
      """
    And STDOUT should not contain:
      """
      Success:
      """

    When I run `wp eval-file check-callback-throw.php`
    Then STDOUT should be:
      """
      a:2:{i:0;s:7:"cbtok 1";i:1;s:7:"cbtok 2";}
      O:8:"stdClass":2:{s:5:"first";s:7:"cbtok 1";s:6:"second";s:7:"cbtok 2";}
      cbtok 3
      """

  @require-mysql
  Scenario: Callback cannot be combined with a finite --regex-limit
    Given a WP install
    And a callback-regex-limit.php file:
      """
      <?php
      function regex_limit_callback( $data, $replacement, $search_regex ) {
        return preg_replace( $search_regex, $replacement, $data );
      }
      """
    And I run `wp post create --post_title='foo foo' --porcelain`
    And save STDOUT as {POST_ID}

    When I try `wp search-replace 'foo' 'bar' wp_posts --include-columns=post_title --regex --regex-limit=1 --callback='regex_limit_callback' --require=callback-regex-limit.php`
    Then STDERR should be:
      """
      Error: You cannot supply a finite --regex-limit together with --callback.
      """
    And the return code should be 1

    When I try `wp eval "new \WP_CLI\SearchReplacer( 'foo', 'bar', false, true, '', '/', false, 1, 'regex_limit_callback' );" --require=callback-regex-limit.php`
    Then STDERR should be:
      """
      Error: You cannot supply a finite --regex-limit together with --callback.
      """
    And the return code should be 1

    When I run `wp db query "SELECT post_title FROM wp_posts WHERE ID = {POST_ID}" --skip-column-names`
    Then STDOUT should be:
      """
      foo foo
      """

    When I run `wp search-replace 'foo' 'bar' wp_posts --include-columns=post_title --regex --regex-limit=-1 --callback='regex_limit_callback' --require=callback-regex-limit.php`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp db query "SELECT post_title FROM wp_posts WHERE ID = {POST_ID}" --skip-column-names`
    Then STDOUT should be:
      """
      bar bar
      """

  @require-mysql
  Scenario: Callback is invoked once for JSON-encoded matches
    Given a WP install
    And a setup-callback-json.php file:
      """
      <?php
      global $wpdb;
      $wpdb->insert( $wpdb->options, array( 'option_name' => 'cb_json_only', 'option_value' => '{"src":"https:\/\/old.example.test\/a"}', 'autoload' => 'no' ) );
      $wpdb->insert( $wpdb->options, array( 'option_name' => 'cb_json_both', 'option_value' => 'https://old.example.test/b {"src":"https:\/\/old.example.test\/b"}', 'autoload' => 'no' ) );
      """
    And a callback-json.php file:
      """
      <?php
      function json_callback( $data, $replacement, $search_regex, $opts ) {
        file_put_contents( ABSPATH . 'json-cb-calls.log', $opts['key']['option_id'] . "\n", FILE_APPEND );
        $data = str_replace( 'https://old.example.test', $replacement, $data );
        return str_replace( 'https:\/\/old.example.test', str_replace( '/', '\/', $replacement ), $data );
      }
      """
    And a check-callback-json.php file:
      """
      <?php
      global $wpdb;
      $calls = file( ABSPATH . 'json-cb-calls.log', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
      echo 'calls:', count( $calls ), '|unique:', count( array_unique( $calls ) ), "\n";
      foreach ( array( 'cb_json_only', 'cb_json_both' ) as $name ) {
        echo $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s", $name ) ), "\n";
      }
      """
    And I run `wp eval-file setup-callback-json.php`

    When I run `wp search-replace 'https://old.example.test' 'https://new.example.test' wp_options --include-columns=option_value --callback='json_callback' --require=callback-json.php`
    Then STDOUT should contain:
      """
      Success: Made 2 replacements.
      """

    When I run `wp eval-file check-callback-json.php`
    Then STDOUT should be:
      """
      calls:2|unique:2
      {"src":"https:\/\/new.example.test\/a"}
      https://new.example.test/b {"src":"https:\/\/new.example.test\/b"}
      """

  @require-mysql
  Scenario: Temporary where tables are dropped when a callback aborts in-process
    Given a WP install
    And a callback-drop-temp.php file:
      """
      <?php
      global $wpdb, $created_tables, $dropped_tables;
      $created_tables = array();
      $dropped_tables = array();

      add_filter(
        'query',
        function ( $query ) {
          global $created_tables, $dropped_tables;
          if ( preg_match( '/^CREATE TEMPORARY TABLE `([^`]+)`/', $query, $m ) ) {
            $created_tables[] = $m[1];
          } elseif ( preg_match( '/^DROP TEMPORARY TABLE IF EXISTS `([^`]+)`/', $query, $m ) ) {
            $dropped_tables[] = $m[1];
          }
          return $query;
        }
      );

      function abort_false_callback() {
        return false;
      }
      function abort_throw_callback() {
        throw new Exception( 'abort in-process' );
      }

      $post_id = wp_insert_post(
        array(
          'post_title'   => 'Title cbtmp',
          'post_content' => 'Content cbtmp',
          'post_status'  => 'publish',
        )
      );

      $res = WP_CLI::runcommand(
        "search-replace 'cbtmp' 'done' --where='posts:post_title,post_content:ID={$post_id}' --callback='abort_false_callback'",
        array(
          'launch'     => false,
          'exit_error' => false,
          'return'     => 'all',
        )
      );
      echo 'false:', $res->return_code, '|', count( $created_tables ), '|', ( $created_tables === $dropped_tables ? 'dropped' : 'leaked' ), "\n";

      $created_tables = array();
      $dropped_tables = array();
      $res            = WP_CLI::runcommand(
        "search-replace 'cbtmp' 'done' --where='posts:post_title,post_content:ID={$post_id}' --callback='abort_throw_callback'",
        array(
          'launch'     => false,
          'exit_error' => false,
          'return'     => 'all',
        )
      );
      echo 'throw:', $res->return_code, '|', $res->stderr, '|', count( $created_tables ), '|', ( $created_tables === $dropped_tables ? 'dropped' : 'leaked' ), "\n";
      """

    When I run `wp eval-file callback-drop-temp.php`
    Then STDOUT should be:
      """
      false:1|1|dropped
      throw:1|Error: Exception: abort in-process|1|dropped
      """
