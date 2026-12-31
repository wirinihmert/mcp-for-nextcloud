<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Connections;

use OCA\Mcp\Controller\DeckTrustController;
use OCA\Mcp\Mcp\Confirmation\ModuleTrustStore;
use OCP\Config\IUserConfig;
use OCP\{IConfig, IRequest, IUser, IUserManager};
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class DeckTrustControllerTest extends TestCase {
	private array $values = [];
	private bool $locked = false;
	private bool $logFails = false;
	private bool $ignoreWrite = false;
	private bool $readFails = false;
	private bool $locksWork = true;
	private ModuleTrustStore $store;
	private IUserManager $users;
	private LoggerInterface $logger;

	protected function setUp(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValueForUsers')->willReturnCallback(function (string $app, string $key, array $uids): array {
			self::assertSame([ModuleTrustStore::APP, ModuleTrustStore::key('deck')], [$app, $key]);
			if ($this->readFails) { throw new \RuntimeException('read unavailable'); }
			return array_intersect_key($this->values, array_flip($uids));
		});
		$config->method('setUserValue')->willReturnCallback(function (string $uid, string $app, string $key, string $raw): void {
			self::assertTrue($this->locked);
			if (!$this->ignoreWrite) { $this->values[$uid] = $raw; }
		});
		$locks = $this->createMock(ILockingProvider::class);
		$locks->method('acquireLock')->willReturnCallback(function (): void { $this->locked = $this->locksWork; });
		$locks->method('isLocked')->willReturnCallback(fn (): bool => $this->locked);
		$locks->method('releaseLock')->willReturnCallback(function (): void { $this->locked = false; });
		$this->store = new ModuleTrustStore($config, $this->createMock(IUserConfig::class), $locks);
		$this->users = $this->createMock(IUserManager::class);
		$this->users->method('get')->willReturnCallback(function (string $uid): ?IUser {
			if (!in_array($uid, ['alice', 'bob'], true)) { return null; }
			$user = $this->createMock(IUser::class);
			$user->method('getUID')->willReturn($uid);
			return $user;
		});
		$this->logger = $this->createMock(LoggerInterface::class);
		$this->logger->method('warning')->willReturnCallback(function (): void { if ($this->logFails) { throw new \RuntimeException('log down'); } });
	}

	private function controller(array $params): DeckTrustController {
		$request = $this->createMock(IRequest::class);
		$request->method('getParam')->willReturnCallback(static fn (string $name) => $params[$name] ?? null);
		return new DeckTrustController('mcp', $request, $this->store, $this->users, $this->logger);
	}

	private function save(bool $enabled, string $uid = 'alice', ?string $revision = null): \OCP\AppFramework\Http\JSONResponse {
		return $this->controller(['uid' => $uid, 'module' => 'deck', 'version' => 3, 'enabled' => $enabled,
			'revision' => $revision ?? $this->store->read($uid, 'deck')['revision']])->update();
	}

	public function testDefaultOffAndIndependentUserSettings(): void {
		$initial = $this->store->read('alice', 'deck')['revision'];
		self::assertNull($this->store->current('alice', 'deck'));
		self::assertSame(200, $this->save(true)->getStatus());
		self::assertTrue($this->store->read('alice', 'deck')['enabled']);
		self::assertNull($this->store->current('bob', 'deck'));
		self::assertSame(200, $this->save(true, 'bob')->getStatus());
		self::assertSame(200, $this->save(false)->getStatus());
		self::assertTrue($this->store->read('bob', 'deck')['enabled']);
		self::assertSame(409, $this->save(true, revision: $initial)->getStatus());
		self::assertNull($this->store->current('alice', 'deck'));
	}

	public function testRejectsWrongModuleUnknownUserNonBooleanAndCrossUserRevision(): void {
		$revision = $this->store->read('alice', 'deck')['revision'];
		$params = ['uid' => 'alice', 'module' => 'deck', 'version' => 3, 'enabled' => true, 'revision' => $revision];
		foreach ([['uid' => 'missing'], ['module' => 'files'], ['enabled' => 'true'], ['enabled' => 1], ['version' => 2], ['version' => null]] as $bad) {
			self::assertSame(400, $this->controller(array_replace($params, $bad))->update()->getStatus());
		}
		self::assertSame(409, $this->save(true, 'bob', $revision)->getStatus());
		self::assertSame([], $this->values);
	}

	public function testInvalidLegacyRuleMustBeResetAndNeverAuthorizes(): void {
		$this->values['alice'] = '{"version":1,"rule":{"grantId":1}}';
		self::assertNull($this->store->current('alice', 'deck'));
		self::assertSame(409, $this->save(true)->getStatus());
		self::assertSame(200, $this->save(false)->getStatus());
		self::assertSame('off', $this->store->read('alice', 'deck')['state']);
	}

	public function testFailureDoesNotAuthorizeAndDisableDoesNotDependOnAudit(): void {
		$this->locksWork = false;
		self::assertSame(503, $this->save(true)->getStatus());
		$this->locksWork = true;
		$this->logFails = true;
		self::assertSame(503, $this->save(true)->getStatus());
		$this->logFails = false;
		$this->ignoreWrite = true;
		self::assertSame(503, $this->save(true)->getStatus());
		self::assertNull($this->store->current('alice', 'deck'));
		$this->ignoreWrite = false;
		self::assertSame(200, $this->save(true)->getStatus());
		$this->logFails = true;
		self::assertSame(200, $this->save(false)->getStatus());
		$this->readFails = true;
		self::assertNull($this->store->current('alice', 'deck'));
		self::assertFalse($this->locked);
	}
}
