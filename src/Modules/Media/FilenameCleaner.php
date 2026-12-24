<?php

declare(strict_types=1);

namespace Miji\Toolbox\Modules\Media;

/**
 * Turns upload file names into lowercase ASCII slugs: "Größe Übersicht (1).JPG" -> "groesse-uebersicht-1.jpg".
 *
 * Two steps: transliterate() before WordPress' own sanitizer, clean() after it.
 */
final class FilenameCleaner {
	/** German transliteration first; remove_accents() would turn "ä" into "a". */
	private const MAP = [
		'ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss', 'ẞ' => 'SS',
	];

	/**
	 * Letters of other scripts to ASCII. Russian comes first because its general transliteration is hard to
	 * read ("Otcet" instead of "Otchet"); the removed characters stand for soft signs and separators.
	 */
	private const TO_LATIN = '[[:L:][:M:][:Nd:]] Russian-Latin/BGN; [[:L:][:M:][:Nd:]] Any-Latin; '
		. "[[:Lm:]\u{B7}\u{2019}] Remove; [[:L:][:M:]] Latin-ASCII";

	/** Three letters or more can come out of one: keep room below the usual limit of 255 bytes. */
	private const MAX_LENGTH = 150;

	/**
	 * Writes out German umlauts and ß ("Größe" -> "Groesse") and other scripts ("Отчёт.pdf" -> "Otchet.pdf");
	 * everything else is left as is.
	 *
	 * Must run before WordPress' sanitizer: full-width letters can turn into "php", which its guard against
	 * double extensions has to see.
	 */
	public static function transliterate(string $filename): string {
		$filename = self::writeOutUmlauts($filename);
		// only with a plain extension, so that transliterating never creates one ("отчёт.ｐｈｐ")
		if (!preg_match('/(.+)(\.[A-Za-z0-9]{1,10})$/sD', $filename, $m) || !preg_match('/(?!\p{Latin})\p{L}/u', $filename)) {
			return $filename;
		}
		$latin = self::toLatin($m[1]);
		return $latin === null ? $filename : mb_substr($latin, 0, self::MAX_LENGTH) . $m[2];
	}

	/**
	 * @return string|null null without PHP's intl extension or if its data lacks the rules
	 */
	private static function toLatin(string $name): ?string {
		$transliterator = class_exists(\Transliterator::class) ? \Transliterator::create(self::TO_LATIN) : null;
		$latin = $transliterator?->transliterate($name);
		return is_string($latin) ? $latin : null;
	}

	private static function writeOutUmlauts(string $text): string {
		// macOS sends decomposed characters ("o" + combining diaeresis); compose them so the map matches
		if (function_exists('normalizer_normalize')) {
			$text = normalizer_normalize($text) ?: $text;
		}
		return strtr($text, self::MAP);
	}

	public static function clean(string $filename): string {
		$extension = '';
		$name = $filename;
		if (preg_match('/(.+)\.([A-Za-z0-9]{1,10})$/s', $filename, $m)) {
			$name = $m[1];
			$extension = strtolower($m[2]);
		}

		$name = remove_accents(self::writeOutUmlauts($name));
		$name = strtolower($name);
		// "-" is left out of the allowed characters on purpose: that also collapses runs of dashes
		// null if PCRE gives up: the name is then replaced below
		$name = preg_replace(['/[^a-z0-9._]+/', '/-*\.-*/'], ['-', '.'], $name) ?? '';
		// keep a trailing "_": core's guard against double extensions ("shell.php_.jpg") relies on it
		$name = rtrim(ltrim($name, '-._'), '-.');

		if ($name === '') {
			$name = 'file';
		}

		return $extension === '' ? $name : $name . '.' . $extension;
	}
}
