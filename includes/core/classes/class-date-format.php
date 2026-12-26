<?php
/**
 * Class responsible for telling the date and the time in a PHP date format apart.
 *
 * @package GatherPress\Core
 * @since TBD
 */

namespace GatherPress\Core;

// Exit if accessed directly.
defined( 'ABSPATH' ) || exit; // @codeCoverageIgnore

/**
 * Class Date_Format.
 *
 * A piece of a format ends where one of the other kind begins, so escaped
 * text stays with the piece it sits in: German '\U\h\r' in
 * 'j. F Y, H:i \U\h\r' belongs to the time. Escaped words and spaces that
 * lead from the date into the time, such as German '\u\m' in
 * 'j. F Y \u\m H:i', belong to neither. A date with the time in its middle
 * is put back together: 'F j g:i a, Y' has the date 'F j, Y'. Timezone
 * characters, and brackets around nothing else, are left out of both.
 *
 * Keep the same as `splitPHPDateTimeFormat()` in src/helpers/datetime.js.
 *
 * @since TBD
 *
 * @phpstan-import-type FormatToken from Utility
 * @phpstan-type FormatPiece array{kind: 'date'|'time', tokens: non-empty-array<int, FormatToken>}
 */
final class Date_Format {

	/**
	 * Matches a character that separates the parts of a format.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private const SEPARATOR = '/^[\s:,\-\/.]$/u';

	/**
	 * Matches text that is only spaces, non-breaking ones included.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private const BLANK = '/^\s*$/u';

	/**
	 * The format's pieces, each only a date or only a time.
	 *
	 * @since TBD
	 *
	 * @var array<int, FormatPiece>
	 */
	private readonly array $pieces;

	/**
	 * Class constructor.
	 *
	 * @since TBD
	 *
	 * @param string $format A PHP date format.
	 */
	public function __construct( string $format ) {
		$this->pieces = self::split_into_pieces( Utility::tokenize_date_format( $format ) );
	}

	/**
	 * The format without its time.
	 *
	 * @since TBD
	 *
	 * @return string The date's format, or an empty string without a date.
	 */
	public function date(): string {
		return $this->join_pieces( 'date' );
	}

	/**
	 * The format with only its time.
	 *
	 * @since TBD
	 *
	 * @return string The time's format, or an empty string without a time.
	 */
	public function time(): string {
		return $this->join_pieces( 'time' );
	}

	/**
	 * Split format tokens into pieces that are each only a date or only a time.
	 *
	 * Anything before the first format character goes with the first piece.
	 * Timezone characters are left out, and so are brackets around nothing else.
	 *
	 * @since TBD
	 *
	 * @param array<int, FormatToken> $tokens The format tokens.
	 *
	 * @return array<int, FormatPiece> The pieces, in order. None for a format with no date or time.
	 */
	private static function split_into_pieces( array $tokens ): array {
		$timezone_chars = array_intersect( Utility::time_format_chars(), Utility::non_time_format_chars() );
		$date_chars     = array_diff( Utility::non_time_format_chars(), $timezone_chars, array( ',' ) );
		$time_chars     = array_diff( Utility::time_format_chars(), $timezone_chars );
		$pieces         = array();
		$lead           = array();

		foreach ( $tokens as $token ) {
			// An escaped token starts with a backslash, so it is in none of these lists.
			$kind = match ( true ) {
				in_array( $token['value'], $timezone_chars, true ) => null,
				in_array( $token['value'], $date_chars, true )     => 'date',
				in_array( $token['value'], $time_chars, true )     => 'time',
				default                                            => '',
			};
			$last = array_key_last( $pieces );

			if ( null === $kind ) {
				// The space before it goes too, so 'a T,' leaves 'a,'.
				if ( null !== $last && preg_match( self::BLANK, end( $pieces[ $last ]['tokens'] )['value'] ) ) {
					array_pop( $pieces[ $last ]['tokens'] );
				}

				continue;
			}

			if ( '' !== $kind && ( null === $last || $pieces[ $last ]['kind'] !== $kind ) ) {
				// An opening bracket goes with what it opens: 'g:i a (l)' leaves 'g:i a'.
				if (
					null !== $last
					&& in_array( end( $pieces[ $last ]['tokens'] )['value'], array( '(', '[' ), true )
				) {
					$lead[] = array_pop( $pieces[ $last ]['tokens'] );
				}

				$pieces[] = array(
					'kind'   => $kind,
					'tokens' => array( ...$lead, $token ),
				);
				$lead     = array();
			} elseif ( null === $last ) {
				$lead = self::drop_empty_brackets( array( ...$lead, $token ) );
			} else {
				/**
				 * A piece keeps its format characters, so it is never empty.
				 *
				 * @var non-empty-array<int, FormatToken> $kept
				 */
				$kept = self::drop_empty_brackets( array( ...$pieces[ $last ]['tokens'], $token ) );

				$pieces[ $last ]['tokens'] = $kept;
			}
		}

		return $pieces;
	}

