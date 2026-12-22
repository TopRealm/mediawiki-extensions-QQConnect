<?php
/**
 * Special:QQConnectAdmin — administrator page for managing QQ bindings.
 *
 * Requires the 'qqconnect-manage' right. Lets an administrator:
 *  - Browse every QQ binding (user, UnionID, nickname, bound time) with
 *    sortable columns and pagination.
 *  - Search by wiki username, QQ nickname or QQ UnionID (substring match;
 *    multiple whitespace-separated terms are ANDed).
 *  - Force-unbind a QQ from any user.
 *
 * Force-unbind only deletes the qqconnect_users row; it does not touch the
 * MediaWiki user account itself.
 */

namespace MediaWiki\Extension\QQConnect\Special;

use HTMLForm;
use MediaWiki\Extension\QQConnect\Pager\QQConnectBindingsPager;
use MediaWiki\Extension\QQConnect\QQConnectConfig;
use MediaWiki\Extension\QQConnect\QQStore;
use MediaWiki\Html\Html;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\User\UserFactory;
use StatusValue;

class SpecialQQConnectAdmin extends SpecialPage {

	/** Session key for the one-shot result message shown after a redirect. */
	private const SESSION_KEY_RESULT = 'QQConnect:adminResult';

	/** @var QQConnectConfig */
	private $config;

	/** @var QQStore */
	private $store;

	/** @var UserFactory */
	private $userFactory;

	public function __construct(
		QQConnectConfig $config,
		QQStore $store,
		UserFactory $userFactory
	) {
		parent::__construct( 'QQConnectAdmin' );
		$this->config = $config;
		$this->store = $store;
		$this->userFactory = $userFactory;
	}

	/** @inheritDoc */
	public function getRestriction(): string {
		return 'qqconnect-manage';
	}

	protected function getGroupName() {
		return 'users';
	}

	public function doesWrites() {
		return true;
	}

	/**
	 * @param string|null $subPage
	 */
	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkPermissions();
		$this->checkReadOnly();

		$out = $this->getOutput();
		$out->addModuleStyles( [
			'ext.QQConnect.styles',
			'ext.QQConnect.codex',
		] );

		if ( $this->getRequest()->getRawVal( 'action' ) === 'unbind' ) {
			$this->handleAdminUnbind();
			return;
		}

