<?php

declare(strict_types=1);

namespace Miji\Toolbox\Tests\Integration\Settings;

use Miji\Toolbox\Settings\Field;
use Miji\Toolbox\Settings\Settings;
use Miji\Toolbox\Tests\Support\FakeModule;
use Miji\Toolbox\Tests\Support\IsolatesSettingsRegistration;
use WP_Error;
use WP_UnitTestCase;

final class SettingsTest extends WP_UnitTestCase {
	use IsolatesSettingsRegistration;

	public function set_up(): void {
		parent::set_up();
		$this->isolateSettingsRegistration();
	}

	public function tear_down(): void {
		$this->restoreSettingsRegistration();
		parent::tear_down();
	}

	private function settings(array $overrides = []): Settings {
		return new Settings([
			new FakeModule('comments', [
				Field::bool('disable', false, 'Disable comments', 'What.', 'How.', 'Why.'),
				Field::choice('mode', ['404' => 'Not found', '301' => 'Redirect'], '404', 'Mode', 'What.', 'How.', 'Why.'),
			]),
			new FakeModule('media', [
				Field::attachment('logo', 'Logo', 'What.', 'How.', 'Why.'),
				Field::color('bg', '', 'Background', 'What.', 'How.', 'Why.'),
				Field::multi('roles', ['editor' => 'Editor', 'author' => 'Author'], [], 'Roles', 'What.', 'How.', 'Why.'),
				Field::text('message', 'Hello', 'Message', 'What.', 'How.', 'Why.'),
			]),
		], $overrides);
	}

	public function test_defaults_apply_when_nothing_is_stored(): void {
		$s = $this->settings();

		$this->assertFalse($s->get('comments', 'disable'));
		$this->assertSame('404', $s->get('comments', 'mode'));
		$this->assertSame(0, $s->get('media', 'logo'));
		$this->assertSame([], $s->get('media', 'roles'));
	}

	public function test_stored_values_are_returned(): void {
		update_option(Settings::OPTION, ['comments' => ['disable' => true], 'media' => ['logo' => 7]]);
		$s = $this->settings();

		$this->assertTrue($s->get('comments', 'disable'));
		$this->assertSame(7, $s->get('media', 'logo'));
		$this->assertSame('404', $s->get('comments', 'mode'), 'unset keys fall back to their default');
	}

	public function test_stored_values_of_the_wrong_shape_fall_back_to_defaults(): void {
		update_option(Settings::OPTION, ['comments' => ['disable' => 'yes please', 'mode' => '500'], 'media' => 'garbage']);
		$s = $this->settings();

		$this->assertFalse($s->get('comments', 'disable'));
		$this->assertSame('404', $s->get('comments', 'mode'));
		$this->assertSame(0, $s->get('media', 'logo'));
	}

	public function test_a_list_is_always_a_list_of_strings(): void {
		update_option(Settings::OPTION, ['media' => ['roles' => ['editor']]]);
		$this->assertSame(['editor'], $this->settings()->strings('media', 'roles'));
		$this->assertSame(['author'], $this->settings(['media' => ['roles' => ['author']]])->strings('media', 'roles'), 'wp-config.php wins');

		delete_option(Settings::OPTION);
		$this->assertSame([], $this->settings()->strings('media', 'roles'));
		$this->assertSame([], $this->settings()->strings('media', 'message'), 'not a list');
	}

	public function test_asking_whether_an_unknown_setting_is_locked_throws(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->settings()->isLocked('comments', 'nope');
	}

	public function test_a_stored_list_with_values_that_were_never_options_falls_back_to_the_default(): void {
		update_option(Settings::OPTION, ['media' => ['roles' => ['editor', 'ghost']]]);

		$this->assertSame([], $this->settings()->get('media', 'roles'));
	}

	public function test_numbered_values_of_a_list_survive_saving_something_else(): void {
		$s = new Settings([new FakeModule('media', [
			Field::multi('widths', ['300' => 'Small', '600' => 'Large'], [], 'Widths', 'W.', 'H.', 'Y.'),
			Field::bool('other', false, 'Other', 'W.', 'H.', 'Y.'),
		])]);
		$this->assertTrue($s->update(['media' => ['widths' => ['600']]]));

		$this->assertTrue($s->update(['media' => ['other' => true]]));

		$this->assertSame(['600'], $s->get('media', 'widths'));
	}

