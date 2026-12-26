<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\tests\Unit\Helper\AiImport;

use OCA\Cookbook\Helper\AiImport\PageTextExtractor;
use PHPUnit\Framework\TestCase;

class PageTextExtractorTest extends TestCase {
	private PageTextExtractor $sut;

	protected function setUp(): void {
		parent::setUp();
		$this->sut = new PageTextExtractor();
	}

	private function document(string $html): \DOMDocument {
		$dom = new \DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
		libxml_clear_errors();
		return $dom;
	}

	public function testKeepsStructure(): void {
		$dom = $this->document('<article><h1>Müsli</h1><ul><li>½ Apfel</li></ul><p>Rühren. Kühlen.</p></article>');

		$this->assertSame(['Müsli', '## Müsli', '- ½ Apfel', 'Rühren. Kühlen.'], $this->sut->getLines($dom));
	}

	public function testTitleOutsideMainIsFirstLine(): void {
		$dom = $this->document('<body><h1>Suppe</h1><main><p>Kochen.</p></main></body>');

		$this->assertSame(['Suppe', 'Kochen.'], $this->sut->getLines($dom));
	}

	public function testDropsNoise(): void {
		$dom = $this->document('<body><p>Ein langer Absatz mit dem eigentlichen Rezepttext, der bleibt.</p>'
			. '<script>var a;</script><nav>Menue</nav><footer>Impressum</footer><aside>Werbung</aside>'
			. '<div class="comments">Toll</div><div id="cookie-banner">Kekse</div></body>');

		$this->assertSame(['Ein langer Absatz mit dem eigentlichen Rezepttext, der bleibt.'], $this->sut->getLines($dom));
	}

	public function testKeepsLargeWrappers(): void {
		$dom = $this->document('<body><div class="has-sidebar"><form><p>Alles steht hier.</p></form></div></body>');

		$this->assertSame(['Alles steht hier.'], $this->sut->getLines($dom));
	}

	public function testSeparatesSuperscriptFractions(): void {
		$dom = $this->document('<ul><li>1<sup>1</sup>/<sub>2</sub> TL Salz</li></ul>');

		$this->assertSame(['- 1 1/2 TL Salz'], $this->sut->getLines($dom));
	}

	public function testDoesNotModifyDocument(): void {
		$dom = $this->document('<body><nav>Menue</nav><p>1<sup>1</sup>/2 Text</p></body>');
		$before = $dom->saveHTML();

		$this->sut->getLines($dom);

		$this->assertSame($before, $dom->saveHTML());
	}

	public function testEmptyDocument(): void {
		$this->assertSame([], $this->sut->getLines(new \DOMDocument()));
	}

	public function testImage(): void {
		$dom = $this->document('<head><meta property="og:image" content="https://example.com/a.jpg"></head><body></body>');

		$this->assertSame('https://example.com/a.jpg', $this->sut->getImage($dom));
		$this->assertSame('', $this->sut->getImage($this->document('<p>x</p>')));
	}

	public static function dpDigitBoundaries(): array {
		return [
			'adjacent spans' => ['<p><span>1</span><span>1/2</span> TL Salz</p>', '1 1/2 TL Salz'],
			'sup and sub' => ['<p><sup>1</sup><sub>2</sub> TL</p>', '1/2 TL'],
			'mathml' => ['<p><math><mn>1</mn><mfrac><mn>1</mn><mn>2</mn></mfrac></math> cup</p>', '1 1/2 cup'],
			'indented mathml' => ["<p><math><mn>1</mn>\n <mfrac>\n  <mn>1</mn>\n  <mn>2</mn>\n </mfrac></math> cup</p>", '1 1/2 cup'],
			'comment inside a number' => ['<p>1<!-- -->00 g</p>', '100 g'],
		];
	}

	/** @dataProvider dpDigitBoundaries */
	public function testKeepsNumbersApart(string $html, string $expected): void {
		$this->assertSame([$expected], $this->sut->getLines($this->document($html)));
	}

	public function testSeparatesBlockElements(): void {
		$dom = $this->document('<body><label>200 g Mehl</label><label>2 Eier</label><pre>Kneten.
Backen.</pre></body>');

		$this->assertSame(['200 g Mehl', '2 Eier', 'Kneten.', 'Backen.'], $this->sut->getLines($dom));
	}

	public function testTitleKeepsWordsAndNumbersApart(): void {
		$dom = $this->document('<body><h1>Omas<br>Kuchen mit 1<sup>1</sup>/2 Eiern</h1></body>');

		$this->assertSame('Omas Kuchen mit 1 1/2 Eiern', $this->sut->getLines($dom)[0]);
	}

	public function testKeepsSmallFormsWithoutControls(): void {
		$dom = $this->document('<body><p>Eine sehr lange Einleitung, die viel länger ist als die Zutatenliste darunter.</p>'
			. '<form class="servings-form"><select><option>1</option><option>12</option></select><textarea>x</textarea>'
			. '<ul><li>Mehl</li></ul></form></body>');

		$this->assertSame(['Eine sehr lange Einleitung, die viel länger ist als die Zutatenliste darunter.', '- Mehl'], $this->sut->getLines($dom));
	}

	public function testDropsLargeCommentSections(): void {
		$dom = $this->document('<body><p>Mehl.</p><div id="comments">'
			. str_repeat('<article class="comment-body">Sehr lecker!</article>', 20) . '</div></body>');

		$this->assertSame(['Mehl.'], $this->sut->getLines($dom));
	}

	public function testKeepsWrapperMarkedAsHavingComments(): void {
		$dom = $this->document('<body><div class="post has-comments"><p>Alles steht hier.</p></div></body>');

		$this->assertSame(['Alles steht hier.'], $this->sut->getLines($dom));
	}

	public function testPageWithoutBody(): void {
		$this->assertSame([], $this->sut->getLines($this->document('<html><head><title>T</title></head></html>')));
	}
}
