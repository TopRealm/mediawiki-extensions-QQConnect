<?php
/**
 * Special:QQConnect — the user-facing QQ account management page.
 *
 * Lets a logged-in user:
 *  - View their currently bound QQ account (nickname, unionid, avatar, time).
 *  - Bind a QQ account (if not bound).
 *  - Change (rebind) their bound QQ account (starts a fresh OAuth flow;
 *    on success the old binding is replaced).
 *  - Unbind their QQ account.
 *
 * This page requires login. Rebinding/unbinding are security-sensitive
 * operations: they trigger AuthManager re-auth via getLoginSecurityLevel when
 * appropriate (the unbind is destructive, so we ask for confirmation).
 */

namespace MediaWiki\Extension\QQConnect\Special;

use HTMLForm;
use MediaWiki\Extension\QQConnect\Auth\QQPrimaryAuthenticationProvider as P;
use MediaWiki\Extension\QQConnect\QQClient;
use MediaWiki\Extension\QQConnect\QQConnectConfig;
use MediaWiki\Extension\QQConnect\QQStore;
use MediaWiki\Extension\QQConnect\Util\NicknameNormalizer;
use MediaWiki\Html\Html;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use Psr\Log\LoggerInterface;
use StatusValue;
use Wikimedia\Timestamp\TimestampFormat as TS;

class SpecialQQConnect extends SpecialPage {

	/** @var QQConnectConfig */
	private $config;

	/** @var QQClient */
	private $client;

	/** @var QQStore */
	private $store;

	/** @var LoggerInterface */
	private $logger;

	public function __construct(
		QQConnectConfig $config,
		QQClient $client,
		QQStore $store
	) {
		parent::__construct( 'QQConnect' );
		$this->config = $config;
		$this->client = $client;
		$this->store = $store;
		$this->logger = LoggerFactory::getInstance( 'qqconnect' );
	}

	protected function getGroupName() {
		return 'users';
	}

	public function requiresLogin() {
		return true;
	}

	/**
	 * @param string|null $subPage
	 */
	public function execute( $subPage ) {
		$this->setHeaders();
		$this->checkLoginSecurityLevel( 'qqconnect-manage-self' );
		$this->checkReadOnly();
		$this->getOutput()->addModuleStyles( [
			'ext.QQConnect.styles',
			'ext.QQConnect.codex',
		] );
		$this->getOutput()->addModules( 'ext.QQConnect.scripts' );

		$user = $this->getUser();
		$binding = $this->store->findBindingByUser( $user->getId() );
		$request = $this->getRequest();

		// HTMLForm action URL is the bare page title; detect unbind form
		// submission via hidden marker field (same pattern as QQConnectLogin).
		if ( $request->getRawVal( '__qqconnect_flow' ) === 'unbind' ) {
			$this->handleUnbind( $binding );
			return;
		}

		// Handle actions from query string.
		$action = $request->getRawVal( 'action' );
		if ( $action === 'bind' && !$binding ) {
			$this->startBindFlow();
			return;
		}
		if ( $action === 'rebind' && $binding ) {
			$this->startRebindFlow();
			return;
		}
		if ( $action === 'unbind' && $binding ) {
			$this->handleUnbind( $binding );
			return;
		}

		// Default: show the management view.
		// If we just completed an unbind, show the success message.
		$authManager = MediaWikiServices::getInstance()->getAuthManager();
		$unbindSuccess = $authManager->getAuthenticationSessionData( 'QQConnect:unbindSuccess', null );
		if ( $unbindSuccess !== null ) {
			$authManager->removeAuthenticationSessionData( 'QQConnect:unbindSuccess' );
			$this->getOutput()->addWikiMsg( 'qqconnect-manage-unbind-success' );
		}
		$this->showManagePage( $binding );
	}

