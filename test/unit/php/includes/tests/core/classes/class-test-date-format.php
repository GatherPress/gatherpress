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
	 * Brackets that held only a timezone are dropped, along with the space before them.
	 *
	 * @since TBD
	 *
	 * @covers ::drop_empty_brackets
	 *
	 * @return void
	 */
	public function test_drop_empty_brackets(): void {
		$drop = static fn( string $format ): string => implode(
			'',
			array_column(
				Utility::invoke_hidden_static_method(
					Date_Format::class,
					'drop_empty_brackets',
					array( Core_Utility::tokenize_date_format( $format ) )
				),
				'value'
			)
		);

		$this->assertSame( 'g:i a', $drop( 'g:i a ()' ) );
		$this->assertSame( 'g:i a', $drop( 'g:i a[, ]' ), 'Punctuation is nothing to keep brackets for.' );
		$this->assertSame( '', $drop( '()' ) );
		$this->assertSame( 'g:i a (', $drop( 'g:i a (' ), 'An open bracket may still get something.' );
		$this->assertSame( '(g:i a)', $drop( '(g:i a)' ) );
		$this->assertSame( 'g:i a (]', $drop( 'g:i a (]' ), 'The brackets must match.' );
		$this->assertSame( ')', $drop( ')' ), 'A closing bracket with nothing before it stays.' );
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
