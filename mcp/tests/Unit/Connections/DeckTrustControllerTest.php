<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Connections;

use OCA\Mcp\Controller\DeckTrustController;
use OCA\Mcp\Modules\Deck\Trust\{DeckTrustRule, DeckTrustStore};
use OCA\Mcp\OAuth\Storage\ListedGrantIdentity;
use OCA\Mcp\Platform\Auth\ConnectionIdentity;
use OCP\AppFramework\Utility\ITimeFactory;
use OCP\IAppConfig;
use OCP\IRequest;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

/** Exercises the actual admin endpoint and canonical app-config store, without a Nextcloud instance. */
final class DeckTrustControllerTest extends TestCase {
	private const UID = 'alice';
	private const CLIENT = 'https://example.test/mcp-client';
	private const DATA = ['uid' => self::UID, 'clientId' => self::CLIENT, 'grantId' => 5, 'createdAt' => 123,
		'boardId' => 9, 'tools' => ['deck_create_card', 'deck_move_card']];
	private ?string $raw = null;
	private bool $locked = false;
	private bool $locksWork = true;
	private bool $ignoreWrite = false;
	private bool $readFails = false;
	private bool $logFails = false;
	private int $writes = 0;
	private int $reads = 0;
	private ?ConnectionIdentity $identity;
	private DeckTrustStore $store;
	private ListedGrantIdentity $grants;
	private LoggerInterface $logger;

	protected function setUp(): void {
		$this->identity = new ConnectionIdentity(self::UID, self::CLIENT, 5, 123);
		$config = $this->createMock(IAppConfig::class);
		$config->method('clearCache')->with(false)->willReturnCallback(function (): void { $this->reads++; });
		$config->method('hasKey')->with(DeckTrustStore::APP, DeckTrustStore::KEY, null)->willReturnCallback(function (): bool {
			if ($this->readFails) { throw new \RuntimeException('private error'); }
			return $this->raw !== null;
		});
		$config->method('getValueString')->with(DeckTrustStore::APP, DeckTrustStore::KEY, '', false)->willReturnCallback(fn (): string => $this->raw ?? '');
		$config->method('setValueString')->willReturnCallback(function (string $app, string $key, string $raw, bool $lazy): bool {
			self::assertSame([DeckTrustStore::APP, DeckTrustStore::KEY, false, true], [$app, $key, $lazy, $this->locked]);
			$this->writes++;
			if (!$this->ignoreWrite) { $this->raw = $raw; }
			return true;
		});
		$locks = $this->createMock(ILockingProvider::class);
		$locks->method('acquireLock')->willReturnCallback(function (): void { self::assertFalse($this->locked); $this->locked = $this->locksWork; });
		$locks->method('isLocked')->willReturnCallback(fn (): bool => $this->locked);
		$locks->method('releaseLock')->willReturnCallback(function (): void { $this->locked = false; });
		$this->store = new DeckTrustStore($config, $locks);
		$this->grants = $this->createMock(ListedGrantIdentity::class);
		$this->grants->method('find')->willReturnCallback(fn (int $id, int $now): ?ConnectionIdentity => $id === $this->identity?->grantId && $now === 1000 ? $this->identity : null);
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->method('warning')->willReturnCallback(function (): void { if ($this->logFails) { throw new \RuntimeException('log down'); } });
	}

