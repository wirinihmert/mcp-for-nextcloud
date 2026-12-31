<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Tools;

use OCA\Mcp\Modules\Deck\Batch\{LabelBatch, LabelBatchPreview};
use OCA\Mcp\Modules\Deck\Presentation\DeckSchema;
use OCA\Mcp\Mcp\Confirmation\PlanState;
use OCA\Mcp\Mcp\Tools\{ToolContext, ToolDefinition, WriteTool};

final class ClassifyCards implements WriteTool {
	public function __construct(private LabelBatch $batch, private LabelBatchPreview $planner) {}

	public static function definition(): ToolDefinition {
		return new ToolDefinition(LabelBatch::CLASSIFY, 'deck', 'edit',
			'Change add/remove label IDs on up to 60 distinct cards, preserving every other label; at most 300 requested associations per batch. Every item uses the usual card scope and native EDIT checks. Stops on a failed or uncertain item.',
			DeckSchema::schema([
				'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => LabelBatch::MAX_ITEMS, 'items' => DeckSchema::schema([
					'cardId' => DeckSchema::integer('Card ID.', 1),
					'add' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'integer', 'minimum' => 1]],
					'remove' => ['type' => 'array', 'maxItems' => 100, 'items' => ['type' => 'integer', 'minimum' => 1]],
				], ['cardId'])],
				'confirm_shared' => DeckSchema::confirmShared(),
				PlanState::ARGUMENT => PlanState::property(),
			], ['items']), 'deck', destructiveHint: true);
	}

	public function preview(array $arguments, ToolContext $context): array {
		return $this->planner->preview(LabelBatch::CLASSIFY, $arguments, $context->userId);
	}

	public function execute(array $arguments, ToolContext $context): array {
		return $this->batch->execute(LabelBatch::CLASSIFY, $arguments, $context->userId);
	}
}
