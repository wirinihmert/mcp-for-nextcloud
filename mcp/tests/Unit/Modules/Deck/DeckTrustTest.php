<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Deck\Db\{Board, Card, Stack, StackMapper};
use OCA\Deck\Service\{BoardService, PermissionService};
use OCA\Mcp\Access\Grants\GrantCatalog;
use OCA\Mcp\Mcp\Tools\ToolRegistry;
use OCA\Mcp\Modules\Deck\Checking\{BoardScope, ScopedCardStatusGateway};
use OCA\Mcp\Modules\Deck\Integration\{CardStatusGateway, CardStatusGatewayInterface, DeckGatewayInterface, DeckServiceContext, ParentBoards, ScopedDeckGateway};
use OCA\Mcp\Modules\Deck\Trust\{DeckDirectWrites, DeckTrustStore};
use OCA\Mcp\Platform\Auth\ConnectionIdentity;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCA\Mcp\Tests\Unit\Tools\Deck\{DeckTestHelpers, DeckTestModule};
use OCP\App\IAppManager;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\{IConfig, IURLGenerator, IUser, IUserManager};
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

require_once __DIR__ . '/../../Tools/Deck/Stubs/deck_stubs.php';

/** Actual registry, Deck catalog, handlers and scoped gateway over mutable native-service doubles. */
final class DeckTrustTest extends TestCase {
	use DeckTestHelpers;

	private const UID = 'alice';
	private const CLIENT = 'https://example.test/mcp-client';
	private const TIME = 1700000000;
	private const MODE = ['execution_mode' => 'direct'];
	private const CREATE = ['stackId' => 10, 'title' => 'Backlog'];
	private const EDIT = ['cardId' => 7, 'description' => 'Development', 'lastModified' => self::TIME];
	private const MOVE = ['cardId' => 7, 'stackId' => 11, 'expectedStackId' => 10, 'lastModified' => self::TIME];

	private ToolRegistry $registry;
	private \OCA\Mcp\Access\Grants\GrantPolicy $policy;
	private bool $aclDenied = false;
	private ?array $allowedBoards = null;
	private bool $excludedBoard = false;
	private bool $protectedCard = false;
	private ?int $doneStack = null;
	private ?int $missingStack = null;
	private \PHPUnit\Framework\MockObject\MockObject&DeckGatewayInterface $inner;
	private ConnectionIdentity $identity;
	private Card $stored;
	private bool $enabled = true;
	private bool $invalid = false;
	private string $owner = self::UID;
	private int $board = 1;
	private array $assignments = [];
	private array $effects = [];
	private int $auditCount = 0;
	private bool $auditFails = false;
	private int $configReads = 0;
	private ?int $revokeOnRead = null;
	private ?int $doneOnRead = null;
	private ?int $regenerateOnRead = null;

