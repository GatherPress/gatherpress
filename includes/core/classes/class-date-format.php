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
 * characters are left out of both, with any brackets around only them.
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
	 * U+FEFF is a space in JavaScript, but not in PHP.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private const SEPARATOR = '/^[\s\x{FEFF}:,\-\/.]$/u';

	/**
	 * Matches text that is only spaces, non-breaking ones included.
	 *
	 * @since TBD
	 *
	 * @var string
	 */
	private const BLANK = '/^[\s\x{FEFF}]*$/u';

	/**
	 * The opening bracket for each closing one. A format can have them escaped.
	 *
	 * @since TBD
	 *
	 * @var array<string, string>
	 */
	private const BRACKETS = array(
		')'   => '(',
		']'   => '[',
		'\\)' => '\\(',
		'\\]' => '\\[',
	);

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
	 * Timezone characters are left out, with any brackets around only them.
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

		foreach ( self::drop_bracketed_timezones( $tokens, $timezone_chars ) as $token ) {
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
				$lead[] = $token;
			} else {
				$pieces[ $last ]['tokens'][] = $token;
			}
		}

		return $pieces;
	}

	/**
	 * Drop the brackets that hold a timezone and no other text, with the timezone.
	 *
	 * The space before them goes too, so 'g:i a (T)' leaves 'g:i a'. Brackets
	 * without a timezone stay, since someone meant them to be there.
	 *
	 * @since TBD
	 *
	 * @param array<int, FormatToken> $tokens         The format tokens.
	 * @param string[]                $timezone_chars The timezone characters.
	 *
	 * @return array<int, FormatToken> The tokens without those brackets.
	 */
	private static function drop_bracketed_timezones( array $tokens, array $timezone_chars ): array {
		$kept = array();

		foreach ( self::split_escapes( $tokens ) as $token ) {
			$kept[]  = $token;
			$opening = self::BRACKETS[ $token['value'] ] ?? null;

			// Only a closing bracket needs a look back, which a long format would make slow for each character.
			if ( null === $opening ) {
				continue;
			}

			$values = array_column( $kept, 'value' );
			$opened = array_keys( $values, $opening, true );

			if ( ! $opened ) {
				continue;
			}

			$start  = (int) end( $opened );
			$inside = array_slice( $values, $start + 1, -1 );
			$other  = array_diff( $inside, $timezone_chars );

			// Letters, digits, escaped text and other brackets are worth keeping these for, and so is text that is
			// not valid UTF-8, which fails to match.
			if ( $other === $inside || 0 !== preg_match( '/[\p{L}\p{N}\\\\()[\]]/u', implode( '', $other ) ) ) {
				continue;
			}

			$has_space = $start > 0 && preg_match( self::BLANK, $values[ $start - 1 ] );
			$kept      = array_slice( $kept, 0, $has_space ? $start - 1 : $start );
		}

		return $kept;
	}

	/**
	 * Split each run of escaped characters, so a bracket in one can be found.
	 *
	 * @since TBD
	 *
	 * @param array<int, FormatToken> $tokens The format tokens.
	 *
	 * @return array<int, FormatToken> The tokens, with one for each escaped character.
	 */
	private static function split_escapes( array $tokens ): array {
		$split = array();

		foreach ( $tokens as $token ) {
			$values = array( $token['value'] );

			// Text that is not valid UTF-8 can only be read by the byte, as the tokenizer does.
			if (
				'literal' === $token['type']
				&& ( preg_match_all( '/\\\\.?/su', $token['value'], $matches )
					|| preg_match_all( '/\\\\.?/s', $token['value'], $matches ) )
			) {
				$values = $matches[0];
			}

			foreach ( $values as $value ) {
				$split[] = array(
					'type'  => $token['type'],
					'value' => $value,
				);
			}
		}

		return $split;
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
