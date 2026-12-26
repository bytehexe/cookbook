<?php

// SPDX-FileCopyrightText: 2026 Nextcloud cookbook contributors
//
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\Cookbook\Helper\AiImport;

/**
 * Read the line numbers from the answer of the language model.
 */
class AnswerReader {
	/**
	 * A field name, the rest of its line, any following lines holding only numbers,
	 * and a following list entry that holds something else
	 */
	private const FIELD = '/^\W*(RECIPE|TITLE|INGREDIENTS|STEPS|SERVINGS)\W*:'
		. '(.*(?:\n[ \t]*(?:(?:[-*•]|\d+\.)[ \t]+)?(?:lines?[ \t]*)?\d[ \t,*\d\-–—]*$)*)'
		. '(?=((?:\n[ \t]*)+(?:[-*•][ \t]|\d)[^\n]*)?)/miu';
	/** Text in parentheses or quotes, which models add to explain a line number */
	private const QUOTED = '/\([^()\n]*\p{L}[^()\n]*\)|"[^"\n]*\p{L}[^"\n]*"|[„“][^“”\n]*\p{L}[^“”\n]*[“”]/u';
	/** Words that models write instead of leaving a field empty */
	private const NOTHING = '/^\s*(?:none|n\/a|not (?:specified|provided|stated|given|explicitly))(?!\p{L})/iu';
	/** Everything a field may hold besides numbers */
	private const FILLER = '/(?<!\p{L})(?:lines?|to|bis|and|und)(?!\p{L})|[\d\s,;.*()\[\]\-–—]+/iu';

	/**
	 * Line numbers start at 1.
	 *
	 * @return ?array{isRecipe: bool, title: int[], ingredients: int[], steps: int[], servings: int[]} Null if the answer is unreadable
	 */
	public function read(string $answer, int $lineCount): ?array {
		$answer = str_replace(["\r\n", "\r"], "\n", $answer);
		$answer = preg_replace(self::QUOTED, '', $answer) ?? '';
		preg_match_all(self::FIELD, $answer, $matches, PREG_SET_ORDER);

		$fields = [];
		foreach ($matches as $match) {
			// A leading line break stays, the first line of a list may carry a marker.
			// A list that goes on with other text must not be cut off silently.
			$rest = preg_match(self::FIELD, $match[3] ?? '') === 1 ? '' : ($match[3] ?? '');
			$fields[strtoupper($match[1])] = rtrim(ltrim($match[2], " \t*"), " \t\n*") . $rest;
		}

		if (!isset($fields['RECIPE'])) {
			return null;
		}

		$isRecipe = stripos($fields['RECIPE'], 'no') !== 0;
		$picks = ['isRecipe' => $isRecipe];
		foreach (['title', 'ingredients', 'steps', 'servings'] as $name) {
			$value = $isRecipe ? ($fields[strtoupper($name)] ?? '') : '';
			if (preg_match(self::NOTHING, $value) === 1) {
				$value = '';
			}
			// Numbers within other text could be amounts or times instead of line numbers.
			if (preg_replace(self::FILLER, '', $value) !== '') {
				if ($name !== 'servings') {
					return null;
				}
				$value = '';
			}
			$picks[$name] = $this->numbers($value, $lineCount);
		}

		return $picks;
	}

	/**
	 * @return int[] The numbers and ranges in the value that are valid line numbers
	 */
	private function numbers(string $value, int $lineCount): array {
		// Drop list markers, a dash would otherwise be read as a range.
		$value = preg_replace('/\n[ \t]*(?:[-*•]|\d+\.)[ \t]+(?=\d|lines?)/iu', "\n", $value) ?? '';
		preg_match_all('/(\d+)(?:\s*(?:-|–|—|to|bis)\s*(?:lines?\s*)?(\d+))?/iu', $value, $matches, PREG_SET_ORDER);

		$found = [];
		foreach ($matches as $match) {
			$first = max((int)$match[1], 1);
			$last = min((int)($match[2] ?? $match[1]), $lineCount);
			for ($n = $first; $n <= $last; $n++) {
				$found[$n] = true;
			}
		}

		return array_keys($found);
	}
}
