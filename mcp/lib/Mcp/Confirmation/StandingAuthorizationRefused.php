<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Mcp\Confirmation;

/** A pre-effect refusal, not evidence that an earlier effect in the same call was undone. */
final class StandingAuthorizationRefused extends \RuntimeException {}