	/**
	 * Show the main management view.
	 *
	 * @param array|null $binding
	 */
	private function showManagePage( ?array $binding ) {
		$out = $this->getOutput();
		$out->setPageTitleMsg( $this->msg( 'qqconnect-special-manage-title' ) );
		$out->addWikiMsg( 'qqconnect-special-manage-intro' );

		$out->addHTML( Html::rawElement(
			'div',
			[ 'class' => 'qqconnect-manage' ],
			( $binding ? $this->getBoundCardHtml( $binding ) : $this->getUnboundCardHtml() )
				. $this->getAboutHtml()
				. $this->getRelatedLinksHtml()
		) );
	}

	/**
	 * Card describing the currently bound QQ account.
	 *
	 * @param array $binding
	 * @return string HTML
	 */
	private function getBoundCardHtml( array $binding ): string {
		$nickname = NicknameNormalizer::forDisplay(
			isset( $binding['qqc_nickname'] ) ? (string)$binding['qqc_nickname'] : null
		);
		$unionid = (string)( $binding['qqc_unionid'] ?? '' );
		$appid = (string)( $binding['qqc_appid'] ?? '' );
		$avatar = (string)( $binding['qqc_avatar'] ?? '' );
		$boundTs = (string)( $binding['qqc_bound_timestamp'] ?? '' );
		$user = $this->getUser();

		$rows = '';

		$rows .= $this->getDetailRowHtml(
			'qqconnect-manage-label-nickname',
			$nickname !== ''
				? Html::element( 'span', [], $nickname )
				: Html::element(
					'span',
					[ 'class' => 'qqconnect-muted' ],
					$this->msg( 'qqconnect-manage-nickname-unknown' )->text()
				)
		);

		if ( $unionid !== '' ) {
			$rows .= $this->getDetailRowHtml(
				'qqconnect-manage-label-unionid',
				Html::element( 'code', [ 'class' => 'qqconnect-unionid' ], $unionid )
					. Html::element(
						'button',
						[
							'type' => 'button',
							'class' => [
								'cdx-button',
								'cdx-button--size-small',
								'cdx-button--weight-quiet',
								'qqconnect-copy',
							],
							'data-qqconnect-copy' => $unionid,
						],
						$this->msg( 'qqconnect-manage-copy' )->text()
					)
			);
		}

		if ( $appid !== '' ) {
			$rows .= $this->getDetailRowHtml(
				'qqconnect-manage-label-appid',
				Html::element( 'code', [], $appid )
			);
		}

		if ( $boundTs !== '' ) {
			$rows .= $this->getDetailRowHtml(
				'qqconnect-manage-label-bound-time',
				Html::element(
					'time',
									[ 'datetime' => wfTimestamp( TS::ISO_8601, $boundTs ) ],
					$this->getLanguage()->userTimeAndDate( $boundTs, $user )
				)
			);
		}

		$rows .= $this->getDetailRowHtml(
			'qqconnect-manage-label-wiki-account',
			$this->getLinkRenderer()->makeKnownLink(
				$user->getUserPage(),
				$user->getName()
			)
		);

		$rebindUrl = $this->getPageTitle()->getLocalURL( [ 'action' => 'rebind' ] );
		$unbindUrl = $this->getPageTitle()->getLocalURL( [ 'action' => 'unbind' ] );

		$actions = Html::element(
			'a',
			[
				'class' => $this->getButtonClasses( 'progressive' ),
				'href' => $rebindUrl,
			],
			$this->msg( 'qqconnect-manage-rebind' )->text()
		) . Html::element(
			'a',
			[
				'class' => $this->getButtonClasses( 'destructive' ),
				'href' => $unbindUrl,
			],
			$this->msg( 'qqconnect-manage-unbind' )->text()
		);

		return $this->wrapCard(
			$this->getAvatarHtml( $avatar ),
			Html::element(
				'h2',
				[ 'class' => 'cdx-card__text__title' ],
				$this->msg( 'qqconnect-manage-card-bound-title' )->text()
			)
				. $this->getStatusChipHtml( 'success', 'qqconnect-manage-status-bound' ),
			Html::rawElement( 'dl', [ 'class' => 'qqconnect-details' ], $rows )
				. Html::rawElement( 'div', [ 'class' => 'qqconnect-actions' ], $actions )
		);
	}

