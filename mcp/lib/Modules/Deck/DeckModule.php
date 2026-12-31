<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck;

use OCA\Mcp\Mcp\Guide\ToolGuideNote;

/** Publishes Deck through the catalog and delegates its guide and confirmation text. */
final class DeckModule extends \OCA\Mcp\Mcp\Tools\CatalogModule implements \OCA\Mcp\Mcp\Tools\RendersReceiptFields {
	/**
	 * @param \Psr\Container\ContainerInterface $container lazy catalog tool container
	 * @param \OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes $guide unchanged workflow notes
	 */
	public function __construct(\Psr\Container\ContainerInterface $container, private \OCA\Mcp\Modules\Deck\Presentation\DeckGuideNotes $guide) {
		parent::__construct($container);
	}
	/** @return list<class-string<\OCA\Mcp\Mcp\Tools\Tool>> the existing ordered tools */
	public static function catalog(): array {
		return DeckToolCatalog::TOOLS;
	}
	/** @return class-string<DeckRegistration> the existing Deck native boundary */
	public static function registration(): ?string {
		return DeckRegistration::class;
	}
	/** The label receipt is not a card; render its nested label instead of an unavailable UI. */
	public function renderReceiptFields(array $receipt): array {
		$rows = [];
		$add = static function (string $label, string $text) use (&$rows): void {
			$rows[] = ['label' => $label, 'text' => \OCA\Mcp\Mcp\Confirmation\PlanText::inline($text)];
		};
		$label = (array)($receipt['label'] ?? []);
		if (is_string($label['title'] ?? null)) {
			$add(\OCA\Mcp\L10n\Translator::t('Label'), $label['title']);
			if (is_string($label['color'] ?? null)) { $add(\OCA\Mcp\L10n\Translator::t('Color'), '#' . $label['color']); }
			if (is_string($receipt['board'] ?? null)) { $add(\OCA\Mcp\L10n\Translator::t('Board'), $receipt['board']); }
		}
		if (array_key_exists('colorVerified', $receipt)) {
			$add(\OCA\Mcp\L10n\Translator::t('Color'), isset($receipt['observedColor']) ? '#' . $receipt['observedColor'] : '—');
			$add(\OCA\Mcp\L10n\Translator::t('Verified'), $receipt['colorVerified'] ? \OCA\Mcp\L10n\Translator::t('yes') : \OCA\Mcp\L10n\Translator::t('no'));
		}
		if (isset($receipt['verifiedCount'], $receipt['count'])) {
			$add(\OCA\Mcp\L10n\Translator::t('Verified'), (int)$receipt['verifiedCount'] . '/' . (int)$receipt['count']);
			foreach ($receipt['items'] ?? [] as $item) {
				$item = (array)$item;
				$target = isset($item['cardId']) ? \OCA\Mcp\L10n\Translator::t('Card #%s', [(int)$item['cardId']]) : (string)($item['title'] ?? '');
				$status = match ($item['status'] ?? '') {
					'verified' => \OCA\Mcp\L10n\Translator::t('Verified'), 'failed' => \OCA\Mcp\L10n\Translator::t('Failed'), 'uncertain' => \OCA\Mcp\L10n\Translator::t('Uncertain'), default => \OCA\Mcp\L10n\Translator::t('Not attempted'),
				};
				$add($status, $target);
			}
		}
		return $rows;
	}

	/** @return list<string|ToolGuideNote> Deck workflow notes. */
	public function guideNotes(): array {
		return $this->guide->notes();
	}
	/**
	 * @param string $tool registered write tool
	 * @param array<string,mixed> $plan unchanged before/after plan
	 * @return string|null existing confirmation text
	 */
	public function renderPlan(string $tool, array $plan): ?string {
		return (new \OCA\Mcp\Modules\Deck\Presentation\DeckPlans\DeckPlanRenderer())->render($tool, $plan);
	}
}

