<?php
/**
 * Standalone flow check for SpecialQQConnectAdmin.
 *
 * Stubs MediaWiki's SpecialPage / HTMLForm / OutputPage / store so the real
 * special page class can be driven through its request flow and the resulting
 * redirects, session messages and store calls asserted.
 *
 * Run with: php tests/standalone-admin-checks.php
 */

namespace MediaWiki\SpecialPage {

	class SpecialPage {
		public string $restriction = '';
		public bool $permissionsChecked = false;
		public bool $readOnlyChecked = false;
		public array $moduleStyles = [];
		public array $modules = [];

		public function __construct( private string $name = '' ) {
		}

		public function setHeaders() {
		}

		public function checkPermissions() {
			$this->permissionsChecked = true;
		}

		public function checkReadOnly() {
			$this->readOnlyChecked = true;
		}

		public function getPageTitle() {
			return new \FakePageTitle();
		}

		public function msg( string $key, ...$params ) {
			return new \FakeMessage( $key, $params );
		}

		public function getRequest() {
			return $GLOBALS['fakeRequest'];
		}

		public function getOutput() {
			return $GLOBALS['fakeOutput'];
		}

		public function getUser() {
			return $GLOBALS['fakeUser'];
		}

		public function getContext() {
			return new \FakeContext();
		}

		public function getConfig() {
			return $GLOBALS['fakeConfig'];
		}
	}
}

namespace MediaWiki {

	class MainConfigNames {
		public const ArticlePath = 'ArticlePath';
		public const Script = 'Script';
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

		public static function openElement( $element, $attribs = [] ) {
			return self::rawElement( $element, $attribs, '' );
		}

		public static function closeElement( $element ) {
			return "</$element>";
		}

		public static function hidden( $name, $value, array $attribs = [] ) {
			return self::rawElement( 'input', $attribs + [
				'type' => 'hidden',
				'name' => $name,
				'value' => $value,
			], '' );
		}
	}
}

namespace MediaWiki\Parser {
	class ParserOptions {
		public static function newFromContext( $context ) {
			return new self();
		}
	}
}

namespace MediaWiki\Extension\QQConnect\Pager {

	class QQConnectBindingsPager {
		public function __construct( ...$args ) {
		}

		public function getFullOutput() {
			return new \FakeParserOutput();
		}
	}
}

namespace MediaWiki\Extension\QQConnect {

	class QQConnectConfig {
	}

	class QQStore {
		public const TABLE = 'qqconnect_users';

		/** @var array<int,array> */
		public array $bindings = [];
		public array $unbindCalls = [];

		public function findBindingByUser( int $userId ): ?array {
			return $this->bindings[$userId] ?? null;
		}

		public function unbind( int $userId ): bool {
			$this->unbindCalls[] = $userId;
			if ( !isset( $this->bindings[$userId] ) ) {
				return false;
			}
			unset( $this->bindings[$userId] );
			return true;
		}

		public function countBindings( ?string $search = null ): int {
			return count( $this->bindings );
		}

		public static function splitSearchTerms( ?string $search ): array {
			if ( $search === null ) {
				return [];
			}
			return preg_split( '/\s+/u', trim( $search ), -1, PREG_SPLIT_NO_EMPTY ) ?: [];
		}
	}
}

namespace MediaWiki\User {
	class UserFactory {
		public array $users = [];

		public function newFromId( int $id ) {
			return $this->users[$id] ?? new \FakeTargetUser( $id, '#' . $id, false );
		}
	}
}

namespace {

