<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Trust;

use OCA\Mcp\Platform\Auth\ConnectionIdentity;

/** The Deck collaboration setting never grants access; the authenticated actor and normal policy still apply. */
final readonly class DeckTrustRule {
	public const OPERATIONS = [
		'deck_create_card' => 'create',
		'deck_edit_card' => 'edit',
		'deck_move_card' => 'move',
	];

	public function __construct(public string $uid) {}

	public function allows(string $userId, ?ConnectionIdentity $connection, string $tool): bool {
		return $connection !== null && $userId === $this->uid && $connection->userId === $this->uid
			&& isset(self::OPERATIONS[$tool]);
	}
}
