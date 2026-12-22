<?php
/**
 * Hook handler for the QQConnect extension.
 *
 * Registered in extension.json under HookHandlers.main and wired to hooks:
 *  - AuthChangeFormFields       : position the "Login with QQ" button on the
 *    login form and add a QQ entry to the account creation form.
 *  - BeforePageDisplay          : load the Codex / extension modules on the
 *    pages that render QQ Connect UI.
 *  - GetPreferences             : add a "QQ Connect" preferences tab entry.
 *  - LocalUserCreated           : complete binding for accounts created via
 *    the "create new account" path of the QQ login flow.
 *  - getUserPermissionsErrors   : enforce $wgQQConnectRequireBind.
 *  - MakeGlobalVariablesScript  : expose safe config values to mw.config.
 *    Exposed: wgQQConnectAppId, wgQQConnectTestMode, wgQQConnectRequireBind.
 *    NOT exposed: AppKey (secret), RedirectUri, Scopes.
 *
 * Also exposes ::onExtensionFunction (registered via ExtensionFunctions) for
 * one-time setup that needs the fully-initialized service container.
 */

namespace MediaWiki\Extension\QQConnect;

use MediaWiki\Auth\AuthManager;
use MediaWiki\Extension\QQConnect\Auth\QQLoginAuthenticationRequest;
use MediaWiki\Extension\QQConnect\Auth\QQPrimaryAuthenticationProvider as P;
use MediaWiki\Html\Html;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use Psr\Log\LoggerInterface;
use RequestContext;

class HookHandler {

	/** @var QQConnectConfig */
	private $config;

	/** @var QQStore */
	private $store;

	/** @var UserFactory */
	private $userFactory;

	/** @var LoggerInterface */
	private $logger;

	public function __construct(
		QQConnectConfig $config,
		QQStore $store,
		UserFactory $userFactory
	) {
		$this->config = $config;
		$this->store = $store;
		$this->userFactory = $userFactory;
		$this->logger = LoggerFactory::getInstance( 'qqconnect' );
	}

	/**
	 * ExtensionFunctions callback.
	 *
	 * Log restrictions are declared declaratively in extension.json
	 * ("LogRestrictions"), which MediaWiki merges into $wgLogRestrictions
	 * before any permission check runs. Mutating the global here would run too
	 * late for some entry points, so nothing is done in this callback.
	 */
	public static function onExtensionFunction() {
	}

	/**
	 * Position the QQ login button on the login form, and add an equivalent
	 * entry to the account creation form.
	 *
	 * On the login form the button itself is provided by
	 * QQLoginAuthenticationRequest; here we tune its position and appearance
	 * and add the class used for the QQ icon.
	 *
	 * On the account creation form we cannot reuse the AuthManager button: a
	 * submitted button would run the whole account creation pipeline (including
	 * PreAuthenticationProvider checks such as ConfirmEdit's captcha) before
	 * our provider ever sees it. Instead we render a Codex-styled link to
	 * Special:QQConnectLogin, which bootstraps the regular QQ login flow.
	 *
	 * @param array $requests
	 * @param array $fieldInfo
	 * @param array &$formDescriptor
	 * @param string $action
	 */
	public function onAuthChangeFormFields(
		$requests,
		$fieldInfo,
		&$formDescriptor,
		$action
	) {
		if ( $action === AuthManager::ACTION_LOGIN ) {
			// Position the QQ login button next to the standard "Log in"
			// button and match its progressive/primary look (the same flags
			// HTMLForm uses for the default submit button). The
			// qqconnect-login-button cssclass is only for the QQ icon: in
			// Codex forms cssclass lands on the field wrapper <div>, not on
			// the <button>, so the stylesheet targets it as an ancestor.
			// Never put cdx-button classes in cssclass — they would end up
			// on the wrapper <div> and break the layout.
			$key = QQLoginAuthenticationRequest::BUTTON_NAME;
			if ( isset( $formDescriptor[$key] ) ) {
				$formDescriptor[$key]['weight'] = 101;
				$formDescriptor[$key]['cssclass'] = 'qqconnect-login-button';
				$formDescriptor[$key]['flags'] = [ 'primary', 'progressive' ];
			}
			return;
		}

		// Only the first step of account creation, and only for anonymous
		// users: a logged-in user creating another account does not need a
		// "log in with QQ" entry.
		if ( $action !== AuthManager::ACTION_CREATE
			|| RequestContext::getMain()->getUser()->isRegistered()
		) {
			return;
		}

		$formDescriptor['qqconnect-signup-entry'] = [
			'type' => 'info',
			'raw' => true,
			'default' => $this->getSignupEntryHtml(),
			// Right below the "Create account" submit button (weight 100),
			// mirroring the position of the button on the login form.
			'weight' => 101,
		];
	}