	if ( !class_exists( \HTMLForm::class ) ) {
		class HTMLForm {
			public static array $lastDescriptor = [];
			public string $method = 'post';
			public string $submitText = '';
			public array $hiddenFields = [];
			public bool $destructive = false;
			public $action = null;
			public $submitCallback = null;
			public bool $shown = false;

			public static function factory( $displayFormat, $descriptor, $context ) {
				self::$lastDescriptor = $descriptor;
				$form = new self();
				$GLOBALS['lastForm'] = $form;
				return $form;
			}

			public function setMethod( $method = 'post' ) {
				$this->method = $method;
				return $this;
			}

			public function setId( $id ) {
				return $this;
			}

			public function setAction( $action ) {
				$this->action = $action;
				return $this;
			}

			public function setSubmitTextMsg( $msg ) {
				$this->submitText = $msg;
				return $this;
			}

			public function setSubmitDestructive() {
				$this->destructive = true;
				return $this;
			}

			public function setSubmitCallback( $cb ) {
				$this->submitCallback = $cb;
				return $this;
			}

			public function addHiddenField( $name, $value, array $attribs = [] ) {
				$this->hiddenFields[$name] = $value;
				return $this;
			}

			public function prepareForm() {
				return $this;
			}

			public function getHTML( $submitResult ) {
				return '<form data-method="' . $this->method . '"></form>';
			}

			public function show() {
				$this->shown = true;
			}
		}
	}

	if ( !class_exists( \StatusValue::class ) ) {
		class StatusValue {
			public static function newGood() {
				return new self();
			}
		}
	}

	if ( !class_exists( \ManualLogEntry::class ) ) {
		class ManualLogEntry {
			public static array $inserted = [];

			public function __construct( public string $type, public string $action ) {
			}

			public function setPerformer( $user ) {
				return $this;
			}

			public function setTarget( $target ) {
				return $this;
			}

			public function insert() {
				self::$inserted[] = $this->type . '/' . $this->action;
			}
		}
	}

	class FakeMessage {
		public function __construct( public string $key, public array $params = [] ) {
		}

		public function params( ...$params ) {
			$this->params = $params;
			return $this;
		}

		public function text(): string {
			return $this->key . ( $this->params ? '(' . implode( ',', $this->params ) . ')' : '' );
		}
	}

	class FakePageTitle {
		public function getLocalURL( array $query = [] ) {
			return '/wiki/Special:QQConnectAdmin' . ( $query ? '?' . http_build_query( $query ) : '' );
		}

		public function getPrefixedText() {
			return 'Special:QQConnectAdmin';
		}

		public function getFullURL( array $query = [] ) {
			return 'https://example.org' . $this->getLocalURL( $query );
		}
	}

	class FakeSession {
		public array $data = [];

		public function set( $key, $value ) {
			$this->data[$key] = $value;
		}

		public function get( $key, $default = null ) {
			return $this->data[$key] ?? $default;
		}

		public function remove( $key ) {
			unset( $this->data[$key] );
		}
	}

	class FakeRequest {
		public array $get = [];
		public array $post = [];
		public bool $posted = false;
		public FakeSession $session;

		public function __construct() {
			$this->session = new FakeSession();
		}

		public function getRawVal( $name ): ?string {
			return $this->get[$name] ?? $this->post[$name] ?? null;
		}

		public function getInt( $name ) {
			return (int)( $this->get[$name] ?? $this->post[$name] ?? 0 );
		}

		public function getVal( $name, $default = null ) {
			return $this->get[$name] ?? $this->post[$name] ?? $default;
		}

		public function getText( $name, $default = '' ) {
			return (string)( $this->get[$name] ?? $this->post[$name] ?? $default );
		}

		public function wasPosted(): bool {
			return $this->posted;
		}

		public function getSession(): FakeSession {
			return $this->session;
		}
	}

	class FakeOutput {
		public array $html = [];
		public array $wikiMsgs = [];
		public array $redirects = [];
		public array $modules = [];
		public $pageTitle = null;

		public function addModuleStyles( $m ) {
		}

		public function addModules( $m ) {
			$this->modules = array_merge( $this->modules, (array)$m );
		}

		public function addHTML( $html ) {
			$this->html[] = $html;
		}

		public function addWikiMsg( $key, ...$params ) {
			$this->wikiMsgs[] = $key;
		}

		public function setPageTitleMsg( $msg ) {
			$this->pageTitle = $msg;
		}

		public function addParserOutputContent( $pout, $options ) {
			$this->html[] = $pout->text;
		}

		public function redirect( $url ) {
			$this->redirects[] = $url;
		}

		public function getHTML(): string {
			return implode( "\n", $this->html );
		}
	}

	class FakeParserOutput {
		public string $text = '<table class="cdx-table__table"></table>';
	}

	class FakeContext {
	}

