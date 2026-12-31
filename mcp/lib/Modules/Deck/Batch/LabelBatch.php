<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Batch;

use OCA\Mcp\Modules\Deck\DeckExecutionContext;
use OCA\Mcp\Modules\Deck\Labels\{CreateLabelHandler, CreateLabelPreview, LabelInput};
use OCA\Mcp\Modules\Deck\Editing\{CardLabelChanges, EditCardLabelsHandler, EditCardLabelsPreview};
use OCA\Mcp\Mcp\Confirmation\{PlanChanged, PlanState};
use OCA\Mcp\Mcp\Tools\Results\ToolResult;
use OCA\Mcp\Mcp\Tools\Validation\ArgumentValidationException;
use OCA\Mcp\Modules\Deck\Integration\DeckErrors;

/** A bounded, sequential batch of existing single-item operations, with fresh admission and observed receipts. */
final class LabelBatch {
	public const CREATE = 'deck_create_labels';
	public const CLASSIFY = 'deck_classify_cards';
	public const MAX_ITEMS = 60;
	public const MAX_CHANGES = 300;

	public function __construct(private DeckExecutionContext $context) {}

	/** All items must be valid and readable/editable at preflight. There is no write in this method. */
	public function preview(string $tool, array $arguments, string $uid): array {
		if (!in_array($tool, [self::CREATE, self::CLASSIFY], true) || !is_array($arguments['items'] ?? null)
			|| !array_is_list($arguments['items']) || count($arguments['items']) < 1 || count($arguments['items']) > self::MAX_ITEMS) {
			throw new ArgumentValidationException('Invalid argument: items', 'items', 'One to 60 items are required.');
		}
		$items = [];
		$seen = [];
		$shared = [];
		$changes = 0;
		foreach ($arguments['items'] as $item) {
			if ($tool === self::CREATE) {
				$input = ['boardId' => $arguments['boardId'], 'title' => LabelInput::title($item['title'])];
				if (isset($item['color'])) { $input['color'] = LabelInput::color($item['color']); }
				$key = mb_strtolower($input['title']);
				$plan = (new CreateLabelPreview($this->context))->plan($input, $uid);
			} else {
				$input = ['cardId' => $item['cardId']] + CardLabelChanges::parse($item);
				$key = $input['cardId'];
				$changes += count($input['add']) + count($input['remove']);
				$plan = (new EditCardLabelsPreview($this->context))->plan($input, $uid);
			}
			if (isset($seen[$key]) || $changes > self::MAX_CHANGES) {
				throw new ArgumentValidationException('Invalid argument: items', 'items', 'Unique targets and at most 300 label changes per batch required.');
			}
			$seen[$key] = true;
			$items[] = ['input' => $input, 'plan' => $plan];
			foreach ($plan['shared'] ?? [] as $board) { $shared[] = $board; }
		}
		$plan = ['action' => $tool, 'count' => count($items), 'items' => $items, 'shared' => $shared,
			'message' => 'All targets are checked before writing. Writes are sequential, not atomic. A failed or uncertain item stops the batch; inspect its result and the unattempted items before retrying.'];
		// Sign the normalized effect arguments and each single-item HMAC.
		return $plan + [PlanState::ARGUMENT => $this->context->planState()->of($tool, $uid, $plan)];
	}

	public function execute(string $tool, array $arguments, string $uid): array {
		$plan = $this->preview($tool, $arguments, $uid);
		PlanState::require($arguments);
		if (!PlanState::matches($plan[PlanState::ARGUMENT], $arguments)
			|| ($plan['shared'] !== [] && ($arguments['confirm_shared'] ?? false) !== true)) {
			throw new PlanChanged($plan);
		}
		$results = [];
		$stopped = false;
		$verified = 0;
		foreach ($plan['items'] as $index => $item) {
			$input = $item['input'];
			$identity = $tool === self::CREATE ? ['title' => $input['title']] : ['cardId' => $input['cardId']];
			if ($stopped) {
				$results[] = ['index' => $index, 'status' => 'not_attempted'] + $identity;
				continue;
			}
			try {
				// Single handlers recompute their own plan and check their native permissions. Never change
				// the approved per-item fingerprint, even when earlier items have already succeeded.
				$single = $this->context->execute($tool === self::CREATE ? CreateLabelHandler::TOOL : EditCardLabelsHandler::TOOL,
					$input + ['confirm' => true, 'confirm_shared' => ($arguments['confirm_shared'] ?? false) === true,
						PlanState::ARGUMENT => $item['plan'][PlanState::ARGUMENT]], $uid);
				$payload = json_decode($single['content'][0]['text'] ?? '', true);
				if (($single['isError'] ?? false) === true) {
					$results[] = ['index' => $index, 'status' => 'failed', 'message' => $single['content'][0]['text'] ?? 'Write refused.'] + $identity;
					$stopped = true;
					continue;
				}
				$observed = is_array($payload) && ($payload['confirmed'] ?? null) === true
					&& $this->verify($tool, $uid, $item, $payload);
				$status = $observed ? 'verified' : 'uncertain';
				$results[] = ['index' => $index, 'status' => $status, 'receipt' => is_array($payload) ? array_intersect_key($payload, array_flip(['confirmed', 'partial', 'label', 'board', 'changed', 'labels', 'labelsCurrent', 'lastObservedLabels', 'added', 'removed', 'applied', 'pending', 'warnings', 'message'])) : null] + $identity;
				if ($observed) { $verified++; } else { $stopped = true; }
			} catch (PlanChanged $error) {
				$results[] = ['index' => $index, 'status' => 'failed', 'message' => 'The item changed before the write.'] + $identity;
				$stopped = true;
			} catch (\Throwable $error) {
				// A failure after a possible effect cannot authorize a duplicate attempt.
				$results[] = ['index' => $index, 'status' => 'uncertain', 'message' => DeckErrors::messageFor($error)] + $identity;
				$stopped = true;
			}
		}
		return ToolResult::json(['confirmed' => $verified === count($results), 'partial' => $verified !== count($results),
			'count' => count($results), 'verifiedCount' => $verified, 'items' => $results,
			'message' => $stopped ? 'Batch stopped. Inspect uncertain and unattempted items before retrying.' : 'All requested items verified against Deck.']);
	}

	private function verify(string $tool, string $uid, array $item, array $payload): bool {
		$input = $item['input'];
		if ($tool === self::CREATE) {
			$id = $payload['label']['id'] ?? null;
			if (!is_int($id) || $id < 1) { return false; }
			$catalogState = $this->context->gateway()->boardLabels()->boardLabelState($uid, $input['boardId']);
			if ($catalogState['boardId'] !== $input['boardId']) { return false; }
			$catalog = $catalogState['labels'];
			foreach ($catalog as $label) {
				if ($label['id'] === $id && $label['title'] === $input['title']
					&& $label['color'] === $item['plan']['label']['color']) { return true; }
			}
			return false;
		}
		$state = $this->context->gateway()->cardLabelState($uid, $input['cardId'], CardLabelChanges::requested($input));
		$actual = array_column($state['labels'], 'id');
		$expected = array_column($item['plan']['after'], 'id');
		sort($actual);
		sort($expected);
		return $actual === $expected;
	}
}
