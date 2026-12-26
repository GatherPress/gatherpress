<?php
/**
 * Class handles unit tests for GatherPress\Core\Date_Format.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Tests\Core;

use GatherPress\Core\Date_Format;
use GatherPress\Core\Utility as Core_Utility;
use GatherPress\Tests\Base;
use PMC\Unit_Test\Utility;

/**
 * Class Test_Date_Format.
 *
 * @coversDefaultClass \GatherPress\Core\Date_Format
 */
class Test_Date_Format extends Base {

	/**
	 * A format's date and time each keep what belongs to them.
	 *
	 * @since TBD
	 *
	 * @covers ::__construct
	 * @covers ::date
	 * @covers ::time
	 *
	 * @dataProvider data_formats
	 *
	 * @param string $format   The format to split.
	 * @param array  $expected The date part and the time part.
	 *
	 * @return void
	 */
	public function test_date_and_time( string $format, array $expected ): void {
		$date_format = new Date_Format( $format );

		$this->assertSame( $expected['date'], $date_format->date() );
		$this->assertSame( $expected['time'], $date_format->time() );
	}

	/**
	 * Data provider for test_date_and_time.
	 *
	 * @since TBD
	 *
	 * @return array[]
	 */
	public function data_formats(): array {
		return array(
			'the date comes first' => array(
				'j. F Y \u\m H:i \U\h\r',
				array(
					'date' => 'j. F Y',
					'time' => 'H:i \U\h\r',
				),
			),
			'the time comes first' => array(
				'H:i \U\h\r, j. F Y',
				array(
					'date' => 'j. F Y',
					'time' => 'H:i \U\h\r',
				),
			),
			'only a date'          => array(
				'Y年n月j日 T',
				array(
					'date' => 'Y年n月j日',
					'time' => '',
				),
			),
			'timezone in brackets' => array(
				'F j, Y g:i a (T)',
				array(
					'date' => 'F j, Y',
					'time' => 'g:i a',
				),
			),
			'only a time'          => array(
				'g:i a T',
				array(
					'date' => '',
					'time' => 'g:i a',
				),
			),
			'no format characters' => array(
				'\a\t',
				array(
					'date' => '',
					'time' => '',
				),
			),
		);
	}

	/**
	 * Splitting into pieces starts a new one at each change between date and time.
	 *
	 * @since TBD
	 *
	 * @covers ::split_into_pieces
	 *
	 * @return void
	 */
	public function test_split_into_pieces(): void {
		$pieces = static fn( string $format ): array => array_map(
			static fn( array $piece ): array => array(
				$piece['kind'],
				implode( '', array_column( $piece['tokens'], 'value' ) ),
			),
			Utility::invoke_hidden_static_method(
				Date_Format::class,
				'split_into_pieces',
				array( Core_Utility::tokenize_date_format( $format ) )
			)
		);

		$this->assertSame(
			array( array( 'date', '\H F j ' ), array( 'time', 'g:i a, ' ), array( 'date', 'Y' ) ),
			$pieces( '\H F j g:i a T, Y' ),
			'Escaped text is no time, what comes first joins the first piece, and the timezone is left out.'
		);
		$this->assertSame( array(), $pieces( '\a\t - T' ) );
		$this->assertSame(
			array( array( 'date', 'F j ' ), array( 'time', 'g:i a ' ), array( 'date', '(l)' ) ),
			$pieces( 'F j g:i a (l)' ),
			'An opening bracket goes with what it opens.'
		);

		foreach ( array( '(T)', '[T]', '(e)', '(P)', '(T, P)', '( T )' ) as $timezone ) {
			$this->assertSame(
				array( array( 'date', 'F j, Y ' ), array( 'time', 'g:i a' ) ),
				$pieces( 'F j, Y g:i a ' . $timezone ),
				'The brackets around a timezone go with it.'
			);
		}

		$this->assertSame(
			array( array( 'time', ' g:i a' ) ),
			$pieces( '(T) g:i a' ),
			'The brackets go when they come first too.'
		);
		$this->assertSame(
			array( array( 'date', 'F j, Y ' ), array( 'time', '(g:i a)' ) ),
			$pieces( 'F j, Y (g:i a T)' ),
			'Brackets that hold more than a timezone stay.'
		);
	}

	/**
	 * Brackets that hold a timezone and no other text are dropped, along with the space before them.
	 *
	 * @since TBD
	 *
	 * @covers ::drop_bracketed_timezones
	 *
	 * @return void
	 */
	public function test_drop_bracketed_timezones(): void {
		$drop = static fn( string $format ): string => implode(
			'',
			array_column(
				Utility::invoke_hidden_static_method(
					Date_Format::class,
					'drop_bracketed_timezones',
					array( Core_Utility::tokenize_date_format( $format ), array( 'T', 'P' ) )
				),
				'value'
			)
		);

		$this->assertSame( 'g:i a', $drop( 'g:i a (T)' ) );
		$this->assertSame( 'g:i a, Y', $drop( 'g:i a[T, P], Y' ) );
		$this->assertSame( 'g:i a', $drop( 'g:i a (T | P)' ) );
		$this->assertSame( '', $drop( '(T)' ) );
		$this->assertSame( 'g:i a', $drop( 'g:i a \(T\)' ), 'Escaped brackets are brackets too.' );
		$this->assertSame( 'g:i a\h', $drop( 'g:i a \(T\)\h' ), 'Also in a run of escaped text.' );
		$this->assertSame( 'g:i a', $drop( "g:i a (T\u{85}\u{FEFF})" ), 'Any space goes, as in JavaScript.' );
		$this->assertSame( 'g:i a ()', $drop( 'g:i a ()' ), 'Brackets without a timezone stay.' );
		$this->assertSame( 'g:i a (---)', $drop( 'g:i a (---)' ) );
		$this->assertSame( '(g:i a T)', $drop( '(g:i a T)' ) );
		$this->assertSame( 'g:i a (\U\T\C P)', $drop( 'g:i a (\U\T\C P)' ) );
		$this->assertSame( 'g:i a (T[)', $drop( 'g:i a (T[)' ), 'So do those with one left open in them.' );
		$this->assertSame( 'g:i a (T', $drop( 'g:i a (T' ), 'Brackets left open stay.' );
		$this->assertSame( 'g:i a (T]', $drop( 'g:i a (T]' ), 'The brackets must match.' );
		$this->assertSame( ') H:i', $drop( ') H:i' ), 'A closing bracket with nothing before it stays.' );
	}

