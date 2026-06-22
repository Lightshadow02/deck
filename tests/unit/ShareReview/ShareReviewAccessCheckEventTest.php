<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Tests\Unit\ShareReview;

use OCA\Deck\ShareReview\ShareReviewAccessCheckEvent;
use PHPUnit\Framework\TestCase;

final class ShareReviewAccessCheckEventTest extends TestCase {

	public function testInitialState(): void {
		$event = new ShareReviewAccessCheckEvent();

		$this->assertFalse($event->isHandled());
		$this->assertFalse($event->isGranted());
		$this->assertNull($event->getReason());
	}

	public function testGrantAccess(): void {
		$event = new ShareReviewAccessCheckEvent();
		$event->grantAccess();

		$this->assertTrue($event->isHandled());
		$this->assertTrue($event->isGranted());
	}

	public function testDenyAccess(): void {
		$event = new ShareReviewAccessCheckEvent();
		$event->denyAccess('not in group');

		$this->assertTrue($event->isHandled());
		$this->assertFalse($event->isGranted());
		$this->assertSame('not in group', $event->getReason());
	}

	public function testGrantThenDenyIsGrantedFalse(): void {
		$event = new ShareReviewAccessCheckEvent();
		$event->grantAccess();
		$event->denyAccess('revoked');

		$this->assertFalse($event->isGranted());
		$this->assertSame('revoked', $event->getReason());
	}

	public function testDenyThenGrantIsGrantedFalse(): void {
		$event = new ShareReviewAccessCheckEvent();
		$event->denyAccess('not allowed');
		$event->grantAccess();

		$this->assertFalse($event->isGranted());
	}
}
