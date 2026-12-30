<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Platform\Auth;

/** Non-secret identity of an authenticated OAuth grant, stable across token rotation. */
final readonly class ConnectionIdentity {
	public function __construct(
		public string $userId,
		public string $clientId,
		public int $grantId,
		public int $createdAt,
	) {}
	public function matches(self $other): bool {
		return $this->userId === $other->userId && $this->clientId === $other->clientId
			&& $this->grantId === $other->grantId && $this->createdAt === $other->createdAt;
	}
}
