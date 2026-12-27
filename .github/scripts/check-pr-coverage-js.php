#!/usr/bin/env php
<?php
/**
 * Check JavaScript test coverage for files changed in a Pull Request.
 *
 * This script:
 * 1. Reads centralized coverage configuration from .github/coverage-config.json
 * 2. Gets list of changed JavaScript files in the PR (from git diff)
 * 3. Parses coverage/clover.xml to check the statements and branches of those files
 * 4. Shows uncovered line numbers for files that don't meet minimum coverage
 * 5. Exits with error code if any changed files don't meet minimum coverage
 *
 * @package GatherPress
 *
 * phpcs:disable WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.NamingConventions.PrefixAllGlobals, WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.YodaConditions, Universal.Operators.DisallowShortTernary
 */

/**
 * Load centralized coverage configuration.
 *
 * @return array Configuration array.
 */
function load_coverage_config(): array {
	$config_file = __DIR__ . '/../coverage-config.json';

	if ( ! file_exists( $config_file ) ) {
		echo "❌ Error: Coverage config file not found at {$config_file}\n";
		exit( 1 );
	}

	$config = json_decode( file_get_contents( $config_file ), true );

	if ( json_last_error() !== JSON_ERROR_NONE ) {
		echo '❌ Error: Invalid JSON in coverage config: ' . json_last_error_msg() . "\n";
		exit( 1 );
	}

	return $config;
}

/**
 * Convert SonarCloud exclusion pattern to file matching pattern.
 *
 * @param string $pattern SonarCloud pattern.
 * @return string File matching pattern.
 */
function convert_sonar_pattern( string $pattern ): string {
	// Remove leading/trailing slashes.
	$pattern = trim( $pattern, '/' );

	// SonarCloud patterns use ** for recursive matching, * for single level.
	// We'll convert these to PHP glob-style patterns for fnmatch.
	return $pattern;
}

/**
 * Convert glob pattern to regex, handling ** for recursive matching.
 *
 * @param string $pattern Glob pattern.
 * @return string Regex pattern.
 */
function glob_to_regex( string $pattern ): string {
	// Escape special regex characters except * and ?.
	$regex = preg_quote( $pattern, '#' );

	// Replace glob patterns with regex equivalents.
	// ** matches any number of directories (including zero).
	$regex = str_replace( '\\*\\*/', '(?:.*/)?', $regex );
	$regex = str_replace( '/\\*\\*', '(?:/.*)?', $regex );
	$regex = str_replace( '\\*\\*', '.*', $regex );

	// * matches anything except /.
	$regex = str_replace( '\\*', '[^/]*', $regex );

	// ? matches a single character except /.
	$regex = str_replace( '\\?', '[^/]', $regex );

	return '#^' . $regex . '$#';
}

/**
 * Check if a file matches any of the exclude patterns.
 *
 * Uses glob-style patterns from coverage-config.json.
 *
 * @param string $file            File path to check.
 * @param array  $exclude_patterns Array of patterns to exclude.
 * @return bool True if file should be excluded.
 */
