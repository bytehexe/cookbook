<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\tests\Unit\Helper\AiImport;

use OCA\Cookbook\Helper\AiImport\AnswerReader;
use PHPUnit\Framework\TestCase;

class AnswerReaderTest extends TestCase {
	private function read(string $answer): ?array {
		return (new AnswerReader())->read($answer, 20);
	}

	public function testReadsNumbersAndRanges(): void {
		$answer = "RECIPE: yes\nTITLE: 2\nINGREDIENTS: 4-6, 8, 5\nSTEPS: 10–12\nSERVINGS: none\nTIME: 3";

		$this->assertSame([
			'isRecipe' => true,
			'title' => [2],
			'ingredients' => [4, 5, 6, 8],
			'steps' => [10, 11, 12],
			'servings' => [],
		], $this->read($answer));
	}

	public function testToleratesMarkdownAndWords(): void {
		$result = $this->read("**RECIPE:** Yes\n- **TITLE:** line 2");

		$this->assertTrue($result['isRecipe']);
		$this->assertSame([2], $result['title']);
	}

	public function testNoRecipe(): void {
		$result = $this->read('RECIPE: no');

		$this->assertFalse($result['isRecipe']);
		$this->assertSame([], $result['ingredients']);
	}

	public static function dpIngredients(): array {
		return [
			'huge range' => ['18-999999999999999999999', [18, 19, 20]],
			'reversed, zero, out of range' => ['9-3, 0, 25', []],
			'value on next lines' => ["\n5-7\n9", [5, 6, 7, 9]],
			'prose afterwards' => ["5\nI skipped 2 ads.", [5]],
		];
	}

	/** @dataProvider dpIngredients */
	public function testRanges(string $value, array $expected): void {
		$this->assertSame($expected, $this->read("RECIPE: yes\nINGREDIENTS: $value")['ingredients']);
	}

	public function testUnreadable(): void {
		$this->assertNull($this->read('Sure! Here is the recipe.'));
		$this->assertNull($this->read(''));
	}

	public static function dpSloppy(): array {
		return [
			'quoted text' => ['4 (500 ml Milch), 5 "60 g Grieß"', [4, 5]],
			'to' => ['4 to 8', [4, 5, 6, 7, 8]],
			'bis' => ['4 bis 6', [4, 5, 6]],
			'em dash' => ['18—20', [18, 19, 20]],
			'brackets' => ['[4, 5]', [4, 5]],
			'one per line' => ["\nline 4\nline 5", [4, 5]],
			'numbered list' => ["\n1. 9\n2. 10", [9, 10]],
			'windows line endings' => ["\r\n5\r\n6\r\n", [5, 6]],
		];
	}

	/** @dataProvider dpSloppy */
	public function testSloppyAnswers(string $value, array $expected): void {
		$this->assertSame($expected, $this->read("RECIPE: yes\nINGREDIENTS: $value")['ingredients']);
	}

	public function testOtherTextInAFieldIsUnreadable(): void {
		$this->assertNull($this->read("RECIPE: yes\nINGREDIENTS: 4: 500 ml Milch"));
		$this->assertNull($this->read("RECIPE: yes\nSTEPS: 4, then 60 minutes"));
	}

	public function testUnreadableServingsAreIgnored(): void {
		$this->assertSame([], $this->read("RECIPE: yes\nSERVINGS: not stated")['servings']);
	}

	public static function dpBulletLists(): array {
		return [
			'dashes' => ["\n- 4\n- 9", [4, 9]],
			'after a comma' => ["4,\n- 9", [4, 9]],
			'ranges in bullets' => ["\n- 4-6\n- 9", [4, 5, 6, 9]],
		];
	}

	/** @dataProvider dpBulletLists */
	public function testBulletsAreNoRanges(string $value, array $expected): void {
		$this->assertSame($expected, $this->read("RECIPE: yes\nINGREDIENTS: $value")['ingredients']);
	}

	public static function dpCopiedText(): array {
		return [
			'text after a number' => ["10\n- 4 EL Granola (10)\n- 1/2 Granatapfel (10)"],
			'text only' => ["\n- Sushireis\n- 300 g Sushireis"],
			'amount without a marker' => ["10\n300 g Sushireis"],
		];
	}

	/** @dataProvider dpCopiedText */
	public function testCopiedTextInAListIsUnreadable(string $value): void {
		$this->assertNull($this->read("RECIPE: yes\nINGREDIENTS: $value\nSTEPS: 18"));
	}

	public static function dpNothing(): array {
		return [
			['N/A'],
			['not specified'],
			['not provided in the given text'],
			['None, as this page has no step-by-step instructions.'],
		];
	}

	/** @dataProvider dpNothing */
	public function testWordsForNothing(string $value): void {
		$this->assertSame([], $this->read("RECIPE: yes\nTITLE: 1\nSTEPS: $value")['steps']);
	}
}