		$this->showList();
	}

	/**
	 * Show the search form, any pending result message, and the paged table.
	 */
	private function showList() {
		$out = $this->getOutput();
		$out->setPageTitleMsg( $this->msg( 'qqconnect-special-admin-title' ) );
		$out->addWikiMsg( 'qqconnect-special-admin-intro' );

		$this->showResultMessage();

		$search = trim( $this->getRequest()->getText( 'search', '' ) );

		$out->addHTML( Html::openElement( 'div', [ 'class' => 'qqconnect-admin' ] ) );
		$out->addHTML( $this->getSearchFormHtml( $search ) );
		$out->addHTML( $this->getSummaryHtml( $search ) );
		$this->showTable( $search );
		$out->addHTML( Html::closeElement( 'div' ) );
	}

	/**
	 * Render the search form.
	 *
	 * The form is a plain GET form: submitting it just reloads the page with a
	 * `search` query parameter, so no submit callback is needed.
	 *
	 * The field is a plain `text` field rather than core's `user` field.
	 * HTMLUserTextField forces the `mediawiki.userSuggest` module and the
	 * `mw-autocomplete-user` class, and in a Codex form that class lands on the
	 * field wrapper <div> as well as on the <input>, so core's
	 * `$('.mw-autocomplete-user').suggestions()` would also attach a broken
	 * instance to the wrapper. Instead we set our own class and wire the same
	 * allusers-backed suggestions widget to the <input> in
	 * ext.QQConnect.admin.scripts (resources/qqconnectadmin.js). That module
	 * depends on core's maintained, non-deprecated jquery.suggestions plugin;
	 * keeping the dependency isolated here means the dependency-free
	 * ext.QQConnect.scripts (clipboard helper on Special:QQConnect) never
	 * pulls jQuery in.
	 *
	 * @param string $search
	 * @return string HTML
	 */
	private function getSearchFormHtml( string $search ): string {
		$formDescriptor = [
			'search' => [
				'type' => 'text',
				'name' => 'search',
				'label-message' => 'qqconnect-admin-search',
				'help-message' => 'qqconnect-admin-search-help',
				// Must not be `required`: an empty box means "list everything".
				'default' => $search,
				'placeholder-message' => 'qqconnect-admin-search-placeholder',
				// CodexHTMLForm copies cssclass onto both the field wrapper
				// <div> and the <input>, so CSS and qqconnectadmin.js both
				// scope to `input`.
				'cssclass' => 'qqconnect-admin-search-input',
				'autofocus' => true,
				'size' => 45,
			],
		];

		$form = HTMLForm::factory( 'codex', $formDescriptor, $this->getContext() );
		$form->setMethod( 'get' );
		$form->setId( 'qqconnect-admin-search-form' );
		$form->setSubmitTextMsg( 'qqconnect-admin-search-submit' );
		// A GET form is never "submitted" server-side; the callback only exists
		// because HTMLForm requires one.
		$form->setSubmitCallback( static function () {
			return false;
		} );
		// getHTML() requires the field data to be loaded. We never call
		// trySubmit(), so no validation runs and nickname / UnionID queries
		// are accepted.
		$form->prepareForm();

		// Username autocomplete, wired up in qqconnectadmin.js.
		$this->getOutput()->addModules( [ 'ext.QQConnect.admin.scripts' ] );

		return Html::rawElement(
			'div',
			[ 'class' => 'qqconnect-admin-search' ],
			$form->getHTML( false )
		);
	}

	/**
	 * Result count / active-filter summary shown above the table.
	 *
	 * @param string $search
	 * @return string HTML
	 */
	private function getSummaryHtml( string $search ): string {
		$total = $this->store->countBindings( $search !== '' ? $search : null );

		$msg = $search !== ''
			? $this->msg( 'qqconnect-admin-summary-search', $total, $search )
			: $this->msg( 'qqconnect-admin-summary', $total );

		$html = Html::element( 'p', [ 'class' => 'qqconnect-admin-summary' ], $msg->text() );

		if ( $search !== '' ) {
			$html .= Html::element(
				'a',
				[
					'class' => [
						'cdx-button',
						'cdx-button--weight-quiet',
						'cdx-button--size-small',
						'cdx-button--fake-button',
						'cdx-button--fake-button--enabled',
						'qqconnect-admin-clear',
					],
					'href' => $this->getPageTitle()->getLocalURL(),
				],
				$this->msg( 'qqconnect-admin-search-clear' )->text()
			);
		}

		return Html::rawElement( 'div', [ 'class' => 'qqconnect-admin-summary-row' ], $html );
	}

	/**
	 * Paged, sortable table of bindings.
	 *
	 * @param string $search
	 */
	private function showTable( string $search ) {
		$pager = new QQConnectBindingsPager(
			$this->getContext(),
			$this->store,
			$this->userFactory,
			$this->getPageTitle(),
			$search
		);

		$this->getOutput()->addHTML( Html::openElement(
			'div',
			[ 'class' => 'qqconnect-admin-table' ]
		) );
		$this->getOutput()->addParserOutputContent(
			$pager->getFullOutput(),
			ParserOptions::newFromContext( $this->getContext() )
		);
		$this->getOutput()->addHTML( Html::closeElement( 'div' ) );
	}

	/**
	 * Handle a force-unbind request, with a POST + CSRF-token confirmation.
	 */
	private function handleAdminUnbind() {
		$request = $this->getRequest();
		$out = $this->getOutput();
		$userId = $request->getInt( 'user' );

		if ( !$userId ) {
			$this->stashResult( 'error', 'qqconnect-admin-unbind-invalid' );
			$out->redirect( $this->getPageTitle()->getFullURL() );
			return;
		}

		$targetUser = $this->userFactory->newFromId( $userId );
		$username = $targetUser->isRegistered() ? $targetUser->getName() : '#' . $userId;

		if ( !$request->wasPosted() ) {
			// Step 1: GET from the table — show the confirmation form. Only
			// this step needs to look the binding up, and a stale replica read
			// here is harmless (the form is just a confirmation).
			if ( !$this->store->findBindingByUser( $userId ) ) {
				$this->stashResult( 'error', 'qqconnect-admin-unbind-not-bound', $userId );
				$out->redirect( $this->getPageTitle()->getFullURL() );
				return;
			}
			$this->showUnbindConfirmForm( $userId, $username );
			return;
		}

		// Step 2: POST from the confirmation form.
		if ( !$this->getUser()->matchEditToken( $request->getVal( 'wpEditToken' ) ) ) {
			$this->stashResult( 'error', 'qqconnect-admin-unbind-token' );
			$out->redirect( $this->getPageTitle()->getFullURL() );
			return;
		}

		// unbind() writes to the primary and reports whether a row was actually
		// deleted, so it is authoritative — no replica read is involved.
		$ok = $this->store->unbind( $userId );
		if ( $ok ) {
			$logEntry = new \ManualLogEntry( 'qqconnect', 'admin-unbind' );
			$logEntry->setPerformer( $this->getUser() );
			$logEntry->setTarget( $targetUser->getUserPage() );
			$logEntry->insert();

			$this->stashResult( 'success', 'qqconnect-admin-unbind-success', $username );
		} else {
			$this->stashResult( 'error', 'qqconnect-admin-unbind-failed', $username );
		}

		$out->redirect( $this->getPageTitle()->getFullURL() );
	}

	/**
	 * Confirmation form for a force-unbind. Posting it performs the unbind.
	 *
	 * The form is a real POST form with an edit token: the previous
	 * implementation relied on `?action=unbind&confirm=1`, which HTMLForm never
	 * submitted, so the "unbind" button silently did nothing.
	 *
	 * @param int $userId
	 * @param string $username
	 */
	private function showUnbindConfirmForm( int $userId, string $username ) {
		$out = $this->getOutput();
		$out->setPageTitleMsg( $this->msg( 'qqconnect-admin-unbind-title' ) );

		$out->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'qqconnect-admin-confirm' ],
			$this->getMessageHtml(
				'warning',
				$this->msg( 'qqconnect-admin-unbind-confirm' )->params( $username )->text()
			)
				. $this->getMessageHtml(
					'error',
					$this->msg( 'qqconnect-admin-unbind-warning' )->params( $username )->text()
				)
		) );

		$formDescriptor = [
			'confirm_info' => [
				'type' => 'info',
				'label-message' => 'qqconnect-admin-unbind-target',
				'default' => $username,
			],
		];

		$form = HTMLForm::factory( 'codex', $formDescriptor, $this->getContext() );
		$form->setMethod( 'post' );
		$form->setAction( $this->getPageTitle()->getLocalURL( [ 'action' => 'unbind' ] ) );
		$form->setSubmitTextMsg( 'qqconnect-admin-unbind' );
		$form->setSubmitDestructive();
		$form->addHiddenField( 'user', $userId );
		// Required so show() validates the token; the actual work happens in
		// handleAdminUnbind() once the POST branch runs.
		$form->setSubmitCallback( static function () {
			return StatusValue::newGood();
		} );
		$form->show();
	}

	/**
	 * Codex message box.
	 *
	 * @param string $variant One of 'warning', 'error', 'success', 'progressive'.
	 * @param string $text
	 * @return string HTML
	 */
	private function getMessageHtml( string $variant, string $text ): string {
		return Html::rawElement(
			'div',
			[
				'class' => [ 'cdx-message', "cdx-message--$variant", 'qqconnect-message' ],
				'role' => $variant === 'error' ? 'alert' : 'status',
			],
			Html::element( 'span', [ 'class' => 'cdx-message__icon' ] )
				. Html::element( 'div', [ 'class' => 'cdx-message__content' ], $text )
		);
	}

	/**
	 * Store a one-shot result message in the session so it survives the
	 * post-redirect-get back to the list view.
	 *
	 * @param string $type 'success' or 'error'
	 * @param string $msgKey
	 * @param string|int ...$params
	 */
	private function stashResult( string $type, string $msgKey, ...$params ) {
		$this->getRequest()->getSession()->set( self::SESSION_KEY_RESULT, [
			'type' => $type,
			'key' => $msgKey,
			'params' => $params,
		] );
	}

	/**
	 * Render and clear the pending result message, if any.
	 */
	private function showResultMessage() {
		$session = $this->getRequest()->getSession();
		$result = $session->get( self::SESSION_KEY_RESULT );
		if ( !$result ) {
			return;
		}
		$session->remove( self::SESSION_KEY_RESULT );

		$text = $this->msg( $result['key'] )->params( ...( $result['params'] ?? [] ) )->text();
		$this->getOutput()->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'qqconnect-admin-result' ],
			$this->getMessageHtml( $result['type'] === 'error' ? 'error' : 'success', $text )
		) );
	}
}