	/**
	 * Card shown when no QQ account is bound yet.
	 *
	 * @return string HTML
	 */
	private function getUnboundCardHtml(): string {
		$bindUrl = $this->getPageTitle()->getLocalURL( [ 'action' => 'bind' ] );

		$header = Html::element(
			'h2',
			[ 'class' => 'cdx-card__text__title' ],
			$this->msg( 'qqconnect-manage-card-unbound-title' )->text()
		) . $this->getStatusChipHtml( 'warning', 'qqconnect-manage-status-not-bound' );

		$body = Html::element(
			'p',
			[ 'class' => 'cdx-card__text__description' ],
			$this->msg( 'qqconnect-manage-card-unbound-desc' )->text()
		);

		if ( $this->config->isRequireBind() ) {
			$body .= $this->getMessageHtml(
				'warning',
				$this->msg( 'qqconnect-manage-require-bind' )->text()
			);
		}

		$body .= Html::rawElement(
			'div',
			[ 'class' => 'qqconnect-actions' ],
			Html::element(
				'a',
				[
					'class' => $this->getButtonClasses( 'progressive' ),
					'href' => $bindUrl,
				],
				$this->msg( 'qqconnect-manage-bind' )->text()
			)
		);

		return $this->wrapCard( $this->getAvatarHtml( '' ), $header, $body );
	}

	/**
	 * Wrap card content in the Codex card structure.
	 *
	 * @param string $avatarHtml
	 * @param string $headerHtml Title plus status chip.
	 * @param string $bodyHtml
	 * @return string HTML
	 */
	private function wrapCard( string $avatarHtml, string $headerHtml, string $bodyHtml ): string {
		return Html::rawElement(
			'section',
			[ 'class' => [ 'cdx-card', 'qqconnect-card' ] ],
			Html::rawElement( 'div', [ 'class' => 'qqconnect-card__avatar' ], $avatarHtml )
				. Html::rawElement(
					'div',
					[ 'class' => [ 'cdx-card__text', 'qqconnect-card__body' ] ],
					Html::rawElement(
						'div',
						[ 'class' => 'qqconnect-card__header' ],
						$headerHtml
					)
						. $bodyHtml
				)
		);
	}

	/**
	 * QQ avatar, or a neutral placeholder when QQ did not provide one.
	 *
	 * @param string $avatar
	 * @return string HTML
	 */
	private function getAvatarHtml( string $avatar ): string {
		if ( $avatar === '' ) {
			return Html::element( 'span', [
				'class' => 'qqconnect-card__avatar-fallback',
				'aria-hidden' => 'true',
			] );
		}

		return Html::element( 'img', [
			'class' => 'qqconnect-card__avatar-img',
			'src' => $avatar,
			'alt' => $this->msg( 'qqconnect-manage-avatar' )->text(),
			'width' => 96,
			'height' => 96,
			'loading' => 'lazy',
		] );
	}

	/**
	 * One row of the details list.
	 *
	 * @param string $labelKey
	 * @param string $valueHtml Already-escaped HTML.
	 * @return string HTML
	 */
	private function getDetailRowHtml( string $labelKey, string $valueHtml ): string {
		return Html::rawElement(
			'div',
			[ 'class' => 'qqconnect-details__row' ],
			Html::element(
				'dt',
				[ 'class' => 'qqconnect-details__label' ],
				$this->msg( $labelKey )->text()
			)
				. Html::rawElement(
					'dd',
					[ 'class' => 'qqconnect-details__value' ],
					$valueHtml
				)
		);
	}

