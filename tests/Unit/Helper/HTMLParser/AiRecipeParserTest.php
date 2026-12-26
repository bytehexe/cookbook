<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\tests\Unit\Helper\HTMLParser;

use OCA\Cookbook\Exception\AiImportException;
use OCA\Cookbook\Exception\HtmlParsingException;
use OCA\Cookbook\Helper\AiImport\AnswerReader;
use OCA\Cookbook\Helper\AiImport\PageTextExtractor;
use OCA\Cookbook\Helper\AiImport\RecipeAssembler;
use OCA\Cookbook\Helper\HTMLParser\AiRecipeParser;
use OCA\Cookbook\Helper\TextCleanupHelper;
use OCA\Cookbook\Service\AiTextService;
use OCP\IL10N;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

class AiRecipeParserTest extends TestCase {
	private const PAGE = '<head><meta property="og:image" content="https://example.com/a.jpg"></head>'
		. '<body><h1>Grießbrei</h1><p>Für 2 Portionen</p><ul><li>500 ml Milch</li><li>60 g Grieß</li></ul>'
		. '<p>Milch aufkochen und Grieß einrühren.</p></body>';

	/** @var AiTextService|MockObject */
	private $ai;
	private AiRecipeParser $sut;

	protected function setUp(): void {
		parent::setUp();

		$this->ai = $this->createMock(AiTextService::class);
		$l = $this->createStub(IL10N::class);
		$l->method('t')->willReturnArgument(0);

		$this->sut = new AiRecipeParser(
			$l,
			$this->createStub(LoggerInterface::class),
			new PageTextExtractor(),
			new AnswerReader(),
			new RecipeAssembler(new TextCleanupHelper()),
			$this->ai,
		);
	}

	private function document(string $html): \DOMDocument {
		$dom = new \DOMDocument();
		libxml_use_internal_errors(true);
		$dom->loadHTML('<?xml encoding="UTF-8">' . $html);
		libxml_clear_errors();
		return $dom;
	}

	public function testParse(): void {
		$this->ai->expects($this->once())->method('generate')
			->willReturnCallback(function (string $prompt) {
				$this->assertStringContainsString("PAGE TEXT:\n1: Grießbrei\n2: ## Grießbrei\n", $prompt);
				$this->assertStringNotContainsString('TIME:', $prompt);
				return "RECIPE: yes\nTITLE: 1\nINGREDIENTS: 4-5\nSTEPS: 6\nSERVINGS: 3";
			});

		$this->assertEquals([
			'@context' => 'http://schema.org',
			'@type' => 'Recipe',
			'name' => 'Grießbrei',
			'recipeIngredient' => ['500 ml Milch', '60 g Grieß'],
			'recipeInstructions' => ['Milch aufkochen und Grieß einrühren.'],
			'recipeYield' => 2,
			'image' => 'https://example.com/a.jpg',
			'keywords' => 'AI import',
		], $this->sut->parse($this->document(self::PAGE)));
	}

	public function testEmptyDocument(): void {
		$this->ai->expects($this->never())->method('generate');

		$this->expectException(HtmlParsingException::class);
		$this->sut->parse(new \DOMDocument());
	}

	public function testPageTooLong(): void {
		$this->ai->expects($this->never())->method('generate');

		$this->expectException(AiImportException::class);
		$this->expectExceptionMessage('The page is too long for the AI import.');
		$this->sut->parse($this->document('<p>' . str_repeat('ü', 40001) . '</p>'));
	}

	public static function dpBadAnswers(): array {
		return [
			'no recipe' => ['RECIPE: no', HtmlParsingException::class],
			'incomplete' => ["RECIPE: yes\nTITLE: 1", HtmlParsingException::class],
			'unreadable' => ['I cannot help.', AiImportException::class],
		];
	}

	/** @dataProvider dpBadAnswers */
	public function testBadAnswers(string $answer, string $exception): void {
		$this->ai->method('generate')->willReturn($answer);

		$this->expectException($exception);
		$this->sut->parse($this->document(self::PAGE));
	}
}
