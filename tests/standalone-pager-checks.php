<?php
/**
 * Standalone rendering check for QQConnectBindingsPager.
 *
 * Stubs the parts of MediaWiki the pager touches (CodexTablePager, Html,
 * LinkRenderer, UserFactory, context) so the real pager class can be exercised
 * and its output asserted without a MediaWiki install.
 *
 * Run with: php tests/standalone-pager-checks.php
 */

namespace MediaWiki\Pager {

	class IndexPager {
		public const DIR_ASCENDING = false;
		public const DIR_DESCENDING = true;
	}

	class CodexTablePager {
		/** @var array */
		protected $fieldNames = [];
		/** @var \stdClass|null */
		protected $currentRow = null;

		public function __construct( string $caption, $context = null, $linkRenderer = null ) {
			if ( trim( $caption ) === '' ) {
				throw new \InvalidArgumentException( 'Table caption is required.' );
			}
		}

		public function msg( string $key, ...$params ) {
			return new \FakeMessage( $key, $params );
		}

		public function getCurrentRow() {
			return $this->currentRow;
		}

		public function getLinkRenderer() {
			return new \MediaWiki\Linker\LinkRenderer();
		}

		public function getLanguage() {
			return new \FakeLanguage();
		}

		public function getUser() {
			return new \FakeUser();
		}

		protected function getFieldNames() {
			return $this->fieldNames;
		}

		protected function getCellAlignment( string $field ): string {
			return 'start';
		}

		protected function getCellAttrs( $field, $value ): array {
			return [ 'class' => [ 'cdx-table-pager__col--' . $field ] ];
		}

		/** Expose the protected helpers the pager overrides, for assertions. */
		public function _call( string $method, ...$args ) {
			return $this->$method( ...$args );
		}

		public function _setCurrentRow( $row ) {
			$this->currentRow = $row;
		}
	}
}

namespace MediaWiki\Html {
	class Html {
		public static function element( $element, $attribs = [], $contents = '' ) {
			return self::rawElement(
				$element,
				$attribs,
				strtr( $contents ?? '', [ '&' => '&amp;', '<' => '&lt;' ] )
			);
		}

		public static function rawElement( $element, $attribs = [], $contents = '' ) {
			$attr = '';
			foreach ( $attribs as $k => $v ) {
				if ( $v === null || $v === false ) {
					continue;
				}
				if ( is_array( $v ) ) {
					$v = implode( ' ', $v );
				}
				if ( is_bool( $v ) ) {
					$attr .= ' ' . $k . '="' . ( $v ? '1' : '0' ) . '"';
				} else {
					$attr .= ' ' . $k . '="' . htmlspecialchars( (string)$v, ENT_QUOTES ) . '"';
				}
			}
			return "<$element$attr>" . ( $contents ?? '' ) . "</$element>";
		}
	}
}

namespace MediaWiki\Title {
	class Title {
		public function __construct( private string $url = '/wiki/Special:QQConnectAdmin' ) {
		}

		public function getLocalURL( array $query = [] ) {
			return $this->url . ( $query ? '?' . http_build_query( $query ) : '' );
		}
	}
}

namespace MediaWiki\User {
	class UserIdentity {
		public function __construct(
			private int $id,
			private string $name,
			private bool $registered = true
		) {
		}

		public function getId(): int {
			return $this->id;
		}

		public function getName(): string {
			return $this->name;
		}

		public function isRegistered(): bool {
			return $this->registered;
		}

		public function getUserPage() {
			return 'User:' . $this->name;
		}
	}

	class UserFactory {
		/** @var array<int,UserIdentity> */
		public array $users = [];

		public function newFromId( int $id ) {
			return $this->users[$id] ?? new UserIdentity( $id, '#' . $id, false );
		}
	}
}

