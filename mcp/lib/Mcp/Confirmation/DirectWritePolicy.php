<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use OCA\Mcp\Platform\Auth\ConnectionIdentity;

/** An explicit server-side standing authorization; never a client approval or a grant of access. */
interface DirectWritePolicy {
	/**
	 * Called only after all normal tool and argument permission checks and schema validation.
	 * @param array<string,mixed> $definition
	 * @param array<string,mixed> $arguments validated arguments
	 * @param array<string,mixed> $raw arguments before defaults
	 * @param \Closure(bool=,?\Closure=):array<string,mixed> $execute ordinary module execution; true binds an internally confirmed fresh server plan (not a client approval)
	 * @return array<string,mixed>|null null means continue with the normal preview, with no effects
	 */
	public function execute(array $definition, array $arguments, array $raw, string $userId, ?ConnectionIdentity $connection, \Closure $execute): ?array;
}

