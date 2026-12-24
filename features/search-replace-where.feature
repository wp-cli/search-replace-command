Feature: Test search-replace --where option

  @require-mysql
  Scenario: Search replace with where clause on single table
    Given a WP install
    And I run `wp post create --post_title='Test foo 1' --post_name=1 --post_status='publish' --porcelain`
    And save STDOUT as {POST1_ID}
    And I run `wp post create --post_title='Test foo 2' --post_name=2 --post_status='draft' --porcelain`
    And save STDOUT as {POST2_ID}

    When I run `wp search-replace 'foo' 'bar' --where='posts::post_status="publish"'`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    # Verify published post was changed
    When I run `wp post get {POST1_ID} --field=title`
    Then STDOUT should be:
      """
      Test bar 1
      """

    # Verify draft post was NOT changed
    When I run `wp post get {POST2_ID} --field=title`
    Then STDOUT should be:
      """
      Test foo 2
      """

  @require-mysql
  Scenario: Search replace with where clause on specific column
    Given a WP install
    And I run `wp post create --post_title='Title xyzfoo' --post_name=1 --post_content='Content xyzfoo' --post_status='publish' --porcelain`
    And save STDOUT as {POST_ID}

    # Only replace in post_title column where post_status is publish
    When I run `wp search-replace 'xyzfoo' 'bar' --where='posts:post_title:post_status="publish"'`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Title bar
      """

    # Content should remain unchanged since we specified only post_title column
    When I run `wp post get {POST_ID} --field=content`
    Then STDOUT should be:
      """
      Content xyzfoo
      """

  @require-mysql
  Scenario: Search replace with where clause using IN subquery
    Given a WP install
    And I run `wp post create --post_title='Post foo' --post_status='publish' --porcelain`
    And save STDOUT as {PUBLISHED_ID}
    And I run `wp post create --post_title='Draft foo' --post_status='draft' --porcelain`
    And save STDOUT as {DRAFT_ID}
    And I run `wp post meta add {PUBLISHED_ID} key1 'value_foo'`
    And I run `wp post meta add {DRAFT_ID} key1 'value_foo'`

    # Only replace postmeta where post_id is in published posts
    When I run `wp search-replace 'foo' 'bar' wp_postmeta --where='postmeta::post_id IN (SELECT ID FROM wp_posts WHERE post_status="publish")'`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    # Check published post's meta was changed
    When I run `wp post meta get {PUBLISHED_ID} key1`
    Then STDOUT should be:
      """
      value_bar
      """

    # Check draft post's meta was NOT changed
    When I run `wp post meta get {DRAFT_ID} key1`
    Then STDOUT should be:
      """
      value_foo
      """

  @require-mysql
  Scenario: Search replace with multiple where specifications
    Given a WP install
    And I run `wp post create --post_title='Pub foo' --post_name='pubpost' --post_status='publish' --porcelain`
    And save STDOUT as {PUB_ID}
    And I run `wp post create --post_title='Draft foo' --post_name='draftpost' --post_status='draft' --porcelain`
    And save STDOUT as {DRAFT_ID}
    And I run `wp option set test_option 'option_foo'`

    # Multiple where specs: posts must be published, options with specific name pattern
    When I run `wp search-replace 'foo' 'bar' --where='posts::post_status="publish";options::option_name LIKE "test_%"'`
    Then STDOUT should contain:
      """
      Success: Made 2 replacements.
      """

    When I run `wp post get {PUB_ID} --field=title`
    Then STDOUT should be:
      """
      Pub bar
      """

    When I run `wp post get {DRAFT_ID} --field=title`
    Then STDOUT should be:
      """
      Draft foo
      """

    When I run `wp option get test_option`
    Then STDOUT should be:
      """
      option_bar
      """

  @require-mysql
  Scenario: Search replace with where clause on multiple tables
    Given a WP install
    And I run `wp post create --post_title='Post fooooo' --post_name='postslug' --post_status='publish' --porcelain`
    And save STDOUT as {POST_ID}
    And I run `wp post meta add {POST_ID} testmeta 'meta_fooooo'`
    And I run `wp option set opt_name 'opt_fooooo'`

    # Apply where to posts (published only) and postmeta (where meta_key LIKE 'test%')
    # This should match the post_title and the testmeta value
    When I run `wp search-replace 'fooooo' 'bar' --where='posts::post_status="publish";postmeta::meta_key LIKE "test%"'`
    Then STDOUT should contain:
      """
      Success: Made 2 replacements.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Post bar
      """

    When I run `wp post meta get {POST_ID} testmeta`
    Then STDOUT should be:
      """
      meta_bar
      """

    # Options should not be affected by posts/postmeta where clause
    When I run `wp option get opt_name`
    Then STDOUT should be:
      """
      opt_fooooo
      """

  @require-mysql
  Scenario: Search replace combining where with dry-run
    Given a WP install
    And I run `wp post create --post_title='Test foo' --post_name='testslug' --post_status='publish' --porcelain`
    And save STDOUT as {POST_ID}
    And I run `wp post create --post_title='Draft foo' --post_name='draftslug' --post_status='draft' --porcelain`
    And save STDOUT as {DRAFT_ID}

    When I run `wp search-replace 'foo' 'bar' --where='posts::post_status="publish"' --dry-run`
    Then STDOUT should contain:
      """
      Success: 1 replacement to be made.
      """

    # Verify nothing was actually changed
    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Test foo
      """

    When I run `wp post get {DRAFT_ID} --field=title`
    Then STDOUT should be:
      """
      Draft foo
      """

  @require-mysql
  Scenario: Search replace with where clause using wildcards in table names
    Given a WP install
    And I run `wp post create --post_title='Post foo' --post_name='postname' --post_content='Content foo' --post_status='publish' --porcelain`
    And save STDOUT as {POST_ID}
    And I run `wp post meta add {POST_ID} test_meta 'meta_foo'`

    # Use wildcard pattern for table matching with WHERE clause
    When I run `wp search-replace 'foo' 'bar' 'wp_post*' --where='posts::post_status="publish";postmeta::post_id IN (SELECT ID FROM wp_posts WHERE post_status="publish")'`
    Then STDOUT should contain:
      """
      Success: Made 3 replacements.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Post bar
      """

    When I run `wp post meta get {POST_ID} test_meta`
    Then STDOUT should be:
      """
      meta_bar
      """

  @require-mysql
  Scenario: Where clause with conflicting column restrictions
    Given a WP install
    And I run `wp post create --post_title='Title foobar' --post_name='testpost' --post_content='Content foobar' --post_excerpt='Excerpt foobar' --post_status='publish' --porcelain`
    And save STDOUT as {POST_ID}

    # Use --where to limit to specific column and row condition
    When I try `wp search-replace 'foobar' 'replaced' --where='posts::post_status="publish"' --include-columns=post_title`
    Then STDERR should contain:
      """
      Warning: Column wildcard (*) was passed to --where. But --include-columns will still restrict replacements to columns: post_title
      """

    And STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    # Verify only title was changed
    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Title replaced
      """

    # Content should remain unchanged since we only specified post_title column
    When I run `wp post get {POST_ID} --field=content`
    Then STDOUT should be:
      """
      Content foobar
      """

    # Now test --where to limit by status (create draft post)
    When I run `wp post create --post_title='Draft foobar' --post_name='draftpost' --post_status='draft' --porcelain`
    Then save STDOUT as {DRAFT_ID}

    # Replace only in published posts using --where
    When I run `wp search-replace 'replaced' 'final' --where='posts::post_status="publish"'`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Title final
      """

    # Draft post should remain unchanged
    When I run `wp post get {DRAFT_ID} --field=title`
    Then STDOUT should be:
      """
      Draft foobar
      """

  @require-mysql
  Scenario: Where clause with verbose output
    Given a WP install
    And I run `wp post create --post_title='Test foo' --post_status='publish' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace 'foo' 'bar' --where='posts::post_status="publish"' --verbose`
    Then STDOUT should contain:
      """
      Checking: wp_posts.post_title
      """
    And STDOUT should contain:
      """
      rows affected
      """

  @require-mysql
  Scenario: Where specifications with and without columns for different tables
    Given a WP install
    And I run `wp post create --post_title='Title foo' --post_content='Content foo' --post_status='publish' --porcelain`
    And save STDOUT as {POST_ID}
    And I run `wp option add test_option 'option_foo'`

    When I run `wp search-replace 'foo' 'bar' --where='posts:post_title:post_status="publish";options::option_name="test_option"'`
    Then STDOUT should contain:
      """
      Success: Made 2 replacements.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Title bar
      """

    When I run `wp post get {POST_ID} --field=content`
    Then STDOUT should be:
      """
      Content foo
      """

    When I run `wp option get test_option`
    Then STDOUT should be:
      """
      option_bar
      """

  @require-mysql
  Scenario: Where conditions with OR and with LIKE patterns
    Given a WP install
    And I run `wp post create --post_title='Foo sale' --post_status='publish' --porcelain`
    And save STDOUT as {SALE_ID}
    And I run `wp post create --post_title='Foo other' --post_status='publish' --porcelain`
    And save STDOUT as {OTHER_ID}
    And I run `wp post create --post_title='nothing here' --post_status='private' --porcelain`

    When I run `wp search-replace 'Foo' 'Bar' --where='posts::post_status="publish" OR post_status="private"' --dry-run`
    Then STDOUT should contain:
      """
      Success: 2 replacements to be made.
      """

    When I run `wp search-replace 'Foo' 'Bar' --where='posts::post_title LIKE "%sale%"'`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp post get {SALE_ID} --field=title`
    Then STDOUT should be:
      """
      Bar sale
      """

    When I run `wp post get {OTHER_ID} --field=title`
    Then STDOUT should be:
      """
      Foo other
      """

  @require-mysql
  Scenario: Where clause with dry-run and a search string that differs when JSON-encoded
    Given a WP install
    And I run `wp post create --post_title='http://Foo.test published' --post_status='publish' --porcelain`
    And I run `wp post create --post_title='http://Foo.test draft' --post_status='draft' --porcelain`

    When I run `wp search-replace 'http://Foo.test' 'http://bar.test' wp_posts --where='posts::post_status="publish"' --dry-run`
    Then STDOUT should contain:
      """
      Success: 1 replacement to be made.
      """

  @require-mysql
  Scenario: Where conditions with semicolons inside quoted literals
    Given a WP install
    And I run `wp option update blogname 'Site foo'`
    And I run `wp post create --post_title='a;b foo' --porcelain`
    And save STDOUT as {POST1_ID}
    And I run `wp post create --post_title="it's;c foo" --porcelain`
    And save STDOUT as {POST2_ID}
    And I run `wp post create --post_title="it's;d foo" --porcelain`
    And save STDOUT as {POST3_ID}
    And I run `wp post create --post_title='other foo' --porcelain`
    And save STDOUT as {POST4_ID}

    When I run `wp search-replace foo bar --where="posts:post_title:post_title IN ('a;b foo', 'it\'s;c foo', 'it''s;d foo');options:option_value:option_name = 'blogname'"`
    Then STDOUT should contain:
      """
      Success: Made 4 replacements.
      """

    When I run `wp post get {POST1_ID} --field=title`
    Then STDOUT should be:
      """
      a;b bar
      """

    When I run `wp post get {POST2_ID} --field=title`
    Then STDOUT should be:
      """
      it's;c bar
      """

    When I run `wp post get {POST3_ID} --field=title`
    Then STDOUT should be:
      """
      it's;d bar
      """

    When I run `wp post get {POST4_ID} --field=title`
    Then STDOUT should be:
      """
      other foo
      """

    When I run `wp option get blogname`
    Then STDOUT should be:
      """
      Site bar
      """

  @require-mysql
  Scenario: Malformed where specifications are rejected before any table is processed
    Given a WP install
    And I run `wp post create --post_title='Post foo' --porcelain`
    And save STDOUT as {POST_ID}

    When I try `wp search-replace foo bar --where='wp_posts:post_title'`
    Then STDERR should be:
      """
      Error: Invalid --where specification 'wp_posts:post_title'. Expected format: <table>[,table]:[column,...]:<SQL-condition>.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where='posts::1=1;wp_postmeta:meta_value'`
    Then STDERR should be:
      """
      Error: Invalid --where specification 'wp_postmeta:meta_value'. Expected format: <table>[,table]:[column,...]:<SQL-condition>.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where=":post_title:1=1"`
    Then STDERR should be:
      """
      Error: Invalid --where specification ':post_title:1=1': no table given.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where="posts::post_title = 'Post foo"`
    Then STDERR should be:
      """
      Error: Invalid --where specification 'posts::post_title = 'Post foo': unterminated ' quote.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where=''`
    Then STDERR should be:
      """
      Error: Invalid --where specification: no condition given. Expected format: <table>[,table]:[column,...]:<SQL-condition>.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where='   '`
    Then STDERR should be:
      """
      Error: Invalid --where specification: no condition given. Expected format: <table>[,table]:[column,...]:<SQL-condition>.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where=';'`
    Then STDERR should be:
      """
      Error: Invalid --where specification: no condition given. Expected format: <table>[,table]:[column,...]:<SQL-condition>.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where='' --export=out.sql`
    Then STDERR should be:
      """
      Error: Invalid --where specification: no condition given. Expected format: <table>[,table]:[column,...]:<SQL-condition>.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where='posts::'`
    Then STDERR should be:
      """
      Error: Invalid --where specification 'posts::': no condition given.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where='posts:post_title:   '`
    Then STDERR should be:
      """
      Error: Invalid --where specification 'posts:post_title:': no condition given.
      """
    And the return code should be 1

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Post foo
      """

  @require-mysql
  Scenario: Where condition of 0 matches no rows
    Given a WP install
    And I run `wp post create --post_title='Post foo' --porcelain`
    And save STDOUT as {POST_ID}

    When I run `wp search-replace foo bar --where='wp_posts:post_title:0'`
    Then STDOUT should contain:
      """
      Success: Made 0 replacements.
      """

    When I run `wp search-replace foo bar --where='wp_posts:post_title:0' --precise`
    Then STDOUT should contain:
      """
      Success: Made 0 replacements.
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Post foo
      """

  @require-mysql
  Scenario Outline: Where condition selects the rows before any column is replaced
    Given a WP install
    And I run `wp post create --post_title='Title foo' --post_content='Content foo' --porcelain`
    And save STDOUT as {MATCH_ID}
    And I run `wp post create --post_title='Other foo' --post_content='Other none' --porcelain`
    And save STDOUT as {OTHER_ID}

    When I run `wp search-replace foo bar --where='<where>' --dry-run --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp search-replace foo bar --where='<where>' --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp post get {MATCH_ID} --field=title`
    Then STDOUT should be:
      """
      Title bar
      """

    When I run `wp post get {MATCH_ID} --field=content`
    Then STDOUT should be:
      """
      Content bar
      """

    When I run `wp post get {OTHER_ID} --field=title`
    Then STDOUT should be:
      """
      Other foo
      """

    Examples:
      | where                                                                            | flags     |
      | posts:post_content,post_title:post_content LIKE "%foo%"                          |           |
      | posts:post_content,post_title:post_content LIKE "%foo%"                          | --precise |
      | posts:post_title:post_content LIKE "%foo%";posts:post_content:post_title LIKE "%foo%" |           |
      | posts:post_title:post_content LIKE "%foo%";posts:post_content:post_title LIKE "%foo%" | --precise |

  @require-mysql
  Scenario Outline: Where condition on a text primary key replaces only the rows it selects
    Given a WP install
    And I run `wp db query "CREATE TABLE wp_slugs ( slug VARCHAR(20) NOT NULL, title TEXT, body TEXT, PRIMARY KEY (slug) )"`
    And I run `wp db query "INSERT INTO wp_slugs VALUES ('01', 'zero one foo', 'zero one foo'), ('1', 'one foo', 'one foo')"`

    When I run `wp search-replace foo bar --all-tables --where="wp_slugs::slug = '1'" --dry-run --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp search-replace foo bar --all-tables --where="wp_slugs::slug = '1'" --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp db query "SELECT CONCAT_WS('|', slug, title, body) FROM wp_slugs ORDER BY slug" --skip-column-names`
    Then STDOUT should be:
      """
      01|zero one foo|zero one foo
      1|one bar|one bar
      """

    Examples:
      | flags     |
      |           |
      | --precise |

  @require-mysql
  Scenario Outline: Where never replaces a primary key column
    Given a WP install
    And I run `wp db query "CREATE TABLE wp_keyed ( slug VARCHAR(20) NOT NULL, title TEXT, body TEXT, PRIMARY KEY (slug) )"`
    And I run `wp db query "INSERT INTO wp_keyed VALUES ('foo', 'foo', 'foo'), ('other', 'foo', 'foo')"`

    When I run `wp search-replace foo bar --all-tables --where="wp_keyed::slug = 'foo'" --dry-run --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp search-replace foo bar --all-tables --where="wp_keyed::slug = 'foo'" --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp db query "SELECT CONCAT_WS('|', slug, title, body) FROM wp_keyed ORDER BY slug" --skip-column-names`
    Then STDOUT should be:
      """
      foo|bar|bar
      other|foo|foo
      """

    Examples:
      | flags     |
      |           |
      | --precise |

  @require-mysql
  Scenario Outline: Where with --precise updates only the selected row of a string primary key named like a WordPress integer column
    Given a WP install
    And I run `wp db query "CREATE TABLE wp_idkeyed ( ID VARCHAR(20) NOT NULL, title TEXT, body TEXT, PRIMARY KEY (ID) )"`
    And I run `wp db query "INSERT INTO wp_idkeyed VALUES ('01', 'zero one foo', 'zero one foo'), ('1', 'one foo', 'one foo')"`

    When I run `wp search-replace foo bar --all-tables --where="<where>" --precise --format=count`
    Then STDOUT should be:
      """
      <count>
      """

    When I run `wp db query "SELECT CONCAT_WS('|', ID, title, body) FROM wp_idkeyed ORDER BY ID" --skip-column-names`
    Then STDOUT should be:
      """
      01|zero one foo|zero one foo
      1|<title>|one bar
      """

    Examples:
      | where                    | count | title   |
      | wp_idkeyed:body:ID = '1' | 1     | one foo |
      | wp_idkeyed::ID = '1'     | 2     | one bar |

  @require-mysql
  Scenario Outline: Where on a table whose primary key is a prefix of a text column
    Given a WP install
    And I run `wp db query "CREATE TABLE wp_prefixed ( slug TEXT NOT NULL, title TEXT, body TEXT, PRIMARY KEY (slug(32)) )"`
    And I run `wp db query "INSERT INTO wp_prefixed VALUES ('one-slug-that-is-longer-than-its-32-character-key', 'foo', 'foo'), ('two-slug-that-is-longer-than-its-32-character-key', 'foo', 'foo')"`

    When I run `wp search-replace foo bar --all-tables --where="wp_prefixed::slug = 'one-slug-that-is-longer-than-its-32-character-key'" --dry-run --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp search-replace foo bar --all-tables --where="wp_prefixed::slug = 'one-slug-that-is-longer-than-its-32-character-key'" --format=count <flags>`
    Then STDOUT should be:
      """
      2
      """

    When I run `wp db query "SELECT CONCAT_WS('|', slug, title, body) FROM wp_prefixed ORDER BY slug" --skip-column-names`
    Then STDOUT should be:
      """
      one-slug-that-is-longer-than-its-32-character-key|bar|bar
      two-slug-that-is-longer-than-its-32-character-key|foo|foo
      """

    Examples:
      | flags     |
      |           |
      | --precise |

  @require-mysql
  Scenario Outline: A failed row selection stops before any column is replaced
    Given a WP install
    And I run `wp post create --post_title='Title foo' --post_content='Content foo' --porcelain`
    And save STDOUT as {POST_ID}

    When I try `wp search-replace foo bar --where='posts:post_content,post_title:no_such_column = 1' <flags>`
    Then STDERR should contain:
      """
      Error: Could not select the rows of table 'wp_posts' that --where matches:
      """
    And STDERR should contain:
      """
      no_such_column
      """
    And the return code should be 1

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Title foo
      """

    When I run `wp post get {POST_ID} --field=content`
    Then STDOUT should be:
      """
      Content foo
      """

    Examples:
      | flags     |
      |           |
      | --dry-run |
      | --precise |

  @require-mysql
  Scenario: A missing privilege for the temporary table gives a clear error
    Given a WP install
    And a wp-content/mu-plugins/deny-temporary-tables.php file:
      """
      <?php
      // A temporary table in information_schema is always denied, like a missing CREATE TEMPORARY TABLES privilege.
      add_filter(
        'query',
        function ( $query ) {
          return preg_replace( '/^CREATE TEMPORARY TABLE /', 'CREATE TEMPORARY TABLE information_schema.', $query );
        }
      );
      """
    And I run `wp post create --post_title='Title foo' --post_content='Content foo' --porcelain`
    And save STDOUT as {POST_ID}

    When I try `wp search-replace foo bar --where='posts::post_status = "publish" OR post_status = "draft"'`
    Then STDERR should contain:
      """
      Error: Could not create a temporary table to hold the rows of table 'wp_posts' that --where matches:
      """
    And STDERR should contain:
      """
      needs the CREATE TEMPORARY TABLES privilege; without it, replace one column per run
      """
    And the return code should be 1

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Title foo
      """

  @require-sqlite
  Scenario: Where conditions for several columns of a table are rejected on SQLite
    Given a WP install
    And I run `wp post create --post_title='Title foo' --post_content='Content foo' --porcelain`
    And save STDOUT as {POST_ID}

    When I try `wp search-replace foo bar --where='posts:post_content,post_title:post_content LIKE "%foo%"'`
    Then STDERR should contain:
      """
      Error: Replacing several columns of table 'wp_posts' with --where is not supported on SQLite.
      """
    And the return code should be 1

    # Read the title from the database: search-replace doesn't flush a persistent object cache.
    When I run `wp db query "SELECT post_title FROM wp_posts WHERE ID = {POST_ID}" --skip-column-names`
    Then STDOUT should be:
      """
      Title foo
      """

    When I run `wp search-replace foo bar --where='posts:post_title:post_content LIKE "%foo%"'`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp db query "SELECT post_title FROM wp_posts WHERE ID = {POST_ID}" --skip-column-names`
    Then STDOUT should be:
      """
      Title bar
      """

  Scenario: Where clause cannot be combined with an export
    Given a WP install

    When I try `wp search-replace 'foo' 'bar' --where='posts::post_status="publish"' --export=out.sql`
    Then STDERR should be:
      """
      Error: You cannot supply --where or --no-revisions together with --export.
      """
    And the return code should be 1

  @require-mysql
  Scenario: Column-scoped where is intersected with --include-columns
    Given a WP install
    And I run `wp post create --post_title='Title1 foo' --post_content='Content1 foo' --post_status='publish' --porcelain`
    And save STDOUT as {POST1_ID}
    And I run `wp post create --post_title='Title2 foo' --post_content='Content2 foo' --post_status='draft' --porcelain`
    And save STDOUT as {POST2_ID}
    And I run `wp option add test_where_opt 'Option foo'`

    # Disjoint --include-columns must not trigger an unfiltered update of post_content.
    When I run `wp search-replace foo bar --where='posts:post_title:ID={POST1_ID}' --include-columns=post_content`
    Then STDOUT should contain:
      """
      Success: Made 0 replacements.
      """

    # Overlapping --include-columns must only update the column covered by --where, on matching rows.
    When I run `wp search-replace foo bar --where='posts:post_title:ID={POST1_ID}' --include-columns=post_title,post_content`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    # Read directly from the database: search-replace doesn't flush a persistent object cache.
    When I run `wp db query "SELECT CONCAT_WS('|', post_title, post_content) FROM wp_posts WHERE ID IN ({POST1_ID}, {POST2_ID}) ORDER BY ID" --skip-column-names`
    Then STDOUT should be:
      """
      Title1 bar|Content1 foo
      Title2 foo|Content2 foo
      """

    # --include-columns restricts multi-column and multi-table --where specifications.
    When I run `wp search-replace foo baz --where='posts:post_content,post_title:ID={POST2_ID};options:option_value:option_name="test_where_opt"' --include-columns=post_title`
    Then STDOUT should contain:
      """
      Success: Made 1 replacement.
      """

    When I run `wp db query "SELECT CONCAT_WS('|', post_title, post_content) FROM wp_posts WHERE ID = {POST2_ID}" --skip-column-names`
    Then STDOUT should be:
      """
      Title2 baz|Content2 foo
      """

    When I run `wp db query "SELECT option_value FROM wp_options WHERE option_name = 'test_where_opt'" --skip-column-names`
    Then STDOUT should be:
      """
      Option foo
      """

  @require-mysql
  Scenario: A failed single-column where clause aborts with an error
    Given a WP install
    And I run `wp post create --post_title='Parent foo' --porcelain`
    And save STDOUT as {PARENT_ID}
    And I run `wp post create --post_title='Child foo' --post_parent={PARENT_ID} --porcelain`
    And save STDOUT as {CHILD_ID}

    When I try `wp search-replace foo bar --where='posts:post_title:no_such_column = 1'`
    Then STDERR should contain:
      """
      Error: Error selecting the rows of column 'post_title' in table 'wp_posts':
      """
    And STDERR should contain:
      """
      no_such_column
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where='posts:post_title:no_such_column = 1' --dry-run`
    Then STDERR should contain:
      """
      Error: Error selecting the rows of column 'post_title' in table 'wp_posts':
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --where='posts:post_title:no_such_column = 1' --precise`
    Then STDERR should contain:
      """
      Error: Error selecting the rows of column 'post_title' in table 'wp_posts':
      """
    And the return code should be 1

    # A self-referencing subquery passes SELECT, then fails the live UPDATE with MySQL error 1093.
    When I try `wp search-replace foo bar --where='posts:post_title:ID IN (SELECT post_parent FROM wp_posts)'`
    Then STDERR should contain:
      """
      Error: Error updating column 'post_title' in table 'wp_posts':
      """
    And the return code should be 1

    When I run `wp post get {PARENT_ID} --field=title`
    Then STDOUT should be:
      """
      Parent foo
      """

    When I run `wp post get {CHILD_ID} --field=title`
    Then STDOUT should be:
      """
      Child foo
      """

  @require-mysql
  Scenario: Where resolves only registered wpdb table aliases, not arbitrary wpdb properties
    Given a WP install
    And a setup-wpdb-prop-tables.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'CREATE TABLE `tables` ( id INT NOT NULL PRIMARY KEY, val TEXT )' );
      $wpdb->query( "INSERT INTO `tables` VALUES (1, 'one foo'), (2, 'two foo')" );
      $wpdb->query( 'CREATE TABLE `prefix` ( id INT NOT NULL PRIMARY KEY, val TEXT )' );
      $wpdb->query( "INSERT INTO `prefix` VALUES (1, 'one foo'), (2, 'two foo')" );
      """
    And a check-wpdb-prop-tables.php file:
      """
      <?php
      global $wpdb;
      foreach ( array( 'tables', 'prefix' ) as $table ) {
        $rows = $wpdb->get_col( "SELECT CONCAT_WS('|', id, val) FROM `{$table}` ORDER BY id" );
        foreach ( $rows as $row ) {
          echo $table, ':', $row, "\n";
        }
      }
      """
    And I run `wp post create --post_title='Post foo' --porcelain`
    And save STDOUT as {POST_ID}
    And I run `wp eval-file setup-wpdb-prop-tables.php`

    When I run `wp search-replace foo bar --all-tables --where='tables::id=1;prefix::id=1'`
    Then STDOUT should contain:
      """
      Success: Made 2 replacements.
      """
    And STDERR should be empty

    When I run `wp eval-file check-wpdb-prop-tables.php`
    Then STDOUT should be:
      """
      tables:1|one bar
      tables:2|two foo
      prefix:1|one bar
      prefix:2|two foo
      """

    When I run `wp post get {POST_ID} --field=title`
    Then STDOUT should be:
      """
      Post foo
      """

  @require-mysql
  Scenario: Single-column where selection is preserved across PHP pages
    Given a WP install
    And a setup-where-pages.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'CREATE TABLE wp_items ( id INT NOT NULL PRIMARY KEY, body TEXT, eligible INT NOT NULL DEFAULT 1 )' );
      $values = array();
      for ( $i = 1; $i <= 505; $i++ ) {
        $values[] = "({$i}, 'foo', 1)";
      }
      $wpdb->query( 'INSERT INTO wp_items (id, body, eligible) VALUES ' . implode( ',', $values ) );
      """
    And I run `wp eval-file setup-where-pages.php`

    When I run `wp search-replace foo bar --precise --all-tables --where="wp_items:body:(SELECT COUNT(*) FROM wp_items WHERE body='foo')=505" --dry-run --format=count`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp search-replace foo bar --precise --all-tables --where="wp_items:body:(SELECT COUNT(*) FROM wp_items WHERE body='foo')=505" --format=count`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'bar'" --skip-column-names`
    Then STDOUT should be:
      """
      505
      """

    # Page 1 is re-read from the captured key table so a change before capture is respected.
    Given a reread-page-one.php file:
      """
      <?php
      add_filter(
        'query',
        function ( $query ) {
          static $done = false;
          if ( ! $done && 0 === strpos( $query, 'CREATE TEMPORARY TABLE ' ) ) {
            $done = true;
            global $wpdb;
            $wpdb->dbh->query( 'UPDATE wp_items SET eligible = 0 WHERE id = 1' );
          }
          return $query;
        }
      );
      WP_CLI::run_command(
        array( 'search-replace', 'bar', 'baz' ),
        array(
          'precise'    => true,
          'all-tables' => true,
          'where'      => 'wp_items:body:eligible = 1',
          'format'     => 'count',
        )
      );
      """
    When I run `wp eval-file reread-page-one.php`
    Then STDOUT should be:
      """
      504
      """

    When I run `wp db query "SELECT body FROM wp_items WHERE id = 1" --skip-column-names`
    Then STDOUT should be:
      """
      bar
      """

  @require-mysql
  Scenario: Single-column multi-page where without temporary table privilege rejects subqueries and allows row-local predicates
    Given a WP install
    And a wp-content/mu-plugins/deny-temporary-tables.php file:
      """
      <?php
      add_filter(
        'query',
        function ( $query ) {
          return preg_replace( '/^CREATE TEMPORARY TABLE /', 'CREATE TEMPORARY TABLE information_schema.', $query );
        }
      );
      """
    And a setup-where-pages.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'CREATE TABLE wp_items ( id INT NOT NULL PRIMARY KEY, body TEXT )' );
      $values = array();
      for ( $i = 1; $i <= 505; $i++ ) {
        $values[] = "({$i}, 'foo')";
      }
      $wpdb->query( 'INSERT INTO wp_items (id, body) VALUES ' . implode( ',', $values ) );
      """
    And I run `wp eval-file setup-where-pages.php`

    When I try `wp search-replace foo bar --precise --all-tables --where="wp_items:body:(SELECT COUNT(*) FROM wp_items WHERE body='foo')=505"`
    Then STDERR should contain:
      """
      Preserving the --where row selection across pages needs the CREATE TEMPORARY TABLES privilege.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --precise --all-tables --where='wp_items:body:(/*!50000SELECT*/ COUNT(*) FROM wp_items)=505'`
    Then STDERR should contain:
      """
      Preserving the --where row selection across pages needs the CREATE TEMPORARY TABLES privilege.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --precise --all-tables --where='wp_items:body:id > 0 /*M!100000 AND (SELECT 1)=1 */'`
    Then STDERR should contain:
      """
      Preserving the --where row selection across pages needs the CREATE TEMPORARY TABLES privilege.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --precise --all-tables --where='wp_items:body:1--(SELECT 1)=2'`
    Then STDERR should contain:
      """
      Preserving the --where row selection across pages needs the CREATE TEMPORARY TABLES privilege.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --precise --all-tables --where="wp_items:body:/* ' */ (SELECT COUNT(*) FROM wp_items)=505 /* ' */"`
    Then STDERR should contain:
      """
      Preserving the --where row selection across pages needs the CREATE TEMPORARY TABLES privilege.
      """
    And the return code should be 1

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'foo'" --skip-column-names`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp search-replace foo bar --precise --all-tables --where="wp_items:body:body != 'it\'s SELECT' /* SELECT */" --format=count`
    Then STDOUT should be:
      """
      505
      """

    Given a run-line-comments.php file:
      """
      <?php
      WP_CLI::run_command(
        array( 'search-replace', 'bar', 'baz' ),
        array(
          'precise'    => true,
          'all-tables' => true,
          'where'      => "wp_items:body:id > 0 -- SELECT\nAND id > 0 # SELECT\nAND id < 1000",
          'format'     => 'count',
        )
      );
      """
    When I run `wp eval-file run-line-comments.php`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'baz'" --skip-column-names`
    Then STDOUT should be:
      """
      505
      """

    # Exactly one full 500-row page does not need a temporary table.
    When I run `wp db query "DELETE FROM wp_items WHERE id > 500"`
    And I run `wp search-replace baz qux --precise --all-tables --where="wp_items:body:(SELECT COUNT(*) FROM wp_items WHERE body='baz')=500" --format=count`
    Then STDOUT should be:
      """
      500
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'qux'" --skip-column-names`
    Then STDOUT should be:
      """
      500
      """

  @require-sqlite
  Scenario: Single-column multi-page where on SQLite rejects subqueries and allows row-local predicates
    Given a WP install
    And a setup-where-pages.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'CREATE TABLE wp_items ( id INT NOT NULL PRIMARY KEY, body TEXT )' );
      for ( $start = 1; $start <= 505; $start += 100 ) {
        $values = array();
        $end    = min( $start + 99, 505 );
        for ( $i = $start; $i <= $end; $i++ ) {
          $values[] = "({$i}, 'foo')";
        }
        $wpdb->query( 'INSERT INTO wp_items (id, body) VALUES ' . implode( ',', $values ) );
      }
      """
    And I run `wp eval-file setup-where-pages.php`

    When I try `wp search-replace foo bar --precise --all-tables --where="wp_items:body:(SELECT COUNT(*) FROM wp_items WHERE body='foo')=505"`
    Then STDERR should contain:
      """
      Error: Preserving the --where row selection across pages for table 'wp_items' is not supported on SQLite.
      """
    And the return code should be 1

    When I try `wp search-replace foo bar --precise --all-tables --where='wp_items:body:(/*!50000SELECT*/ COUNT(*) FROM wp_items)=505'`
    Then STDERR should contain:
      """
      Error: Preserving the --where row selection across pages for table 'wp_items' is not supported on SQLite.
      """
    And the return code should be 1

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'foo'" --skip-column-names`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp search-replace foo bar --precise --all-tables --where="wp_items:body:id > 0 /* SELECT */" --format=count`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'bar'" --skip-column-names`
    Then STDOUT should be:
      """
      505
      """

    # Exactly one full 500-row page does not need a temporary table.
    When I run `wp db query "DELETE FROM wp_items WHERE id > 500"`
    And I run `wp search-replace bar baz --precise --all-tables --where="wp_items:body:(SELECT COUNT(*) FROM wp_items WHERE body='bar')=500" --format=count`
    Then STDOUT should be:
      """
      500
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'baz'" --skip-column-names`
    Then STDOUT should be:
      """
      500
      """

  @require-sqlite
  Scenario: Single-column multi-page where on SQLite rejects tables with triggers
    Given a WP install
    And a setup-where-trigger.php file:
      """
      <?php
      global $wpdb;
      $wpdb->query( 'CREATE TABLE wp_items ( id INT NOT NULL PRIMARY KEY, body TEXT, eligible INT NOT NULL )' );
      for ( $start = 1; $start <= 505; $start += 100 ) {
        $values = array();
        $end    = min( $start + 99, 505 );
        for ( $i = $start; $i <= $end; $i++ ) {
          $values[] = "({$i}, 'foo', 1)";
        }
        $wpdb->query( 'INSERT INTO wp_items (id, body, eligible) VALUES ' . implode( ',', $values ) );
      }
      $wpdb->get_driver()->get_sqlite_pdo()->exec(
        'CREATE TRIGGER change_later_eligibility AFTER UPDATE OF body ON wp_items WHEN NEW.id = 1 BEGIN UPDATE wp_items SET eligible = 0 WHERE id = 501; END'
      );
      """
    And I run `wp eval-file setup-where-trigger.php`

    When I try `wp search-replace foo bar --precise --all-tables --where="wp_items:body:eligible = 1"`
    Then STDERR should contain:
      """
      Error: Preserving the --where row selection across pages for table 'wp_items' is not supported on SQLite.
      """
    And the return code should be 1

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'foo' AND eligible = 1" --skip-column-names`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp eval 'global $wpdb; $wpdb->get_driver()->get_sqlite_pdo()->exec( "DROP TRIGGER change_later_eligibility" );'`
    And I run `wp search-replace foo bar --precise --all-tables --where="wp_items:body:eligible = 1" --format=count`
    Then STDOUT should be:
      """
      505
      """

    When I run `wp db query "SELECT COUNT(*) FROM wp_items WHERE body = 'bar'" --skip-column-names`
    Then STDOUT should be:
      """
      505
      """
