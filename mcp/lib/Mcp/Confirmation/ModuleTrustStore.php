<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

/** Versioned module-wide standing authorization. Older, narrower grants are never evaluated. */
final class ModuleTrustStore {
	public const APP = 'mcp';
	public const VERSION = 3;
	public const MODULES = ['deck'];

	public static function supports(string $module): bool { return in_array($module, self::MODULES, true); }

	public static function key(string $module): string {
		if (!self::supports($module)) { throw new \InvalidArgumentException('Unsupported collaboration module'); }
		return 'wir_collaboration_v3_' . $module;
	}

	public function __construct(private IConfig $config, private IUserConfig $userConfig, private ILockingProvider $locks) {}

	/** @return array{revision:string,state:string,enabled:bool} */
	public function read(string $uid, string $module): array {
		$this->userConfig->clearCache($uid, false);
		$values = $this->config->getUserValueForUsers(self::APP, self::key($module), [$uid]);
		$raw = $values[$uid] ?? null;
		$revision = hash('sha256', json_encode([$uid, $module, $raw], JSON_THROW_ON_ERROR));
		$state = ['revision' => $revision, 'state' => 'off', 'enabled' => false];
		if ($raw === null) { return $state; }
		$invalid = ['revision' => $revision, 'state' => 'invalid', 'enabled' => false];
		if (!is_string($raw) || strlen($raw) > 1024) { return $invalid; }
		try {
			$record = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
			if (!is_array($record) || count($record) !== 3 || ($record['version'] ?? null) !== self::VERSION
				|| !is_string($record['generation'] ?? null) || !preg_match('/\A[0-9a-f]{32}\z/', $record['generation'])
				|| !is_bool($record['enabled'] ?? null)) { return $invalid; }
			return $record['enabled'] ? ['revision' => $revision, 'state' => 'configured', 'enabled' => true] : $state;
		} catch (\JsonException) {
			return $invalid;
		}
	}

	/** @return array{revision:string,state:string,enabled:bool}|null */
	public function current(string $uid, string $module): ?array {
		try {
			$state = $this->read($uid, $module);
			return $state['enabled'] ? $state : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/** Compare-and-set; a fresh generation prevents a stale on/off/on edit. */
	public function replace(string $uid, string $module, string $expected, bool $enabled, \Closure $beforeWrite): array {
		$lock = 'mcp/collaboration/v3/' . self::key($module) . '/' . hash('sha256', $uid);
		$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			if (!$this->locks->isLocked($lock, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new \RuntimeException('Lock unavailable');
			}
			$before = $this->read($uid, $module);
			if (!hash_equals($before['revision'], $expected) || ($before['state'] === 'invalid' && $enabled)) {
				throw new \DomainException('Stale or invalid collaboration settings');
			}
			$beforeWrite();
			$raw = json_encode(['version' => self::VERSION, 'generation' => bin2hex(random_bytes(16)), 'enabled' => $enabled], JSON_THROW_ON_ERROR);
			$this->config->setUserValue($uid, self::APP, self::key($module), $raw);
			$after = $this->read($uid, $module);
			if ($after !== ['revision' => hash('sha256', json_encode([$uid, $module, $raw], JSON_THROW_ON_ERROR)),
				'state' => $enabled ? 'configured' : 'off', 'enabled' => $enabled]) {
				throw new \RuntimeException('Cannot verify collaboration settings');
			}
			return $after;
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}

