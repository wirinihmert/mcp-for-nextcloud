<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trust;

use OCA\Mcp\Mcp\Confirmation\DirectWritePolicy;
use OCA\Mcp\Mcp\Confirmation\ExecutionMode;
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;
use OCA\Mcp\Modules\Deck\Integration\{CardStatusGatewayInterface, DeckGatewayInterface, ParentBoards, ScopedDeckGateway};
use OCA\Mcp\Modules\Deck\Presentation\DeckRefusalMessages;
use OCA\Mcp\Platform\Auth\ConnectionIdentity;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;

/**
 * Collaboration on permitted Deck boards for an explicitly enabled user, regardless of board ownership.
 * The ordinary scoped Deck gateway performs the effect. The request-local permit is checked again
 * there, after its normal scope and card protections. Native Deck APIs do not offer an atomic CAS.
 */
final class DeckDirectWrites implements DirectWritePolicy {
	private ?DeckTrustRule $active = null;
	private string $revision = '';
	private ?ConnectionIdentity $connection = null;
	private ?int $board = null;
	private string $tool = '';
	private array $arguments = [];
	private bool $effectStarted = false;

	/** The container is lazy: no Deck services are resolved for other tools or an inactive rule. */
	public function __construct(private DeckTrustStore $store, private ContainerInterface $container, private LoggerInterface $logger) {}

	public function execute(array $definition, array $arguments, array $raw, string $userId, ?ConnectionIdentity $connection, \Closure $execute): ?array {
		$tool = $definition['name'] ?? '';
		if (!ExecutionMode::requested($raw) || ($definition['module'] ?? '') !== 'deck'
			|| ($definition['app'] ?? '') !== 'deck' || !isset(DeckTrustRule::OPERATIONS[$tool])
			|| ($definition['operation'] ?? '') !== DeckTrustRule::OPERATIONS[$tool] || $this->active !== null
			|| !self::simpleArguments($tool, $arguments, $raw)) {
			return null;
		}
		$current = $this->store->current($userId);
		$rule = $current['rule'] ?? null;
		if ($rule === null || !$rule->allows($userId, $connection, $tool)) {
			return null;
		}
		// Ineligible objects and unavailable facts take the existing preview path (which still checks rights).
		try {
			if (($board = $this->eligible($rule, $tool, $arguments)) === null) {
				return null;
			}
		} catch (\Throwable) {
			return null;
		}
		$this->active = $rule;
		$this->connection = $connection;
		$this->board = $board;
		$this->revision = $current['revision'];
		$this->tool = $tool;
		$this->arguments = $arguments;
		$this->effectStarted = false;
		try {
			$result = $execute();
			if ($this->effectStarted && !($result['isError'] ?? false)) {
				// Add a server-produced authorization marker to the original receipt, not a confirmation.
				// Never turn a presentation failure after a possible effect into an error that invites a retry.
				try {
					$data = json_decode($result['content'][0]['text'] ?? '', true, 64, JSON_THROW_ON_ERROR);
					if (is_array($data) && !array_is_list($data) && !($data['requiresConfirmation'] ?? false)) {
						$data['authorizationMode'] = 'direct';
						$result['content'][0]['text'] = ToolResult::encode($data);
					}
				} catch (\Throwable) {
					// The existing receipt remains authoritative.
				}
			}
			return $result;
		} finally {
			$this->active = null;
			$this->connection = null;
			$this->board = null;
			$this->revision = '';
			$this->tool = '';
			$this->arguments = [];
			$this->effectStarted = false;
		}
	}

	/**
	 * The ordinary shared-board confirmation gate may accept only this active, request-local admission.
	 * The scoped gateway still checks the exact object, revision and native rights again before writing.
	 * @param string $tool Handler tool name.
	 * @param string $uid Authenticated actor.
	 * @param array<string,mixed> $arguments The exact validated handler arguments (not a client-supplied permit).
	 * @return bool Whether the same direct operation is currently admitted.
	 */
	public function permitsShared(string $tool, string $uid, array $arguments): bool {
		return $this->active !== null && !$this->effectStarted && $this->active->uid === $uid
			&& $this->tool === $tool && $this->arguments === $arguments;
	}

	/** Reject additional Deck effects during a direct call, even if a future handler adds them. */
	public function denyOtherEffect(): void {
		if ($this->active !== null) {
			throw self::refusal();
		}
	}

