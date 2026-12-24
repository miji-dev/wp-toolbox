<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Unit\Media;

use Miji\Toolbox\Modules\Media\FilenameCleaner;
use PHPUnit\Framework\TestCase;

require_once dirname(__DIR__, 2) . '/Support/without-intl.php';

final class FilenameCleanerTest extends TestCase {
	/**
	 * @dataProvider names
	 */
	public function test_cleans(string $input, string $expected): void {
		$this->assertSame($expected, FilenameCleaner::clean($input));
	}

	public static function names(): array {
		return [
			'german umlauts' => ['Größe Übersicht Ä.JPG', 'groesse-uebersicht-ae.jpg'],
			'capital sharp s' => ['STRAẞE.png', 'strasse.png'],
			'accents' => ['Café  Crème (1).png', 'cafe-creme-1.png'],
			'other latin letters' => ['Æble Øl Åse.png', 'aeble-ol-ase.png'],
			'dots and underscores stay' => ['Mein_Bild.final.v2.jpeg', 'mein_bild.final.v2.jpeg'],
			'runs of dashes' => ['---Hello---World---.pdf', 'hello-world.pdf'],
			'special characters' => ['a&b=c?#.png', 'a-b-c.png'],
			'emoji' => ['emoji 😀 test.png', 'emoji-test.png'],
			'non-latin script that was not transliterated' => ['日本語.jpg', 'file.jpg'],
			'uppercase extension' => ['photo.JPG', 'photo.jpg'],
			'no extension' => ['README', 'readme'],
			'core double-extension guard is kept' => ['shell.php_.jpg', 'shell.php_.jpg'],
			'already clean' => ['logo-2026.svg', 'logo-2026.svg'],
			'dash before extension' => ['Bild -.png', 'bild.png'],
			'mixed runs of dashes and specials' => ['a - & -- b.png', 'a-b.png'],
			'a dot inside the name is not an extension' => ['Nr.5 Angebot', 'nr.5-angebot'],
			'line break in the name' => ["日本\n語.jpg", 'file.jpg'],
		];
	}

	public function test_decomposed_umlauts_from_macos(): void {
		if (!class_exists(\Normalizer::class)) {
			$this->markTestSkipped('intl extension not available');
		}
		$this->assertSame('groesse.jpg', FilenameCleaner::clean("Gro\u{0308}\u{00DF}e.jpg"));
	}

	/**
	 * @dataProvider foreignNames
	 */
	public function test_other_scripts_are_written_in_latin_letters(string $input, string $expected): void {
		$this->requireTransliterator();

		$this->assertSame($expected, FilenameCleaner::clean(FilenameCleaner::transliterate($input)));
	}

	public static function foreignNames(): array {
		return [
			'russian' => ['Отчёт за июнь.PDF', 'otchet-za-iyun.pdf'],
			'no dashes for soft signs and separators' => ['Фильм Советский.mp4', 'film-sovetskiy.mp4'],
			'ukrainian' => ['Київ.jpg', 'kiiv.jpg'],
			'greek' => ['Αθήνα.jpg', 'athena.jpg'],
			'japanese' => ['日本語.jpg', 'ri-ben-yu.jpg'],
			'hindi with its own digits' => ['हिन्दी १२.jpg', 'hindi-12.jpg'],
			'mixed with german' => ['Größe Москва.jpg', 'groesse-moskva.jpg'],
			'line break in the name' => ["日本\n語.jpg", 'ri-ben-yu.jpg'],
			'only symbols' => ['🎉.jpg', 'file.jpg'],
		];
	}

	/**
	 * @dataProvider unchangedNames
	 */
	public function test_leaves_other_names_as_they_are(string $input): void {
		$this->assertSame($input, FilenameCleaner::transliterate($input));
	}

	public static function unchangedNames(): array {
		return [
			'accents are left to WordPress' => ['Café·Ł’x ½.png'],
			'an extension must not appear by transliteration' => ['отчёт.ｐｈｐ'],
			'nor after WordPress removes the last dot' => ['отчёт.ｐｈｐ.'],
			'a line break after the extension' => ["Отчёт.pdf\n"],
			'invalid UTF-8' => ["Отчёт\xFF.pdf"],
			'long latin names' => [str_repeat('a', 200) . '.png'],
		];
	}

	public function test_long_names_stay_short_enough_for_the_file_system(): void {
		$this->requireTransliterator();

		// 80 characters fit into the 255 bytes of a file name, but their transliteration doesn't
		$name = FilenameCleaner::transliterate(str_repeat('中', 80) . '.jpg');
		$this->assertSame(154, strlen($name));
		$this->assertStringStartsWith('zhong', $name);
		$this->assertStringEndsWith('.jpg', $name);

		// counted in characters, so that none is cut in half
		$emojis = str_repeat('🎉', 60);
		$this->assertSame("zhong$emojis.jpg", FilenameCleaner::transliterate("中$emojis.jpg"));
	}

	public function test_without_the_intl_extension_other_scripts_are_left_as_they_are(): void {
		$GLOBALS['wptb_without_intl'] = true;
		try {
			$this->assertSame('Groesse Отчёт.pdf', FilenameCleaner::transliterate('Größe Отчёт.pdf'));
		} finally {
			unset($GLOBALS['wptb_without_intl']);
		}
	}

	private function requireTransliterator(): void {
		if (!class_exists(\Transliterator::class)) {
			$this->markTestSkipped('intl extension not available');
		}
	}

	/**
	 * @dataProvider names
	 */
	public function test_is_idempotent(string $input): void {
		$once = FilenameCleaner::clean($input);
		$this->assertSame($once, FilenameCleaner::clean($once));
	}

	/**
	 * @dataProvider names
	 */
	public function test_result_only_contains_safe_characters(string $input): void {
		$this->assertMatchesRegularExpression('/^[a-z0-9][a-z0-9._-]*$/', FilenameCleaner::clean($input));
	}
}