	/**
	 * Drop the brackets that format tokens end with, if a timezone was all they held.
	 *
	 * The space before them goes too, so 'g:i a (T)' leaves 'g:i a'.
	 *
	 * @since TBD
	 *
	 * @param non-empty-array<int, FormatToken> $tokens The format tokens, without timezone characters.
	 *
	 * @return array<int, FormatToken> The tokens without the empty brackets.
	 */
	private static function drop_empty_brackets( array $tokens ): array {
		$pairs   = array(
			')' => '(',
			']' => '[',
		);
		$opening = $pairs[ end( $tokens )['value'] ] ?? null;
		$inside  = self::trailing_separators( array_slice( $tokens, 0, -1 ) );
		$start   = count( $tokens ) - count( $inside ) - 2;

		if ( null === $opening || $start < 0 || $opening !== $tokens[ $start ]['value'] ) {
			return $tokens;
		}

		if ( $start > 0 && preg_match( self::BLANK, $tokens[ $start - 1 ]['value'] ) ) {
			--$start;
		}

		return array_slice( $tokens, 0, $start );
	}

	/**
	 * Join the pieces of one kind back into a format.
	 *
	 * Where a piece of the other kind was between two of them, the
	 * punctuation after it separates them, or else the punctuation before it
	 * and a space: both 'F j g:i a, Y' and 'F j, g:i a Y' have the date
	 * 'F j, Y'.
	 *
	 * @since TBD
	 *
	 * @param string $kind The kind to keep, `date` or `time`.
	 *
	 * @return string The joined format, or an empty string without a piece of that kind.
	 */
	private function join_pieces( string $kind ): string {
		$joined = array();
		$after  = array();

		foreach ( $this->pieces as $index => $piece ) {
			if ( $kind !== $piece['kind'] ) {
				$after = self::trailing_separators( $piece['tokens'] );
				continue;
			}

			if ( $joined ) {
				$before = self::trailing_separators( $joined );
				$joined = array_slice( $joined, 0, count( $joined ) - count( $before ) );

				if ( preg_match( self::BLANK, implode( '', array_column( $after, 'value' ) ) ) ) {
					$space = array(
						'type'  => 'char',
						'value' => ' ',
					);
					$after = array( ...self::drop_lead_in( $before ), $space );
				}

				$joined = array( ...$joined, ...$after );
			}

			$joined = array( ...$joined, ...$piece['tokens'] );

			if ( 'date' === $kind && isset( $this->pieces[ $index + 1 ] ) ) {
				$joined = self::drop_lead_in( $joined );
			}
		}

		$start  = count( self::trailing_separators( array_reverse( $joined ) ) );
		$end    = count( $joined ) - count( self::trailing_separators( $joined ) );
		$joined = array_slice( $joined, $start, $end - $start );

		return implode( '', array_column( $joined, 'value' ) );
	}

	/**
	 * The separators that format tokens end with.
	 *
	 * @since TBD
	 *
	 * @param array<int, FormatToken> $tokens The format tokens.
	 *
	 * @return array<int, FormatToken> The tokens after the last one that is not a separator.
	 */
	private static function trailing_separators( array $tokens ): array {
		$count = count( $tokens );

		while ( $count > 0 && preg_match( self::SEPARATOR, $tokens[ $count - 1 ]['value'] ) ) {
			--$count;
		}

		return array_slice( $tokens, $count );
	}

	/**
	 * Drop the escaped words and spaces that end a date and lead into the time.
	 *
	 * Unescaped text stays, so the Japanese day suffix '日' in 'Y年n月j日 H:i'
	 * is still part of the date.
	 *
	 * @since TBD
	 *
	 * @param array<int, FormatToken> $tokens The date's tokens.
	 *
	 * @return array<int, FormatToken> The tokens without the lead-in.
	 */
	private static function drop_lead_in( array $tokens ): array {
		$last = end( $tokens );

		while ( $last && ( 'literal' === $last['type'] || preg_match( self::BLANK, $last['value'] ) ) ) {
			array_pop( $tokens );
			$last = end( $tokens );
		}

		return $tokens;
	}
}