	protected function setUp(): void {
		$this->identity = new ConnectionIdentity(self::UID, self::CLIENT, 5, 123);
		$this->stored = $this->card(['id' => 7]);
		$this->policy = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		foreach (GrantCatalog::CATALOG['deck'] as $operation) {
			$this->policy->setGrant(self::UID, 'deck', $operation, true);
		}
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValueForUsers')->with(DeckTrustStore::APP, DeckTrustStore::KEY, [self::UID])->willReturnCallback(function (): array {
			$this->configReads++;
			if ($this->configReads === $this->doneOnRead) { $this->doneStack = 11; }
			return [self::UID => $this->invalid ? '{"version":1}' : json_encode(['version' => 2,
				'generation' => str_repeat($this->configReads === $this->regenerateOnRead ? 'b' : 'a', 32),
				'enabled' => $this->configReads !== $this->revokeOnRead && $this->enabled], JSON_THROW_ON_ERROR)];
		});

		$container = $this->createMock(ContainerInterface::class);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (string $message): void {
			if (str_starts_with($message, 'WIR MCP Deck standing authorization:')) {
				if ($this->auditFails) {
					throw new \RuntimeException('audit unavailable');
				}
				$this->auditCount++;
			}
		});
		$direct = new DeckDirectWrites(new DeckTrustStore($config, $this->createMock(\OCP\Config\IUserConfig::class), $this->createMock(ILockingProvider::class)), $container, $logger);
		$parents = $this->createMock(ParentBoards::class);
		$parents->method('ofStack')->willReturnCallback(static fn (string $uid, int $id): int => $id === 20 ? 2 : 1);
		$parents->method('ofCard')->willReturnCallback(fn (): int => $this->board);
		$this->inner = $this->createMock(DeckGatewayInterface::class);
		$this->inner->method('listBoards')->willReturn([new Board(['id' => 1, 'title' => 'IT']), new Board(['id' => 2, 'title' => 'Other'])]);
		$this->inner->method('listStacks')->willReturnCallback(static fn (string $uid, int $board): array => $board === 1
			? [new Stack(['id' => 10, 'title' => 'Backlog']), new Stack(['id' => 11, 'title' => 'Work'])]
			: [new Stack(['id' => 20, 'title' => 'Other'])]);
		foreach (['stackOwnership', 'cardOwnership'] as $method) {
			$this->inner->method($method)->willReturnCallback(function (): array {
				if ($this->aclDenied) { throw new \OCA\Deck\NoPermissionException('Denied'); }
				return $this->ownershipOf($this->owner);
			});
		}
		$this->inner->method('cardBoardId')->willReturnCallback(fn (): int => $this->board);
		$this->inner->method('cardAssignments')->willReturnCallback(fn (): array => $this->assignments);
		foreach (['findCard', 'cardState'] as $method) {
			$this->inner->method($method)->willReturnCallback(fn (): Card => clone $this->stored);
		}
		$this->inner->method('createCard')->willReturnCallback(function (string $uid, int $stack, string $title, string $text): Card {
			$this->effects[] = 'create';
			$this->stored = $this->card(['id' => 7, 'stackId' => $stack, 'title' => $title, 'description' => $text]);
			return clone $this->stored;
		});
		$this->inner->method('updateCard')->willReturnCallback(function (string $uid, Card $card, string $title, string $text): Card {
			$this->effects[] = 'edit';
			$this->stored = $this->card(['id' => 7, 'stackId' => $card->getStackId(), 'title' => $title,
				'description' => $text, 'lastModified' => self::TIME + 1]);
			return clone $this->stored;
		});
		$this->inner->method('moveCard')->willReturnCallback(function (string $uid, int $id, int $stack): Card {
			$this->effects[] = 'move';
			$this->stored = $this->card(['id' => $id, 'stackId' => $stack, 'title' => $this->stored->getTitle(),
				'description' => $this->stored->getDescription(), 'lastModified' => self::TIME + 2]);
			return clone $this->stored;
		});
		$scopePolicy = $this->createMock(\OCA\Mcp\Access\Grants\GrantPolicy::class);
		$scopePolicy->method('scopeItems')->willReturnCallback(fn (): ?array => $this->allowedBoards);
		$exclusions = $this->createMock(\OCA\Mcp\Access\Excluding\CollectionExclusions::class);
		$exclusions->method('snapshot')->willReturnCallback(fn (): array => $this->excludedBoard ? ['deck.board:1' => true] : []);
		$cardConfig = $this->createMock(\OCP\IAppConfig::class);
		$cardConfig->method('hasKey')->willReturn(true);
		$cardConfig->method('getValueString')->willReturnCallback(fn (): string =>
			(new \OCA\Mcp\Access\Excluding\Cards\CardRuleCodec())->encode(new \OCA\Mcp\Access\Excluding\Cards\CardRuleDocument([], $this->protectedCard
				? [new \OCA\Mcp\Access\Excluding\Cards\CardAdministrativeRule(str_repeat('b', 32), '7', 1)] : [])));
		$scope = new BoardScope($scopePolicy, $exclusions, new \OCA\Mcp\Access\Excluding\Cards\CardRuleEnforcement(new \OCA\Mcp\Access\Excluding\Cards\CardRuleConfig($cardConfig)));
		$gateway = new ScopedDeckGateway($this->inner, $scope, $parents, $direct);
		$native = $this->createMock(ContainerInterface::class);
		$stacks = $this->createMock(StackMapper::class);
		$stacks->method('findAll')->willReturnCallback(function (int $board): array {
			$lists = [];
			foreach ($board === 1 ? [10, 11] : [20] as $id) {
				if ($id === $this->missingStack) { continue; }
				$list = new class(['id' => $id]) extends Stack {
					protected bool $isDoneColumn = false;
					public function getIsDoneColumn(): bool { return $this->isDoneColumn; }
					public function markDone(bool $done): void { $this->isDoneColumn = $done; }
				};
				$list->markDone($id === $this->doneStack);
				$lists[] = $list;
			}
			return $lists;
		});
		$permissions = $this->createMock(PermissionService::class);
		$permissions->method('checkPermission')->willReturn(true);
		$nativeServices = [StackMapper::class => $stacks, PermissionService::class => $permissions,
			BoardService::class => $this->createMock(BoardService::class)];
		$native->method('get')->willReturnCallback(static fn (string $id): object => $nativeServices[$id]);
		$services = [DeckGatewayInterface::class => $gateway, ParentBoards::class => $parents,
			CardStatusGatewayInterface::class => new ScopedCardStatusGateway(new CardStatusGateway(new DeckServiceContext($native), $config), $scope, $parents)];
		$container->method('get')->willReturnCallback(static fn (string $id): object => $services[$id] ?? throw new \LogicException($id));
		$apps = $this->createMock(IAppManager::class);
		$apps->method('isEnabledForUser')->willReturn(true);
		$users = $this->createMock(IUserManager::class);
		$users->method('get')->willReturn($this->createMock(IUser::class));
		$module = DeckTestModule::build($container, $apps, $logger, $this->createMock(IURLGenerator::class), $this->createMock(ITimeFactory::class), $users);
		DeckTestModule::setGateway($module, $gateway);
		$this->registry = new ToolRegistry([$module], $this->policy, $apps, $users, $logger, directWrites: $direct);
	}

	public function testCreateEditMoveExactlyOnce(): void {
		foreach ([
			'deck_create_card' => self::CREATE,
			'deck_edit_card' => self::EDIT,
			'deck_move_card' => array_replace(self::MOVE, ['lastModified' => self::TIME + 1]),
		] as $tool => $args) {
			$result = $this->call($tool, $args + self::MODE);
			$this->success($result);
			self::assertSame('direct', $this->payload($result)['authorizationMode']);
		}
		self::assertSame(['create', 'edit', 'move'], $this->effects);
		self::assertSame(11, $this->stored->getStackId());
		self::assertSame('Development', $this->stored->getDescription());
		self::assertSame(3, $this->auditCount);
	}

	public function testReceivedBoardPermitsAllThreeSimpleWrites(): void {
		$this->owner = 'pedro';
		$this->testCreateEditMoveExactlyOnce();
	}

	public function testOrdinaryConfirmedCallOnReceivedBoardStillNeedsSharedConfirmation(): void {
		$this->owner = 'pedro';
		$result = $this->call('deck_create_card', self::CREATE + ['confirm' => true]);
		self::assertTrue($this->payload($result)['requiresConfirmation'] ?? false);
		self::assertSame([], $this->effects);
		self::assertSame(0, $this->auditCount);
	}

	public function testOrdinaryPreviewAndExplicitFalseStillNeverWrite(): void {
		$this->noEffect($this->call('deck_create_card', self::CREATE));
		$this->noEffect($this->call('deck_create_card', self::CREATE + self::MODE + ['confirm' => false]));
		self::assertSame(0, $this->configReads);
	}

	/** @return iterable<string,array{string}> */
	public static function declinedScenarios(): iterable {
		foreach (['disabled', 'invalid config', 'other uid', 'no OAuth',
			'ACL failure', 'outside scope', 'excluded board', 'protected card', 'done destination', 'done origin', 'missing list', 'labels', 'assignees', 'deadline',
			'stale edit', 'missing version', 'assigned card', 'cross-board move', 'changed source', 'explicit order'] as $case) {
			yield $case => [$case];
		}
	}

	#[DataProvider('declinedScenarios')]
	public function testIneligibleCallsDoNotWrite(string $case): void {
		$tool = 'deck_create_card';
		$args = self::CREATE + self::MODE;
		$identity = $this->identity;
		switch ($case) {
			case 'disabled': $this->enabled = false; break;
			case 'invalid config': $this->invalid = true; break;
			case 'other uid': $identity = new ConnectionIdentity('bob', self::CLIENT, 5, 123); break;
			case 'no OAuth': $identity = null; break;
			case 'ACL failure': $this->aclDenied = true; break;
			case 'outside scope': $this->allowedBoards = ['2']; break;
			case 'excluded board': $this->excludedBoard = true; break;
			case 'protected card': $tool = 'deck_edit_card'; $args = self::EDIT + self::MODE; $this->protectedCard = true; break;
			case 'done destination': $tool = 'deck_move_card'; $args = self::MOVE + self::MODE; $this->doneStack = 11; break;
			case 'done origin': $tool = 'deck_move_card'; $args = self::MOVE + self::MODE; $this->doneStack = 10; break;
			case 'missing list': $this->missingStack = 10; break;
			case 'labels': $args['labels'] = []; break;
			case 'assignees': $args['assignees'] = []; break;
			case 'deadline': $args['duedate'] = null; break;
			case 'stale edit': $tool = 'deck_edit_card'; $args = array_replace(self::EDIT, ['lastModified' => 1]) + self::MODE; break;
			case 'missing version': $tool = 'deck_edit_card'; $args = self::EDIT + self::MODE; unset($args['lastModified']); break;
			case 'assigned card': $tool = 'deck_edit_card'; $args = self::EDIT + self::MODE; $this->assignments = [new \OCA\Deck\Db\Assignment()]; break;
			case 'cross-board move': $tool = 'deck_move_card'; $args = array_replace(self::MOVE, ['stackId' => 20]) + self::MODE; break;
			case 'changed source': $tool = 'deck_move_card'; $args = array_replace(self::MOVE, ['expectedStackId' => 11]) + self::MODE; break;
			case 'explicit order': $tool = 'deck_move_card'; $args = self::MOVE + self::MODE + ['order' => 0]; break;
		}
		$result = $this->registry->call($tool, $args, self::UID, connection: $identity);
		$this->noEffect($result);
	}

	public function testNewGrantAndClientCanUseAnotherPermittedBoard(): void {
		$identity = new ConnectionIdentity(self::UID, 'new-client', 8, 456);
		$result = $this->registry->call('deck_create_card', ['stackId' => 20, 'title' => 'Another board'] + self::MODE, self::UID, connection: $identity);
		$this->success($result);
		self::assertSame('direct', $this->payload($result)['authorizationMode']);
		self::assertSame(['create'], $this->effects);
	}

	public function testPermissionDenialRemainsEffective(): void {
		$this->policy->setGrant(self::UID, 'deck', 'create', false);
		$this->expectException(\OCA\Mcp\Mcp\Tools\UnknownToolException::class);
		$this->call('deck_create_card', self::CREATE + self::MODE);
	}

	public function testRuleRevocationBetweenAdmissionAndEffectStopsWrite(): void {
		$this->revokeOnRead = 2;
		$result = $this->call('deck_create_card', self::CREATE + self::MODE);
		self::assertTrue($result['isError'] ?? false);
		self::assertSame([], $this->effects);
		// A later ordinary confirmed call does not inherit the now-cleared direct permit.
		$this->success($this->call('deck_create_card', self::CREATE + ['confirm' => true]));
		self::assertSame(['create'], $this->effects);
		self::assertSame(0, $this->auditCount);
	}

	public function testRuleGenerationChangeEvenWithSameContentsStopsWrite(): void {
		$this->regenerateOnRead = 2;
		$result = $this->call('deck_create_card', self::CREATE + self::MODE);
		self::assertTrue($result['isError'] ?? false);
		self::assertSame([], $this->effects);
		self::assertSame(0, $this->auditCount);
	}

	public function testNewDoneColumnBetweenAdmissionAndEffectStopsMove(): void {
		$this->doneOnRead = 2;
		$result = $this->call('deck_move_card', self::MOVE + self::MODE);
		self::assertTrue($result['isError'] ?? false);
		self::assertSame([], $this->effects);
		self::assertSame(0, $this->auditCount);
	}

	public function testDeleteDoesNotAcceptDirectMode(): void {
		$this->inner->expects(self::never())->method('deleteCard');
		$this->expectException(\InvalidArgumentException::class);
		$this->call('deck_delete_card', ['cardId' => 7] + self::MODE);
	}

	public function testAuditFailureStopsNativeWrite(): void {
		$this->auditFails = true;
		$result = $this->call('deck_create_card', self::CREATE + self::MODE);
		self::assertTrue($result['isError'] ?? false);
		self::assertSame([], $this->effects);
	}

	public function testContradictoryOrUnknownModeRefused(): void {
		foreach ([self::MODE + ['confirm' => true], ['execution_mode' => 'unknown']] as $invalid) {
			try {
				$this->call('deck_create_card', self::CREATE + $invalid);
				self::fail('Expected argument rejection');
			} catch (\InvalidArgumentException) {
				self::assertSame([], $this->effects);
			}
		}
	}

	private function call(string $tool, array $args): array {
		return $this->registry->call($tool, $args, self::UID, connection: $this->identity);
	}

	private function success(array $result): void {
		self::assertFalse($result['isError'] ?? false, json_encode($result, JSON_UNESCAPED_UNICODE));
		self::assertFalse($result['structuredContent']['requiresConfirmation'] ?? false);
	}

	private function noEffect(array $result): void {
		self::assertTrue(($result['structuredContent']['requiresConfirmation'] ?? false) || ($result['isError'] ?? false), json_encode($result, JSON_UNESCAPED_UNICODE));
		self::assertSame([], $this->effects);
		self::assertSame(0, $this->auditCount);
	}
}
