<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trust;

use OCP\Config\IUserConfig;
use OCP\IConfig;
use OCP\Lock\ILockingProvider;

/** Per-user, per-module collaboration; only Deck is implemented in this pilot. No RC2 rule migration. */
final class DeckTrustStore {
	public const APP = 'mcp';
	public const MODULE = 'deck';
	public const KEY = 'wir_collaboration_v2_deck';

	public function __construct(private IConfig $config, private IUserConfig $userConfig, private ILockingProvider $locks) {}

	/** @return array{revision:string,state:string,enabled:bool} */
	public function read(string $uid): array {
		$this->userConfig->clearCache($uid, false);
		$values = $this->config->getUserValueForUsers(self::APP, self::KEY, [$uid]);
		$raw = $values[$uid] ?? null;
		$revision = hash('sha256', json_encode([$uid, self::MODULE, $raw], JSON_THROW_ON_ERROR));
		$state = ['revision' => $revision, 'state' => 'off', 'enabled' => false];
		if ($raw === null) { return $state; }
		$invalid = ['revision' => $revision, 'state' => 'invalid', 'enabled' => false];
		if (!is_string($raw) || strlen($raw) > 1024) { return $invalid; }
		try {
			$record = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
			if (!is_array($record) || count($record) !== 3 || ($record['version'] ?? null) !== 2
				|| !is_string($record['generation'] ?? null) || !preg_match('/\A[0-9a-f]{32}\z/', $record['generation'])
				|| !is_bool($record['enabled'] ?? null)) { return $invalid; }
			return $record['enabled'] ? ['revision' => $revision, 'state' => 'configured', 'enabled' => true] : $state;
		} catch (\JsonException) {
			return $invalid;
		}
	}

	/** @return array{revision:string,rule:DeckTrustRule}|null */
	public function current(string $uid): ?array {
		try {
			$state = $this->read($uid);
			return $state['enabled'] ? ['revision' => $state['revision'], 'rule' => new DeckTrustRule($uid)] : null;
		} catch (\Throwable) {
			return null;
		}
	}

	/** Compare-and-set; a fresh generation prevents a stale on/off/on edit. */
	public function replace(string $uid, string $expected, bool $enabled, \Closure $beforeWrite): array {
		$lock = 'mcp/collaboration/deck/' . hash('sha256', $uid);
		$this->locks->acquireLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			if (!$this->locks->isLocked($lock, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new \RuntimeException('Lock unavailable');
			}
			$before = $this->read($uid);
			if (!hash_equals($before['revision'], $expected) || ($before['state'] === 'invalid' && $enabled)) {
				throw new \DomainException('Stale or invalid collaboration settings');
			}
			$beforeWrite();
			$raw = json_encode(['version' => 2, 'generation' => bin2hex(random_bytes(16)), 'enabled' => $enabled], JSON_THROW_ON_ERROR);
			$this->config->setUserValue($uid, self::APP, self::KEY, $raw);
			$after = $this->read($uid);
			if ($after !== ['revision' => hash('sha256', json_encode([$uid, self::MODULE, $raw], JSON_THROW_ON_ERROR)),
				'state' => $enabled ? 'configured' : 'off', 'enabled' => $enabled]) {
				throw new \RuntimeException('Cannot verify collaboration settings');
			}
			return $after;
		} finally {
			$this->locks->releaseLock($lock, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
