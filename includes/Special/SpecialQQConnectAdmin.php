<?php
/**
 * Special:QQConnectAdmin — adminstrator page for managing QQ bindings.
 *
 * Requires the 'qqconnect-manage' right. Lets an administrator:
 *  - List all QQ bindings (user, openid, nickname, bound time).
 *  - Search by username prefix.
 *  - Force-unbind a QQ from any user.
 *
 * Force-unbind only deletes the qqconnect_users row; it does not touch the
 * MediaWiki user account itself.
 */

namespace MediaWiki\Extension\QQConnect\Special;

use ErrorPageError;
use HTMLForm;
use MediaWiki\Extension\QQConnect\QQConnectConfig;
use MediaWiki\Extension\QQConnect\QQStore;
use MediaWiki\Html\Html;
use MediaWiki\SpecialPage\SpecialPage;
use PermissionsError;
use StatusValue;

class SpecialQQConnectAdmin extends SpecialPage {

	/** @var QQConnectConfig */
	private $config;

	/** @var QQStore */
	private $store;

	public function __construct(
		QQConnectConfig $config,
		QQStore $store
	) {
		parent::__construct( 'QQConnectAdmin' );
		$this->config = $config;
		$this->store = $store;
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
		// Permission check (uses the restriction passed to the constructor).
		$this->checkPermissions();
		$this->checkReadOnly();
		$this->getOutput()->addModuleStyles( [
			'ext.QQConnect.styles',
			'ext.QQConnect.codex',
		] );

		$request = $this->getRequest();

		// Handle force-unbind.
		if ( $request->getRawVal( 'action' ) === 'unbind' ) {
			$this->handleAdminUnbind();
			return;
		}

		// Show the list + search form.
		$this->showList();
	}

	/**
	 * Show the list of bindings with a search form.
	 */
	private function showList() {
		$out = $this->getOutput();
		$out->setPageTitleMsg( $this->msg( 'qqconnect-special-admin-title' ) );
		$out->addWikiMsg( 'qqconnect-special-admin-intro' );

		// Search form.
		$formDescriptor = [
			'search' => [
				'type' => 'text',
				'name' => 'search',
				'label-message' => 'qqconnect-admin-search',
				'default' => $this->getRequest()->getVal( 'search', '' ),
			],
		];
		$form = HTMLForm::factory( 'codex', $formDescriptor, $this->getContext() );
		$form->setMethod( 'get' );
		$form->setSubmitTextMsg( 'qqconnect-admin-search-submit' );
		// The form's submit callback isn't used since method=get; we just
		// render it and read the query string.
		$form->setSubmitCallback( static function () {
			return false;
		} );
		$form->show();

		// Load bindings.
		$search = $this->getRequest()->getVal( 'search', '' );
		$bindings = $this->store->listBindings( $search !== '' ? $search : null, 200 );

		if ( !$bindings ) {
			$out->addWikiMsg( 'qqconnect-admin-nobody' );
			return;
		}

		// Render a table.
		$headerCells = '';
		foreach ( [
			'qqconnect-admin-list-user',
			'qqconnect-admin-list-openid',
			'qqconnect-admin-list-nickname',
			'qqconnect-admin-list-bound',
			'qqconnect-admin-list-actions',
		] as $msgKey ) {
			$headerCells .= Html::element(
				'th',
				[ 'scope' => 'col' ],
				$this->msg( $msgKey )->text()
			);
		}

		$rows = '';
		foreach ( $bindings as $row ) {
			$username = $row['user_name'] ?? ( '#' . $row['qqc_user'] );
			$unionid = $row['qqc_unionid'] ?? '';
			$nickname = $row['qqc_nickname'] ?? '';
			$boundTs = $row['qqc_bound_timestamp'] ?? '';
			$boundDisplay = $boundTs
				? $this->getLanguage()->userTimeAndDate( $boundTs, $this->getUser() )
				: '';
			$unbindUrl = $this->getPageTitle()->getLocalURL( [
				'action' => 'unbind',
				'user' => $row['qqc_user'],
			] );

			$rows .= Html::rawElement(
				'tr',
				[],
				Html::element( 'td', [], $username )
					. Html::rawElement(
						'td',
						[],
						Html::element( 'code', [], $unionid )
					)
					. Html::element( 'td', [], $nickname )
					. Html::element( 'td', [], $boundDisplay )
					. Html::rawElement(
						'td',
						[],
						Html::element(
							'a',
							[
								'class' => [
									'cdx-button',
									'cdx-button--action-destructive',
									'cdx-button--weight-primary',
									'cdx-button--fake-button',
									'cdx-button--fake-button--enabled',
									'qqconnect-admin-unbind',
								],
								'href' => $unbindUrl,
							],
							$this->msg( 'qqconnect-admin-unbind' )->text()
						)
					)
			);
		}

		$out->addHTML( Html::rawElement(
			'table',
			[ 'class' => [ 'wikitable', 'qqconnect-admin-table' ] ],
			Html::rawElement( 'thead', [], Html::rawElement( 'tr', [], $headerCells ) )
				. Html::rawElement( 'tbody', [], $rows )
		) );
	}