function should_exclude_file( string $file, array $exclude_patterns ): bool {
	// Always exclude test files.
	if ( strpos( $file, 'test/' ) === 0 || strpos( $file, '/test/' ) !== false ) {
		return true;
	}

	foreach ( $exclude_patterns as $pattern ) {
		$pattern = convert_sonar_pattern( $pattern );

		// Convert glob pattern to regex and match.
		$regex = glob_to_regex( $pattern );

		if ( preg_match( $regex, $file ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Get list of JavaScript files changed in the PR.
 *
 * @param string $base_ref Base branch (e.g., 'develop').
 * @return array List of changed JavaScript file paths.
 */
function get_changed_js_files( string $base_ref ): array {
	// Get list of changed files from git diff.
	exec( "git diff --name-only origin/{$base_ref}...HEAD", $output, $return_code );

	if ( $return_code !== 0 ) {
		echo "❌ Error: Failed to get changed files from git\n";
		exit( 1 );
	}

	// Filter to only JavaScript/TypeScript files in src directory that still exist.
	$js_files = array_filter(
		$output,
		function ( $file ) {
			return ( str_starts_with( $file, 'src/' ) &&
				file_exists( $file ) &&
				( str_ends_with( $file, '.js' ) || str_ends_with( $file, '.jsx' ) ||
					str_ends_with( $file, '.ts' ) || str_ends_with( $file, '.tsx' ) ) );
		}
	);

	return array_values( $js_files );
}

/**
 * Parse coverage XML and extract coverage data for a specific file.
 *
 * @param SimpleXMLElement $coverage_xml Coverage XML data.
 * @param string           $file_path    File path to get coverage for.
 * @return array|null Coverage data with 'covered', 'total', 'percentage', 'uncovered_lines', or null for a file that
 *                    isn't in the report. Statements and branches both count, as they do in SonarCloud.
 */
function get_file_coverage( SimpleXMLElement $coverage_xml, string $file_path ): ?array {
	// Normalize file path for comparison.
	$normalized_path = ltrim( $file_path, '/' );

	// Search for the file in the coverage XML.
	foreach ( $coverage_xml->xpath( '//file' ) as $file ) {
		$xml_path = (string) $file['path'];

		// Check if this is the file we're looking for.
		// Jest coverage paths are absolute, so we check if it ends with our relative path.
		if ( str_ends_with( $xml_path, $normalized_path ) ) {
			$metrics = $file->metrics[0];

			if ( ! $metrics ) {
				continue;
			}

			$total   = (int) $metrics['statements'] + (int) $metrics['conditionals'];
			$covered = (int) $metrics['coveredstatements'] + (int) $metrics['coveredconditionals'];

			// A file with nothing to run, such as one that only re-exports, has nothing to cover.
			$percentage = $total === 0 ? 100 : ( $covered / $total ) * 100;

			// Extract uncovered line numbers.
			$uncovered_lines = array();
			foreach ( $file->line as $line ) {
				// A branch line gives how many of its branches no test takes as `falsecount`.
				if ( (int) $line['count'] === 0 || (int) $line['falsecount'] > 0 ) {
					$uncovered_lines[] = (int) $line['num'];
				}
			}

			return array(
				'covered'         => $covered,
				'total'           => $total,
				'percentage'      => $percentage,
				'uncovered_lines' => $uncovered_lines,
			);
		}
	}

	return null;
}

/**
 * Format uncovered line numbers into ranges.
 *
 * Converts [1, 2, 3, 5, 7, 8, 9] to "1-3, 5, 7-9".
 *
 * @param array $lines Array of line numbers.
 * @return string Formatted string of line ranges.
 */
function format_line_ranges( array $lines ): string {
	if ( empty( $lines ) ) {
		return '';
	}

	sort( $lines );
	$ranges     = array();
	$start      = $lines[0];
	$end        = $lines[0];
	$line_count = count( $lines );

	for ( $i = 1; $i < $line_count; $i++ ) {
		if ( $lines[ $i ] === $end + 1 ) {
			// Consecutive line, extend the range.
			$end = $lines[ $i ];
		} else {
			// Gap found, save current range and start new one.
			$ranges[] = ( $start === $end ) ? (string) $start : "{$start}-{$end}";
			$start    = $lines[ $i ];
			$end      = $lines[ $i ];
		}
	}

	// Add final range.
	$ranges[] = ( $start === $end ) ? (string) $start : "{$start}-{$end}";

	return implode( ', ', $ranges );
}

/**
 * Main execution function.
 */
function main(): void {
	echo "=== PR JavaScript Coverage Check ===\n\n";

	// Load configuration.
	$config = load_coverage_config();

	$min_coverage     = $config['minCoverage'] ?? 80;
	$exclude_patterns = $config['excludePatterns'] ?? array();

	echo "Configuration loaded:\n";
	echo "  Minimum coverage: {$min_coverage}%\n";
	echo '  Exclude patterns: ' . count( $exclude_patterns ) . " patterns\n\n";

	// Get base branch from environment variable or default to 'develop'.
	$base_ref = getenv( 'GITHUB_BASE_REF' ) ?: 'develop';

	echo "Checking coverage for JavaScript files changed from origin/{$base_ref}...\n\n";

	// Get changed JavaScript files.
	$changed_files = get_changed_js_files( $base_ref );

	if ( empty( $changed_files ) ) {
		echo "✅ No JavaScript files changed in this PR.\n";
		exit( 0 );
	}

	echo 'Found ' . count( $changed_files ) . " changed JavaScript file(s):\n";
	foreach ( $changed_files as $file ) {
		echo "  - {$file}\n";
	}
	echo "\n";

	// Filter out excluded files before loading coverage.
	$files_to_check = array_filter(
		$changed_files,
		function ( $file ) use ( $exclude_patterns ) {
			return ! should_exclude_file( $file, $exclude_patterns );
		}
	);

	if ( empty( $files_to_check ) ) {
		echo "✅ All changed JavaScript files are excluded from coverage checks.\n";
		echo "Changed files match exclusion patterns from .github/coverage-config.json\n";
		exit( 0 );
	}

	echo 'Files requiring coverage check: ' . count( $files_to_check ) . "\n";
	foreach ( $files_to_check as $file ) {
		echo "  - {$file}\n";
	}
	echo "\n";

	// Load coverage XML.
	$coverage_file = __DIR__ . '/../../coverage/clover.xml';

	if ( ! file_exists( $coverage_file ) ) {
		echo "❌ Error: Coverage file not found at {$coverage_file}\n";
		echo "Please run 'npm run test:unit:js' first to generate coverage data.\n";
		exit( 1 );
	}

	$coverage_xml = simplexml_load_file( $coverage_file );

	if ( ! $coverage_xml ) {
		echo "❌ Error: Failed to parse coverage XML\n";
		exit( 1 );
	}

	// Check coverage for each file that needs checking.
	$failed_files     = array();
	$missing_coverage = array();
	$passed_files     = array();

	foreach ( $files_to_check as $file ) {

		// Get coverage data for this file.
		$coverage = get_file_coverage( $coverage_xml, $file );

		if ( $coverage === null ) {
			// File not in coverage report - this means no test imports it.
			// This is a failure because changed files should have test coverage.
			$missing_coverage[] = $file;
			echo "❌ {$file} - Not in coverage report (no test imports this file)\n";
			continue;
		}

		$percentage = round( $coverage['percentage'], 2 );
		$covered    = $coverage['covered'];
		$total      = $coverage['total'];

		// Check if coverage meets minimum.
		if ( $percentage < $min_coverage ) {
			$failed_files[] = array(
				'file'            => $file,
				'percentage'      => $percentage,
				'covered'         => $covered,
				'total'           => $total,
				'uncovered_lines' => $coverage['uncovered_lines'],
			);

			$line_ranges = format_line_ranges( $coverage['uncovered_lines'] );

			echo "❌ {$file} - {$percentage}% coverage ({$covered}/{$total} statements and branches)\n";
			// The report has no line for some branches, such as a parameter's default value that no test uses.
			echo empty( $line_ranges )
				? "   A branch isn't covered. Run `npm run test:unit:js`, and see its Uncovered Line #s column.\n"
				: "   Lines not fully covered: {$line_ranges}\n";
		} else {
			$passed_files[] = $file;
			echo "✅ {$file} - {$percentage}% coverage ({$covered}/{$total} statements and branches)\n";
		}
	}

	// Count excluded files.
	$excluded_count = count( $changed_files ) - count( $files_to_check );

	// Summary.
	echo "\n=== Summary ===\n";
	echo '✅ Passed: ' . count( $passed_files ) . " file(s)\n";
	echo '⏭️  Excluded: ' . $excluded_count . " file(s)\n";
	echo '❌ Low coverage: ' . count( $failed_files ) . " file(s)\n";
	echo '❌ Missing coverage: ' . count( $missing_coverage ) . " file(s)\n\n";

	$has_failures = ! empty( $failed_files ) || ! empty( $missing_coverage );

	// If any files failed, provide detailed information and exit with error.
	if ( $has_failures ) {
		if ( ! empty( $failed_files ) ) {
			echo "=== JavaScript Files Requiring Additional Test Coverage ===\n\n";

			foreach ( $failed_files as $failed ) {
				echo "File: {$failed['file']}\n";
				echo "  Coverage: {$failed['percentage']}% ({$failed['covered']}/{$failed['total']} statements and branches)\n";
				echo "  Required: {$min_coverage}%\n";

				if ( ! empty( $failed['uncovered_lines'] ) ) {
					$line_ranges = format_line_ranges( $failed['uncovered_lines'] );
					echo "  Lines not fully covered: {$line_ranges}\n";
					echo '  Total uncovered: ' . count( $failed['uncovered_lines'] ) . " lines\n";
				}

				echo "\n";
			}

			echo "Please add tests to cover the missing lines in the files listed above.\n";
			echo "Minimum required coverage: {$min_coverage}%\n\n";
		}

		if ( ! empty( $missing_coverage ) ) {
			echo "=== JavaScript Files With No Test Coverage ===\n\n";
			echo "The following files are not in the coverage report, which means no test file imports them:\n\n";

			foreach ( $missing_coverage as $file ) {
				echo "  - {$file}\n";
			}

			echo "\nThese files need to have tests created that import and test their functionality.\n";
			echo "Create a test file that imports the module to ensure it appears in the coverage report.\n\n";
		}

		exit( 1 );
	}

	echo "✅ All changed JavaScript files meet the minimum coverage requirement of {$min_coverage}%\n";
	exit( 0 );
}

// Run the script.
main();