	private function controller(array $params = []): DeckTrustController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name) => $params[$name] ?? null);
		$time = $this->createMock(ITimeFactory::class);
		$time->method('getTime')->willReturn(1000);
		return new DeckTrustController('mcp', $request, $this->store, $this->grants, $time, $this->logger);
	}

	private function save(array $rule = self::DATA, ?string $revision = null): \OCP\AppFramework\Http\JSONResponse {
		return $this->controller(['revision' => $revision ?? $this->store->read()['revision'], 'mode' => 'deck', 'rule' => $rule])->update();
	}

	private function disable(?string $revision = null): \OCP\AppFramework\Http\JSONResponse {
		return $this->controller(['revision' => $revision ?? $this->store->read()['revision'], 'mode' => 'off', 'rule' => null])->update();
	}

	public function testExplicitSaveAndDisableRoundTripThroughTheRuntimeStore(): void {
		$initial = $this->controller()->show()->getData();
		self::assertSame('off', $initial['state']);
		self::assertNull($this->store->current());
		$response = $this->save();
		self::assertSame(200, $response->getStatus());
		$state = $response->getData();
		self::assertSame(self::DATA, $state['rule']);
		self::assertSame('configured', $state['state']);
		self::assertSame($state, $this->controller()->show()->getData());
		self::assertTrue($this->store->current()['rule']->allows(self::UID, $this->identity, 'deck_move_card'));
		self::assertFalse($this->store->current()['rule']->allows(self::UID, $this->identity, 'deck_edit_card'));
		self::assertNotSame($initial['revision'], $state['revision']);
		$off = $this->disable()->getData();
		self::assertSame('off', $off['state']);
		self::assertNotSame($initial['revision'], $off['revision']);
		self::assertNull($this->store->current());
		self::assertSame(2, $this->writes);
		self::assertFalse($this->locked);
		self::assertSame(409, $this->save(revision: $initial['revision'])->getStatus(), 'off/on/off cannot revive an old edit');
	}

	public function testCompareAndSetRejectsStaleWriteAndDoesNotTransferToAnotherGrant(): void {
		$initial = $this->store->read()['revision'];
		self::assertSame(200, $this->save()->getStatus());
		self::assertSame(409, $this->disable($initial)->getStatus());
		$this->identity = new ConnectionIdentity(self::UID, self::CLIENT, 6, 124);
		self::assertSame(409, $this->save(array_replace(self::DATA, ['grantId' => 6, 'createdAt' => 124]))->getStatus());
		self::assertSame(1, $this->writes);
		self::assertSame(5, $this->store->current()['rule']->connection->grantId);
	}

	public function testStoredGrantMustMatchTheCurrentListedIdentity(): void {
		foreach ([null, new ConnectionIdentity('bob', self::CLIENT, 5, 123), new ConnectionIdentity(self::UID, 'different', 5, 123),
			new ConnectionIdentity(self::UID, self::CLIENT, 5, 124)] as $identity) {
			$this->identity = $identity;
			self::assertSame(409, $this->save()->getStatus());
		}
		self::assertSame(0, $this->writes);
		self::assertNull($this->store->current());
	}

	public function testMalformedRulesAndUnrecognizedModesCannotWrite(): void {
		foreach ([['boardId' => '9'], ['boardId' => 0], ['createdAt' => 0], ['tools' => []], ['tools' => ['deck_delete_card']],
			['tools' => ['deck_move_card', 'deck_move_card']], ['uid' => '*'], ['extra' => true]] as $change) {
			self::assertSame(400, $this->save(array_replace(self::DATA, $change))->getStatus());
		}
		foreach ([[], ['mode' => 'direct'], ['mode' => 'off', 'rule' => self::DATA]] as $params) {
			self::assertSame(400, $this->controller($params + ['revision' => $this->store->read()['revision']])->update()->getStatus());
		}
		self::assertSame(0, $this->writes);
	}

	public function testInvalidConfigCanOnlyBeDisabledAndNoRuleIsExposed(): void {
		$this->raw = '{"rule":"secret-like-data"}';
		$state = $this->controller()->show()->getData();
		self::assertSame('invalid', $state['state']);
		self::assertNull($state['rule']);
		self::assertStringNotContainsString('secret-like-data', json_encode($state));
		self::assertNull($this->store->current());
		self::assertSame(409, $this->save()->getStatus());
		self::assertSame(200, $this->disable()->getStatus());
		self::assertSame('off', $this->store->read()['state']);
	}

	public function testMissingLockAndAuditFailureCannotEnableAndDisableDoesNotDependOnAudit(): void {
		$this->locksWork = false;
		self::assertSame(503, $this->save()->getStatus());
		$this->locksWork = true;
		$this->logFails = true;
		self::assertSame(503, $this->save()->getStatus());
		self::assertSame(0, $this->writes);
		self::assertFalse($this->locked);
		$this->logFails = false;
		self::assertSame(200, $this->save()->getStatus());
		$this->logFails = true;
		self::assertSame(200, $this->disable()->getStatus());
		self::assertNull($this->store->current());
	}

	public function testFailedReadBackIsNotReportedAsSuccessAndUnknownStateRefusesDirectExecution(): void {
		$this->ignoreWrite = true;
		self::assertSame(503, $this->save()->getStatus());
		self::assertNull($this->store->current());
		$this->readFails = true;
		self::assertSame(503, $this->controller()->show()->getStatus());
		self::assertNull($this->store->current());
		self::assertFalse($this->locked);
		self::assertGreaterThan(3, $this->reads);
	}
}
