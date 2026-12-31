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

final class CreateLabels implements WriteTool {
	public function __construct(private LabelBatch $batch, private LabelBatchPreview $planner) {}

	public static function definition(): ToolDefinition {
		return new ToolDefinition(LabelBatch::CREATE, 'deck', 'labels',
			'Create up to 60 board labels with optional colors. All targets are preflighted; each native result is read back. Stops at the first failed or uncertain item. No automatic retry.',
			DeckSchema::schema([
				'boardId' => DeckSchema::integer('Board ID.', 1),
				'items' => ['type' => 'array', 'minItems' => 1, 'maxItems' => LabelBatch::MAX_ITEMS, 'items' => DeckSchema::schema([
					'title' => DeckSchema::string('Label title.', 1, 100),
					'color' => DeckSchema::string('Six hexadecimal digits, optionally prefixed by #.', 6, 7),
				], ['title'])],
				'confirm_shared' => DeckSchema::confirmShared(),
				PlanState::ARGUMENT => PlanState::property(),
			], ['boardId', 'items']), 'deck', destructiveHint: false);
	}

	public function preview(array $arguments, ToolContext $context): array {
		return $this->planner->preview(LabelBatch::CREATE, $arguments, $context->userId);
	}

	public function execute(array $arguments, ToolContext $context): array {
		return $this->batch->execute(LabelBatch::CREATE, $arguments, $context->userId);
	}
}