	/**
	 * A timezone in brackets goes the same way whatever characters are around it.
	 *
	 * @since TBD
	 *
	 * @covers ::time
	 *
	 * @return void
	 */
	public function test_time_with_unusual_characters(): void {
		foreach ( array( "\u{85}", "\u{FEFF}", "\u{180E}" ) as $space ) {
			$this->assertSame(
				'H:i',
				( new Date_Format( "H:i{$space}(T)" ) )->time(),
				'The same characters are spaces as in JavaScript.'
			);
		}

		$this->assertSame(
			"H:i \\(\\h\\\xff\\)",
			( new Date_Format( "H:i \\(T\\h\\\xff\\)" ) )->time(),
			'Brackets around text that is not valid UTF-8 stay.'
		);
	}

	/**
	 * A run of escaped characters becomes a token for each, and nothing else changes.
	 *
	 * @since TBD
	 *
	 * @covers ::split_escapes
	 *
	 * @return void
	 */
	public function test_split_escapes(): void {
		$tokens = Utility::invoke_hidden_static_method(
			Date_Format::class,
			'split_escapes',
			array( Core_Utility::tokenize_date_format( "H\n\日\)\\" ) )
		);

		$this->assertSame( array( 'H', "\n", '\日', '\)', '\\' ), array_column( $tokens, 'value' ) );
		$this->assertSame(
			array( 'char', 'char', 'literal', 'literal', 'literal' ),
			array_column( $tokens, 'type' )
		);

		foreach ( array( "Y年 H:i \xff", "H:i \\h\\\xe0\\)" ) as $format ) {
			$tokens = Utility::invoke_hidden_static_method(
				Date_Format::class,
				'split_escapes',
				array( Core_Utility::tokenize_date_format( $format ) )
			);

			$this->assertSame(
				$format,
				implode( '', array_column( $tokens, 'value' ) ),
				'Text that is not valid UTF-8 stays whole.'
			);
		}
	}

	/**
	 * Joining the pieces of one kind keeps the punctuation from around what was between them.
	 *
	 * @since TBD
	 *
	 * @covers ::join_pieces
	 *
	 * @return void
	 */
	public function test_join_pieces(): void {
		$join = static fn( string $format, string $kind ): string => Utility::invoke_hidden_method(
			new Date_Format( $format ),
			'join_pieces',
			array( $kind )
		);

		$this->assertSame( 'F j, Y', $join( 'F j g:i a, Y', 'date' ), 'The punctuation after the time.' );
		$this->assertSame( 'F j, Y', $join( 'F j, g:i a Y', 'date' ), 'The punctuation before the time.' );
		$this->assertSame( 'g i', $join( 'g F j, Y i', 'time' ) );
		$this->assertSame( '', $join( 'F j', 'time' ) );
	}

	/**
	 * Trailing separators are the unescaped ones a run of tokens ends with.
	 *
	 * @since TBD
	 *
	 * @covers ::trailing_separators
	 *
	 * @return void
	 */
	public function test_trailing_separators(): void {
		$trailing = static fn( string $format ): string => implode(
			'',
			array_column(
				Utility::invoke_hidden_static_method(
					Date_Format::class,
					'trailing_separators',
					array( Core_Utility::tokenize_date_format( $format ) )
				),
				'value'
			)
		);

		$this->assertSame( ', ', $trailing( 'g:i a, ' ) );
		$this->assertSame( ' ', $trailing( 'g:i a \- ' ) );
		$this->assertSame( '', $trailing( 'g:i a' ) );
		$this->assertSame( ' - ', $trailing( ' - ' ) );
	}

	/**
	 * Dropping the lead-in removes the escaped words and spaces ending a date.
	 *
	 * @since TBD
	 *
	 * @covers ::drop_lead_in
	 *
	 * @return void
	 */
	public function test_drop_lead_in(): void {
		$this->assertSame(
			Core_Utility::tokenize_date_format( 'j. F Y' ),
			Utility::invoke_hidden_method(
				new Date_Format( '' ),
				'drop_lead_in',
				array( Core_Utility::tokenize_date_format( 'j. F Y \u\m ' ) )
			),
			'Failed to assert the escaped word and spaces before the time were dropped.'
		);
		$this->assertSame(
			array(),
			Utility::invoke_hidden_method(
				new Date_Format( '' ),
				'drop_lead_in',
				array( Core_Utility::tokenize_date_format( ' \u\m' ) )
			),
			'Failed to assert a lead-in with nothing before it leaves no tokens.'
		);
	}
}