	class FakeConfig {
		public string $articlePath = '/wiki/$1';

		public function get( $name ) {
			if ( $name === \MediaWiki\MainConfigNames::ArticlePath ) {
				return $this->articlePath;
			}
			if ( $name === \MediaWiki\MainConfigNames::Script ) {
				return '/index.php';
			}
			return null;
		}
	}

	class FakeTargetUser {
		public function __construct(
			private int $id,
			private string $name,
			private bool $registered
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

	class FakePerformer {
		public function matchEditToken( $token ) {
			return $token === 'good-token';
		}
	}

	require_once __DIR__ . '/../includes/Special/SpecialQQConnectAdmin.php';

	use MediaWiki\Extension\QQConnect\QQConnectConfig;
	use MediaWiki\Extension\QQConnect\QQStore;
	use MediaWiki\Extension\QQConnect\Special\SpecialQQConnectAdmin;
	use MediaWiki\User\UserFactory;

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

	/**
	 * Build a fresh page + collaborators and run one request.
	 */
	function run(
		array $get = [],
		array $post = [],
		bool $posted = false,
		array $bindings = [],
		string $articlePath = '/wiki/$1'
	) {
		$store = new QQStore();
		$store->bindings = $bindings;

		$userFactory = new UserFactory();
		$userFactory->users[7] = new FakeTargetUser( 7, 'Zorua Fox', true );

		$GLOBALS['fakeRequest'] = new FakeRequest();
		$GLOBALS['fakeRequest']->get = $get;
		$GLOBALS['fakeRequest']->post = $post;
		$GLOBALS['fakeRequest']->posted = $posted;
		$GLOBALS['fakeOutput'] = new FakeOutput();
		$GLOBALS['fakeUser'] = new FakePerformer();
		$GLOBALS['fakeConfig'] = new FakeConfig();
		$GLOBALS['fakeConfig']->articlePath = $articlePath;

		$page = new SpecialQQConnectAdmin(
			new QQConnectConfig(),
			$store,
			$userFactory
		);
		$page->execute( null );

		return [ $page, $store, $GLOBALS['fakeOutput'], $GLOBALS['fakeRequest'] ];
	}

	echo "List view\n";
	[ , , $out ] = run( [], [], false, [ 7 => [ 'qqc_user' => 7 ] ] );
	checkContains( 'renders the pager table', $out->getHTML(), 'cdx-table__table' );
	check( 'no redirect on plain list', $out->redirects, [] );

	echo "\nUnbind — GET shows confirmation, does NOT unbind\n";
	[ , $store, $out ] = run( [ 'action' => 'unbind', 'user' => '7' ], [], false, [ 7 => [ 'qqc_user' => 7 ] ] );
	check( 'nothing unbound on GET', $store->unbindCalls, [] );
	check( 'binding still present', isset( $store->bindings[7] ), true );
	checkContains( 'shows confirmation prompt', $out->getHTML(), 'qqconnect-admin-unbind-confirm' );
	checkContains( 'shows destructive warning', $out->getHTML(), 'qqconnect-admin-unbind-warning' );
	check( 'no redirect (form rendered in place)', $out->redirects, [] );

	echo "\nUnbind — POST with valid token actually unbinds\n";
	[ , $store, $out, $req ] = run(
		[ 'action' => 'unbind' ],
		[ 'user' => '7', 'wpEditToken' => 'good-token' ],
		true,
		[ 7 => [ 'qqc_user' => 7 ] ]
	);
	check( 'unbind called for the right user', $store->unbindCalls, [ 7 ] );
	check( 'binding removed', isset( $store->bindings[7] ), false );
	check( 'redirects after success (PRG)', count( $out->redirects ), 1 );
	$stashed = $req->session->get( 'QQConnect:adminResult' );
	check( 'success message stashed', $stashed['type'] ?? null, 'success' );
	check( 'success message key', $stashed['key'] ?? null, 'qqconnect-admin-unbind-success' );
	check( 'success message names the user', $stashed['params'] ?? null, [ 'Zorua Fox' ] );
	check( 'log entry written', \ManualLogEntry::$inserted, [ 'qqconnect/admin-unbind' ] );

	echo "\nUnbind — POST with bad token is rejected\n";
	\ManualLogEntry::$inserted = [];
	[ , $store, $out, $req ] = run(
		[ 'action' => 'unbind' ],
		[ 'user' => '7', 'wpEditToken' => 'bad-token' ],
		true,
		[ 7 => [ 'qqc_user' => 7 ] ]
	);
	check( 'no unbind attempted', $store->unbindCalls, [] );
	check( 'binding preserved', isset( $store->bindings[7] ), true );
	check( 'no log entry', \ManualLogEntry::$inserted, [] );
	$stashed = $req->session->get( 'QQConnect:adminResult' );
	check( 'token error stashed', $stashed['key'] ?? null, 'qqconnect-admin-unbind-token' );
	check( 'token error is an error', $stashed['type'] ?? null, 'error' );

	echo "\nUnbind — no target user\n";
	[ , $store, , $req ] = run( [ 'action' => 'unbind' ], [], false, [ 7 => [ 'qqc_user' => 7 ] ] );
	check( 'no unbind attempted', $store->unbindCalls, [] );
	$stashed = $req->session->get( 'QQConnect:adminResult' );
	check( 'invalid-target error stashed', $stashed['key'] ?? null, 'qqconnect-admin-unbind-invalid' );

	echo "\nUnbind — target already unbound\n";
	[ , $store, , $req ] = run( [ 'action' => 'unbind', 'user' => '7' ], [], false, [] );
	check( 'no unbind attempted', $store->unbindCalls, [] );
	$stashed = $req->session->get( 'QQConnect:adminResult' );
	check( 'not-bound error stashed', $stashed['key'] ?? null, 'qqconnect-admin-unbind-not-bound' );

	echo "\nUnbind — POST on a binding that vanished mid-flow reports failure\n";
	[ , $store, , $req ] = run(
		[ 'action' => 'unbind' ],
		[ 'user' => '7', 'wpEditToken' => 'good-token' ],
		true,
		[] // no binding: unbind() deletes 0 rows
	);
	check( 'unbind attempted', $store->unbindCalls, [ 7 ] );
	$stashed = $req->session->get( 'QQConnect:adminResult' );
	check( 'failure message stashed', $stashed['key'] ?? null, 'qqconnect-admin-unbind-failed' );
	check( 'failure is an error', $stashed['type'] ?? null, 'error' );

	echo "\nResult message rendering\n";
	// Seed a session result, then render the list: the message must appear and
	// then be cleared so it is not shown twice.
	$store = new QQStore();
	$userFactory = new UserFactory();
	$GLOBALS['fakeRequest'] = new FakeRequest();
	$GLOBALS['fakeRequest']->session->set( 'QQConnect:adminResult', [
		'type' => 'success',
		'key' => 'qqconnect-admin-unbind-success',
		'params' => [ 'Zorua Fox' ],
	] );
	$GLOBALS['fakeOutput'] = new FakeOutput();
	$GLOBALS['fakeUser'] = new FakePerformer();
	$page = new SpecialQQConnectAdmin( new QQConnectConfig(), $store, $userFactory );
	$page->execute( null );
	$html = $GLOBALS['fakeOutput']->getHTML();
	checkContains( 'success message rendered as cdx-message', $html, 'cdx-message--success' );
	checkContains( 'success message has status role', $html, 'role="status"' );
	checkContains( 'success message text present', $html, 'qqconnect-admin-unbind-success(Zorua Fox)' );
	check(
		'session result cleared after render',
		$GLOBALS['fakeRequest']->session->get( 'QQConnect:adminResult' ),
		null
	);

	$GLOBALS['fakeRequest'] = new FakeRequest();
	$GLOBALS['fakeRequest']->session->set( 'QQConnect:adminResult', [
		'type' => 'error',
		'key' => 'qqconnect-admin-unbind-failed',
		'params' => [ 'Zorua Fox' ],
	] );
	$GLOBALS['fakeOutput'] = new FakeOutput();
	$page = new SpecialQQConnectAdmin( new QQConnectConfig(), $store, $userFactory );
	$page->execute( null );
	$html = $GLOBALS['fakeOutput']->getHTML();
	checkContains( 'error message rendered as cdx-message--error', $html, 'cdx-message--error' );
	checkContains( 'error message has alert role', $html, 'role="alert"' );

	echo "\nSearch form\n";
	[ , , $out ] = run( [ 'search' => 'zorua fox' ] );
	$html = $out->getHTML();
	checkContains( 'search form present', $html, 'id="qqconnect-admin-search-form"' );
	checkContains( 'search form uses GET', $html, 'method="get"' );
	checkContains( 'search form targets the special page', $html, 'action="/wiki/Special:QQConnectAdmin"' );
	checkContains( 'lookup mount point present', $html, 'id="qqconnect-admin-search-app"' );
	checkContains( 'search value prefilled from request', $html, 'data-initial-search="zorua fox"' );
	checkContains( 'lookup field name is search', $html, 'data-name="search"' );
	checkContains( 'label passed to the lookup', $html, 'data-label="qqconnect-admin-search"' );
	checkContains( 'placeholder passed to the lookup', $html, 'data-placeholder="qqconnect-admin-search-placeholder"' );
	checkContains( 'help text passed to the lookup', $html, 'data-help="qqconnect-admin-search-help"' );
	checkContains( 'submit label passed to the lookup', $html, 'data-submit-label="qqconnect-admin-search-submit"' );
	check( 'search module added', in_array( 'ext.QQConnect.search', $out->modules, true ), true );
	check( 'old jquery admin module not added', in_array( 'ext.QQConnect.admin.scripts', $out->modules, true ), false );
	check( 'search form no longer rendered by HTMLForm', str_contains( $html, 'mw-htmlform-submit-buttons' ), false );

	echo "\nSearch form with index.php article path\n";
	[ , , $out ] = run( [ 'search' => 'abc' ], [], false, [], '/index.php?title=$1' );
	$html = $out->getHTML();
	checkContains( 'form posts to the script path', $html, 'action="/index.php"' );
	checkContains( 'hidden title field present', $html, 'name="title"' );
	checkContains( 'hidden title is the special page', $html, 'value="Special:QQConnectAdmin"' );

	echo "\nConfirm form is a POST to ?action=unbind with the target user\n";
	// Capture the HTMLForm built by showUnbindConfirmForm().
	$captured = null;
	$origFactory = \HTMLForm::class;
	[ , , $out ] = run( [ 'action' => 'unbind', 'user' => '7' ], [], false, [ 7 => [ 'qqc_user' => 7 ] ] );
	// Re-inspect via a fresh form build using reflection on the page.
	$store = new QQStore();
	$store->bindings = [ 7 => [ 'qqc_user' => 7 ] ];
	$userFactory = new UserFactory();
	$userFactory->users[7] = new FakeTargetUser( 7, 'Zorua Fox', true );
	$GLOBALS['fakeRequest'] = new FakeRequest();
	$GLOBALS['fakeRequest']->get = [ 'action' => 'unbind', 'user' => '7' ];
	$GLOBALS['fakeOutput'] = new FakeOutput();
	$GLOBALS['fakeUser'] = new FakePerformer();
	$page = new SpecialQQConnectAdmin( new QQConnectConfig(), $store, $userFactory );
	$page->execute( null );
	// The stub records the last-built form in a global for inspection.
	$form = $GLOBALS['lastForm'] ?? null;
	check( 'confirm form was built', $form !== null, true );
	check( 'confirm form uses POST', $form->method ?? null, 'post' );
	check( 'confirm form targets ?action=unbind', str_contains( (string)( $form->action ?? '' ), 'action=unbind' ), true );
	check( 'confirm form carries the target user id', $form->hiddenFields['user'] ?? null, 7 );
	check( 'confirm submit is destructive', $form->destructive ?? null, true );
	check( 'confirm submit is labelled unbind', $form->submitText ?? null, 'qqconnect-admin-unbind' );
	check( 'confirm form was shown', $form->shown ?? null, true );

	echo "\n";
	if ( $failures ) {
		printf( "%d/%d checks FAILED\n", $failures, $checks );
		exit( 1 );
	}
	printf( "All %d checks passed\n", $checks );
}