	/**
	 * Codex status chip.
	 *
	 * @param string $variant One of 'success', 'warning', 'error', 'progressive'.
	 * @param string $msgKey
	 * @return string HTML
	 */
	private function getStatusChipHtml( string $variant, string $msgKey ): string {
		return Html::rawElement(
			'span',
			[ 'class' => [ 'cdx-info-chip', "cdx-info-chip--$variant" ] ],
			Html::element(
				'span',
				[ 'class' => 'cdx-info-chip__text' ],
				$this->msg( $msgKey )->text()
			)
		);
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
			[ 'class' => [ 'cdx-message', "cdx-message--$variant", 'qqconnect-message' ] ],
			Html::element( 'span', [ 'class' => 'cdx-message__icon' ] )
				. Html::element( 'div', [ 'class' => 'cdx-message__content' ], $text )
		);
	}

	/**
	 * Codex classes for a link rendered as a button.
	 *
	 * @param string $action One of 'progressive', 'destructive'.
	 * @return string[]
	 */
	private function getButtonClasses( string $action ): array {
		return [
			'cdx-button',
			"cdx-button--action-$action",
			'cdx-button--weight-primary',
			// Required on <a> elements: :enabled only matches
			// <button>/<input>, so fake buttons need these two classes.
			'cdx-button--fake-button',
			'cdx-button--fake-button--enabled',
			'qqconnect-btn',
		];
	}

	/**
	 * Explanatory section shown below the status card.
	 *
	 * @return string HTML
	 */
	private function getAboutHtml(): string {
		$items = '';
		foreach ( [
			'qqconnect-manage-about-login',
			'qqconnect-manage-about-unique',
			'qqconnect-manage-about-rebind',
			'qqconnect-manage-about-unbind',
			'qqconnect-manage-about-2fa',
		] as $msgKey ) {
			$items .= Html::element( 'li', [], $this->msg( $msgKey )->text() );
		}

		return Html::rawElement(
			'section',
			[ 'class' => 'qqconnect-about' ],
			Html::element(
				'h2',
				[ 'class' => 'qqconnect-about__title' ],
				$this->msg( 'qqconnect-manage-about-title' )->text()
			)
				. Html::rawElement( 'ul', [ 'class' => 'qqconnect-about__list' ], $items )
		);
	}

	/**
	 * Links to the administration page and the log, for users who are allowed
	 * to see them.
	 *
	 * @return string HTML
	 */
	private function getRelatedLinksHtml(): string {
		if ( !$this->getAuthority()->isAllowed( 'qqconnect-manage' ) ) {
			return '';
		}

		$links = [
			Html::element(
				'a',
				[ 'href' => SpecialPage::getTitleFor( 'QQConnectAdmin' )->getLocalURL() ],
				$this->msg( 'qqconnect-manage-admin-link' )->text()
			),
			Html::element(
				'a',
				[ 'href' => SpecialPage::getTitleFor( 'Log', 'qqconnect' )->getLocalURL() ],
				$this->msg( 'qqconnect-manage-log-link' )->text()
			),
		];

		$items = '';
		foreach ( $links as $link ) {
			$items .= Html::rawElement( 'li', [], $link );
		}

		return Html::rawElement(
			'nav',
			[ 'class' => 'qqconnect-related' ],
			Html::rawElement( 'ul', [ 'class' => 'qqconnect-related__list' ], $items )
		);
	}

	/**
	 * Start the bind flow (user is logged in, not yet bound).
	 *
	 * We reuse the QQConnectLogin OAuth round-trip, but set a session flag so
	 * that on callback the special page knows to bind to the *current* user
	 * rather than routing through the choose page.
	 */
	private function startBindFlow() {
		if ( $this->config->isTestMode() || !$this->config->isConfigured() ) {
			$this->getOutput()->redirect(
				SpecialPage::getTitleFor( 'QQConnectLogin' )->getFullURL( [ 'action' => 'test' ] )
			);
			return;
		}
		$state = $this->client->generateState();
		$redirectUri = $this->getConfiguredRedirectUri();
		$authManager = MediaWikiServices::getInstance()->getAuthManager();
		$authManager->setAuthenticationSessionData( P::SESSION_KEY_STATE, $state );
		$authManager->setAuthenticationSessionData( P::SESSION_KEY_REDIRECT, $redirectUri );
		// Flag: this OAuth round-trip is for binding the current user.
		$authManager->setAuthenticationSessionData( 'QQConnect:bindMode', 'bind' );
		$authorizeUrl = $this->client->getAuthorizeUrl( $redirectUri, $state );
		$this->getOutput()->redirect( $authorizeUrl );
	}

	/**
	 * Start the rebind flow (user is logged in and already bound). The OAuth
	 * round-trip replaces the old binding.
	 */
	private function startRebindFlow() {
		if ( $this->config->isTestMode() || !$this->config->isConfigured() ) {
			$this->getOutput()->redirect(
				SpecialPage::getTitleFor( 'QQConnectLogin' )->getFullURL( [ 'action' => 'test' ] )
			);
			return;
		}
		$state = $this->client->generateState();
		$redirectUri = $this->getConfiguredRedirectUri();
		$authManager = MediaWikiServices::getInstance()->getAuthManager();
		$authManager->setAuthenticationSessionData( P::SESSION_KEY_STATE, $state );
		$authManager->setAuthenticationSessionData( P::SESSION_KEY_REDIRECT, $redirectUri );
		$authManager->setAuthenticationSessionData( 'QQConnect:bindMode', 'rebind' );
		$authorizeUrl = $this->client->getAuthorizeUrl( $redirectUri, $state );
		$this->getOutput()->redirect( $authorizeUrl );
	}

	/**
	 * Handle the unbind action (with confirmation).
	 *
	 * @param array $binding
	 */
	private function handleUnbind( ?array $binding ) {
		if ( !$binding ) {
			$this->getOutput()->addWikiMsg( 'qqconnect-manage-not-bound' );
			return;
		}

		// Show a confirmation form.
		$formDescriptor = [
			'confirm_info' => [
				'type' => 'info',
				'default' => $this->msg( 'qqconnect-manage-confirm-unbind' )->text(),
			],
			'__qqconnect_flow' => [
				'type' => 'hidden',
				'name' => '__qqconnect_flow',
				'default' => 'unbind',
			],
		];
		$form = HTMLForm::factory( 'codex', $formDescriptor, $this->getContext() );
		$form->setSubmitTextMsg( 'qqconnect-manage-unbind' );
		$form->setSubmitDestructive();
		$form->setSubmitCallback( [ $this, 'onUnbindConfirm' ] );
		$form->show();
	}

	/**
	 * @param array $data
	 * @return StatusValue
	 */
	public function onUnbindConfirm( array $data ) {
		$userId = $this->getUser()->getId();
		$ok = $this->store->unbind( $userId );
		if ( $ok ) {
			$logEntry = new \ManualLogEntry( 'qqconnect', 'unbind' );
			$logEntry->setPerformer( $this->getUser() );
			$logEntry->setTarget( $this->getUser()->getUserPage() );
			$logEntry->insert();

			// Stash success flag so execute() shows the message.
			MediaWikiServices::getInstance()->getAuthManager()
				->setAuthenticationSessionData( 'QQConnect:unbindSuccess', true );
		}
		// MW 1.43 HTMLForm::show() does not redirect on newGood().
		$this->getOutput()->redirect( $this->getPageTitle()->getFullURL() );
		return StatusValue::newGood();
	}

	/**
	 * @return string
	 */
	private function getConfiguredRedirectUri(): string {
		$configured = $this->config->getRedirectUri();
		if ( $configured ) {
			return $configured;
		}
		return SpecialPage::getTitleFor( 'QQConnectLogin' )->getFullURL();
	}

	/**
	 * Make the unbind/rebind actions security-sensitive so they require a
	 * recent re-authentication.
	 *
	 * @return string|false
	 */
	protected function getLoginSecurityLevel() {
		return 'qqconnect-manage-self';
	}
}
