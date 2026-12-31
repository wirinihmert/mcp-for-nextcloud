<?php
/*
 * SPDX-FileCopyrightText: 2026 WIR IN IHMERT e.V.
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Modules\Deck\Editing;

use OCA\Mcp\Modules\Deck\Labels\LabelInput;
use OCA\Mcp\Modules\Deck\Failures\DeckRefusalException;

/** Absent means unchanged; explicit null clears the native color. No additional permission. */
final readonly class CardColorChange {
	public function __construct(public ?string $value) {}

	public static function property(): array {
		return ['type' => ['string', 'null'], 'minLength' => 6, 'maxLength' => 7,
			'description' => 'Card color as six hexadecimal digits, optionally prefixed with #; null resets the color. Omit to keep the default or current color. Requires native Deck card color support (Deck 1.18+).'];
	}

	public static function from(array $arguments): ?self {
		return array_key_exists('color', $arguments) ? new self(LabelInput::color($arguments['color'])) : null;
	}

	/** Native API compatibility: reject before invoking any method that cannot persist color. */
	public function requireNative(string|object $service, string $method): void {
		$parameters = array_map(static fn (\ReflectionParameter $p): string => $p->getName(),
			(new \ReflectionMethod($service, $method))->getParameters());
		$tail = $method === 'create' ? ['startdate', 'color'] : ['done', 'startdate', 'color'];
		$offset = $method === 'create' ? 7 : 10;
		if (array_slice($parameters, $offset, count($tail)) !== $tail) {
			throw new DeckRefusalException('Card colors are not supported by this Deck version.');
		}
	}
}
