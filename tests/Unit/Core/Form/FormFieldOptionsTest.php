<?php

declare(strict_types=1);

namespace TAW\Tests\Unit\Core\Form;

use Brain\Monkey\Functions;
use TAW\Core\Form\Form;
use TAW\Tests\TestCase;

/**
 * Per-field and per-form wording a theme can set (v1.107.0): a select's
 * `placeholder` names its empty choice, `autocomplete` prints as the
 * attribute (WCAG 2.2 1.3.5), and `messages.general` replaces the generic
 * failure text, in the response and in the script's own fallback.
 */
final class FormFieldOptionsTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $_POST = [];
        Functions\when('add_action')->justReturn(true);
        Functions\when('__')->returnArg(1);
        Functions\when('esc_attr')->alias(static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES));
        Functions\when('esc_html')->alias(static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES));
        Functions\when('esc_html__')->returnArg(1);
        Functions\when('esc_js')->returnArg(1);
        Functions\when('esc_url')->returnArg(1);
        Functions\when('admin_url')->returnArg(1);
        Functions\when('wp_nonce_field')->justReturn('');
        Functions\when('is_ssl')->justReturn(true);
        Functions\when('wp_json_encode')->alias(static fn ($v) => json_encode($v));
        Functions\when('wp_parse_url')->alias(static fn (string $url, int $c = -1) => parse_url($url, $c));
        Functions\when('home_url')->alias(static fn (string $path = '') => 'https://example.com' . $path);
    }

    protected function tearDown(): void
    {
        $_POST = [];
        parent::tearDown();
    }

    /** @param array<string, mixed> $config */
    private function render(array $config): string
    {
        $form = Form::register($config + ['id' => 'test_form_' . bin2hex(random_bytes(4))]);
        ob_start();
        try {
            $form->render();
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    /* ── select placeholder ───────────────────────────────────────────── */

    public function test_two_selects_each_name_their_empty_choice(): void
    {
        $html = $this->render(['fields' => [
            ['id' => 'topic', 'label' => 'Topic', 'type' => 'select', 'placeholder' => 'Topic', 'options' => ['a' => 'A']],
            ['id' => 'size', 'label' => 'Company size', 'type' => 'select', 'placeholder' => 'Company size', 'options' => ['s' => 'Small']],
        ]]);

        $this->assertStringContainsString('<option value="" disabled selected>Topic</option>', $html);
        $this->assertStringContainsString('<option value="" disabled selected>Company size</option>', $html);
        $this->assertStringNotContainsString('Select an option…', $html);
    }

    public function test_a_select_without_a_placeholder_prints_what_it_did(): void
    {
        $html = $this->render(['fields' => [['id' => 'topic', 'label' => 'Topic', 'type' => 'select', 'options' => ['a' => 'A']]]]);

        $this->assertStringContainsString(
            '<select id="topic" name="topic" class="taw-input"><option value="" disabled selected>Select an option…</option><option value="a">A</option></select>',
            $html
        );
    }

    public function test_the_empty_choice_is_escaped(): void
    {
        $html = $this->render(['fields' => [['id' => 'topic', 'type' => 'select', 'placeholder' => '<b>Pick</b>', 'options' => []]]]);

        $this->assertStringContainsString('<option value="" disabled selected>&lt;b&gt;Pick&lt;/b&gt;</option>', $html);
    }

    /* ── autocomplete ─────────────────────────────────────────────────── */

    public function test_autocomplete_prints_on_inputs_selects_and_textareas(): void
    {
        $html = $this->render(['fields' => [
            ['id' => 'first', 'label' => 'First name', 'type' => 'text', 'autocomplete' => 'given-name'],
            ['id' => 'mail', 'label' => 'Email', 'type' => 'email', 'autocomplete' => 'email'],
            ['id' => 'country', 'label' => 'Country', 'type' => 'select', 'autocomplete' => 'country-name', 'options' => []],
            ['id' => 'address', 'label' => 'Address', 'type' => 'textarea', 'autocomplete' => 'street-address'],
            ['id' => 'born', 'label' => 'Birthday', 'type' => 'date', 'autocomplete' => 'bday'],
        ]]);

        $this->assertStringContainsString('<input type="text" id="first" name="first" class="taw-input" placeholder="" autocomplete="given-name">', $html);
        $this->assertStringContainsString('<input type="email" id="mail" name="mail" class="taw-input" placeholder="" autocomplete="email">', $html);
        $this->assertStringContainsString('<select id="country" name="country" class="taw-input" autocomplete="country-name">', $html);
        $this->assertStringContainsString('<textarea id="address" name="address" rows="4" class="taw-input" placeholder="" autocomplete="street-address"></textarea>', $html);
        $this->assertStringContainsString('<input type="date" id="born" name="born" class="taw-input" autocomplete="bday">', $html);
    }

    public function test_without_the_key_no_attribute_is_printed(): void
    {
        $html = $this->render(['fields' => [
            ['id' => 'first', 'label' => 'First name', 'type' => 'text'],
            ['id' => 'notes', 'label' => 'Notes', 'type' => 'textarea'],
        ]]);

        $this->assertStringContainsString('<input type="text" id="first" name="first" class="taw-input" placeholder="">', $html);
        $this->assertStringContainsString('<textarea id="notes" name="notes" rows="4" class="taw-input" placeholder=""></textarea>', $html);
        $this->assertSame(1, substr_count($html, 'autocomplete='), 'only the honeypot\'s autocomplete="off"');
    }

    public function test_autocomplete_is_escaped_and_never_inferred(): void
    {
        $html = $this->render(['fields' => [
            ['id' => 'email', 'label' => 'Email', 'type' => 'email'],
            ['id' => 'x', 'type' => 'text', 'autocomplete' => '"><script>'],
        ]]);

        $this->assertStringContainsString('autocomplete="&quot;&gt;&lt;script&gt;"', $html);
        $this->assertStringContainsString('<input type="email" id="email" name="email" class="taw-input" placeholder="">', $html, 'an email field gets no autocomplete by itself');
    }

    /* ── messages.general ─────────────────────────────────────────────── */

    public function test_messages_general_replaces_the_text_for_an_unexpected_failure(): void
    {
        $this->assertSame(['general' => 'Our form is resting. Write to hello@example.com.'], $this->failingSubmission([
            'messages' => ['general' => 'Our form is resting. Write to hello@example.com.'],
        ]));
    }

    public function test_without_it_the_text_stays(): void
    {
        $this->assertSame(['general' => 'Something went wrong. Please try again.'], $this->failingSubmission([]));
    }

    public function test_the_script_falls_back_to_messages_general_when_the_request_fails(): void
    {
        $custom = $this->render(['messages' => ['general' => 'Our form is resting.'], 'fields' => []]);
        $default = $this->render(['fields' => []]);

        $this->assertStringContainsString("generalEl.textContent = 'Our form is resting.';", $custom);
        $this->assertStringContainsString("generalEl.textContent = 'A network error occurred. Please try again.';", $default);
    }

    /**
     * process() for a form whose on_submit throws a plain \Exception.
     *
     * @param array<string, mixed> $config
     * @return mixed the error response's data
     */
    private function failingSubmission(array $config): mixed
    {
        Functions\when('check_ajax_referer')->justReturn(true);
        Functions\when('wp_unslash')->returnArg(1);
        Functions\when('sanitize_text_field')->returnArg(1);
        Functions\when('esc_url_raw')->returnArg(1);
        Functions\when('is_wp_error')->justReturn(false);
        Functions\when('update_post_meta')->justReturn(true);
        Functions\when('get_bloginfo')->justReturn('Test Site');
        Functions\when('wp_insert_post')->justReturn(555);
        Functions\when('sanitize_key')->alias(static fn (string $k) => strtolower($k));
        Functions\when('get_option')->alias(static fn (string $key, mixed $default = false) => $default);
        Functions\when('wp_send_json_error')->alias(static function ($data = null) {
            throw new \RuntimeException('__error__' . json_encode($data));
        });
        \TAW\Core\Log\Logger::setSinks();

        $form = Form::register($config + [
            'id'         => 'test_form_' . bin2hex(random_bytes(4)),
            'rate_limit' => false,
            'fields'     => [],
            'on_submit'  => static function (): void {
                throw new \LogicException('SQLSTATE[HY000] in /var/www/secret.php');
            },
        ]);
        try {
            $form->process();
        } catch (\RuntimeException $e) {
            if (str_starts_with($e->getMessage(), '__error__')) {
                return json_decode(substr($e->getMessage(), 9), true);
            }
            throw $e;
        } finally {
            \TAW\Core\Log\Logger::reset();
        }
        $this->fail('process() should end in wp_send_json_error().');
    }
}
