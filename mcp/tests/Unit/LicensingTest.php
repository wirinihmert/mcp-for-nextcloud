<?php
/*
 * SPDX-FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>
 * SPDX-License-Identifier: AGPL-3.0-or-later
 */
declare(strict_types=1);

namespace OCA\Mcp\Tests\Unit;

use PHPUnit\Framework\TestCase;

final class LicensingTest extends TestCase {
	/** Only original downstream source files may start with the downstream copyright; retain upstream attribution elsewhere. */
	private const DOWNSTREAM_SOURCES = [
		'Mcp/Confirmation/ModuleDirectWrites.php',
		'Mcp/Confirmation/StandingAuthorizationRefused.php',
		'Mcp/Confirmation/ModuleTrustStore.php',
		'Modules/Deck/Batch/LabelBatch.php',
		'Modules/Deck/Batch/LabelBatchPreview.php',
		'Modules/Deck/Tools/CreateLabels.php',
		'Modules/Deck/Tools/ClassifyCards.php',
		'Modules/Deck/Editing/CardColorChange.php',
		'Controller/DeckTrustController.php',
		'OAuth/Storage/ListedGrantIdentity.php',
		'Modules/Deck/Trust/DeckTrustStore.php',
		'Mcp/Confirmation/DirectWritePolicy.php',
		'Mcp/Confirmation/ExecutionMode.php',
		'Mcp/Confirmation/WriteExecution.php',
		'Modules/Deck/Trust/DeckDirectWrites.php',
		'Modules/Deck/Trust/DeckTrustRule.php',
		'Platform/Auth/ConnectionIdentity.php',
	];

	/** Every library source must declare its copyright and license in its PHP header. */
	public function testEveryLibraryFileHasSpdxHeader(): void {
		$lib = __DIR__ . '/../../lib';
		$files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($lib, \FilesystemIterator::SKIP_DOTS));
		$missing = [];
		foreach ($files as $file) {
			if (!$file->isFile()) {
				continue;
			}
			$relative = substr($file->getPathname(), strlen($lib) + 1);
			if (!self::hasHeader((string)file_get_contents($file->getPathname()), in_array($relative, self::DOWNSTREAM_SOURCES, true))) {
				$missing[] = $file->getPathname();
			}
		}
		$this->assertSame([], $missing, 'Library sources without the SPDX header');
	}

	/** A contributor keeps their own copyright line after ours; ours and the project license stay mandatory. */
	public function testHeaderAcceptsContributorCopyrightOnlyBesidesOursAndTheProjectLicense(): void {
		$ours = ' * ' . 'SPDX-' . 'FileCopyrightText: 2026 Sintax (Jhonatan Jaworski) <contato@sintax.tech>';
		$theirs = ' * ' . 'SPDX-' . 'FileCopyrightText: 2026 Jane Doe <jane@example.invalid>';
		$license = ' * ' . 'SPDX-' . 'License-Identifier: AGPL-3.0-or-later';
		$header = static fn (string ...$lines): string => "<?php\n/*\n" . implode("\n", $lines) . "\n */\ndeclare(strict_types=1);\n";
		$downstream = ' * ' . 'SPDX-' . 'FileCopyrightText: 2026 WIR IN IHMERT e.V.';
		$this->assertTrue(self::hasHeader($header($ours, $license)));
		$this->assertTrue(self::hasHeader($header($ours, $downstream, $license)));
		$this->assertTrue(self::hasHeader($header($downstream, $license), true));
		$this->assertFalse(self::hasHeader($header($downstream, $license)), 'upstream source must retain upstream copyright');
		$this->assertFalse(self::hasHeader($header($theirs, $license), true), 'downstream source must retain downstream copyright');
		$this->assertFalse(self::hasHeader($header($downstream), true), 'downstream license is mandatory');
		$this->assertTrue(self::hasHeader($header($ours, $theirs, $license)));
		$this->assertFalse(self::hasHeader($header($theirs, $license)), 'our copyright comes first');
		$this->assertFalse(self::hasHeader($header($theirs, $ours, $license)), 'our copyright comes first');
		$this->assertFalse(self::hasHeader($header($ours, $theirs)), 'the license is mandatory');
		$this->assertFalse(self::hasHeader($header($ours, $theirs, ' * ' . 'SPDX-' . 'License-Identifier: MIT')), 'only the project license');
		$this->assertFalse(self::hasHeader($header($ours, ' * contributed by Jane', $license)), 'only SPDX copyright lines in between');
	}

	/**
	 * @param string $source a PHP source
	 * @return bool whether it opens with the correct project copyright, any further SPDX copyright lines and the project license
	 */
	private static function hasHeader(string $source, bool $downstream = false): bool {
		// The tag names are split so the REUSE tool does not read this pattern as a header.
		$owner = $downstream ? '2026 WIR IN IHMERT e\.V\.' : '2026 Sintax \(Jhonatan Jaworski\) <contato@sintax\.tech>';
		return preg_match('~\A<\?php\s*/\*\s*\* ' . 'SPDX-' . 'FileCopyrightText: ' . $owner
			. '(?:\s*\* ' . 'SPDX-' . 'FileCopyrightText: \d{4}(?:-\d{4})? [^\r\n]+)*'
			. '\s*\* ' . 'SPDX-' . 'License-Identifier: AGPL-3\.0-or-later\s*\*/~', $source) === 1;
	}
}