namespace MediaWiki\Linker {
	class LinkRenderer {
		public function makeKnownLink( $target, $text = null, array $attribs = [], array $query = [] ) {
			return '<a href="/wiki/' . htmlspecialchars( (string)$target ) . '">'
				. htmlspecialchars( (string)$text ) . '</a>';
		}
	}
}

namespace MediaWiki\Context {
	interface IContextSource {
	}
}

namespace MediaWiki\Extension\QQConnect {

	interface QQStoreContract {
	}

	class QQStore {
		public const TABLE = 'qqconnect_users';

		public function buildSearchConds( $db, array $terms ): array {
			return [];
		}

		public static function splitSearchTerms( ?string $search ): array {
			if ( $search === null ) {
				return [];
			}
			$terms = preg_split( '/\s+/u', trim( $search ), -1, PREG_SPLIT_NO_EMPTY );
			return $terms ?: [];
		}
	}
}

namespace MediaWiki\Extension\QQConnect\Util {
	class NicknameNormalizer {
		public static function forDisplay( ?string $nickname ): string {
			if ( $nickname === null || $nickname === '' ) {
				return '';
			}
			$value = html_entity_decode( $nickname, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
			return trim( preg_replace( '/\s+/u', ' ', $value ) ?? $value );
		}
	}
}

namespace Wikimedia\Timestamp {
	class TimestampFormat {
		public const ISO_8601 = 'ISO_8601';
	}
}

namespace {

	if ( !function_exists( 'wfTimestamp' ) ) {
		function wfTimestamp( $format, $ts ) {
			return '2026-01-01T00:00:00Z';
		}
	}

	require_once __DIR__ . '/../includes/Pager/QQConnectBindingsPager.php';

	use MediaWiki\Context\IContextSource;
	use MediaWiki\Extension\QQConnect\Pager\QQConnectBindingsPager;
	use MediaWiki\Extension\QQConnect\QQStore;
	use MediaWiki\Extension\QQConnect\Util\NicknameNormalizer;
	use MediaWiki\Title\Title;
	use MediaWiki\User\UserFactory;

	class FakeMessage {
		public function __construct( private string $key, private array $params = [] ) {
		}

		public function text(): string {
			return $this->key;
		}
	}

	class FakeLanguage {
		public function userTimeAndDate( $ts, $user ) {
			return '2026-01-01 00:00';
		}
	}

	class FakeUser {
		public function getId(): int {
			return 1;
		}
	}

	class FakeContext implements IContextSource {
		public function msg( string $key, ...$params ) {
			return new FakeMessage( $key, $params );
		}

		public function getLanguage() {
			return new FakeLanguage();
		}

		public function getUser() {
			return new FakeUser();
		}

		public function getDatabase() {
			return null;
		}

		public function getLinkRenderer() {
			return new \MediaWiki\Linker\LinkRenderer();
		}