	public function test_an_unknown_module_in_the_overrides_does_not_stop_the_others(): void {
		// a list instead of module names ends up under its number
		$s = $this->settings([0 => ['disable' => true], 'comments' => ['disable' => true]]);

		$this->assertTrue($s->isLocked('comments', 'disable'));
		$this->assertSame(['0'], $s->invalidOverrides());
	}

	public function test_a_rejected_line_break_names_the_setting(): void {
		$result = $this->settings()->update(['media' => ['bg' => "#123456\n"]]);

		$this->assertWPError($result);
		$this->assertStringContainsString('wptb_settings[media][bg]', $result->get_error_message());
	}

	public function test_unknown_setting_throws(): void {
		$this->expectException(\InvalidArgumentException::class);
		$this->settings()->get('comments', 'nope');
	}

	public function test_overrides_win_and_are_reported_as_locked(): void {
		update_option(Settings::OPTION, ['comments' => ['disable' => false]]);
		$s = $this->settings(['comments' => ['disable' => true]]);

		$this->assertTrue($s->get('comments', 'disable'));
		$this->assertTrue($s->isLocked('comments', 'disable'));
		$this->assertFalse($s->isLocked('comments', 'mode'));
	}

	public function test_invalid_overrides_are_ignored_with_a_notice(): void {
		$s = $this->settings(['comments' => ['mode' => '500', 'unknown' => true], 'nope' => []]);

		$this->assertSame('404', $s->get('comments', 'mode'));
		$this->assertFalse($s->isLocked('comments', 'mode'));
		$this->assertSame(['comments.mode', 'comments.unknown', 'nope'], $s->invalidOverrides());
	}

	public function test_overrides_with_a_trailing_line_break_are_invalid(): void {
		$s = $this->settings(['media' => ['bg' => "#123456\n"]]);

		$this->assertSame('', $s->get('media', 'bg'));
		$this->assertSame(['media.bg'], $s->invalidOverrides());
	}

	public function test_update_validates_and_stores_the_full_set(): void {
		$s = $this->settings();

		$result = $s->update(['comments' => ['disable' => true], 'media' => ['roles' => ['editor']]]);

		$this->assertTrue($result);
		$stored = get_option(Settings::OPTION);
		$this->assertTrue($stored['comments']['disable']);
		$this->assertSame('404', $stored['comments']['mode'], 'untouched keys are kept');
		$this->assertSame(['editor'], $stored['media']['roles']);
		$this->assertTrue($s->get('comments', 'disable'), 'the instance sees the new value');
	}

	/**
	 * @dataProvider invalidInput
	 */
	public function test_update_rejects_invalid_input_without_storing_anything(array $input): void {
		$s = $this->settings();

		$result = $s->update($input);

		$this->assertInstanceOf(WP_Error::class, $result);
		$this->assertFalse(get_option(Settings::OPTION));
	}

	public static function invalidInput(): array {
		return [
			'wrong type' => [['comments' => ['disable' => 'yes']]],
			'not an option' => [['comments' => ['mode' => '500']]],
			'out of range' => [['media' => ['logo' => -1]]],
			'not a colour' => [['media' => ['bg' => 'red;}</style>']]],
			'unknown role' => [['media' => ['roles' => ['administrator']]]],
			'duplicate items' => [['media' => ['roles' => ['editor', 'editor']]]],
			'text too long' => [['media' => ['message' => str_repeat('x', 501)]]],
			// PHP's "$" also matches before a final line break
			'colour with trailing line break' => [['media' => ['bg' => "#123456\n"]]],
			'unknown key' => [['comments' => ['nope' => true]]],
			'unknown module' => [['nope' => ['x' => true]]],
			'module not an object' => [['comments' => 'x']],
		];
	}

	public function test_text_is_sanitized_on_update(): void {
		$s = $this->settings();

		$s->update(['media' => ['message' => "<script>alert(1)</script>Hi\n there"]]);

		$this->assertSame('Hi there', $s->get('media', 'message'));
	}



