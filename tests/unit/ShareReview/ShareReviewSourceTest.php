<?php

declare(strict_types=1);

/**
 * SPDX-FileCopyrightText: 2026 Nextcloud GmbH and Nextcloud contributors
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */

namespace OCA\Deck\Tests\Unit\ShareReview;

use OCA\Deck\Service\BoardService;
use OCA\Deck\ShareReview\ShareReviewAccessCheckEvent;
use OCA\Deck\ShareReview\ShareReviewSource;
use OCP\AppFramework\Db\DoesNotExistException;
use OCP\Constants;
use OCP\DB\Exception;
use OCP\DB\IResult;
use OCP\DB\QueryBuilder\IExpressionBuilder;
use OCP\DB\QueryBuilder\IQueryBuilder;
use OCP\EventDispatcher\IEventDispatcher;
use OCP\IDBConnection;
use OCP\Share\IShare;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ShareReviewSourceTest extends TestCase {
	private MockObject $db;
	private MockObject $logger;
	private MockObject $boardService;
	private MockObject $eventDispatcher;
	private ShareReviewSource $source;

	protected function setUp(): void {
		parent::setUp();
		$this->db = $this->createMock(IDBConnection::class);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->boardService = $this->createMock(BoardService::class);
		$this->eventDispatcher = $this->createMock(IEventDispatcher::class);
		$this->source = new ShareReviewSource(
			$this->db,
			$this->logger,
			$this->boardService,
			$this->eventDispatcher,
		);
	}

	private function makeResult(array $rows): MockObject {
		$result = $this->createMock(IResult::class);
		$result->method('fetchAll')->willReturn($rows);
		$result->method('closeCursor')->willReturn(true);
		return $result;
	}

	private function makeQb(array $fetchRows = [], int $statementRows = 0): MockObject {
		$expr = $this->createMock(IExpressionBuilder::class);
		$expr->method('eq')->willReturn('1=1');

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('addSelect')->willReturnSelf();
		$qb->method('selectAlias')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('leftJoin')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('orderBy')->willReturnSelf();
		$qb->method('delete')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturn('?');
		$qb->method('expr')->willReturn($expr);
		$qb->method('executeQuery')->willReturn($this->makeResult($fetchRows));
		$qb->method('executeStatement')->willReturn($statementRows);

		return $qb;
	}

	private function makeThrowingQb(): MockObject {
		$expr = $this->createMock(IExpressionBuilder::class);

		$qb = $this->createMock(IQueryBuilder::class);
		$qb->method('select')->willReturnSelf();
		$qb->method('addSelect')->willReturnSelf();
		$qb->method('selectAlias')->willReturnSelf();
		$qb->method('from')->willReturnSelf();
		$qb->method('leftJoin')->willReturnSelf();
		$qb->method('where')->willReturnSelf();
		$qb->method('orderBy')->willReturnSelf();
		$qb->method('delete')->willReturnSelf();
		$qb->method('createNamedParameter')->willReturn('?');
		$qb->method('expr')->willReturn($expr);
		$qb->method('executeQuery')->willThrowException($this->createMock(Exception::class));
		$qb->method('executeStatement')->willThrowException($this->createMock(Exception::class));
		return $qb;
	}

	/** @param array<string, mixed> $overrides */
	private function makeShareRow(array $overrides = []): array {
		return array_merge([
			'id' => 1,
			'board_id' => 10,
			'type' => 0,
			'participant' => 'bob',
			'board_title' => 'My Board',
			'board_owner' => 'alice',
			'permission_edit' => 0,
			'permission_share' => 0,
			'permission_manage' => 0,
			'created_at' => 1700000000,
			'last_modified_at' => 0,
		], $overrides);
	}

	public function testGetName(): void {
		$this->assertSame('Deck', $this->source->getName());
	}

	public function testGetSharesEmpty(): void {
		$this->db->method('getQueryBuilder')->willReturn($this->makeQb());

		$this->assertSame([], $this->source->getShares());
	}

	public function testGetSharesUserShare(): void {
		$this->db->method('getQueryBuilder')->willReturn($this->makeQb([$this->makeShareRow()]));

		$shares = $this->source->getShares();

		$this->assertCount(1, $shares);
		$share = $shares[0];
		$this->assertSame(1, $share['id']);
		$this->assertSame('Deck', $share['app']);
		$this->assertSame('My Board (Board)', $share['object']);
		$this->assertSame('alice', $share['initiator']);
		$this->assertSame(IShare::TYPE_USER, $share['type']);
		$this->assertSame('bob', $share['recipient']);
		$this->assertSame(Constants::PERMISSION_READ, $share['permissions']);
		$this->assertFalse($share['password']);
		$this->assertSame(date('Y-m-d H:i:s', 1700000000), $share['time']);
		$this->assertSame('', $share['action']);
	}

	public function testGetSharesUsesLastModifiedAtWhenNewer(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['created_at' => 1700000000, 'last_modified_at' => 1800000000])])
		);

		$shares = $this->source->getShares();

		$this->assertSame(date('Y-m-d H:i:s', 1800000000), $shares[0]['time']);
	}

	public function testGetSharesGroupShare(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['type' => 1, 'participant' => 'developers'])])
		);

		$shares = $this->source->getShares();

		$this->assertCount(1, $shares);
		$this->assertSame(IShare::TYPE_GROUP, $shares[0]['type']);
		$this->assertSame('developers', $shares[0]['recipient']);
	}

	public function testGetSharesCircleShare(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['type' => 7, 'participant' => 'circle-uid'])])
		);

		$shares = $this->source->getShares();

		$this->assertSame(IShare::TYPE_CIRCLE, $shares[0]['type']);
	}

	public function testGetSharesRemoteShare(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['type' => 6, 'participant' => 'user@remote.example'])])
		);

		$shares = $this->source->getShares();

		$this->assertSame(IShare::TYPE_REMOTE, $shares[0]['type']);
	}

	public function testGetSharesMissingBoardFallback(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['board_id' => 42, 'board_title' => null, 'board_owner' => null])])
		);

		$shares = $this->source->getShares();

		$this->assertCount(1, $shares);
		$this->assertSame('Board 42 (Board)', $shares[0]['object']);
	}

	public function testGetSharesReturnsEmptyOnDbException(): void {
		$this->db->method('getQueryBuilder')->willReturn($this->makeThrowingQb());
		$this->logger->expects($this->once())->method('error');

		$this->assertSame([], $this->source->getShares());
	}

	public function testComputePermissionsAllFalse(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow([
				'permission_edit' => 0,
				'permission_share' => 0,
				'permission_manage' => 0,
			])])
		);

		$shares = $this->source->getShares();

		$this->assertSame(Constants::PERMISSION_READ, $shares[0]['permissions']);
	}

	public function testComputePermissionsEditFlag(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['permission_edit' => 1])])
		);

		$shares = $this->source->getShares();

		$expected = Constants::PERMISSION_READ | Constants::PERMISSION_UPDATE | Constants::PERMISSION_CREATE | Constants::PERMISSION_DELETE;
		$this->assertSame($expected, $shares[0]['permissions']);
	}

	public function testComputePermissionsShareFlag(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['permission_share' => 1])])
		);

		$shares = $this->source->getShares();

		$expected = Constants::PERMISSION_READ | Constants::PERMISSION_SHARE;
		$this->assertSame($expected, $shares[0]['permissions']);
	}

	public function testComputePermissionsManageFlag(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow(['permission_manage' => 1])])
		);

		$shares = $this->source->getShares();

		$expected = Constants::PERMISSION_READ | 32;
		$this->assertSame($expected, $shares[0]['permissions']);
	}

	public function testComputePermissionsAllTrue(): void {
		$this->db->method('getQueryBuilder')->willReturn(
			$this->makeQb([$this->makeShareRow([
				'permission_edit' => 1,
				'permission_share' => 1,
				'permission_manage' => 1,
			])])
		);

		$shares = $this->source->getShares();

		$expected = Constants::PERMISSION_READ
			| Constants::PERMISSION_UPDATE
			| Constants::PERMISSION_CREATE
			| Constants::PERMISSION_DELETE
			| Constants::PERMISSION_SHARE
			| 32;
		$this->assertSame($expected, $shares[0]['permissions']);
	}

	public function testDeleteShareNonNumericReturnsFalse(): void {
		$this->eventDispatcher->expects($this->never())->method('dispatchTyped');

		$this->assertFalse($this->source->deleteShare('abc'));
	}

	public function testDeleteShareEventNotHandledReturnsFalse(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(ShareReviewAccessCheckEvent::class));
		$this->boardService->expects($this->never())->method('deleteAclForShareReview');

		$this->assertFalse($this->source->deleteShare('7'));
	}

	public function testDeleteShareEventDeniedReturnsFalse(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(ShareReviewAccessCheckEvent::class))
			->willReturnCallback(function (ShareReviewAccessCheckEvent $event): void {
				$event->denyAccess('not in group');
			});
		$this->boardService->expects($this->never())->method('deleteAclForShareReview');

		$this->assertFalse($this->source->deleteShare('7'));
	}

	public function testDeleteShareEventGrantedReturnsTrue(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->with($this->isInstanceOf(ShareReviewAccessCheckEvent::class))
			->willReturnCallback(function (ShareReviewAccessCheckEvent $event): void {
				$event->grantAccess();
			});
		$this->boardService->expects($this->once())->method('deleteAclForShareReview')->with(7);

		$this->assertTrue($this->source->deleteShare('7'));
	}

	public function testDeleteShareDoesNotExistReturnsFalse(): void {
		$this->eventDispatcher->expects($this->once())
			->method('dispatchTyped')
			->willReturnCallback(function (ShareReviewAccessCheckEvent $event): void {
				$event->grantAccess();
			});
		$this->boardService->expects($this->once())
			->method('deleteAclForShareReview')
			->willThrowException($this->createMock(DoesNotExistException::class));

		$this->assertFalse($this->source->deleteShare('7'));
	}
}
