<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

use InvalidArgumentException;
use OCA\Mcp\Mcp\Tools\{CatalogModule, ToolModule};
use OCA\Mcp\Platform\Auth\ConnectionIdentity;

/** Dispatch only after ToolRegistry has checked all grants, capabilities and argument types. */
final class WriteExecution {
	/**
	 * @param array<string,mixed> $definition
	 * @param array<string,mixed> $arguments validated arguments
	 * @param array<string,mixed> $raw arguments before defaults
	 * @return array{array<string,mixed>,bool} result and whether the result is a preview
	 */
	public static function run(ToolModule $module, array $definition, array $arguments, array $raw,
		string $userId, bool $chatApps, bool $compactChatApps, ?ConnectionIdentity $connection, ?DirectWritePolicy $directWrites): array {
		if (isset($arguments[ExecutionMode::ARGUMENT]) && WriteGate::confirmed($arguments)) {
			throw new InvalidArgumentException('Use either direct execution or confirmation, not both.');
		}
		$directRequested = ExecutionMode::requested($arguments);
		unset($arguments[ExecutionMode::ARGUMENT]);
		$name = $definition['name'];
		$execute = static fn (): array => $module instanceof CatalogModule
			? $module->call($name, $arguments, $userId, $chatApps) : $module->call($name, $arguments, $userId);
		if (WriteGate::isWrite($definition) && !WriteGate::confirmed($arguments)) {
			$result = $directRequested ? $directWrites?->execute($definition, $arguments, $raw, $userId, $connection, $execute) : null;
			if ($result === null) {
				$plan = WriteGate::plan($module, $definition, $arguments, $userId);
				return [PlanRenderer::result($module, $name, $plan, $chatApps, $compactChatApps), true];
			}
			return [$result, false];
		}
		return [$execute(), false];
	}
}
