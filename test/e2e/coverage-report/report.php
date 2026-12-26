<?php
/**
 * Reports the PHP lines the E2E tests ran, from what `collect.php` recorded.
 *
 * Files no request loaded count too, with every line missed.
 *
 * @package GatherPress\Tests
 * @since TBD
 */

namespace GatherPress\Tests\E2E\Coverage;

use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Driver\PcovDriver;
use SebastianBergmann\CodeCoverage\Filter;
use SebastianBergmann\CodeCoverage\Node\File;
use SebastianBergmann\CodeCoverage\RawCodeCoverageData;
use SebastianBergmann\CodeCoverage\Report\Html\Facade;
use SebastianBergmann\CodeCoverage\StaticAnalysis\ParsingFileAnalyser;

// phpcs:disable WordPress -- WordPress isn't loaded.

$root = dirname( __DIR__, 3 );

require $root . '/vendor/autoload.php';

$filter = new Filter();
$filter->includeDirectory( $root . '/includes', '.php' );
$filter->excludeDirectory( $root . '/includes/data', '.php' );
$filter->includeDirectory( $root . '/src', '.php' );

$ran = array();

foreach ( glob( $root . '/coverage/e2e/php/*.json' ) as $path ) {
	foreach ( json_decode( file_get_contents( $path ), true ) as $file => $lines ) {
		// The build copies each block's PHP files from `src/` as they are.
		$file = str_replace( $root . '/build/', $root . '/src/', $file );

		if ( is_file( $file ) ) {
			$ran[ $file ] = ( $ran[ $file ] ?? array() ) + array_fill_keys( $lines, 1 );
		}
	}
}

if ( ! $ran ) {
	fwrite( STDERR, "No request to the test site recorded any coverage.\n" );
	exit( 1 );
}

$coverage = new CodeCoverage( new PcovDriver( $filter ), $filter );

// Every line that can run counts as missed until a request ran it.
$analyser = new ParsingFileAnalyser( true, false );

foreach ( $filter->files() as $file ) {
	$coverage->append( RawCodeCoverageData::fromUncoveredFile( $file, $analyser ), 'e2e', false );
}

$coverage->append( RawCodeCoverageData::fromXdebugWithoutPathCoverage( $ran ), 'e2e' );

$files = array();

foreach ( $coverage->getReport() as $node ) {
	if ( $node instanceof File && $node->numberOfExecutableLines() ) {
		$files[ substr( $node->pathAsString(), strlen( $root ) + 1 ) ] = array(
			'lines' => $node->numberOfExecutableLines(),
			'ran'   => $node->numberOfExecutedLines(),
			'used'  => 0 < $node->numberOfExecutedLines(),
		);
	}
}

file_put_contents( $root . '/coverage/e2e/php.json', json_encode( $files ) );
( new Facade() )->process( $coverage, $root . '/coverage/e2e/html-php' );