	public function test_update_cannot_change_locked_values(): void {
		$s = $this->settings(['comments' => ['disable' => true]]);

		$s->update(['comments' => ['disable' => false, 'mode' => '301']]);

		$this->assertTrue($s->get('comments', 'disable'));
		$this->assertSame('301', $s->get('comments', 'mode'));
		$this->assertArrayNotHasKey('disable', get_option(Settings::OPTION)['comments'], 'locked values are not written to the database');
	}

	public function test_all_returns_every_effective_value(): void {
		update_option(Settings::OPTION, ['media' => ['logo' => 7]]);
		$s = $this->settings(['comments' => ['disable' => true]]);

		$all = $s->all();

		$this->assertSame(['disable' => true, 'mode' => '404'], $all['comments']);
		$this->assertSame(7, $all['media']['logo']);
		$this->assertSame('', $all['media']['bg']);
	}

	public function test_locked_lists_the_overridden_keys_per_module(): void {
		$s = $this->settings(['comments' => ['disable' => true], 'media' => ['bg' => '#000000', 'logo' => -5]]);

		$this->assertSame(['comments' => ['disable'], 'media' => ['bg']], $s->locked(), 'invalid overrides are not locked');
	}

	public function test_schema_describes_every_module_and_field(): void {
		$schema = $this->settings()->schema();

		$this->assertSame('object', $schema['type']);
		$this->assertFalse($schema['additionalProperties']);
		$this->assertSame(['disable', 'mode'], array_keys($schema['properties']['comments']['properties']));
		$this->assertFalse($schema['properties']['comments']['additionalProperties']);
		$this->assertSame(['type' => 'boolean', 'default' => false], $schema['properties']['comments']['properties']['disable']);
	}

	public function test_duplicate_module_ids_are_rejected(): void {
		$this->expectException(\InvalidArgumentException::class);
		new Settings([new FakeModule('a', []), new FakeModule('a', [])]);
	}

	public function test_duplicate_field_keys_are_rejected(): void {
		$this->expectException(\InvalidArgumentException::class);
		new Settings([new FakeModule('a', [Field::bool('x', false, 'L', 'What.', 'How.', 'Why.'), Field::bool('x', true, 'L', 'What.', 'How.', 'Why.')])]);
	}

	public function test_email_fields_reject_anything_but_one_address(): void {
		$s = new Settings([new FakeModule('mail', [Field::email('to', 'To', 'W.', 'H.', 'Y.')])]);

		$this->assertTrue($s->update(['mail' => ['to' => 'dev@example.org']]));
		foreach (['dev', "dev@example.org\n", 'a@example.org, b@example.org'] as $invalid) {
			$this->assertWPError($s->update(['mail' => ['to' => $invalid]]));
		}
		$this->assertSame('dev@example.org', $s->get('mail', 'to'));
	}

	public function test_a_list_default_with_other_keys_and_values_still_gives_a_list_of_strings(): void {
		$s = new Settings([new FakeModule('media', [
			Field::multi('roles', static fn (): array => ['editor' => 'Editor'], [3 => 7, 5 => 'editor'], 'Roles', 'W.', 'H.', 'Y.'),
		])]);

		$this->assertSame(['editor'], $s->strings('media', 'roles'));
	}

	public function test_stored_values_are_only_checked_again_after_they_changed(): void {
		update_option(Settings::OPTION, ['comments' => ['mode' => '500']]);
		$s = $this->settings();
		$rejected = 0;
		// every rejection of a stored value creates a WP_Error
		add_action('wp_error_added', static function () use (&$rejected): void {
			$rejected++;
		});

		$s->get('comments', 'mode');
		$first = $rejected;
		$s->get('comments', 'mode');
		$s->get('comments', 'disable');

		$this->assertGreaterThan(0, $first);
		$this->assertSame($first, $rejected, 'settings are read many times per request');

		update_option(Settings::OPTION, ['comments' => ['mode' => '301']]);
		$this->assertSame('301', $s->get('comments', 'mode'));
	}
}
