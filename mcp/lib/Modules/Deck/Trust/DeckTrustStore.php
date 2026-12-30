<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trust;

use OCP\IAppConfig;
use OCP\Lock\ILockingProvider;

/** One installation-wide pilot rule, stored in the existing Nextcloud app configuration. */
final class DeckTrustStore {
	public const APP = 'mcp';
	public const KEY = 'wir_deck_trust';
	private const LOCK = 'mcp/deck/trust-settings';

	public function __construct(private IAppConfig $config, private ILockingProvider $locks) {}

	/** @return array{revision:string, state:string, rule:?array} Read afresh; invalid values never authorize. */
	public function read(): array {
		$this->config->clearCache(false);
		if (!$this->config->hasKey(self::APP, self::KEY, null)) {
			return ['revision' => hash('sha256', 'absent'), 'state' => 'off', 'rule' => null];
		}
		$raw = $this->config->getValueString(self::APP, self::KEY, '', false);
		$revision = hash('sha256', 'record:' . $raw);
		$invalid = ['revision' => $revision, 'state' => 'invalid', 'rule' => null];
		if (strlen($raw) > 8192) { return $invalid; }
		try {
			$record = json_decode($raw, true, 12, JSON_THROW_ON_ERROR);
			if (!is_array($record) || count($record) !== 3 || ($record['version'] ?? null) !== 1
				|| !is_string($record['generation'] ?? null) || !preg_match('/\A[0-9a-f]{32}\z/', $record['generation'])
				|| !array_key_exists('rule', $record)) { return $invalid; }
			if ($record['rule'] === null) { return ['revision' => $revision, 'state' => 'off', 'rule' => null]; }
			$rule = DeckTrustRule::parse(json_encode($record['rule'], JSON_THROW_ON_ERROR));
			return $rule === null ? $invalid : ['revision' => $revision, 'state' => 'configured', 'rule' => $rule->data()];
		} catch (\JsonException) {
			return $invalid;
		}
	}

	/** Refuse an unreadable or malformed rule, with no legacy system-config fallback.
	 * @return array{revision:string,rule:DeckTrustRule}|null
	 */
	public function current(): ?array {
		try {
			$state = $this->read();
			$rule = $state['state'] === 'configured' ? DeckTrustRule::parse(json_encode($state['rule'], JSON_THROW_ON_ERROR)) : null;
			return $rule === null ? null : ['revision' => $state['revision'], 'rule' => $rule];
		} catch (\Throwable) {
			return null;
		}
	}

	/**
	 * Serialize administrative edits and compare a fresh revision. A new random generation prevents an old
	 * browser tab from reactivating a rule even after off -> enabled -> off. No storage change on a stale edit.
	 * @param \Closure():?DeckTrustRule $desired Checked under the mutex, when the expected revision is current.
	 * @return array{revision:string,state:string,rule:?array}
	 */
	public function replace(string $expected, \Closure $desired): array {
		$this->locks->acquireLock(self::LOCK, ILockingProvider::LOCK_EXCLUSIVE);
		try {
			if (!$this->locks->isLocked(self::LOCK, ILockingProvider::LOCK_EXCLUSIVE)) {
				throw new \RuntimeException('Lock unavailable');
			}
			$before = $this->read();
			if (!hash_equals($before['revision'], $expected)) { throw new \DomainException('Stale trust settings'); }
			$rule = $desired();
			if ($before['state'] === 'invalid' && $rule !== null) { throw new \DomainException('Disable invalid rule first'); }
			if ($rule !== null && $before['rule'] !== null) {
				$existing = DeckTrustRule::parse(json_encode($before['rule'], JSON_THROW_ON_ERROR));
				if ($existing === null || !$rule->connection->matches($existing->connection)) { throw new \DomainException('Disable existing rule first'); }
			}
			$data = $rule?->data();
			$raw = json_encode(['version' => 1, 'generation' => bin2hex(random_bytes(16)), 'rule' => $data], JSON_THROW_ON_ERROR);
			$this->config->setValueString(self::APP, self::KEY, $raw, false);
			$after = $this->read();
			$expectedState = $rule === null ? 'off' : 'configured';
			if ($after !== ['revision' => hash('sha256', 'record:' . $raw), 'state' => $expectedState, 'rule' => $data]) {
				throw new \RuntimeException('Cannot verify trust settings');
			}
			return $after;
		} finally {
			$this->locks->releaseLock(self::LOCK, ILockingProvider::LOCK_EXCLUSIVE);
		}
	}
}
