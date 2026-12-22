<?php
/**
 * Pager listing every QQ binding for Special:QQConnectAdmin.
 *
 * Built on core's CodexTablePager so the table gets Codex styling, sortable
 * column headers, the items-per-page selector and the first/prev/next/last
 * navigation for free. Rows are paged on (qqc_bound_timestamp, qqc_user),
 * which is unique per row, so index-based paging never repeats or skips
 * bindings.
 */

namespace MediaWiki\Extension\QQConnect\Pager;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\QQConnect\QQStore;
use MediaWiki\Extension\QQConnect\Util\NicknameNormalizer;
use MediaWiki\Html\Html;
use MediaWiki\Pager\CodexTablePager;
use MediaWiki\Pager\IndexPager;
use MediaWiki\Title\Title;
use MediaWiki\User\UserFactory;
use Wikimedia\Timestamp\TimestampFormat as TS;

class QQConnectBindingsPager extends CodexTablePager {

	/** @var QQStore */
	private $store;

	/** @var UserFactory */
	private $userFactory;

	/** @var Title */
	private $title;

	/** @var string Raw search string from the request. */
	private $search;

	/**
	 * @param IContextSource $context
	 * @param QQStore $store
	 * @param UserFactory $userFactory
	 * @param Title $title Title of Special:QQConnectAdmin (used for links).
	 * @param string $search Free-text search; empty for no filter.
	 */
	public function __construct(
		IContextSource $context,
		QQStore $store,
		UserFactory $userFactory,
		Title $title,
		string $search = ''
	) {
		parent::__construct(
			$context->msg( 'qqconnect-admin-table-caption' )->text(),
			$context,
			null
		);
		$this->store = $store;
		$this->userFactory = $userFactory;
		$this->title = $title;
		$this->search = $search;
	}

	/** @inheritDoc */
	public function getTitle(): Title {
		return $this->title;
	}

	/**
	 * Always show the navigation bar, even for a single page of results, so the
	 * layout does not jump around as the result set grows and the
	 * items-per-page selector stays reachable.
	 *
	 * @return bool
	 */
	protected function isNavigationBarShown() {
		return true;
	}

	/**
	 * Show a visible caption above the table so the page still reads well when
	 * the table is wide.
	 *
	 * @return bool
	 */
	protected function shouldShowVisibleCaption(): bool {
		return true;
	}

	/** @inheritDoc */
	protected function getFieldNames() {
		return [
			'qqc_user' => $this->msg( 'qqconnect-admin-list-user' )->text(),
			'qqc_unionid' => $this->msg( 'qqconnect-admin-list-openid' )->text(),
			'qqc_nickname' => $this->msg( 'qqconnect-admin-list-nickname' )->text(),
			'qqc_bound_timestamp' => $this->msg( 'qqconnect-admin-list-bound' )->text(),
			'qqc_actions' => $this->msg( 'qqconnect-admin-list-actions' )->text(),
		];
	}

	/**
	 * Only the bound timestamp is offered as a sortable column: it is the only
	 * column with an index-backed, meaningful order for paging.
	 *
	 * @param string $field
	 * @return bool
	 */
	protected function isFieldSortable( $field ) {
		return $field === 'qqc_bound_timestamp';
	}

	/** @inheritDoc */
	public function getDefaultSort() {
		return 'qqc_bound_timestamp';
	}

	/** @inheritDoc */
	protected function getDefaultDirections() {
		return IndexPager::DIR_DESCENDING;
	}

	/**
	 * Page on the binding timestamp with the user id as a tiebreaker, so the
	 * offset is unique.
	 *
	 * @return array
	 */
	public function getIndexField() {
		return [ [ 'qqc_bound_timestamp', 'qqc_user' ] ];
	}

	/** @inheritDoc */
	public function getQueryInfo() {
		return [
			'tables' => [ QQStore::TABLE, 'user' ],
			'fields' => [
				'qqc_user',
				'qqc_unionid',
				'qqc_appid',
				'qqc_nickname',
				'qqc_avatar',
				'qqc_bound_timestamp',
				'user_name',
			],
			'conds' => $this->store->buildSearchConds(
				$this->getDatabase(),
				QQStore::splitSearchTerms( $this->search )
			),
			'join_conds' => [ 'user' => [ 'INNER JOIN', [ 'user_id = qqc_user' ] ] ],
		];
	}

	/**
	 * Keep the search term in every self-link (sort headers, pager buttons).
	 *
	 * @return array
	 */
	public function getDefaultQuery() {
		$query = parent::getDefaultQuery();
		$query['search'] = $this->search;
		return $query;
	}

