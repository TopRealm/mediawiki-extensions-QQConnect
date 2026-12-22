<?php
/**
 * Standalone sanity checks for the QQConnect nickname normalizer, runnable
 * without a MediaWiki install (no composer / mbstring required).
 *
 * Run with: php tests/standalone-checks.php
 */

namespace UtfNormal {
	/**
	 * Minimal stand-in for UtfNormal\Validator::cleanUp() so the test can run
	 * without MediaWiki's vendor directory. The real implementation also does
	 * NFC normalization; for these cases "drop invalid bytes" is enough.
	 */
	class Validator {
		public static function cleanUp( string $s ): string {
			$out = @iconv( 'UTF-8', 'UTF-8//IGNORE', $s );
			return $out === false ? '' : $out;
		}
	}
}

namespace {
	require_once __DIR__ . '/../includes/Util/NicknameNormalizer.php';

	use MediaWiki\Extension\QQConnect\Util\NicknameNormalizer;

	$failures = 0;
	$checks = 0;

	function check( string $label, $actual, $expected ) {
		global $failures, $checks;
		$checks++;
		if ( $actual === $expected ) {
			echo "  ok   $label\n";
		} else {
			$failures++;
			printf(
				"  FAIL %s\n       expected: %s\n       actual:   %s\n",
				$label,
				var_export( $expected, true ),
				var_export( $actual, true )
			);
		}
	}

	echo "NicknameNormalizer::normalize\n";

	check( 'null -> empty', NicknameNormalizer::normalize( null ), '' );
	check( 'empty -> empty', NicknameNormalizer::normalize( '' ), '' );
	check( 'plain ascii', NicknameNormalizer::normalize( 'Peter' ), 'Peter' );
	check( 'cjk', NicknameNormalizer::normalize( '张三' ), '张三' );
	check( 'emoji (outside BMP)', NicknameNormalizer::normalize( 'Zorua🦊' ), 'Zorua🦊' );

	check(
		'ampersand entity decoded',
		NicknameNormalizer::normalize( 'Tom &amp; Jerry' ),
		'Tom & Jerry'
	);
	check(
		'angle bracket entities decoded',
		NicknameNormalizer::normalize( '&lt;b&gt;bold&lt;/b&gt;' ),
		'<b>bold</b>'
	);
	check(
		'quote entities decoded',
		NicknameNormalizer::normalize( 'It&#39;s &quot;quoted&quot;' ),
		'It\'s "quoted"'
	);
	check(
		'double-encoded ampersand decoded',
		NicknameNormalizer::normalize( 'Tom &amp;amp; Jerry' ),
		'Tom & Jerry'
	);
	check(
		'plain ampersand untouched',
		NicknameNormalizer::normalize( 'Tom & Jerry' ),
		'Tom & Jerry'
	);
	check(
		'text that merely contains & is not decoded again',
		NicknameNormalizer::normalize( 'R&D team' ),
		'R&D team'
	);

	check(
		'whitespace runs collapsed',
		NicknameNormalizer::normalize( "a   b\tc\nd" ),
		'a b c d'
	);
	check(
		'leading/trailing whitespace trimmed',
		NicknameNormalizer::normalize( '  spaced  ' ),
		'spaced'
	);
	check(
		'control characters stripped',
		NicknameNormalizer::normalize( "a\x00b\x1Fc\x7Fd" ),
		'abcd'
	);

	// Idempotency: normalizing an already-normal value must not change it.
	foreach ( [ 'Tom & Jerry', 'Zorua🦊', '张三', 'R&D' ] as $v ) {
		check( "idempotent: $v", NicknameNormalizer::normalize( $v ), $v );
	}

	// Truncation: 255 bytes is the column limit; must not split a character.
	$long = str_repeat( '中', 200 ); // 600 bytes
	$trunc = NicknameNormalizer::normalize( $long );
	check( 'truncated within 255 bytes', strlen( $trunc ) <= 255, true );
	check( 'truncation kept valid utf-8', preg_match( '//u', $trunc ) === 1, true );

	echo "\n";
	if ( $failures ) {
		printf( "%d/%d checks FAILED\n", $failures, $checks );
		exit( 1 );
	}
	printf( "All %d checks passed\n", $checks );
}