	/**
	 * Handle a force-unbind request, with confirmation.
	 */
	private function handleAdminUnbind() {
		$request = $this->getRequest();
		$userId = (int)$request->getInt( 'user' );
		$confirmed = $request->getBool( 'confirm' );

		if ( !$userId ) {
			$this->getOutput()->addWikiMsg( 'qqconnect-admin-nobody' );
			return;
		}

		$binding = $this->store->findBindingByUser( $userId );
		if ( !$binding ) {
			$this->getOutput()->addWikiMsg( 'qqconnect-admin-nobody' );
			return;
		}

		$userFactory = \MediaWiki\MediaWikiServices::getInstance()->getUserFactory();
		$targetUser = $userFactory->newFromId( $userId );
		$username = $targetUser->getName();

		if ( !$confirmed ) {
			$formDescriptor = [
				'confirm_info' => [
					'type' => 'info',
					'default' => $this->msg( 'qqconnect-admin-unbind-confirm' )->params( $username )->text(),
				],
			];
			$form = HTMLForm::factory( 'codex', $formDescriptor, $this->getContext() );
			$form->setSubmitTextMsg( 'qqconnect-admin-unbind' );
			$form->setSubmitDestructive();
			$form->setSubmitCallback( [ $this, 'onAdminUnbindConfirm' ] );
			// Pass the user id via a hidden field so it survives submission.
			$form->addHiddenField( 'user', $userId );
			$form->show();
			return;
		}

		$this->onAdminUnbindConfirm( [ 'user' => $userId ] );
	}

	/**
	 * @param array $data
	 * @return StatusValue
	 */
	public function onAdminUnbindConfirm( array $data ) {
		$userId = (int)( $data['user'] ?? 0 );
		if ( !$userId ) {
			return StatusValue::newFatal( 'qqconnect-admin-nobody' );
		}
		$userFactory = \MediaWiki\MediaWikiServices::getInstance()->getUserFactory();
		$targetUser = $userFactory->newFromId( $userId );
		$username = $targetUser->getName();
		$ok = $this->store->unbind( $userId );
		if ( $ok ) {
			$logEntry = new \ManualLogEntry( 'qqconnect', 'admin-unbind' );
			$logEntry->setPerformer( $this->getUser() );
			$logEntry->setTarget( $targetUser->getUserPage() );
			$logEntry->insert();

			$this->getOutput()->addWikiMsg( 'qqconnect-admin-unbind-success', $username );
		} else {
			$this->getOutput()->addWikiMsg( 'qqconnect-admin-nobody' );
		}
		$this->getOutput()->addReturnTo( $this->getPageTitle() );
		return StatusValue::newGood();
	}
}