	/**
	 * Build the "Log in with QQ" entry shown on Special:CreateAccount.
	 *
	 * @return string HTML
	 */
	private function getSignupEntryHtml(): string {
		$context = RequestContext::getMain();
		$request = $context->getRequest();

		// Keep the user on the page they originally wanted to reach.
		$returnToTitle = Title::newFromText( $request->getVal( 'returnto', '' ) );
		$returnToUrl = $returnToTitle
			? $returnToTitle->getFullURL()
			: Title::newMainPage()->getFullURL();

		$url = SpecialPage::getTitleFor( 'QQConnectLogin' )->getLocalURL( [
			'returnto' => $returnToUrl,
		] );

		// cdx-button--fake-button / --fake-button--enabled are required on
		// <a> elements because :enabled only matches <button>/<input>.
		$button = Html::element(
			'a',
			[
				'class' => [
					'cdx-button',
					'cdx-button--action-progressive',
					'cdx-button--weight-primary',
					'cdx-button--fake-button',
					'cdx-button--fake-button--enabled',
					'qqconnect-qq-button',
				],
				'href' => $url,
			],
			$this->msg( 'qqconnect-login-button' )->text()
		);

		return Html::rawElement(
			'div',
			[ 'class' => 'qqconnect-signup-entry' ],
			$button
				. Html::element(
					'p',
					[ 'class' => 'qqconnect-signup-entry__hint' ],
					$this->msg( 'qqconnect-signup-entry-hint' )->text()
				)
		);
	}

	/**
	 * Load the extension modules on the pages that render QQ Connect UI.
	 *
	 * The login and account creation forms are Codex forms in MediaWiki 1.47,
	 * so core already ships the Codex button styles there; only our own
	 * stylesheet (icon, layout) is needed. Special:Preferences still renders an
	 * OOUI form, so the Codex component styles are loaded explicitly for the
	 * "Manage QQ binding" button.
	 *
	 * @param \OutputPage $out
	 * @param \Skin $skin
	 */
	public function onBeforePageDisplay( $out, $skin ): void {
		$title = $out->getTitle();
		if ( !$title || !$title->isSpecialPage() ) {
			return;
		}

		[ $name, ] = MediaWikiServices::getInstance()->getSpecialPageFactory()
			->resolveAlias( $title->getDBkey() );
		if ( $name === null ) {
			return;
		}

		switch ( $name ) {
			case 'Userlogin':
			case 'CreateAccount':
				$out->addModuleStyles( 'ext.QQConnect.styles' );
				break;
			case 'Preferences':
			case 'QQConnectLogin':
				$out->addModuleStyles( [ 'ext.QQConnect.styles', 'ext.QQConnect.codex' ] );
				break;
			case 'QQConnect':
				$out->addModuleStyles( [ 'ext.QQConnect.styles', 'ext.QQConnect.codex' ] );
				$out->addModules( 'ext.QQConnect.scripts' );
				break;
			case 'QQConnectAdmin':
				$out->addModuleStyles( [ 'ext.QQConnect.styles', 'ext.QQConnect.codex' ] );
				$out->addModules( 'ext.QQConnect.admin.scripts' );
				break;
		}
	}

	/**
	 * Add QQ Connect binding status to the "User profile" preferences tab.
	 *
	 * Uses the sub-section key 'personal/qqconnect' so the binding status and
	 * management link appear as a compact group INSIDE the existing "User
	 * profile" tab rather than creating a separate top-level tab.
	 *
	 * The sub-section heading is the i18n message prefs-qqconnect.
	 *
	 * @param User $user
	 * @param array &$preferences
	 */
	public function onGetPreferences( $user, &$preferences ) {
		$binding = $this->store->findBindingByUser( $user->getId() );

		if ( $binding ) {
			$nickname = $binding['qqc_nickname'] ?? $binding['qqc_unionid'];
			// Use array format for label-message to pass $nickname as $1.
			$preferences['qqconnect-bound'] = [
				'type' => 'info',
				'label-message' => [ 'qqconnect-prefs-bound', $nickname ],
				'default' => '',
				'section' => 'personal/qqconnect',
			];
		} else {
			$preferences['qqconnect-bound'] = [
				'type' => 'info',
				'label-message' => 'qqconnect-prefs-not-bound',
				'default' => '',
				'section' => 'personal/qqconnect',
			];
		}

		// A link to the management page styled as a Codex progressive button.
		// cdx-button--fake-button and cdx-button--fake-button--enabled are
		// required on <a> elements because :enabled only matches
		// <button>/<input>, not links.
		$manageUrl = SpecialPage::getTitleFor( 'QQConnect' )->getLocalURL();
		$preferences['qqconnect-manage-link'] = [
			'type' => 'info',
			'raw' => true,
			'label-message' => 'qqconnect-prefs-section-desc',
			'default' => Html::element(
				'a',
				[
					'class' => [
						'cdx-button',
						'cdx-button--action-progressive',
						'cdx-button--weight-primary',
						'cdx-button--fake-button',
						'cdx-button--fake-button--enabled',
					],
					'href' => $manageUrl,
				],
				$this->msg( 'qqconnect-prefs-manage' )->text()
			),
			'section' => 'personal/qqconnect',
		];
	}

