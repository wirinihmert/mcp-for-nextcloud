<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Access\Grants\GrantPolicy;
use OCA\Mcp\Mcp\Tools\ArgumentGrants;
use OCA\Mcp\Mcp\Tools\Discovery\ToolAccess;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Platform\Auth\ConnectionIdentity;
use Psr\Log\LoggerInterface;

/** Request-local, module-wide standing authorization. Never grants a tool or a native permission. */
final class ModuleDirectWrites implements DirectWritePolicy {
	private ?array $active = null;

	public function __construct(private ModuleTrustStore $store, private LoggerInterface $logger,
		private ToolAccess $access, private GrantPolicy $grants) {}

	public function execute(array $definition, array $arguments, array $raw, string $userId, ?ConnectionIdentity $connection, \Closure $execute): ?array {
		$module = $definition['module'] ?? '';
		if (!ExecutionMode::requested($raw) || !ModuleTrustStore::supports($module)
			|| !WriteGate::isWrite($definition) || $connection === null || $connection->userId !== $userId
			|| ($raw['confirm_shared'] ?? null) === false || $this->active !== null) {
			return null;
		}
		$current = $this->store->current($userId, $module);
		if ($current === null) { return null; }
		$this->active = ['uid' => $userId, 'module' => $module, 'revision' => $current['revision'],
			'connection' => $connection, 'definition' => $definition, 'raw' => $raw];
		try {
			$this->check($module, $userId);
			$result = $execute(true, fn () => $this->check($module, $userId));
			if (!($result['isError'] ?? false)) {
				// Add provenance without changing the existing outcome or suppressing partial/unknown results.
				try {
					$data = json_decode($result['content'][0]['text'] ?? '', true, 64, JSON_THROW_ON_ERROR);
					if (is_array($data) && !array_is_list($data)
						&& !($data['requiresConfirmation'] ?? false) && !($data['requiresSharedConfirmation'] ?? false)) {
						$data['authorizationMode'] = 'direct';
						$result['content'][0]['text'] = ToolResult::encode($data);
						if (isset($result['structuredContent']) && is_array($result['structuredContent'])) {
							$result['structuredContent']['authorizationMode'] = 'direct';
						}
					}
				} catch (\Throwable) { /* The original result remains authoritative. */ }
			}
			return $result;
		} finally {
			$this->active = null;
		}
	}

	/** Call at each module effect boundary. Non-direct calls retain their normal confirmation path. */
	public function beforeEffect(string $module, string $uid): void {
		if ($this->active === null) { return; }
		$this->check($module, $uid);
		try {
			$this->logger->warning('WIR MCP module standing authorization: {module}/{tool}, grant {grant}', [
				'app' => 'mcp', 'uid' => $uid, 'module' => $module,
				'tool' => $this->active['definition']['name'], 'grant' => $this->active['connection']->grantId,
			]);
		} catch (\Throwable) {
			throw new StandingAuthorizationRefused('Standing authorization audit unavailable');
		}
	}

	private function check(string $module, string $uid): void {
		$active = $this->active;
		if ($active === null || $active['uid'] !== $uid || $active['module'] !== $module
			|| $active['connection']->userId !== $uid) {
			throw new StandingAuthorizationRefused('Standing authorization context mismatch');
		}
		try {
			$state = $this->store->current($uid, $module);
			if ($state === null || !hash_equals($active['revision'], $state['revision'])
				|| !$this->access->allowed($active['definition'], $uid)
				|| ArgumentGrants::refusal($this->grants, $active['definition'], $active['raw'], $uid) !== null) {
				throw new StandingAuthorizationRefused('Standing authorization no longer available');
			}
		} catch (\Throwable) {
			throw new StandingAuthorizationRefused('Standing authorization no longer available');
		}
	}
}
