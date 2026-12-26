<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\tests\Unit\Helper\AiImport;

use OCA\Cookbook\Helper\AiImport\RecipeAssembler;
use OCA\Cookbook\Helper\TextCleanupHelper;
use PHPUnit\Framework\TestCase;

class RecipeAssemblerTest extends TestCase {
	/** Assemble a recipe where each argument is the text of the lines picked for that field */
	private function assemble(array $title, array $ingredients, array $steps, array $servings = []): ?array {
		$lines = [];
		$picks = [];
		foreach (compact('title', 'ingredients', 'steps', 'servings') as $field => $texts) {
			$picks[$field] = [];
			foreach ($texts as $text) {
				$lines[] = $text;
				$picks[$field][] = count($lines);
			}
		}

		return (new RecipeAssembler(new TextCleanupHelper()))->assemble($lines, $picks);
	}

	public function testBuildsRecipe(): void {
		$result = $this->assemble(['## Brot'], ['- 200 g Mehl'], ['- Backen bei 180 °C.']);

		$this->assertSame([
			'name' => 'Brot',
			'recipeIngredient' => ['200 g Mehl'],
			'recipeInstructions' => ['Backen bei 180 °C.'],
		], $result);
	}

	public function testHeadings(): void {
		$result = $this->assemble(
			['Brot'],
			['## Zutaten', '## Teig', '- 200 g Mehl', '## Soße', '- 1 EL Öl', '## Tipps'],
			['## Zubereitung', 'Backen.']
		);

		$this->assertSame(['## Teig', '200 g Mehl', '## Soße', '1 EL Öl'], $result['recipeIngredient']);
		$this->assertSame(['Backen.'], $result['recipeInstructions']);
	}

	public function testSingleLeadingHeadingIsDropped(): void {
		$result = $this->assemble(['Brot'], ['## Zutaten für 4', '- 200 g Mehl'], ['Backen.']);

		$this->assertSame(['200 g Mehl'], $result['recipeIngredient']);
	}

	public function testStepLinesAreNoIngredients(): void {
		$lines = ['Brot', '- Mehl', 'Backen.'];
		$picks = ['title' => [1], 'ingredients' => [2, 3], 'steps' => [3], 'servings' => []];

		$result = (new RecipeAssembler(new TextCleanupHelper()))->assemble($lines, $picks);

		$this->assertSame(['Mehl'], $result['recipeIngredient']);
	}

	public static function dpIncomplete(): array {
		return [
			'no ingredients' => [['Brot'], [], ['Backen.']],
			'only a heading' => [['Brot'], ['## Zutaten'], ['Backen.']],
			'no steps' => [['Brot'], ['Mehl'], []],
			'text would be changed' => [['Brot'], ['Mehl'], ['Backen <5 Minuten bei 200 °C']],
			'title too long' => [[str_repeat('a', 257)], ['Mehl'], ['Backen.']],
		];
	}

	/** @dataProvider dpIncomplete */
	public function testRejected(array $title, array $ingredients, array $steps): void {
		$this->assertNull($this->assemble($title, $ingredients, $steps));
	}

	public static function dpServings(): array {
		return [
			['4 Portionen', 4],
			['Für 4 Portionen, Zubereitung 10 Minuten', 4],
			['Serves 6', 6],
			['Servings: 2', 2],
			['4 Portionen | 30-40 Minuten', 4],
			['70 Minuten', null],
			['4', null],
			['4-6 Portionen', null],
			['4 bis 6 Portionen', null],
			['Serves 4 to 6', null],
			['1,5 Portionen', null],
		];
	}

	/** @dataProvider dpServings */
	public function testServings(string $line, ?int $expected): void {
		$result = $this->assemble(['Brot'], ['Mehl'], ['Backen.'], [$line]);

		$this->assertSame($expected, $result['recipeYield'] ?? null);
	}

	public static function dpAmbiguousServings(): array {
		return [
			['1 2 4 12 Portionen', null],
			['4 a 6 Portionen', null],
			['4 bis maximal 6 Personen', null],
			['4—6 Portionen', null],
			['Portionen: 1 2 4 12', null],
			['Nährwerte pro 1 Portion', null],
			['Calories per 1 serving', null],
			['30 Minuten | 4 Portionen', 4],
		];
	}

	/** @dataProvider dpAmbiguousServings */
	public function testAmbiguousServings(string $line, ?int $expected): void {
		$result = $this->assemble(['Brot'], ['Mehl'], ['Backen.'], [$line]);

		$this->assertSame($expected, $result['recipeYield'] ?? null);
	}

	public static function dpTitlePicks(): array {
		return [
			'first line' => [[1], 'Brot'],
			'heading' => [[2], 'Bauernbrot'],
			'ingredient' => [[3], 'Brot'],
			'nothing' => [[], 'Brot'],
		];
	}

	/** @dataProvider dpTitlePicks */
	public function testTitleIsHeadingOrFirstLine(array $title, string $expected): void {
		$lines = ['Brot', '## Bauernbrot', '- 200 g Mehl', 'Backen.'];
		$picks = ['title' => $title, 'ingredients' => [3], 'steps' => [4], 'servings' => []];

		$result = (new RecipeAssembler(new TextCleanupHelper()))->assemble($lines, $picks);

		$this->assertSame($expected, $result['name']);
	}
}