	/** @inheritDoc */
	public function formatValue( $name, $value ) {
		$row = $this->getCurrentRow();

		switch ( $name ) {
			case 'qqc_user':
				return $this->formatUserCell( $row );
			case 'qqc_unionid':
				return Html::element(
					'code',
					[ 'class' => 'qqconnect-admin-unionid' ],
					(string)$value
				);
			case 'qqc_nickname':
				return $this->formatNicknameCell( $row );
			case 'qqc_bound_timestamp':
				return $this->formatTimestampCell( (string)$value );
			case 'qqc_actions':
				return $this->formatActionsCell( $row );
			default:
				return htmlspecialchars( (string)$value );
		}
	}

	/**
	 * Wiki account, linked to the user page, with the QQ avatar beside it.
	 *
	 * @param \stdClass $row
	 * @return string HTML
	 */
	private function formatUserCell( $row ): string {
		$userId = (int)$row->qqc_user;
		$user = $this->userFactory->newFromId( $userId );
		$registered = $user->isRegistered();
		$name = $registered ? $user->getName() : '#' . $userId;

		$avatar = (string)( $row->qqc_avatar ?? '' );
		$avatarHtml = $avatar !== ''
			? Html::element( 'img', [
				'class' => 'qqconnect-admin-avatar',
				'src' => $avatar,
				'alt' => '',
				'width' => 32,
				'height' => 32,
				'loading' => 'lazy',
			] )
			: Html::element( 'span', [
				'class' => 'qqconnect-admin-avatar-fallback',
				'aria-hidden' => 'true',
			] );

		$link = $registered
			? $this->getLinkRenderer()->makeKnownLink( $user->getUserPage(), $name )
			: Html::element( 'span', [], $name );

		return Html::rawElement(
			'span',
			[ 'class' => 'qqconnect-admin-user' ],
			$avatarHtml . $link
		);
	}

	/**
	 * QQ nickname, normalized so entity-encoded and malformed values still
	 * render. Falls back to a muted placeholder when QQ gave us nothing.
	 *
	 * @param \stdClass $row
	 * @return string HTML
	 */
	private function formatNicknameCell( $row ): string {
		$raw = $row->qqc_nickname;
		$nickname = NicknameNormalizer::forDisplay( $raw === null ? null : (string)$raw );

		if ( $nickname === '' ) {
			return Html::element(
				'span',
				[ 'class' => 'qqconnect-muted' ],
				$this->msg( 'qqconnect-manage-nickname-unknown' )->text()
			);
		}

		return Html::element( 'span', [ 'class' => 'qqconnect-admin-nickname' ], $nickname );
	}

	/**
	 * @param string $timestamp MediaWiki BINARY(14) timestamp.
	 * @return string HTML
	 */
	private function formatTimestampCell( string $timestamp ): string {
		if ( $timestamp === '' ) {
			return '';
		}
		return Html::element(
			'time',
			[ 'datetime' => wfTimestamp( TS::ISO_8601, $timestamp ) ],
			$this->getLanguage()->userTimeAndDate( $timestamp, $this->getUser() )
		);
	}

	/**
	 * Force-unbind link for this row.
	 *
	 * @param \stdClass $row
	 * @return string HTML
	 */
	private function formatActionsCell( $row ): string {
		$url = $this->title->getLocalURL( [
			'action' => 'unbind',
			'user' => (int)$row->qqc_user,
		] );

		return Html::element(
			'a',
			[
				'class' => [
					'cdx-button',
					'cdx-button--action-destructive',
					'cdx-button--weight-normal',
					'cdx-button--size-small',
					'cdx-button--fake-button',
					'cdx-button--fake-button--enabled',
					'qqconnect-admin-unbind',
				],
				'href' => $url,
			],
			$this->msg( 'qqconnect-admin-unbind' )->text()
		);
	}

	/** @inheritDoc */
	protected function getCellAlignment( string $field ): string {
		return $field === 'qqc_actions' ? 'end' : 'start';
	}

	/** @inheritDoc */
	protected function getCellAttrs( $field, $value ): array {
		$attrs = parent::getCellAttrs( $field, $value );
		$attrs['class'][] = 'qqconnect-admin-cell';
		$attrs['class'][] = 'qqconnect-admin-cell--' . $field;
		return $attrs;
	}

	/**
	 * Empty-state row shown when the query matches nothing.
	 *
	 * @return string HTML
	 */
	protected function getEmptyBody(): string {
		$colspan = count( $this->getFieldNames() );
		$msgKey = $this->search !== ''
			? 'qqconnect-admin-no-results'
			: 'qqconnect-admin-nobody';

		return Html::rawElement(
			'tr',
			[ 'class' => 'cdx-table__table__empty-state' ],
			Html::element(
				'td',
				[ 'class' => 'cdx-table__table__empty-state-content', 'colspan' => $colspan ],
				$this->msg( $msgKey )->text()
			)
		);
	}
}
