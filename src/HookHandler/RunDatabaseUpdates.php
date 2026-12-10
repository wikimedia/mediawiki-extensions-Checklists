<?php

namespace MediaWiki\Extension\Checklists\HookHandler;

use MediaWiki\Installer\Hook\LoadExtensionSchemaUpdatesHook;
use PopulateChecklistItemsActor;

class RunDatabaseUpdates implements LoadExtensionSchemaUpdatesHook {

	/**
	 * @inheritDoc
	 */
	public function onLoadExtensionSchemaUpdates( $updater ) {
		$dbType = $updater->getDB()->getType();
		$dir = dirname( __DIR__, 2 );

		$updater->addExtensionTable(
			'checklist_items',
			"$dir/db/$dbType/checklist_items.sql"
		);
		$updater->addExtensionField(
			'checklist_items',
			'ci_completed',
			"$dir/db/$dbType/checklist_items_completed_patch.sql"
		);
		$updater->addExtensionField(
			'checklist_items',
			'ci_author_actor',
			"$dir/db/$dbType/checklist_items_actor_patch.sql"
		);
		$updater->addPostDatabaseUpdateMaintenance( PopulateChecklistItemsActor::class );
	}
}
