<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\Helper\AiImport;

use OCA\Cookbook\Helper\TextCleanupHelper;

/**
 * Build a recipe by copying the lines of a page that the language model picked.
 */
class RecipeAssembler {
	private const HEADING = '## ';
	private const MAX_NAME_LENGTH = 256;

	private const UNIT = '(?:Portion(?:en)?|Personen|servings?)';
	private const KEYWORD = '(?:serves|servings\s*:|Portionen\s*:)';
	private const TO = '\s*(?:-|–|—|bis|to|or|oder)\s*';
	/** Parts of a line that state different things */
	private const SEPARATOR = '/[|;•·]/u';

	public function __construct(
		private TextCleanupHelper $textCleanupHelper,
	) {
	}

	/**
	 * @param string[] $lines The lines of the page
	 * @param array{title: int[], ingredients: int[], steps: int[], servings: int[], isRecipe?: bool} $picks Line numbers starting at 1
	 * @return ?array The recipe, or null if the picked lines do not form a complete and unaltered recipe
	 */
	public function assemble(array $lines, array $picks): ?array {
		$name = $this->findName($lines, $picks['title']);

		$ingredients = $this->tidyHeadings($this->copy($lines, array_diff($picks['ingredients'], $picks['steps'])));
		$steps = $this->tidyHeadings($this->copy($lines, $picks['steps']));

		if ($name === '' || !$this->hasContent($ingredients) || !$this->hasContent($steps)) {
			return null;
		}

		// The recipe filters clean up all texts. Reject the recipe if that would alter one of them.
		if (strlen($name) > self::MAX_NAME_LENGTH
			|| !$this->isSameText($name, $this->textCleanupHelper->cleanUp($name, true, false, false))) {
			return null;
		}
		foreach (array_merge($ingredients, $steps) as $entry) {
			if (!$this->isSameText($entry, $this->textCleanupHelper->cleanUp($entry, false))) {
				return null;
			}
		}

		$recipe = [
			'name' => $name,
			'recipeIngredient' => $ingredients,
			'recipeInstructions' => $steps,
		];

		$servings = $this->findServings($this->copy($lines, $picks['servings']));
		if ($servings !== null) {
			$recipe['recipeYield'] = $servings;
		}

		return $recipe;
	}

	/**
	 * Models sometimes pick an ingredient or a paragraph as the title. The picked line is only
	 * used if it is a heading, otherwise the first line, which is the title of the page.
	 */
	private function findName(array $lines, array $numbers): string {
		$picked = $lines[($numbers[0] ?? 1) - 1] ?? '';
		if (str_starts_with($picked, self::HEADING)) {
			return substr($picked, strlen(self::HEADING));
		}

		return $this->copy($lines, [1])[0] ?? '';
	}

	/**
	 * @return string[] The picked lines without list markers
	 */
	private function copy(array $lines, array $numbers): array {
		$copied = [];
		foreach ($numbers as $number) {
			$line = $lines[$number - 1] ?? '';
			if (str_starts_with($line, '- ')) {
				$line = substr($line, 2);
			}
			if ($line !== '') {
				$copied[] = $line;
			}
		}

		return $copied;
	}

	/**
	 * Drop headings without entries and a single heading above the whole list, such as "Ingredients"
	 */
	private function tidyHeadings(array $entries): array {
		$kept = [];
		foreach ($entries as $index => $entry) {
			$next = $entries[$index + 1] ?? self::HEADING;
			if (!str_starts_with($entry, self::HEADING) || !str_starts_with($next, self::HEADING)) {
				$kept[] = $entry;
			}
		}

		$headings = array_filter($kept, fn (string $entry) => str_starts_with($entry, self::HEADING));
		if (array_keys($headings) === [0]) {
			array_shift($kept);
		}

		return $kept;
	}

	private function hasContent(array $entries): bool {
		foreach ($entries as $entry) {
			if (!str_starts_with($entry, self::HEADING)) {
				return true;
			}
		}

		return false;
	}

	private function isSameText(string $first, string $second): bool {
		return preg_replace('/\s+/u', '', $first) === preg_replace('/\s+/u', '', $second);
	}

	/**
	 * @return ?int The number of servings, only if a line states exactly one number for it
	 */
	private function findServings(array $lines): ?int {
		$range = '/\d' . self::TO . '\d+\s*' . self::UNIT . '|' . self::KEYWORD . '\s*\d+' . self::TO . '\d/iu';
		// No other number may precede the match, and "per serving" states no number of servings.
		$unit = '/^(?:(?!(?<!\pL)(?:pro|per|je)\s+\d)\D)*?(?<![.,\/])(\d{1,3})\s*' . self::UNIT . '\b/iu';
		// After a keyword, the number must be the only one.
		$keyword = '/^\D*?' . self::KEYWORD . '\s*(\d{1,3})(?![\d.,\/])\D*$/iu';

		foreach ($lines as $line) {
			foreach (preg_split(self::SEPARATOR, $line) ?: [] as $part) {
				if (preg_match($range, $part) === 1) {
					continue;
				}
				foreach ([$unit, $keyword] as $pattern) {
					if (preg_match($pattern, $part, $match) === 1 && (int)$match[1] > 0) {
						return (int)$match[1];
					}
				}
			}
		}

		return null;
	}
}
