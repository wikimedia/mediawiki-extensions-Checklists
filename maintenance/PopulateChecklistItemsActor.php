<?php

use MediaWiki\Maintenance\LoggedUpdateMaintenance;

$IP = getenv( 'MW_INSTALL_PATH' );
if ( $IP === false ) {
	$IP = __DIR__ . '/../../..';
}
require_once "$IP/maintenance/Maintenance.php";

class PopulateChecklistItemsActor extends LoggedUpdateMaintenance {

	/** @var string[] User ID column => actor column */
	private const COLUMNS = [
		'ci_author' => 'ci_author_actor',
	];

	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Populates checklist_items.ci_author_actor from checklist_items.ci_author' );
		$this->setBatchSize( 100 );
		$this->requireExtension( 'Checklists' );
	}

	/**
	 * @return string
	 */
	protected function getUpdateKey() {
		return 'Checklists-' . __CLASS__;
	}

	/**
	 * @return bool
	 */
	protected function doDBUpdates() {
		$dbw = $this->getPrimaryDB();
		foreach ( self::COLUMNS as $actorField ) {
			if ( !$dbw->fieldExists( 'checklist_items', $actorField, __METHOD__ ) ) {
				$this->output( "Field checklist_items.$actorField does not exist, run update.php first\n" );
				return false;
			}
		}
		$userIdentityLookup = $this->getServiceContainer()->getUserIdentityLookup();
		$actorNormalization = $this->getServiceContainer()->getActorNormalization();

		foreach ( self::COLUMNS as $userField => $actorField ) {
			$updated = 0;
			$unknown = 0;
			$lastUserId = 0;
			while ( true ) {
				$userIds = $dbw->newSelectQueryBuilder()
					->select( $userField )
					->distinct()
					->from( 'checklist_items' )
					->where( [
						$actorField => 0,
						$dbw->expr( $userField, '>', $lastUserId ),
					] )
					->orderBy( $userField )
					->limit( $this->getBatchSize() )
					->caller( __METHOD__ )
					->fetchFieldValues();
				if ( !$userIds ) {
					break;
				}
				foreach ( $userIds as $userId ) {
					$lastUserId = (int)$userId;
					$user = $userIdentityLookup->getUserIdentityByUserId( $lastUserId );
					if ( !$user ) {
						$this->output( "User with ID $lastUserId does not exist, skipping\n" );
						$unknown++;
						continue;
					}
					$actorId = $actorNormalization->acquireActorId( $user, $dbw );
					$dbw->newUpdateQueryBuilder()
						->update( 'checklist_items' )
						->set( [ $actorField => $actorId ] )
						->where( [ $userField => $lastUserId, $actorField => 0 ] )
						->caller( __METHOD__ )
						->execute();
					$updated += $dbw->affectedRows();
				}
				$this->waitForReplication();
			}
			$this->output( "Populated $actorField for $updated rows, $unknown unknown user IDs skipped\n" );
		}

		return true;
	}
}

$maintClass = PopulateChecklistItemsActor::class;
require_once RUN_MAINTENANCE_IF_MAIN;
