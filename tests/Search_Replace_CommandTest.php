<?php

namespace WP_CLI\Search\Tests;

use ReflectionMethod;
use Search_Replace_Command;
use WP_CLI\Tests\TestCase;

/**
 * Tests the column type classifiers and SQL quoting helpers of Search_Replace_Command.
 */
class Search_Replace_CommandTest extends TestCase {

	/**
	 * Calls a private static method of Search_Replace_Command.
	 *
	 * @param string $method  Method name.
	 * @param mixed  ...$args Method arguments.
	 * @return mixed Method return value.
	 */
	private static function call( $method, ...$args ) {
		$reflection = new ReflectionMethod( Search_Replace_Command::class, $method );
		if ( PHP_VERSION_ID < 80100 ) {
			$reflection->setAccessible( true );
		}
		return $reflection->invokeArgs( null, $args );
	}

	public function test_is_numeric_col_detects_numeric_types() {
		$types = array(
			'tinyint(1)',
			'smallint(5) unsigned',
			'mediumint(8)',
			'int(11)',
			'INT',
			'integer',
			'bigint(20) unsigned',
			'bigint',
			'decimal(10,2)',
			'numeric(5)',
			'dec(4,1)',
			'fixed(4,1)',
			'float',
			'double',
			'real',
			'bit(1)',
			'bool',
			'boolean',
			'year(4)',
			' int(11) ',
		);

		foreach ( $types as $type ) {
			$this->assertTrue( self::call( 'is_numeric_col', $type ), $type );
		}
	}

	public function test_is_numeric_col_rejects_non_numeric_types() {
		$types = array(
			'varchar(191)',
			'char(32)',
			'text',
			'longtext',
			'binary(16)',
			'varbinary(255)',
			'datetime',
			'date',
			"enum('1','2')",
			"set('1','2')",
			'point',
			'internal_type',
			'integers',
		);

		foreach ( $types as $type ) {
			$this->assertFalse( self::call( 'is_numeric_col', $type ), $type );
		}
	}

	public function test_is_enum_col() {
		$this->assertTrue( self::call( 'is_enum_col', "enum('1','2','10')" ) );
		$this->assertTrue( self::call( 'is_enum_col', "ENUM ('a','b')" ) );
		$this->assertTrue( self::call( 'is_enum_col', "set('a','b')" ) );
		$this->assertFalse( self::call( 'is_enum_col', 'varchar(10)' ) );
		$this->assertFalse( self::call( 'is_enum_col', 'int(11)' ) );
		$this->assertFalse( self::call( 'is_enum_col', 'settings' ) );
	}

	public function test_esc_sql_value_quotes_integer_looking_text_values() {
		$this->assertSame( "'1'", self::call( 'esc_sql_value', '1' ) );
		$this->assertSame( "'001'", self::call( 'esc_sql_value', '001' ) );
		$this->assertSame( "'-1'", self::call( 'esc_sql_value', '-1', false ) );
		$this->assertSame( "'1abc'", self::call( 'esc_sql_value', '1abc', false ) );
		$this->assertSame( "'it\\'s'", self::call( 'esc_sql_value', "it's", false ) );
	}

	public function test_esc_sql_value_leaves_integers_unquoted_for_numeric_columns() {
		$this->assertSame( '1', self::call( 'esc_sql_value', '1', true ) );
		$this->assertSame( '0', self::call( 'esc_sql_value', '0', true ) );
		$this->assertSame( '+5', self::call( 'esc_sql_value', '+5', true ) );
		$this->assertSame( '-9223372036854775808', self::call( 'esc_sql_value', '-9223372036854775808', true ) ); // Signed BIGINT minimum.
		$this->assertSame( '9223372036854775807', self::call( 'esc_sql_value', '9223372036854775807', true ) ); // Signed BIGINT maximum.
		$this->assertSame( '18446744073709551615', self::call( 'esc_sql_value', '18446744073709551615', true ) ); // Unsigned BIGINT maximum.
	}

	public function test_esc_sql_value_quotes_non_integers_for_numeric_columns() {
		$this->assertSame( "'1.5'", self::call( 'esc_sql_value', '1.5', true ) );
		$this->assertSame( "'1e3'", self::call( 'esc_sql_value', '1e3', true ) );
		$this->assertSame( "'123456789012345678901'", self::call( 'esc_sql_value', '123456789012345678901', true ) ); // 21 digits.
		$this->assertSame( "''", self::call( 'esc_sql_value', '', true ) );
	}

	public function test_esc_sql_value_handles_arrays() {
		$this->assertSame( array( "'1'", "'a'" ), self::call( 'esc_sql_value', array( '1', 'a' ) ) );
		$this->assertSame( array( '1', "'a'" ), self::call( 'esc_sql_value', array( '1', 'a' ), true ) );
	}

	public function test_esc_sql_key_order() {
		$this->assertSame( '`id`', self::call( 'esc_sql_key_order', 'id' ) );
		$this->assertSame( '`id`', self::call( 'esc_sql_key_order', 'id', false ) );
		$this->assertSame( 'CAST(`id` AS CHAR)', self::call( 'esc_sql_key_order', 'id', true ) );
		$this->assertSame( 'CAST(`we``ird` AS CHAR)', self::call( 'esc_sql_key_order', 'we`ird', true ) );
	}
}
