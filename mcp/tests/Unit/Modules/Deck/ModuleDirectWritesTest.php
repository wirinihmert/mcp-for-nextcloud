<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit\Modules\Deck;

use OCA\Mcp\Mcp\Confirmation\{ModuleDirectWrites, ModuleTrustStore, StandingAuthorizationRefused};
use OCA\Mcp\Mcp\Tools\Discovery\{CapabilityRegistry, ToolAccess};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\Auth\ConnectionIdentity;
use OCA\Mcp\Tests\Unit\InMemoryConfig;
use OCA\Mcp\Tests\Unit\OAuth\Storage\InMemoryOAuthStore;
use OCP\App\IAppManager;
use OCP\{IConfig, IUserManager};
use OCP\Config\IUserConfig;
use OCP\Lock\ILockingProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class ModuleDirectWritesTest extends TestCase {
	private bool $enabled = true;
	private bool $auditFails = false;
	private int $effects = 0;
	private \OCA\Mcp\Access\Grants\GrantPolicy $grants;
	private ModuleDirectWrites $direct;
	private const MODE = ['execution_mode' => 'direct'];

	protected function setUp(): void {
		$config = $this->createMock(IConfig::class);
		$config->method('getUserValueForUsers')->willReturnCallback(function (string $app, string $key, array $users): array {
			self::assertSame(ModuleTrustStore::key('deck'), $key);
			return $users === ['alice'] && $this->enabled
				? ['alice' => json_encode(['version' => 3, 'generation' => str_repeat('a', 32), 'enabled' => true])]
				: [];
		});
		$this->grants = InMemoryConfig::policy((new InMemoryConfig())->mock($this), new InMemoryOAuthStore());
		$this->grants->setGrant('alice', 'deck', 'edit', true);
		$this->grants->setGrant('alice', 'deck', 'labels', true);
		$logger = $this->createMock(LoggerInterface::class);
		$logger->method('warning')->willReturnCallback(function (): void {
			if ($this->auditFails) { throw new \RuntimeException('audit unavailable'); }
		});
		$access = new ToolAccess($this->grants, $this->createMock(IAppManager::class), $this->createMock(IUserManager::class), null, new CapabilityRegistry([], $logger));
		$this->direct = new ModuleDirectWrites(new ModuleTrustStore($config, $this->createMock(IUserConfig::class), $this->createMock(ILockingProvider::class)), $logger, $access, $this->grants);
	}

	private function invoke(string $operation, array $raw = self::MODE, string $uid = 'alice', ?string $connectionUid = 'alice', ?\Closure $before = null, string $module = 'deck'): ?array {
		$definition = ['module' => $module, 'operation' => $operation, 'name' => 'deck_test_' . $operation];
		$connection = $connectionUid === null ? null : new ConnectionIdentity($connectionUid, 'https://client.test', 8, 1);
		return $this->direct->execute($definition, $raw, $raw, $uid, $connection, function (bool $standing, \Closure $check) use ($uid, $before, $module): array {
			self::assertTrue($standing);
			$check();
			if ($before !== null) { $before(); }
			$this->direct->beforeEffect($module, $uid);
			$this->effects++;
			return ToolResult::json(['confirmed' => true]);
		});
	}

	public function testAllGrantedModuleWritesUseSameStandingMode(): void {
		foreach (['edit', 'labels'] as $op) {
			$result = $this->invoke($op);
			self::assertSame('direct', json_decode($result['content'][0]['text'], true)['authorizationMode']);
		}
		self::assertSame(2, $this->effects);
	}

	public function testNoAuthorityFromArgumentOrWrongIdentityAndOtherModules(): void {
		self::assertNull($this->invoke('edit', connectionUid: null));
		self::assertNull($this->invoke('edit', connectionUid: 'bob'));
		self::assertNull($this->invoke('edit', uid: 'bob', connectionUid: 'bob'));
		self::assertNull($this->invoke('edit', self::MODE + ['confirm' => false]));
		self::assertNull($this->invoke('edit', self::MODE + ['confirm_shared' => false]));
		self::assertNull($this->invoke('edit', module: 'files'));
		self::assertNull($this->invoke('read'));
		self::assertSame(0, $this->effects);
	}

	public function testDeniedGrantCannotBeOverridden(): void {
		$this->grants->setGrant('alice', 'deck', 'labels', false);
		$this->expectException(StandingAuthorizationRefused::class);
		try { $this->invoke('labels'); } finally { self::assertSame(0, $this->effects); }
	}

	public function testTrustRevocationBeforeEffectStopsAndContextIsCleared(): void {
		try {
			$this->invoke('edit', before: function (): void { $this->enabled = false; });
			self::fail('Revoked trust must not authorize an effect');
		} catch (StandingAuthorizationRefused) {}
		self::assertSame(0, $this->effects);
		self::assertNull($this->invoke('edit'));
		$this->enabled = true;
		self::assertNotNull($this->invoke('edit'));
	}

	public function testAuditFailureStopsEffect(): void {
		$this->auditFails = true;
		$this->expectException(StandingAuthorizationRefused::class);
		try { $this->invoke('edit'); } finally { self::assertSame(0, $this->effects); }
	}
}
