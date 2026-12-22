<?php
/**
 * Standalone check that the QQStore search conditions produce the expected SQL
 * shape, using a stub IReadableDatabase. Runs without a MediaWiki install.
 *
 * Run with: php tests/standalone-search-checks.php
 */

namespace Wikimedia\Rdbms\Platform {
	if ( !interface_exists( ISQLPlatform::class ) ) {
		interface ISQLPlatform {
			public const LIST_OR = 4;
		}
	}
}

namespace Wikimedia\Rdbms {
	if ( !interface_exists( IReadableDatabase::class ) ) {
		interface IReadableDatabase {
		}
	}
	if ( !interface_exists( IDatabase::class ) ) {
		interface IDatabase extends IReadableDatabase {
		}
	}
	if ( !interface_exists( ILoadBalancer::class ) ) {
		interface ILoadBalancer {
		}
	}
}

namespace MediaWiki\User {
	if ( !class_exists( UserFactory::class ) ) {
		class UserFactory {
		}
	}
}

namespace {
	// IDBAccessObject is only used for a transaction constant we never reach.
	if ( !interface_exists( \IDBAccessObject::class ) ) {
		eval( 'interface IDBAccessObject { public const ATOMIC_CANCELABLE = 1; }' );
	}

	require_once __DIR__ . '/../includes/QQStore.php';

	use MediaWiki\Extension\QQConnect\QQStore;
	use Wikimedia\Rdbms\IReadableDatabase;
	use Wikimedia\Rdbms\Platform\ISQLPlatform;

	/**
	 * Records the SQL fragments the store builds so the test can assert on them.
	 */
	class FakeDb implements IReadableDatabase {
		public array $lists = [];

		public function anyString() {
			return '%';
		}

		public function buildLike( $param, ...$params ) {
			$all = array_merge( [ $param ], $params );
			return ' LIKE \'' . implode( '', $all ) . '\'';
		}

		public function makeList( array $a, $mode = self::LIST_AND ) {
			$this->lists[] = [ $a, $mode ];
			return '(' . implode( ' OR ', $a ) . ')';
		}
	}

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

	echo "QQStore::splitSearchTerms\n";
	check( 'null -> []', QQStore::splitSearchTerms( null ), [] );
	check( 'empty -> []', QQStore::splitSearchTerms( '' ), [] );
	check( 'whitespace only -> []', QQStore::splitSearchTerms( "  \t\n " ), [] );
	check( 'single term', QQStore::splitSearchTerms( 'zorua' ), [ 'zorua' ] );
	check( 'two terms', QQStore::splitSearchTerms( 'zorua fox' ), [ 'zorua', 'fox' ] );
	check(
		'collapses runs of whitespace',
		QQStore::splitSearchTerms( "  zorua   fox \t tail " ),
		[ 'zorua', 'fox', 'tail' ]
	);
	check( 'cjk term', QQStore::splitSearchTerms( '张三' ), [ '张三' ] );

	echo "\nQQStore::buildSearchConds\n";

	/**
	 * Minimal load balancer stand-in; the tested methods never touch it.
	 */
	class FakeLoadBalancer implements \Wikimedia\Rdbms\ILoadBalancer {
	}

	$store = new QQStore( new FakeLoadBalancer(), new \MediaWiki\User\UserFactory() );

	$db = new FakeDb();
	$conds = $store->buildSearchConds( $db, QQStore::splitSearchTerms( 'zorua' ) );
	check( 'one term -> one cond', count( $conds ), 1 );
	check( 'single-term cond matches all three columns', $conds[0] === "(user_name LIKE '%zorua%' OR qqc_nickname LIKE '%zorua%' OR qqc_unionid LIKE '%zorua%')", true );
	check( 'single-term cond uses LIST_OR', $db->lists[0][1] === ISQLPlatform::LIST_OR, true );

	$db = new FakeDb();
	$conds = $store->buildSearchConds( $db, QQStore::splitSearchTerms( 'zorua fox' ) );
	check( 'two terms -> two conds (ANDed by caller)', count( $conds ), 2 );
	check(
		'second term also matches all three columns',
		$conds[1] === "(user_name LIKE '%fox%' OR qqc_nickname LIKE '%fox%' OR qqc_unionid LIKE '%fox%')",
		true
	);

	$db = new FakeDb();
	$conds = $store->buildSearchConds( $db, QQStore::splitSearchTerms( '' ) );
	check( 'no terms -> no conds (lists everything)', $conds, [] );

	$db = new FakeDb();
	$conds = $store->buildSearchConds( $db, QQStore::splitSearchTerms( '张三🦊' ) );
	check( 'cjk + emoji term passes through', $conds[0] === "(user_name LIKE '%张三🦊%' OR qqc_nickname LIKE '%张三🦊%' OR qqc_unionid LIKE '%张三🦊%')", true );

	echo "\n";
	if ( $failures ) {
		printf( "%d/%d checks FAILED\n", $failures, $checks );
		exit( 1 );
	}
	printf( "All %d checks passed\n", $checks );
}
