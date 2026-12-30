<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trust;

use OCA\Mcp\Platform\Auth\ConnectionIdentity;

/** One explicit pilot rule. Unknown fields, wildcards, coercion and partial configuration are refused. */
final readonly class DeckTrustRule {
	public const OPERATIONS = [
		'deck_create_card' => 'create',
		'deck_edit_card' => 'edit',
		'deck_move_card' => 'move',
	];

	/** @param list<string> $tools */
	private function __construct(public ConnectionIdentity $connection, public int $boardId, public array $tools) {}

	public static function parse(mixed $value): ?self {
		if (!is_string($value) || $value === '' || strlen($value) > 4096) {
			return null;
		}
		try {
			$row = json_decode($value, true, 8, JSON_THROW_ON_ERROR);
		} catch (\JsonException) {
			return null;
		}
		$keys = ['uid', 'clientId', 'grantId', 'createdAt', 'boardId', 'tools'];
		if (!is_array($row) || count($row) !== count($keys) || array_diff($keys, array_keys($row)) !== []) {
			return null;
		}
		foreach (['uid', 'clientId'] as $key) {
			if (!is_string($row[$key]) || trim($row[$key]) === '' || $row[$key] === '*') {
				return null;
			}
		}
		foreach (['grantId', 'createdAt', 'boardId'] as $key) {
			if (!is_int($row[$key]) || $row[$key] < 1) {
				return null;
			}
		}
		$tools = $row['tools'];
		if (!is_array($tools) || !array_is_list($tools) || $tools === [] || count($tools) > count(self::OPERATIONS)) {
			return null;
		}
		foreach ($tools as $tool) {
			if (!is_string($tool) || !isset(self::OPERATIONS[$tool])) {
				return null;
			}
		}
		if (count(array_unique($tools)) !== count($tools)) {
			return null;
		}
		return new self(new ConnectionIdentity($row['uid'], $row['clientId'], $row['grantId'], $row['createdAt']), $row['boardId'], $tools);
	}

	/** @return array{uid:string,clientId:string,grantId:int,createdAt:int,boardId:int,tools:list<string>} */
	public function data(): array {
		return ['uid' => $this->connection->userId, 'clientId' => $this->connection->clientId,
			'grantId' => $this->connection->grantId, 'createdAt' => $this->connection->createdAt,
			'boardId' => $this->boardId, 'tools' => $this->tools];
	}

	public function matches(?self $other): bool {
		return $other !== null && $this->connection->matches($other->connection)
			&& $this->boardId === $other->boardId && $this->tools === $other->tools;
	}

	public function allows(string $userId, ?ConnectionIdentity $connection, string $tool): bool {
		return $connection !== null && $userId === $this->connection->userId
			&& $connection->matches($this->connection) && in_array($tool, $this->tools, true);
	}
}
