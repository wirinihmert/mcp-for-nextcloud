<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

/** Explicit request for a pre-authorized direct write; it grants no authority by itself. */
final class ExecutionMode {
	public const ARGUMENT = 'execution_mode';
	public const DIRECT = 'direct';
	public const CONFIRM_DESCRIPTION = 'Send true only after showing the plan and obtaining explicit approval for this call. Without confirm=true, the server previews unless explicitly requested direct execution is covered by a standing authorization. An explicit false always requests a preview. Never combine confirm=true with direct mode.';

	/** @return array<string,mixed> */
	public static function property(): array {
		return [
			'type' => 'string',
			'enum' => [self::DIRECT],
			'description' => 'Optional direct execution, only for an action requested by the user and covered by an administrator-configured standing authorization for this OAuth connection and board. Omit confirm when requesting direct execution. If not authorized, the server returns a normal confirmation plan or refusal. Never use to override client approvals, a cancellation, or to retry an ambiguous result.',
		];
	}

	/** @param array<string,mixed> $arguments validated arguments */
	public static function requested(array $arguments): bool {
		return ($arguments[self::ARGUMENT] ?? null) === self::DIRECT && !array_key_exists(WriteGate::CONFIRM, $arguments);
	}
}
