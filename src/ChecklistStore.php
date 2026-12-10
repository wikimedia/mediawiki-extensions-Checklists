<?php

namespace MediaWiki\Extension\Checklists;

use DateTime;
use MediaWiki\Page\PageIdentity;
use MediaWiki\Title\TitleFactory;
use MediaWiki\User\ActorNormalization;
use MediaWiki\User\User;
use MediaWiki\User\UserFactory;
use stdClass;
use Wikimedia\Rdbms\ILoadBalancer;

class ChecklistStore {
	/** @var ILoadBalancer */
	private $lb;

	/** @var UserFactory */
	private $userFactory;

	/** @var TitleFactory */
	private $titleFactory;

	/** @var ActorNormalization */
	private $actorNormalization;

	/** @var array */
	private $conds = [];

	/**
	 * @param ILoadBalancer $loadBalancer
	 * @param UserFactory $userFactory
	 * @param TitleFactory $titleFactory
	 * @param ActorNormalization $actorNormalization
	 */
	public function __construct(
		ILoadBalancer $loadBalancer, UserFactory $userFactory, TitleFactory $titleFactory,
		ActorNormalization $actorNormalization
	) {
		$this->lb = $loadBalancer;
		$this->userFactory = $userFactory;
		$this->titleFactory = $titleFactory;
		$this->actorNormalization = $actorNormalization;
	}

	/**
	 * @param string $id
	 *
	 * @return $this
	 */
	public function id( string $id ): ChecklistStore {
		$this->conds['ci_id'] = $id;
		return $this;
	}

	/**
	 * @param User $user
	 *
	 * @return $this
	 */
	public function forUser( User $user ): ChecklistStore {
		if ( $user->isRegistered() ) {
			$db = $this->lb->getConnection( DB_REPLICA );
			// Users without an actor cannot have items; -1 never matches
			$this->conds['ci_author_actor'] = $this->actorNormalization->findActorId( $user, $db ) ?? -1;
		}
		return $this;
	}

	/**
	 * @param PageIdentity $page
	 *
	 * @return $this
	 */
	public function forPageIdentity( PageIdentity $page ): ChecklistStore {
		if ( $page->exists() ) {
			$this->conds['ci_page'] = $page->getId();
		}
		return $this;
	}

	/**
	 * @param array|null $conds
	 *
	 * @return ChecklistItem[]
	 */
	public function query( $conds = [] ): array {
		$db = $this->lb->getConnection( DB_PRIMARY );
		$res = $db->select(
			[ 'ci' => 'checklist_items', 'p' => 'page', 'a' => 'actor' ],
			[ 'ci.*', 'p.page_title', 'p.page_id', 'p.page_namespace', 'a.actor_user', 'a.actor_name' ],
			array_merge( $this->conds, $conds ),
			__METHOD__,
			[],
			[
				'p' => [ 'INNER JOIN', 'page_id = ci_page' ],
				'a' => [ 'LEFT JOIN', 'a.actor_id = ci.ci_author_actor' ]
			]
		);
		$this->conds = [];

		$items = [];
		foreach ( $res as $row ) {
			$items[] = $this->newFromRow( $row );
		}
		return $items;
	}

	/**
	 * @param ChecklistItem $item
	 *
	 * @return bool
	 */
	public function persist( ChecklistItem $item ): bool {
		$db = $this->lb->getConnection( DB_PRIMARY );
		if ( !$item->getId() ) {
			return false;
		}
		if ( $this->exists( $item->getId() ) ) {
			return $db->update(
				'checklist_items',
				$this->dbSerialize( $item, $db ),
				[ 'ci_id' => $item->getId() ],
				__METHOD__
			);
		} else {
			$re = $db->insert(
				'checklist_items',
				array_merge( [ 'ci_id' => $item->getId() ], $this->dbSerialize( $item, $db ) ),
				__METHOD__
			);
			return $re;
		}
	}

	/**
	 * @param ChecklistItem $item
	 * @param \Wikimedia\Rdbms\IDatabase $db
	 *
	 * @return array
	 */
	private function dbSerialize( ChecklistItem $item, \Wikimedia\Rdbms\IDatabase $db ): array {
		return [
			'ci_text' => $item->getText(),
			'ci_value' => $item->getValue(),
			'ci_page' => $item->getPage()->getId(),
			'ci_author' => $item->getAuthor()->getId(),
			'ci_author_actor' => $item->getAuthor()->isRegistered() ?
				$this->actorNormalization->acquireActorId( $item->getAuthor(), $db ) :
				0,
			'ci_created' => $db->timestamp( $item->getCreated()->format( 'YmdHis' ) ),
			'ci_touched' => $db->timestamp( $item->getModified()->format( 'YmdHis' ) ),
			'ci_completed' => $item->getCompleted() ?
				$db->timestamp( $item->getCompleted()->format( 'YmdHis' ) ) :
				null,
			'ci_hash' => $item->getHash(),
		];
	}

	/**
	 * @param string $id
	 *
	 * @return bool
	 */
	private function exists( string $id ): bool {
		$db = $this->lb->getConnection( DB_REPLICA );
		return (bool)$db->selectField( 'checklist_items', 'ci_id', [ 'ci_id' => $id ], __METHOD__ );
	}

	/**
	 * @param stdClass $row
	 *
	 * @return ChecklistItem
	 */
	private function newFromRow( stdClass $row ): ChecklistItem {
		return new ChecklistItem(
			$row->ci_id,
			$row->ci_text,
			$row->ci_value,
			$this->titleFactory->newFromRow( $row ),
			DateTime::createFromFormat( 'YmdHis', wfTimestamp( TS_MW, $row->ci_created ) ),
			DateTime::createFromFormat( 'YmdHis', wfTimestamp( TS_MW, $row->ci_touched ) ),
			$this->getAuthorFromRow( $row ),
			!empty( $row->ci_completed ) ?
				DateTime::createFromFormat( 'YmdHis', wfTimestamp( TS_MW, $row->ci_completed ) ) :
				null
		);
	}

	/**
	 * @param stdClass $row
	 *
	 * @return User
	 */
	private function getAuthorFromRow( stdClass $row ): User {
		if ( $row->actor_name !== null ) {
			return $this->userFactory->newFromAnyId( $row->actor_user, $row->actor_name, $row->ci_author_actor );
		}
		// Actor not populated yet: keep the legacy author, so that persisting the item does not lose it
		return $this->userFactory->newFromId( (int)$row->ci_author );
	}

	/**
	 * @param ChecklistItem $item
	 *
	 * @return bool
	 */
	public function delete( ChecklistItem $item ): bool {
		$db = $this->lb->getConnection( DB_PRIMARY );
		return $db->delete(
			'checklist_items',
			[ 'ci_id' => $item->getId() ],
			__METHOD__
		);
	}
}