		public function getRequest() {
			return null;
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

	function checkContains( string $label, string $haystack, string $needle ) {
		check( $label, str_contains( $haystack, $needle ), true );
	}

	$userFactory = new UserFactory();
	$userFactory->users[7] = new \MediaWiki\User\UserIdentity( 7, 'Zorua Fox' );

	$pager = new QQConnectBindingsPager(
		new FakeContext(),
		new QQStore(),
		$userFactory,
		new Title(),
		''
	);

	echo "Structure\n";
	check( 'index field is timestamp + user id', $pager->getIndexField(), [ [ 'qqc_bound_timestamp', 'qqc_user' ] ] );
	check( 'default sort is bound timestamp', $pager->getDefaultSort(), 'qqc_bound_timestamp' );
	check( 'only timestamp is sortable', $pager->_call( 'isFieldSortable', 'qqc_bound_timestamp' ), true );
	check( 'username not sortable', $pager->_call( 'isFieldSortable', 'qqc_user' ), false );
	check( 'nickname not sortable', $pager->_call( 'isFieldSortable', 'qqc_nickname' ), false );
	check( 'actions column right-aligned', $pager->_call( 'getCellAlignment', 'qqc_actions' ), 'end' );
	check( 'nickname column left-aligned', $pager->_call( 'getCellAlignment', 'qqc_nickname' ), 'start' );

	echo "\nUser cell\n";
	$row = (object)[
		'qqc_user' => 7,
		'qqc_unionid' => 'ABCDEF0123456789',
		'qqc_appid' => '123456',
		'qqc_nickname' => 'Zorua',
		'qqc_avatar' => 'https://example.org/a.png',
		'qqc_bound_timestamp' => '20260101000000',
		'user_name' => 'Zorua Fox',
	];
	$pager->_setCurrentRow( $row );
	$html = $pager->formatValue( 'qqc_user', 7 );
	checkContains( 'user cell links to user page', $html, '/wiki/User:Zorua Fox' );
	checkContains( 'user cell shows username', $html, 'Zorua Fox' );
	checkContains( 'user cell shows avatar', $html, 'https://example.org/a.png' );

	echo "\nUnionID cell\n";
	$html = $pager->formatValue( 'qqc_unionid', 'ABCDEF0123456789' );
	checkContains( 'unionid wrapped in code', $html, '<code' );
	checkContains( 'unionid value present', $html, 'ABCDEF0123456789' );

	echo "\nNickname cell (special characters)\n";
	$row->qqc_nickname = 'Tom &amp; Jerry';
	$pager->_setCurrentRow( $row );
	$html = $pager->formatValue( 'qqc_nickname', 'Tom &amp; Jerry' );
	checkContains( 'entity decoded then re-escaped for output', $html, 'Tom &amp; Jerry' );
	check( 'no double-escaped &amp;amp;', str_contains( $html, '&amp;amp;' ), false );

	$row->qqc_nickname = null;
	$pager->_setCurrentRow( $row );
	$html = $pager->formatValue( 'qqc_nickname', null );
	checkContains( 'missing nickname shows muted placeholder', $html, 'qqconnect-manage-nickname-unknown' );

	$row->qqc_nickname = 'Zorua🦊张三';
	$pager->_setCurrentRow( $row );
	$html = $pager->formatValue( 'qqc_nickname', 'Zorua🦊张三' );
	checkContains( 'emoji + cjk nickname rendered', $html, 'Zorua🦊张三' );

	echo "\nTimestamp cell\n";
	$html = $pager->formatValue( 'qqc_bound_timestamp', '20260101000000' );
	checkContains( 'timestamp uses <time>', $html, '<time' );
	checkContains( 'timestamp has datetime attr', $html, 'datetime=' );
	check( 'empty timestamp renders nothing', $pager->formatValue( 'qqc_bound_timestamp', '' ), '' );

	echo "\nActions cell\n";
	$html = $pager->formatValue( 'qqc_actions', null );
	checkContains( 'unbind link present', $html, 'action=unbind' );
	checkContains( 'unbind link carries user id', $html, 'user=7' );
	checkContains( 'unbind link is destructive', $html, 'cdx-button--action-destructive' );

	echo "\nEmpty body\n";
	$pager2 = new QQConnectBindingsPager(
		new FakeContext(), new QQStore(), $userFactory, new Title(), 'nomatch'
	);
	$html = $pager2->_call( 'getEmptyBody' );
	checkContains( 'search-empty message when filtering', $html, 'qqconnect-admin-no-results' );
	checkContains( 'empty row spans all columns', $html, 'colspan="5"' );

	$pager3 = new QQConnectBindingsPager(
		new FakeContext(), new QQStore(), $userFactory, new Title(), ''
	);
	$html = $pager3->_call( 'getEmptyBody' );
	checkContains( 'nobody message when unfiltered', $html, 'qqconnect-admin-nobody' );

	echo "\n";
	if ( $failures ) {
		printf( "%d/%d checks FAILED\n", $failures, $checks );
		exit( 1 );
	}
	printf( "All %d checks passed\n", $checks );
}