	/**
	 * Complete the binding for accounts created via the QQ "create new
	 * account" path. When a user finishes Special:CreateAccount after having
	 * chosen "create" on the QQ choose page, the pending QQ identity is in the
	 * session; we bind it to the freshly-created user.
	 *
	 * This runs for BOTH manual and auto-created accounts, but we only act
	 * when there is a pending QQ identity in the session.
	 *
	 * @param User $user
	 * @param bool $autocreated
	 */
	public function onLocalUserCreated( $user, $autocreated ) {
		$authManager = MediaWikiServices::getInstance()->getAuthManager();
		// QQConnect:pending is stored in an independent session secret
		// (not inside authData), so we read it directly from the session.
		$session = \RequestContext::getMain()->getRequest()->getSession();
		$pending = $session->getSecret( P::SESSION_KEY_PENDING );
		if ( !$pending ) {
			return;
		}
		// Only bind if not already bound (avoid double-binding if the hook
		// fires twice or the user somehow already has a binding).
		if ( $this->store->userIsBound( $user->getId() ) ) {
			$session->setSecret( P::SESSION_KEY_PENDING, null );
			return;
		}
		// Verify the QQ isn't bound to another user (shouldn't happen since we
		// just checked at callback time, but be safe).
		if ( $this->store->unionidIsBound( $pending['unionid'] ) ) {
			$this->logger->warning(
				'Cannot bind pending QQ {unionid} to new user {user}: unionid already bound',
				[ 'unionid' => $pending['unionid'], 'user' => $user->getName() ]
			);
			$session->setSecret( P::SESSION_KEY_PENDING, null );
			return;
		}
		$ok = $this->store->bind(
			$user->getId(),
			$pending['unionid'],
			$pending['appid'],
			$pending['nickname'] ?? '',
			$pending['avatar'] ?? ''
		);
		if ( $ok ) {
			$this->logger->info(
				'Bound pending QQ {unionid} to newly created user {user}',
				[ 'unionid' => $pending['unionid'], 'user' => $user->getName() ]
			);
			$logEntry = new \ManualLogEntry( 'qqconnect', 'bind' );
			$logEntry->setPerformer( $user );
			$logEntry->setTarget( $user->getUserPage() );
			$logEntry->setParameters( [
				'4::nickname' => $pending['nickname'] ?? '',
			] );
			$logEntry->insert();
		}
		$session->setSecret( P::SESSION_KEY_PENDING, null );
	}

	/**
	 * Enforce $wgQQConnectRequireBind: block editing by users without a bound
	 * QQ account.
	 *
	 * @param Title $title
	 * @param User $user
	 * @param string $action
	 * @param array|string|false &$result
	 * @return bool|void
	 */
	public function onGetUserPermissionsErrors( $title, $user, $action, &$result ) {
		if ( !$this->config->isRequireBind() ) {
			return true;
		}
		// Only gate edit actions.
		$editActions = [ 'edit', 'create', 'move', 'delete', 'upload', 'createpage', 'createtalk' ];
		if ( !in_array( $action, $editActions, true ) ) {
			return true;
		}
		// Exempt users with the manage right (admins) and anons (anons can't
		// edit most wikis anyway, and we don't want to block them from
		// anything they could normally do).
		if ( !$user->isRegistered() ) {
			return true;
		}
		if ( MediaWikiServices::getInstance()->getPermissionManager()
			->userHasRight( $user, 'qqconnect-manage' ) ) {
			return true;
		}
		// Allow if the user has a bound QQ.
		if ( $this->store->userIsBound( $user->getId() ) ) {
			return true;
		}
		// Block: set the error message and abort.
		$result = [ 'qqconnect-error-require-bind' ];
		return false;
	}

	/**
	 * Expose safe extension config values to the client-side mw.config so
	 * that front-end JavaScript can read them via mw.config.get().
	 *
	 * Exposed:
	 *  - wgQQConnectAppId      (APPID, needed by QQ JS SDK)
	 *  - wgQQConnectTestMode   (so the front-end can adapt UI accordingly)
	 *  - wgQQConnectRequireBind (so the front-end can show early warnings)
	 *
	 * Deliberately NOT exposed:
	 *  - wgQQConnectAppKey     (SECRET — must stay server-side only)
	 *  - wgQQConnectRedirectUri (server-side flow only)
	 *  - wgQQConnectScopes     (server-side OAuth param only)
	 *
	 * @param array &$vars
	 * @param \OutputPage $out
	 */
	public function onMakeGlobalVariablesScript( &$vars, $out ): void {
		$vars['wgQQConnectAppId'] = $this->config->getAppId();
		$vars['wgQQConnectTestMode'] = $this->config->isTestMode();
		$vars['wgQQConnectRequireBind'] = $this->config->isRequireBind();
	}

	/**
	 * Helper: produce a localized "bound to $1" string for preferences.
	 *
	 * @param string $nickname
	 * @return string
	 */
	private function formatBound( string $nickname ): string {
		return htmlspecialchars( $nickname );
	}

	/**
	 * Shorthand for $this->getContext()->msg() — but hook handlers don't have a
	 * context, so use a request-context-independent Message.
	 *
	 * @param string $key
	 * @return \Message
	 */
	private function msg( string $key ) {
		return wfMessage( $key );
	}
}
