<?php

namespace MediaWiki\Extension\Checklists\Tests;

use DateTime;
use MediaWiki\Extension\Checklists\ChecklistItem;
use MediaWiki\Page\PageIdentity;
use PHPUnit\Framework\TestCase;

/**
 * @covers \MediaWiki\Extension\Checklists\ChecklistItem
 */
class ChecklistItemTest extends TestCase {

	public function testCheckingSetsCompletionDate() {
		$item = $this->createItem( '' );
		$this->assertNull( $item->getCompleted() );

		$before = new DateTime( 'now' );
		$item->setValue( '1' );
		$this->assertTrue( $item->isChecked() );
		$this->assertInstanceOf( DateTime::class, $item->getCompleted() );
		$this->assertGreaterThanOrEqual( $before->getTimestamp(), $item->getCompleted()->getTimestamp() );
	}

	public function testUncheckingClearsCompletionDate() {
		$item = $this->createItem( '1', new DateTime( '2026-01-01 10:00:00' ) );
		$item->setValue( '' );
		$this->assertFalse( $item->isChecked() );
		$this->assertNull( $item->getCompleted() );
	}

	public function testSameStatusKeepsCompletionDate() {
		$completed = new DateTime( '2026-01-01 10:00:00' );
		$item = $this->createItem( '1', $completed );
		$item->setValue( 'checked' );
		$this->assertSame( $completed, $item->getCompleted() );
	}

	public function testItemsCheckedBeforeRecordingHaveNoDate() {
		$item = $this->createItem( '1' );
		$item->setValue( '1' );
		$this->assertNull( $item->getCompleted() );
		$this->assertNull( $item->jsonSerialize()['completed'] );
	}

	/**
	 * @param string $value
	 * @param DateTime|null $completed
	 * @return ChecklistItem
	 */
	private function createItem( string $value, ?DateTime $completed = null ): ChecklistItem {
		return new ChecklistItem(
			'id', 'Text', $value, $this->createMock( PageIdentity::class ),
			new DateTime(), new DateTime(), null, $completed
		);
	}
}