	/**
	 * The actual scoped gateway calls this immediately before its native create/update/reorder.
	 * Unknown state, a changed rule, a different object, or a second write all refuse before the native call.
	 */
	public function requireEffect(string $tool, string $userId, ?int $cardId, ?int $stackId): void {
		$rule = $this->active;
		if ($rule === null) {
			return;
		}
		$args = $this->arguments;
		if ($this->effectStarted || $this->tool !== $tool || $userId !== $rule->uid
			|| $cardId !== ($args['cardId'] ?? null) || ($tool !== 'deck_edit_card' && $stackId !== ($args['stackId'] ?? null))) {
			throw self::refusal();
		}
		try {
			$current = $this->store->current($userId);
			if ($current === null || $this->revision !== $current['revision'] || !$current['rule']->allows($userId, $this->connection, $tool) || $this->eligible($rule, $tool, $args, $tool === 'deck_edit_card' ? $stackId : null) !== $this->board) {
				throw self::refusal();
			}
			// Pre-effect audit, no card text, tokens or user-supplied payload. A failed audit refuses the write.
			$this->logger->warning('WIR MCP Deck standing authorization: {tool} on board {board}, grant {grant}', [
				'app' => 'mcp', 'tool' => $tool, 'board' => $this->board, 'grant' => $this->connection?->grantId,
				'uid' => $userId, 'card' => $cardId, 'stack' => $stackId,
			]);
		} catch (\Throwable) {
			throw self::refusal();
		}
		$this->effectStarted = true;
	}


	/** Permit only the exact simple pilot argument shapes, never indirect effects such as labels or assignments. */
	private static function simpleArguments(string $tool, array $args, array $raw): bool {
		$keys = match ($tool) {
			'deck_create_card' => ['execution_mode', 'stackId', 'title', 'description'],
			'deck_edit_card' => ['execution_mode', 'cardId', 'title', 'description', 'lastModified'],
			'deck_move_card' => ['execution_mode', 'cardId', 'stackId', 'expectedStackId', 'lastModified'],
			default => [],
		};
		if ($keys === [] || array_diff(array_keys($raw), $keys) !== []) {
			return false;
		}
		foreach ($tool === 'deck_create_card' ? ['stackId'] : ($tool === 'deck_edit_card' ? ['cardId', 'lastModified'] : ['cardId', 'stackId', 'expectedStackId', 'lastModified']) as $field) {
			if (!is_int($args[$field] ?? null) || $args[$field] < 1) {
				return false;
			}
		}
		return $tool !== 'deck_edit_card' || isset($args['title']) || isset($args['description']);
	}

	/**
	 * Fresh native facts through the existing guarded gateway; also reject cards with any existing assignment.
	 * @param int|null $editStack Stack in the exact card object used by native whole-form update
	 */
	private function eligible(DeckTrustRule $rule, string $tool, array $args, ?int $editStack = null): ?int {
		$uid = $rule->uid;
		$gateway = $this->container->get(DeckGatewayInterface::class);
		if (!$gateway instanceof ScopedDeckGateway || !$gateway->hasDirectGuard($this)) {
			return null;
		}
		$parents = $this->container->get(ParentBoards::class);
		$state = $this->container->get(CardStatusGatewayInterface::class);
		$editableStack = static function (int $stack) use ($uid, $gateway, $parents): ?int {
			// This gateway checks the existing board scope and native EDIT, not ownership alone.
			$gateway->stackOwnership($uid, $stack);
			$board = $parents->ofStack($uid, $stack);
			return $board > 0 && $parents->ofStack($uid, $stack) === $board ? $board : null;
		};
		$destination = $tool === 'deck_edit_card' ? null : $editableStack($args['stackId']);
		if ($tool !== 'deck_edit_card' && $destination === null) {
			return null;
		}
		if ($tool === 'deck_create_card') {
			return $state->admitsSimpleChange($uid, $destination, $args['stackId']) ? $destination : null;
		}
		$id = $args['cardId'];
		// Native EDIT and item protection still apply on received boards.
		$gateway->cardOwnership($uid, $id);
		$board = $gateway->cardBoardId($uid, $id);
		$card = $gateway->cardState($uid, $id);
		$stack = (int)$card->getStackId();
		if ($board === null || (int)$card->getDeletedAt() !== 0 || $card->getArchived() || (int)$card->getLastModified() !== $args['lastModified']
			|| ($editStack !== null && $editStack !== $stack)
			|| ($tool === 'deck_move_card' && ($args['expectedStackId'] !== $stack || $destination !== $board))
			|| $editableStack($stack) !== $board || $gateway->cardAssignments($uid, $id) !== []) {
			return null;
		}
		return $state->admitsSimpleChange($uid, $board, $stack, $tool === 'deck_move_card' ? $args['stackId'] : null) ? $board : null;
	}

	private static function refusal(): DeckRefusalException {
		return new DeckRefusalException(DeckRefusalMessages::errorNotFoundOrForbidden());
	}
}
