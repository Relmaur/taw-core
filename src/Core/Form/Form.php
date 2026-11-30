<?php

declare(strict_types=1);

namespace TAW\Core\Form;

use TAW\Core\Icons\Lucide;
use TAW\Core\Log\Logger;
use TAW\Core\Mail\Mailer;
use TAW\Helpers\Framework;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Form — configuration-driven frontend form with AJAX processing, validation, and email delivery.
 *
 * Features:
 *  - CSRF protection (WordPress nonces)
 *  - Honeypot spam protection
 *  - Rate limiting (per-IP, per-form, transient-backed — 5 attempts/60s by default)
 *  - Optional Cloudflare Turnstile bot verification ('turnstile' => true + wp-config.php keys)
 *  - Field sanitization & validation, including optional min_length/max_length/pattern/min/max rules,
 *    each with an optional per-field custom message ('{rule}_message', e.g. 'required_message').
 *    A form-wide default can also be set once via 'messages' => ['required' => '...', 'email' => '...',
 *    'min_length' => '...', 'max_length' => '...', 'pattern' => '...', 'min' => '...', 'max' => '...']
 *    (label/value placeholders use sprintf's %s/%d — see the built-in defaults for the exact signature
 *    per rule). Precedence: field-level '{rule}_message' > form-level 'messages.{rule}' > English default.
 *  - AJAX submission via admin-ajax.php — bypasses WP routing, no 404 risk
 *  - Inline field-level and general error display
 *  - Optional email delivery via Mailer + MJML templates; 'email' => false sends none
 *  - Submission persistence via SubmissionsHandler (CPT)
 *  - Multi-step wizard with Prev/Next navigation and step indicator
 *  - Structural field types: html, heading, divider
 *  - Input field types: text, email, url, tel, number, textarea, select, date,
 *                       checkbox, radio, checkbox_group, image, wysiwyg
 *  - Conditional visibility with AND (default) or OR relation
 *  - 'messages' => ['general' => '...'] replaces the generic failure text (and the script's
 *    network-error text); a select's 'placeholder' names its empty choice; a field's
 *    'autocomplete' prints as the attribute on its input/select/textarea (never inferred)
 *  - form.css: filter 'taw_form_css_enqueue' (false = not on this page); a form printed
 *    anyway prints its stylesheet right before itself (ensureStyle())
 *  - Optional 'on_submit' callback — function(array $data, int|false $postId): void,
 *    called after a successful submission is saved; throw a \RuntimeException to
 *    reject with a message shown to the submitter — any other \Throwable is logged
 *    and shown a generic message instead, never its own message (see 'On Submit Callback' in
 *    the README)
 *
 * ── Single-step usage ────────────────────────────────────────────────────────
 *
 *   Form::register([
 *       'id'           => 'contact',
 *       'submit_label' => 'Send Message',
 *       'submit_icon'  => 'send', // optional — a Lucide icon name (via Lucide::render()), or raw '<svg>...</svg>'
 *       'class'        => 'contact-form', // optional — extra class(es) on the <form>, appended to `taw-form`
 *       'button_class' => 'btn-black',    // optional — extra class(es) on the primary buttons, appended to `taw-btn taw-btn-primary`
 *       'rate_limit'   => ['max' => 5, 'window' => 60], // optional — this is the default; pass false to disable
 *       'turnstile'    => true, // optional — requires TAW_TURNSTILE_SITE_KEY/SECRET_KEY in wp-config.php
 *       'redirect'     => '/thank-you/', // optional — after a successful submit, go here (a path, or a URL on this site / allowed_redirect_hosts)
 *       'fields'       => [
 *           ['id' => 'name',    'label' => 'Name',    'type' => 'text',  'required' => true, 'required_message' => 'Please tell us your name.', 'min_length' => 2, 'max_length' => 80],
 *           ['id' => 'email',   'label' => 'Email',   'type' => 'email', 'required' => true, 'email_message' => 'That doesn\'t look like a real email address.'],
 *           ['id' => 'phone',   'label' => 'Phone',   'type' => 'tel', 'pattern' => '[0-9+ ()-]{7,20}', 'pattern_message' => 'Enter a valid phone number.'],
 *           ['id' => 'guests',  'label' => 'Guests',  'type' => 'number', 'min' => 1, 'max' => 20],
 *           ['id' => 'message', 'label' => 'Message', 'type' => 'textarea', 'max_length' => 2000],
 *       ],
 *   ]);
 *
 * ── Multi-step usage ─────────────────────────────────────────────────────────
 *
 *   Form::register([
 *       'id'           => 'onboarding',
 *       'submit_label' => 'Submit',
 *       'next_label'   => 'Continue',
 *       'prev_label'   => 'Back',
 *       'steps' => [
 *           [
 *               'title'  => 'Personal Info',
 *               'fields' => [
 *                   ['type' => 'heading', 'label' => '1. General Data', 'subtitle' => 'Personal identification'],
 *                   ['id' => 'name', 'label' => 'Full Name', 'type' => 'text', 'width' => 50, 'required' => true],
 *                   ['id' => 'dob',  'label' => 'Date of Birth', 'type' => 'date', 'width' => 50],
 *               ],
 *           ],
 *           [
 *               'title'  => 'Contact',
 *               'fields' => [
 *                   ['type' => 'divider'],
 *                   ['id' => 'email', 'label' => 'Email', 'type' => 'email', 'required' => true],
 *                   ['id' => 'estado_civil', 'label' => 'Marital Status', 'type' => 'radio',
 *                    'options' => ['single' => 'Single', 'married' => 'Married']],
 *                   ['id' => 'spouse', 'label' => 'Spouse Name', 'type' => 'text',
 *                    'conditions' => ['relation' => 'any', 'rules' => [
 *                        ['field' => 'estado_civil', 'operator' => '==', 'value' => 'married'],
 *                    ]]],
 *                   // 'required_if' takes the same rule syntax as 'conditions', but the
 *                   // field always stays visible/submitted — only its required-ness
 *                   // toggles. Use this instead of 'conditions' when a field should
 *                   // remain in view either way (e.g. an open-ended "message" box that's
 *                   // optional in general but mandatory for one specific dropdown choice).
 *                   ['id' => 'other_details', 'label' => 'Please specify', 'type' => 'textarea',
 *                    'required_if' => [
 *                        ['field' => 'category', 'operator' => '==', 'value' => 'other'],
 *                    ]],
 *               ],
 *           ],
 *       ],
 *   ]);
 *
 * ── Template ─────────────────────────────────────────────────────────────────
 *
 *   Form::display('contact');
 *
 * @package TAW
 */
class Form
{
    /** @var self[] All registered forms, keyed by form ID. */
    private static array $registry = [];

    private static bool $styleHooked = false;

    private string $id;
    private array $config;

    /** Field types that are structural/cosmetic — no input, no validation, no submission. */
    private const STRUCTURAL_TYPES = ['html', 'heading', 'divider'];

    public static function register(array $config): self
    {
        $instance = new self($config);
        return $instance;
    }

    /**
     * Get every registered form, keyed by id.
     *
     * @return array<string, self>
     */
    public static function getAll(): array
    {
        return self::$registry;
    }

    /**
     * The raw config array this form was registered with.
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    public static function display(string $id): void
    {
        $form = self::$registry[$id] ?? null;

        if (!$form) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
                trigger_error(
                    '[TAW Form] Form "' . esc_html($id) . '" was not registered. '
                    . 'Call Form::register() before using Form::display().',
                    E_USER_WARNING
                );
            }
            return;
        }

        $form->render();
    }

    public function __construct(array $config)
    {
        $this->id     = $config['id'];
        $this->config = $config;

        self::$registry[$this->id] = $this;

        add_action('wp_ajax_nopriv_taw_form_' . $this->id, [$this, 'process']);
        add_action('wp_ajax_taw_form_' . $this->id, [$this, 'process']);

        if (!self::$styleHooked) {
            self::$styleHooked = true;
            add_action('wp_enqueue_scripts', static function () {
                // A theme returns false on pages it knows print no form; a
                // form printed there anyway brings it along (ensureStyle()).
                if (apply_filters('taw_form_css_enqueue', true) === false) {
                    return;
                }
                self::enqueueStyle();
            });
            add_filter('style_loader_tag', [self::class, 'asyncStyleTag'], 100, 2);
        }
    }

    private static function enqueueStyle(): void
    {
        wp_enqueue_style('taw-form', Framework::url('assets/form.css'), [], Framework::version());
    }

    /**
     * The stylesheet for a form printed on a page that was told it has none
     * (`taw_form_css_enqueue` false, or a theme dequeued `taw-form`): past
     * the head it's printed right before the form, where a stylesheet link
     * holds back what follows it, so the form never shows unstyled; before
     * the head it's enqueued as usual. Only on pages that ran
     * `wp_enqueue_scripts`: an admin or REST preview prints as it always has.
     */
    private function ensureStyle(): void
    {
        if (!did_action('wp_enqueue_scripts') || wp_style_is('taw-form', 'enqueued') || wp_style_is('taw-form', 'done')) {
            return;
        }
        self::enqueueStyle();
        if (did_action('wp_head')) {
            self::$printingInline = true;
            try {
                wp_print_styles(['taw-form']);
            } finally {
                self::$printingInline = false;
            }
        }
    }

    /** While ensureStyle() prints the link in the body: blocking is the point there. */
    private static bool $printingInline = false;

    /**
     * Opt-in (`add_filter('taw_form_css_async', '__return_true')`): form.css
     * stays in <head> (where it always is, so a theme's own form styles that
     * come after it keep winning) but doesn't block rendering: media="print"
     * + onload, with a <noscript> copy, as BaseBlock loads block CSS. Forms
     * register on every request, so the plain <link> holds up first paint on
     * every page, form or not. It also hides gaps in a theme's critical CSS:
     * turn it on once critical.scss carries the first viewport, or the page
     * shifts when app.css lands (1.93.3 had it on by default; desktop CLS
     * went to ~1.0 on most sites). Priority 100 reads the href from the tag,
     * after a cache plugin (Hummingbird) has rewritten it.
     */
    public static function asyncStyleTag(string $html, string $handle): string
    {
        if ($handle !== 'taw-form' || self::$printingInline || str_contains($html, 'media="print"') || str_contains($html, "media='print'")
            || !apply_filters('taw_form_css_async', false)) {
            return $html;
        }
        if (!preg_match('/href=[\'"]([^\'"]+)[\'"]/', $html, $match)) {
            return $html;
        }
        $id = 'taw-form-css';
        $url = esc_url($match[1]);

        return '<link rel="stylesheet" id="' . $id . '" href="' . $url . '" media="print" onload="this.media=\'all\'">' . "\n"
            . '<noscript><link rel="stylesheet" id="' . $id . '" href="' . $url . '"></noscript>' . "\n";
    }

    /* -------------------------------------------------------------------------
     * Helpers
     * ---------------------------------------------------------------------- */

    private function isMultiStep(): bool
    {
        return !empty($this->config['steps']);
    }

    /**
     * Flat list of all input fields (structural types excluded), from steps or flat config.
     * Used for server-side processing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getInputFields(): array
    {
        $fields = [];

        if ($this->isMultiStep()) {
            foreach ($this->config['steps'] as $step) {
                foreach (($step['fields'] ?? []) as $field) {
                    if (isset($field['id']) && !in_array($field['type'] ?? 'text', self::STRUCTURAL_TYPES, true)) {
                        $fields[] = $field;
                    }
                }
            }
        } else {
            foreach (($this->config['fields'] ?? []) as $field) {
                if (isset($field['id']) && !in_array($field['type'] ?? 'text', self::STRUCTURAL_TYPES, true)) {
                    $fields[] = $field;
                }
            }
        }

        return $fields;
    }

    /**
     * Maps each input field ID to its step index.
     * Returns an empty array for single-step forms.
     *
     * @return array<string, int>
     */
    private function buildFieldToStepMap(): array
    {
        $map = [];

        if (!$this->isMultiStep()) {
            return $map;
        }

        foreach ($this->config['steps'] as $i => $step) {
            foreach (($step['fields'] ?? []) as $field) {
                if (isset($field['id'])) {
                    $map[$field['id']] = $i;
                }
            }
        }

        return $map;
    }

    /**
     * Returns required field IDs grouped by step index.
     * Used by the JS step validator.
     *
     * @return array<int, list<string>>
     */
    private function buildStepRequiredMap(): array
    {
        $map = [];

        if (!$this->isMultiStep()) {
            return $map;
        }

        foreach ($this->config['steps'] as $i => $step) {
            $map[$i] = [];
            foreach (($step['fields'] ?? []) as $field) {
                if (!empty($field['required']) && isset($field['id'])) {
                    $map[$i][] = $field['id'];
                }
            }
        }

        return $map;
    }

    /* -------------------------------------------------------------------------
     * Processing (AJAX handler)
     * ---------------------------------------------------------------------- */

    public function process(): void
    {
        // Rate limit BEFORE the nonce check — a flooding script doesn't need a
        // valid nonce to cause load (check_ajax_referer() dies cheaply on a bad
        // nonce, but WP still bootstraps the full request each time), so this
        // has to be the very first thing that runs.
        $rateLimit = $this->config['rate_limit'] ?? ['max' => 5, 'window' => 60];
        if ($rateLimit !== false) {
            $max = $rateLimit['max'] ?? 5;
            $window = $rateLimit['window'] ?? 60;
            $ip = SubmissionsHandler::getUserIp();

            if (RateLimiter::tooManyAttempts($this->id, $ip, $max, $window)) {
                wp_send_json_error([
                    'general' => $this->config['messages']['rate_limited']
                        ?? __('Too many attempts. Please wait a moment and try again.', 'taw-core'),
                ]);
            }
        }

        check_ajax_referer($this->id . '_action', $this->id . '_nonce');

        // Honeypot — silently succeed so bots think they submitted correctly.
        if (!empty($_POST['taw_hp_check'])) {
            wp_send_json_success();
        }

        // Turnstile — checked after the cheap local checks above (rate limit,
        // nonce, honeypot), since this one costs an outbound HTTP call to
        // Cloudflare; no point paying that cost for a request that was going
        // to be rejected locally anyway.
        if (!empty($this->config['turnstile']) && Turnstile::isConfigured()) {
            $token = isset($_POST['cf-turnstile-response']) ? (string) wp_unslash($_POST['cf-turnstile-response']) : '';

            if (!Turnstile::verify($token, SubmissionsHandler::getUserIp())) {
                wp_send_json_error([
                    'general' => $this->config['messages']['turnstile_failed']
                        ?? __('We could not verify you are human. Please try again.', 'taw-core'),
                ]);
            }
        }

        $inputFields = $this->getInputFields();

        // First pass: collect raw values so conditions can be evaluated.
        // 'image' fields are skipped here — uploaded files live in $_FILES,
        // not $_POST, and are handled entirely separately below.
        $raw = [];
        foreach ($inputFields as $field) {
            if (($field['type'] ?? '') === 'image') {
                continue;
            }

            $posted = $_POST[$field['id']] ?? null;

            // checkbox_group arrives as an array when names use the [] suffix.
            if (is_array($posted)) {
                $raw[$field['id']] = implode(',', array_map('sanitize_text_field', wp_unslash($posted)));
            } else {
                $raw[$field['id']] = $posted !== null ? wp_unslash($posted) : '';
            }
        }

        $data   = [];
        $errors = [];

        foreach ($inputFields as $field) {
            $fieldId = $field['id'];

            if (!$this->conditionsMet($field['conditions'] ?? [], $raw)) {
                continue;
            }

            // 'image' fields never reach the $_POST-based checks below —
            // uploads are binary, not string data, and need their own
            // upload/mime handling (see processImageUpload()).
            if (($field['type'] ?? '') === 'image') {
                $result = $this->processImageUpload($field);
                if ($result['error'] !== null) {
                    $errors[$fieldId] = $result['error'];
                } else {
                    $data[$fieldId] = $result['value'];
                }
                continue;
            }

            $value = $raw[$fieldId];
            $label = $field['label'] ?? $fieldId;

            // 'required_if' reuses the same rule syntax as 'conditions', but only
            // governs whether blankness is an error — unlike 'conditions', it never
            // hides or skips the field, since the whole point is a field that stays
            // visible/submitted either way and is only sometimes mandatory.
            $isRequired = !empty($field['required'])
                || (!empty($field['required_if']) && $this->conditionsMet($field['required_if'], $raw));

            if ($isRequired && $this->isBlank((string) $value, $field['type'] ?? 'text')) {
                $errors[$fieldId] = $this->requiredMessage($field, $label);
                continue;
            }

            // Skip length/pattern/range checks on an empty, non-required field —
            // "optional and blank" shouldn't fail a min_length/pattern rule.
            if ('' !== trim((string) $value)) {
                $ruleError = $this->validateRules($field, (string) $value, $label);
                if ($ruleError !== null) {
                    $errors[$fieldId] = $ruleError;
                    continue;
                }
            }

            $sanitized = $this->sanitize($value, $field['type'] ?? 'text');

            // Check the raw value's blankness, not the sanitized value's — sanitize_email()
            // reduces an unfixable value (e.g. missing "@") to '', which would otherwise look
            // like "nothing to validate" and let a malformed, non-blank input through as blank.
            if (($field['type'] ?? '') === 'email' && '' !== trim((string) $value) && !is_email($sanitized)) {
                $errors[$fieldId] = $this->emailMessage($field);
            }

            $data[$fieldId] = $sanitized;
        }

        if (!empty($errors)) {
            wp_send_json_error(['errors' => $errors]);
        }

        $pageUrl = isset($_POST['taw_form_page_url'])
            ? esc_url_raw(wp_unslash($_POST['taw_form_page_url']))
            : '';

        // Save first — guaranteed record regardless of email outcome.
        $postId = SubmissionsHandler::saveSubmission($this->id, $inputFields, $data, $this->config['webhook'] ?? [], $pageUrl);

        // Optional custom processing (e.g. creating a post from the submitted
        // data) — runs after the audit record above is guaranteed to exist,
        // so a failure here still leaves a trace of what was submitted.
        // Throw a \RuntimeException to reject the submission with a message
        // shown to the submitter — the *only* exception type whose message
        // is ever surfaced. Anything else is treated as unexpected (a bug, a
        // DB failure, etc.) and logged instead: this handler runs for
        // anonymous, unauthenticated submitters (wp_ajax_nopriv_), so
        // echoing an arbitrary exception's message back to them would risk
        // leaking internal detail (file paths, query fragments, stack-trace-
        // adjacent text) the same way a raw PHP error display would.
        if (isset($this->config['on_submit']) && is_callable($this->config['on_submit'])) {
            try {
                ($this->config['on_submit'])($data, $postId);
            } catch (\RuntimeException $e) {
                $this->cleanupUploadedFiles($data);
                wp_send_json_error(['general' => $e->getMessage()]);
            } catch (\Throwable $e) {
                Logger::error(
                    'form.on_submit_callback_threw',
                    sprintf('on_submit callback for form "%s" threw an unexpected %s.', $this->id, get_class($e)),
                    ['form_id' => $this->id, 'exception' => get_class($e), 'error' => $e->getMessage()],
                );
                $this->cleanupUploadedFiles($data);
                wp_send_json_error(['general' => $this->generalMessage()]);
            }
        }

        $sent = $this->sendEmail($data);
        if (!$sent) {
            Logger::error(
                'form.email_delivery_failed',
                sprintf('Email delivery failed for form "%s" — submission was saved to the database.', $this->id),
                ['form_id' => $this->id],
            );
        }

        $success = [
            'message' => $this->config['messages']['success'] ?? __('Thank you! Your message has been sent.', 'taw-core'),
        ];
        $redirect = $this->redirectUrl();
        if ($redirect !== null) {
            $success['redirect'] = $redirect;
        }

        wp_send_json_success($success);
    }

    /** A form-level `messages.{$key}` the theme set, or null. */
    private function configuredMessage(string $key): ?string
    {
        $message = $this->config['messages'][$key] ?? null;

        return is_string($message) && $message !== '' ? $message : null;
    }

    /**
     * What the visitor sees when a submission fails unexpectedly (an
     * on_submit callback threw something other than a \RuntimeException):
     * `messages.general`, else the built-in text. Never the error itself.
     */
    private function generalMessage(): string
    {
        return $this->configuredMessage('general') ?? __('Something went wrong. Please try again.', 'taw-core');
    }

    /**
     * The optional `'redirect'` config key as the URL to send the visitor to
     * after a successful submission, or null to show the inline success
     * message only (as without the key). A site-relative path (`/thank-you/`)
     * resolves through home_url(); an absolute URL is taken as is. Checked
     * here, at submission time, with wp_validate_redirect() (this site's host
     * or an `allowed_redirect_hosts` one): anything else is ignored with one
     * warning naming the form only, never what was submitted.
     */
    private function redirectUrl(): ?string
    {
        $configured = $this->config['redirect'] ?? null;
        if ($configured === null || $configured === '' || $configured === false) {
            return null;
        }

        $target = is_string($configured) ? trim($configured) : '';
        if ($target !== '' && !preg_match('#^[a-z][a-z0-9+.\-]*:#i', $target) && !str_starts_with($target, '//')) {
            $target = home_url('/' . ltrim($target, '/'));
        }

        $valid = $target !== '' ? (string) wp_validate_redirect($target, '') : '';
        if ($valid === '') {
            Logger::warning(
                'form.redirect_rejected',
                sprintf('The redirect for form "%s" is not a path or a URL on this site; the success message shows instead.', $this->id),
                ['form_id' => $this->id],
            );
            return null;
        }

        return $valid;
    }

    /* -------------------------------------------------------------------------
     * Sanitize / Conditions
     * ---------------------------------------------------------------------- */

    /**
     * Resolve the error message for a missing required field. Precedence:
     * field-level 'required_message' > form-level 'messages.required' >
     * built-in English default.
     */
    private function requiredMessage(array $field, string $label): string
    {
        /* translators: %s: field label */
        $template = $this->config['messages']['required'] ?? __('%s is required.', 'taw-core');

        return $field['required_message'] ?? sprintf($template, $label);
    }

    /**
     * Resolve the error message for an invalid email field. Precedence:
     * field-level 'email_message' > form-level 'messages.email' > built-in
     * English default. No label interpolation — unlike the other rules,
     * the built-in default doesn't reference the field name.
     */
    private function emailMessage(array $field): string
    {
        return $field['email_message']
            ?? $this->config['messages']['email']
            ?? __('Invalid email address.', 'taw-core');
    }

    /**
     * Validate a non-empty field value against its optional min_length,
     * max_length, pattern, min, and max rules. Only called for values that
     * already passed the required check and aren't blank — an optional
     * empty field never fails these.
     *
     * @return string|null Error message, or null if the value is valid.
     */
    private function validateRules(array $field, string $value, string $label): ?string
    {
        if (isset($field['min_length']) && mb_strlen($value) < (int) $field['min_length']) {
            /* translators: 1: field label, 2: minimum length */
            $template = $this->config['messages']['min_length'] ?? __('%1$s must be at least %2$d characters.', 'taw-core');
            return $field['min_length_message'] ?? sprintf($template, $label, (int) $field['min_length']);
        }

        if (isset($field['max_length']) && mb_strlen($value) > (int) $field['max_length']) {
            /* translators: 1: field label, 2: maximum length */
            $template = $this->config['messages']['max_length'] ?? __('%1$s must be no more than %2$d characters.', 'taw-core');
            return $field['max_length_message'] ?? sprintf($template, $label, (int) $field['max_length']);
        }

        if (!empty($field['pattern'])) {
            // Field-authored regex, not user input — @ delimiter avoids clashing
            // with a pattern that itself contains a forward slash.
            $matched = @preg_match('@^(?:' . $field['pattern'] . ')$@u', $value);
            if ($matched === false) {
                // Malformed pattern in the field config itself — a developer
                // error, not a user-input problem. Fail safe (reject) and log,
                // rather than silently accepting anything.
                Logger::warning(
                    'form.invalid_field_pattern',
                    sprintf('Invalid regex pattern in field "%s" — rejecting the value fail-safe.', $field['id']),
                    ['form_id' => $this->id, 'field_id' => $field['id'], 'pattern' => $field['pattern']],
                );
                return sprintf(__('%s could not be validated.', 'taw-core'), $label);
            }
            if ($matched === 0) {
                $template = $this->config['messages']['pattern'] ?? __('%s is not in the correct format.', 'taw-core');
                return $field['pattern_message'] ?? sprintf($template, $label);
            }
        }

        if (($field['type'] ?? '') === 'number' && is_numeric($value)) {
            $numeric = (float) $value;

            if (isset($field['min']) && $numeric < (float) $field['min']) {
                /* translators: 1: field label, 2: minimum value */
                $template = $this->config['messages']['min'] ?? __('%1$s must be at least %2$s.', 'taw-core');
                return $field['min_message'] ?? sprintf($template, $label, $field['min']);
            }

            if (isset($field['max']) && $numeric > (float) $field['max']) {
                /* translators: 1: field label, 2: maximum value */
                $template = $this->config['messages']['max'] ?? __('%1$s must be no more than %2$s.', 'taw-core');
                return $field['max_message'] ?? sprintf($template, $label, $field['max']);
            }
        }

        return null;
    }

    private function sanitize(mixed $value, string $type): string
    {
        return match ($type) {
            'email'         => sanitize_email($value),
            'textarea'      => sanitize_textarea_field($value),
            'wysiwyg'       => wp_kses_post($value),
            'url'           => esc_url_raw($value),
            'date'          => sanitize_text_field($value),
            'checkbox'      => ($value === '1') ? '1' : '0',
            'radio'         => sanitize_text_field($value),
            'checkbox_group'=> sanitize_text_field($value), // comma-separated
            default         => sanitize_text_field($value),
        };
    }

    /**
     * Whether a required field's raw value counts as empty. Plain string
     * fields use a simple trim(); 'wysiwyg' fields need their tags stripped
     * first, since TinyMCE's own "empty" state serializes as '<p>&nbsp;</p>'
     * — a value that would otherwise pass a naive trim() check even though
     * the editor is visually empty.
     */
    private function isBlank(string $value, string $type): bool
    {
        if ($type === 'wysiwyg') {
            return '' === trim(wp_strip_all_tags($value));
        }

        return '' === trim($value);
    }

    /**
     * Handles a single 'image' field's uploaded file, entirely outside the
     * $_POST-based pipeline above — uploads live in $_FILES. Never returns
     * both a value and an error.
     *
     * @return array{value: int, error: string|null}
     */
    private function processImageUpload(array $field): array
    {
        $fieldId = $field['id'];
        $label   = $field['label'] ?? $fieldId;
        $file    = $_FILES[$fieldId] ?? null;
        $error   = $file['error'] ?? UPLOAD_ERR_NO_FILE;

        if ($error === UPLOAD_ERR_NO_FILE) {
            if (!empty($field['required'])) {
                return ['value' => 0, 'error' => $this->requiredMessage($field, $label)];
            }
            return ['value' => 0, 'error' => null];
        }

        if ($error !== UPLOAD_ERR_OK) {
            /* translators: %s: field label */
            $message = $field['upload_message'] ?? sprintf(__('%s could not be uploaded. Please try a different file.', 'taw-core'), $label);
            return ['value' => 0, 'error' => $message];
        }

        // admin-ajax.php (both wp_ajax_ and wp_ajax_nopriv_ contexts) does
        // NOT auto-load these — they're admin-panel-specific includes only
        // pulled in by wp-admin/includes/admin.php, which admin-ajax.php
        // deliberately skips to stay lightweight.
        require_once ABSPATH . 'wp-admin/includes/file.php';
        require_once ABSPATH . 'wp-admin/includes/image.php';
        require_once ABSPATH . 'wp-admin/includes/media.php';

        // 0 = unattached — the real post this belongs to (if any) doesn't
        // exist yet at validation time; a registrant's 'on_submit' callback
        // attaches it to whatever it creates (e.g. via set_post_thumbnail()).
        $attachmentId = media_handle_upload($fieldId, 0);

        if (is_wp_error($attachmentId)) {
            return ['value' => 0, 'error' => $field['upload_message'] ?? $attachmentId->get_error_message()];
        }

        // media_handle_upload() only enforces WordPress's general upload
        // mime whitelist, not that the file is specifically an image — the
        // client-side accept="image/*" hint is trivially bypassable, so this
        // is the authoritative check for what an 'image' field promises.
        if (!wp_attachment_is_image($attachmentId)) {
            wp_delete_attachment($attachmentId, true);
            /* translators: %s: field label */
            $message = $field['upload_message'] ?? sprintf(__('%s must be an image file.', 'taw-core'), $label);
            return ['value' => 0, 'error' => $message];
        }

        return ['value' => (int) $attachmentId, 'error' => null];
    }

    /**
     * Deletes any attachments this submission's 'image' field(s) uploaded —
     * called when 'on_submit' rejects the submission after the upload
     * already succeeded, so a failed submission doesn't leave a real,
     * disk-consuming attachment permanently orphaned in the Media Library
     * (nothing else would ever clean it up, since it was never attached to
     * whatever on_submit failed to create).
     */
    private function cleanupUploadedFiles(array $data): void
    {
        foreach ($this->getInputFields() as $field) {
            if (($field['type'] ?? '') === 'image' && !empty($data[$field['id']])) {
                wp_delete_attachment((int) $data[$field['id']], true);
            }
        }
    }

    /**
     * Returns true when the conditions array is satisfied by $values.
     *
     * Conditions format (backwards-compatible):
     *
     *   // AND (all rules must pass — default)
     *   'conditions' => [
     *       ['field' => 'x', 'operator' => '==', 'value' => 'y'],
     *   ]
     *
     *   // OR (any rule must pass)
     *   'conditions' => [
     *       'relation' => 'any',
     *       'rules' => [
     *           ['field' => 'x', 'operator' => '==', 'value' => 'y'],
     *           ['field' => 'x', 'operator' => '==', 'value' => 'z'],
     *       ],
     *   ]
     *
     * @param array<mixed>         $conditions
     * @param array<string, mixed> $values
     */
    private function conditionsMet(array $conditions, array $values): bool
    {
        if (empty($conditions)) {
            return true;
        }

        $relation = $conditions['relation'] ?? 'all';
        $rules    = $conditions['rules']    ?? $conditions;

        // Filter to actual rule objects (handles the case where 'relation' key bleeds in).
        $rules = array_values(array_filter($rules, fn($r) => is_array($r) && isset($r['field'])));

        if (empty($rules)) {
            return true;
        }

        foreach ($rules as $rule) {
            $field    = $rule['field']    ?? '';
            $operator = $rule['operator'] ?? '==';
            $expected = (string) ($rule['value'] ?? '');
            $actual   = (string) ($values[$field] ?? '');

            $passes = match ($operator) {
                '!='       => $actual !== $expected,
                '>'        => (float) $actual >  (float) $expected,
                '<'        => (float) $actual <  (float) $expected,
                '>='       => (float) $actual >= (float) $expected,
                '<='       => (float) $actual <= (float) $expected,
                'contains' => str_contains($actual, $expected),
                default    => $actual === $expected,
            };

            if ($relation === 'any' && $passes) {
                return true;
            }

            if ($relation !== 'any' && !$passes) {
                return false;
            }
        }

        return $relation !== 'any';
    }

    /* -------------------------------------------------------------------------
     * Email
     * ---------------------------------------------------------------------- */

    private function sendEmail(array $data): bool
    {
        // 'email' => false: the form sends nothing itself (e.g. its
        // 'on_submit' callback sends its own designed email instead).
        if (($this->config['email'] ?? null) === false) {
            return true;
        }

        $emailConfig = $this->config['email'] ?? [];
        $templateIn  = $emailConfig['to_self']['template']   ?? null;
        $templateOut = $emailConfig['to_client']['template'] ?? null;

        if ($templateIn && $templateOut) {
            return $this->sendWithTemplate($data);
        }

        $to      = $emailConfig['to'] ?? get_option('admin_email');
        $subject = $emailConfig['subject'] ?? 'New Form Submission';
        $body    = 'New submission from ' . get_bloginfo('name') . ":\n\n";
        $headers = [];

        foreach ($this->getInputFields() as $field) {
            $body .= ($field['label'] ?? $field['id']) . ': ' . ($data[$field['id']] ?? '-') . "\n";
        }

        foreach ($this->getInputFields() as $field) {
            if (($field['type'] ?? '') === 'email' && !empty($data[$field['id']])) {
                $headers[] = 'Reply-To: ' . $data[$field['id']];
                break;
            }
        }

        return wp_mail($to, $subject, $body, $headers);
    }

    /**
     * Every {{variable}} placeholder here — both {{all_fields}} and each
     * individual {{field_id}} — is HTML-escaped via esc_html() before it
     * reaches MailTemplate::compile(), which interpolates values directly
     * into an HTML email body (Content-Type: text/html) with no escaping
     * of its own. Fields are already plain-text-sanitized upstream
     * (sanitize_text_field()), so esc_html() only ever neutralizes HTML
     * metacharacters (<, >, &, quotes) in submitted content — it never
     * strips legitimate data. This applies even to placeholders a template
     * uses inside an attribute (e.g. a mailto: href built from an email
     * field): HTML-entity-encoding is the correct encoding for attribute
     * values too, not just element text. There is intentionally no raw,
     * unescaped variant of these placeholders — a template that needs a
     * truly raw value has to source it another way.
     */
    private function sendWithTemplate(array $formData): bool
    {
        $emailConfig = $this->config['email'];

        $replacements = [
            'form_id'   => $this->id,
            'site_name' => get_bloginfo('name'),
        ];

        $allFields = '';
        foreach ($this->getInputFields() as $field) {
            $label                       = $field['label'] ?? $field['id'];
            $value                       = $formData[$field['id']] ?? '-';
            $replacements[$field['id']] = esc_html($value);
            $allFields                  .= '<p><strong>' . esc_html($label) . ':</strong> ' . esc_html($value) . '</p>';
        }
        $replacements['all_fields'] = $allFields;

        $shared = array_merge($replacements, ['site_url' => get_site_url()]);

        // 'to' accepts a single address, an array of addresses, or a
        // pre-joined comma-separated string — wp_mail() (which Mailer::send()
        // forwards to unmodified) already treats a comma-separated string as
        // multiple recipients, so an array is just joined here for callers'
        // convenience. Falls back to admin_email, same as before this option
        // existed, so every existing form config keeps working unchanged.
        $toSelf = $emailConfig['to_self']['to'] ?? get_option('admin_email');
        if (is_array($toSelf)) {
            $toSelf = implode(', ', array_filter($toSelf));
        }

        try {
            (new Mailer())
                ->to((string) $toSelf)
                ->subject($emailConfig['to_self']['subject'] ?? 'New Form Submission')
                ->template($emailConfig['to_self']['template'])
                ->setVariables($shared)
                ->send();

            $clientEmail = null;
            foreach ($this->getInputFields() as $field) {
                if (($field['type'] ?? '') === 'email' && !empty($formData[$field['id']])) {
                    $clientEmail = $formData[$field['id']];
                    break;
                }
            }

            if ($clientEmail) {
                $shared['client_name'] = esc_html($formData['name'] ?? '');

                (new Mailer())
                    ->to($clientEmail)
                    ->subject($emailConfig['to_client']['subject'] ?? "Got your message — I'll be in touch soon")
                    ->template($emailConfig['to_client']['template'])
                    ->setVariables($shared)
                    ->send();
            }
        } catch (\Throwable $e) {
            Logger::error(
                'form.send_with_template_failed',
                sprintf('sendWithTemplate failed for form "%s".', $this->id),
                ['form_id' => $this->id, 'exception' => get_class($e), 'error' => $e->getMessage()],
            );
            return false;
        }

        return true;
    }

    /* -------------------------------------------------------------------------
     * Rendering
     * ---------------------------------------------------------------------- */

    /**
     * The full URL of the page currently being rendered, built from the
     * actual request rather than get_permalink() — forms can be embedded
     * outside The Loop (headers, footers, sidebars) where a global $post
     * isn't reliably available, and this needs to work in every context.
     */
    private static function currentPageUrl(): string
    {
        $host = $_SERVER['HTTP_HOST'] ?? (string) wp_parse_url(home_url(), PHP_URL_HOST);
        $uri  = $_SERVER['REQUEST_URI'] ?? '/';

        return (is_ssl() ? 'https://' : 'http://') . $host . $uri;
    }

    public function render(): void
    {
        $this->ensureStyle();

        $formId      = esc_attr($this->id);
        $ajaxUrl     = esc_url(admin_url('admin-ajax.php'));
        $isMultiStep = $this->isMultiStep();

        // The JS submit handler always sends the request as multipart
        // (new FormData(form)) regardless of this attribute, but it's still
        // correct HTML to declare it whenever an 'image' field is present.
        $hasImageField = false;
        foreach ($this->getInputFields() as $field) {
            if (($field['type'] ?? '') === 'image') {
                $hasImageField = true;
                break;
            }
        }

        echo '<form method="post"'
            . ' action="' . $ajaxUrl . '"'
            . ' class="taw-form' . $this->extraClasses('class') . '"'
            . ' data-taw-form="' . $formId . '"'
            . ($isMultiStep ? ' data-taw-multistep' : '')
            . ($hasImageField ? ' enctype="multipart/form-data"' : '')
            . ' novalidate>';

        wp_nonce_field($this->id . '_action', $this->id . '_nonce');
        echo '<input type="hidden" name="action" value="taw_form_' . $formId . '">';
        echo '<input type="hidden" name="taw_form_id" value="' . $formId . '">';

        // Captured server-side at render time (not read from the submission
        // request's Referer header, which browsers/privacy tools can strip
        // or omit) — the same form can be embedded on many different pages,
        // and downstream automations (an n8n webhook routing submissions to
        // different spreadsheets by page/section, for example) need to know
        // which one this particular submission came from.
        echo '<input type="hidden" name="taw_form_page_url" value="' . esc_attr(self::currentPageUrl()) . '">';

        // Honeypot — hidden from real users, filled by bots.
        echo '<div style="display:none;" aria-hidden="true">';
        echo '<label>Leave this empty <input type="text" name="taw_hp_check" value="" tabindex="-1" autocomplete="off"></label>';
        echo '</div>';

        if (!empty($this->config['turnstile'])) {
            $this->renderTurnstile();
        }

        echo '<div class="taw-hidden taw-general-error" data-taw-general-error role="alert"></div>';

        if ($isMultiStep) {
            $this->renderMultiStepBody();
        } else {
            $submitLabel  = $this->config['submit_label'] ?? __('Send Message', 'taw-core');
            $loadingLabel = $this->config['submit_loading_label'] ?? __('Sending...', 'taw-core');

            echo '<div class="taw-form-grid">';
            foreach (($this->config['fields'] ?? []) as $field) {
                $this->renderField($field);
            }
            echo '</div>';

            echo '<div class="taw-hidden taw-success" data-taw-success role="status"></div>';

            echo '<div class="taw-form-actions">';
            $this->renderSubmitButton($submitLabel, $loadingLabel);
            echo '</div>';
        }

        echo '</form>';

        $this->renderScript();
    }

    private function renderMultiStepBody(): void
    {
        $steps        = $this->config['steps'];
        $count        = count($steps);
        $submitLabel  = $this->config['submit_label'] ?? __('Submit', 'taw-core');
        $loadingLabel = $this->config['submit_loading_label'] ?? __('Sending...', 'taw-core');
        $prevLabel    = $this->config['prev_label'] ?? __('Back', 'taw-core');
        $nextLabel    = $this->config['next_label'] ?? __('Next', 'taw-core');

        // ── Compact progress (mobile) ─────────────────────────────
        $firstTitle = $steps[0]['title'] ?? '';
        echo '<div class="taw-step-progress" data-taw-step-progress aria-hidden="true">';
        echo '<div class="taw-step-progress-meta">';
        echo '<span class="taw-step-progress-count" data-taw-step-progress-count>1 / ' . $count . '</span>';
        echo '<span class="taw-step-progress-title" data-taw-step-progress-title>' . esc_html($firstTitle) . '</span>';
        echo '</div>';
        echo '<div class="taw-step-progress-track"><div class="taw-step-progress-fill" data-taw-step-progress-fill></div></div>';
        echo '</div>';

        // ── Step indicator (desktop) ──────────────────────────────
        echo '<div class="taw-step-indicator" data-taw-step-indicator aria-label="Form progress">';
        foreach ($steps as $i => $step) {
            echo '<div class="taw-step-dot' . ($i === 0 ? ' is-active' : '') . '" data-taw-step-dot="' . $i . '">';
            echo '<span class="taw-step-dot-number">' . ($i + 1) . '</span>';
            if (!empty($step['title'])) {
                echo '<span class="taw-step-dot-label">' . esc_html($step['title']) . '</span>';
            }
            echo '</div>';

            if ($i < $count - 1) {
                echo '<div class="taw-step-connector" data-taw-step-connector="' . $i . '"></div>';
            }
        }
        echo '</div>';

        // ── Step panels ───────────────────────────────────────────
        foreach ($steps as $i => $step) {
            echo '<div class="taw-step-panel" data-taw-step-panel="' . $i . '"' . ($i > 0 ? ' hidden' : '') . '>';
            echo '<div class="taw-form-grid">';
            foreach (($step['fields'] ?? []) as $field) {
                $this->renderField($field);
            }
            echo '</div>';
            echo '</div>';
        }

        echo '<div class="taw-hidden taw-success" data-taw-success role="status"></div>';

        // ── Navigation buttons ────────────────────────────────────
        echo '<div class="taw-form-actions" data-taw-form-actions>';

        echo '<button type="button" class="taw-btn taw-btn-secondary" data-taw-prev hidden>';
        echo esc_html($prevLabel);
        echo '</button>';

        echo '<button type="button" class="taw-btn taw-btn-primary' . $this->extraClasses('button_class') . '" data-taw-next>';
        echo esc_html($nextLabel);
        echo '</button>';

        echo '<div data-taw-submit-wrap hidden>';
        $this->renderSubmitButton($submitLabel, $loadingLabel);
        echo '</div>';

        echo '</div>';
    }

    /**
     * Extra CSS class(es) a form's own config appends to one of the
     * framework's fixed class lists — `'class'` on the `<form>`,
     * `'button_class'` on the primary buttons (submit, and Next on a
     * multi-step form). Returns a leading-space, attribute-escaped string
     * ready to concatenate after the built-in classes (or `''` when unset),
     * so the defaults are never replaced — only added to. That's the
     * per-form styling hook: a theme scopes overrides to `.my-form
     * .taw-input` instead of an ancestor wrapper it has to invent, and
     * different forms on one site can carry different button treatments.
     *
     * Developer-authored config (same trust level as every other
     * `Form::register()` option), escaped for attribute context only.
     */
    private function extraClasses(string $key): string
    {
        $classes = $this->config[$key] ?? '';
        if (!is_string($classes)) {
            return '';
        }

        $classes = trim($classes);

        return $classes === '' ? '' : ' ' . esc_attr($classes);
    }

    private function renderSubmitButton(string $label, string $loadingLabel): void
    {
        echo '<button type="submit" data-taw-submit'
            . ' data-loading-label="' . esc_attr($loadingLabel) . '"'
            . ' class="taw-btn taw-btn-primary' . $this->extraClasses('button_class') . '">';
        echo '<svg class="taw-hidden taw-btn-spinner" data-taw-spinner'
            . ' xmlns="http://www.w3.org/2000/svg" fill="none" viewBox="0 0 24 24">'
            . '<circle class="taw-spinner-track" cx="12" cy="12" r="10" stroke="currentColor" stroke-width="4"></circle>'
            . '<path class="taw-spinner-fill" fill="currentColor" d="M4 12a8 8 0 018-8V0C5.373 0 0 5.373 0 12h4z"></path>'
            . '</svg>';
        echo '<span data-taw-submit-label>' . esc_html($label) . '</span>';
        $this->renderSubmitIcon();
        echo '</button>';
    }

    /**
     * Render an optional icon inside the submit button, after the label —
     * `'submit_icon' => 'send'` (a Lucide icon name, via `Lucide::render()`)
     * or `'submit_icon' => '<svg>...</svg>'` (raw SVG/HTML, printed as-is).
     * No config, no output — the default submit button is unchanged.
     *
     * No `Lucide::isEnabled()` gate: per Lucide's own docblock, `render()`
     * needs no `enable()` call — only the admin *picker* (the `icon`
     * metabox field type) is gated behind it. `submit_icon` is a direct,
     * developer-authored `Lucide::render()` call, same as a template
     * echoing an icon by hand, so it follows that same rule; an unknown
     * icon name (Lucide never vendored, or the icon system never enabled)
     * makes `Lucide::render()` itself return `''`, which this method
     * already treats as "render nothing."
     *
     * `'submit_icon'` is developer-authored config (the same trust level as
     * every other `Form::register()` option, e.g. Metabox's own `icon`
     * metabox-config key), not end-user input, so raw HTML is printed
     * without `wp_kses_post()` — same trust model as that field.
     *
     * Wrapped in `aria-hidden="true"`: the button's accessible name already
     * comes from the label span, so the icon is decorative.
     */
    private function renderSubmitIcon(): void
    {
        $icon = $this->config['submit_icon'] ?? '';
        if ($icon === '' || !is_string($icon)) {
            return;
        }

        $markup = str_starts_with(ltrim($icon), '<') ? $icon : Lucide::render($icon);

        if ($markup === '') {
            return;
        }

        echo '<span class="taw-btn-icon" aria-hidden="true">' . $markup . '</span>';
    }

    /**
     * Render the Cloudflare Turnstile widget, if configured. A form can opt
     * in via `'turnstile' => true`, but this only actually renders anything
     * when TAW_TURNSTILE_SITE_KEY is defined — an opted-in form on a site
     * that hasn't configured keys yet degrades to "no widget, no
     * server-side check" (see process()) rather than blocking submission
     * outright, with a WP_DEBUG-only notice so misconfiguration is visible
     * to developers, not to visitors.
     */
    private function renderTurnstile(): void
    {
        $siteKey = Turnstile::siteKey();

        if ($siteKey === null) {
            if (defined('WP_DEBUG') && WP_DEBUG) {
                // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_trigger_error
                trigger_error(
                    '[TAW Form] Form "' . esc_html($this->id) . '" has \'turnstile\' => true, '
                    . 'but TAW_TURNSTILE_SITE_KEY/TAW_TURNSTILE_SECRET_KEY are not defined. '
                    . 'The widget will not render and no verification will run.',
                    E_USER_WARNING
                );
            }
            return;
        }

        Turnstile::enqueueScript();

        echo '<div class="cf-turnstile" data-sitekey="' . esc_attr($siteKey) . '" data-theme="light"></div>';
        // Explicit-mode render call for this specific widget — see the doc
        // comment on Turnstile::enqueueScript() for why implicit
        // (auto-scanning) mode doesn't work once a page-transition library
        // is in the picture. Inline (no `src`), so it's covered by the
        // same "re-run inline scripts after a client-side navigation"
        // fix (whatever form it takes on a given site) as Form's own
        // submit-handler script below.
        echo '<script>window.TAWTurnstile.render(document.currentScript.previousElementSibling);</script>';
    }

    /* -------------------------------------------------------------------------
     * Field rendering
     * ---------------------------------------------------------------------- */

    /**
     * Renders a "?" trigger + popover for a field's optional 'help' string,
     * e.g. a plain-language privacy summary next to a consent checkbox.
     * No-op if 'help' isn't set. Always called as a sibling of the field's
     * <label>, never nested inside one — a <label> wrapping a
     * checkbox/radio toggles that control on any click inside it,
     * including on the trigger button.
     *
     * Default trigger is CSS-only (:hover / :focus in form.css) — no JS
     * dependency, works for touch/keyboard via focus as well as mouse
     * hover. Hover proved hard to use for longer popups in practice (the
     * pointer has to cross from the trigger into the popup to scroll it,
     * and hover is lost the instant it leaves either element), so a field
     * can opt into 'trigger_on_click' => true instead: hover/focus do
     * nothing, and the popup opens/closes only via the click handling in
     * renderScript(), tracked through the trigger's aria-expanded state
     * (also what form.css keys off of for the click variant).
     *
     * 'help_modal' => true goes a step further: instead of a popover
     * anchored to the trigger, the help text opens as a centered modal
     * dialog with its own dimmed backdrop — for cases where an anchored
     * popup still reads as "attached to one small icon" rather than as
     * its own piece of content. Implies click triggering regardless of
     * 'trigger_on_click' (a full-screen backdrop opening/closing on
     * hover would be unusable).
     *
     * Renders a native <dialog> (opened via .showModal() in
     * renderScript()), not a positioned <span> — deliberately. A
     * fixed-position "backdrop" span, however high its own z-index,
     * still only ever competes for stacking order within whichever
     * ancestor's stacking context it happens to be nested in (anything
     * with position + a non-auto z-index, transform, opacity < 1,
     * filter, isolation, or will-change creates one). Since this markup
     * can land inside an arbitrary page's arbitrary section wrappers,
     * there's no z-index value that's safe from ending up trapped behind
     * something like a fixed header with its own stacking context and a
     * lower-looking-but-actually-unrelated z-index (confirmed happening
     * in practice: a section wrapper with position:relative; z-index:1
     * silently sank a backdrop with z-index:1000 behind a header at
     * z-index:50). A native <dialog>'s top layer is a real fix, not a
     * bigger number — it renders above the entire document tree by
     * construction, independent of ancestor stacking contexts entirely.
     */
    private function renderHelp(array $field): void
    {
        if (empty($field['help'])) {
            return;
        }

        $isModal        = !empty($field['help_modal']);
        $clickTriggered = $isModal || !empty($field['trigger_on_click']);

        $wrapperClasses = ['taw-help'];
        if ($clickTriggered) {
            $wrapperClasses[] = 'taw-help--click';
        }
        if ($isModal) {
            $wrapperClasses[] = 'taw-help--modal';
        }

        $triggerAttrs = $clickTriggered
            ? ' aria-haspopup="' . ($isModal ? 'dialog' : 'true') . '" aria-expanded="false"'
            : '';

        $helpText = nl2br(esc_html($field['help']));

        if ($isModal) {
            printf(
                '<span class="%s"><button type="button" class="taw-help-trigger" aria-label="%s"%s>?</button>'
                    . '<dialog class="taw-help-popup"><button type="button" class="taw-help-close" aria-label="%s">&times;</button>%s</dialog></span>',
                esc_attr(implode(' ', $wrapperClasses)),
                esc_attr__('More information', 'taw-core'),
                $triggerAttrs,
                esc_attr__('Close', 'taw-core'),
                $helpText
            );
            return;
        }

        printf(
            '<span class="%s"><button type="button" class="taw-help-trigger" aria-label="%s"%s>?</button><span class="taw-help-popup" role="tooltip">%s</span></span>',
            esc_attr(implode(' ', $wrapperClasses)),
            esc_attr__('More information', 'taw-core'),
            $triggerAttrs,
            $helpText
        );
    }

    /**
     * A field's `'width'` (percent, 1–100) as its span across the form
     * grid's 12 columns. Emitted as the `--taw-span` custom property on the
     * field's wrapper — `form.css` turns it into `grid-column`. It used to
     * be an inline `grid-column: span N / span N`, which no stylesheet rule
     * can beat without `!important`; a custom property leaves `grid-column`
     * itself free for a theme to override (e.g. full-width on mobile) with
     * an ordinary selector.
     */
    private static function columnSpan(array $field): int
    {
        $width = max(1, min(100, (int) ($field['width'] ?? 100)));

        return max(1, min(12, (int) round($width / 100 * 12)));
    }

    private function renderField(array $field): void
    {
        $type = $field['type'] ?? 'text';

        // ── Structural types ──────────────────────────────────────
        if (in_array($type, self::STRUCTURAL_TYPES, true)) {
            $style = '--taw-span: ' . self::columnSpan($field) . ';';

            switch ($type) {
                case 'html':
                    echo '<div style="' . $style . '">' . wp_kses_post($field['content'] ?? '') . '</div>';
                    return;

                case 'heading':
                    echo '<div class="taw-field-heading" style="' . $style . '">';
                    echo '<h3 class="taw-heading-label">' . esc_html($field['label'] ?? '') . '</h3>';
                    if (!empty($field['subtitle'])) {
                        echo '<p class="taw-heading-subtitle">' . esc_html($field['subtitle']) . '</p>';
                    }
                    echo '</div>';
                    return;

                case 'divider':
                    echo '<hr class="taw-divider" style="' . $style . '">';
                    return;
            }
        }

        // ── Input fields ──────────────────────────────────────────
        $id          = $field['id'];
        $label       = $field['label'] ?? '';
        $placeholder = $field['placeholder'] ?? '';
        $required    = !empty($field['required']);
        $conditions  = $field['conditions'] ?? [];
        $inputClass  = 'taw-input';

        // Unlike $conditions (which hides the whole field), 'required_if' only
        // toggles this asterisk — the field itself always renders. Starts
        // `hidden`; renderScript()'s evaluateRequiredIf() reveals it once the
        // rule is met, mirroring the server-side check in process().
        $requiredIf       = $field['required_if'] ?? [];
        $requiredIfMarker = !empty($requiredIf)
            ? ' <span class="taw-required" aria-hidden="true" hidden data-taw-required-if="' . esc_attr(wp_json_encode($requiredIf)) . '">*</span>'
            : '';

        $wrapAttrs = 'class="taw-form-field"'
            . ' style="--taw-span: ' . self::columnSpan($field) . ';"'
            . ' data-taw-field-wrap="' . esc_attr($id) . '"';

        if (!empty($conditions)) {
            $wrapAttrs .= ' data-taw-conditions="' . esc_attr(wp_json_encode($conditions)) . '" hidden';
        }

        echo '<div ' . $wrapAttrs . '>';

        $labellessTypes = ['checkbox', 'radio', 'checkbox_group'];

        if ($label && !in_array($type, $labellessTypes, true)) {
            echo '<label for="' . esc_attr($id) . '" class="taw-field-label">';
            echo esc_html($label);
            if ($required) {
                echo ' <span class="taw-required" aria-hidden="true">*</span>';
            } elseif ($requiredIfMarker !== '') {
                echo $requiredIfMarker;
            }
            echo '</label>';
            $this->renderHelp($field);
        }

        switch ($type) {

            case 'textarea':
                printf(
                    '<textarea id="%1$s" name="%1$s" rows="%2$d" class="%3$s" placeholder="%4$s"%5$s%6$s></textarea>',
                    esc_attr($id),
                    intval($field['rows'] ?? 4),
                    $inputClass,
                    esc_attr($placeholder),
                    $this->lengthAttrs($field),
                    $this->autocompleteAttr($field)
                );
                break;

            case 'select':
                echo '<select id="' . esc_attr($id) . '" name="' . esc_attr($id) . '" class="' . $inputClass . '"' . $this->autocompleteAttr($field) . '>';
                // 'placeholder' names the empty choice, as it fills an empty text input.
                $emptyChoice = is_string($field['placeholder'] ?? null) && $field['placeholder'] !== ''
                    ? $field['placeholder']
                    : __('Select an option…', 'taw-core');
                echo '<option value="" disabled selected>' . esc_html($emptyChoice) . '</option>';
                foreach (($field['options'] ?? []) as $optVal => $optLabel) {
                    echo '<option value="' . esc_attr($optVal) . '">' . esc_html($optLabel) . '</option>';
                }
                echo '</select>';
                break;

            case 'radio':
                if ($label) {
                    echo '<span class="taw-field-label">' . esc_html($label);
                    if ($required) {
                        echo ' <span class="taw-required" aria-hidden="true">*</span>';
                    } elseif ($requiredIfMarker !== '') {
                        echo $requiredIfMarker;
                    }
                    echo '</span>';
                    $this->renderHelp($field);
                }
                $layout = $field['layout'] ?? 'horizontal';
                $groupClass = $layout === 'vertical'
                    ? 'taw-option-group taw-option-group--vertical'
                    : 'taw-option-group';
                echo '<div class="' . $groupClass . '" role="radiogroup">';
                foreach (($field['options'] ?? []) as $optVal => $optLabel) {
                    $optId = esc_attr($id . '_' . $optVal);
                    echo '<label class="taw-option-label">';
                    printf(
                        '<input type="radio" id="%s" name="%s" value="%s" class="taw-check">',
                        $optId,
                        esc_attr($id),
                        esc_attr($optVal)
                    );
                    echo '<span>' . esc_html($optLabel) . '</span>';
                    echo '</label>';
                }
                echo '</div>';
                break;

            case 'checkbox_group':
                if ($label) {
                    echo '<span class="taw-field-label">' . esc_html($label);
                    if ($required) {
                        echo ' <span class="taw-required" aria-hidden="true">*</span>';
                    } elseif ($requiredIfMarker !== '') {
                        echo $requiredIfMarker;
                    }
                    echo '</span>';
                    $this->renderHelp($field);
                }
                $layout = $field['layout'] ?? 'horizontal';
                $groupClass = $layout === 'vertical'
                    ? 'taw-option-group taw-option-group--vertical'
                    : 'taw-option-group';
                echo '<div class="' . $groupClass . '">';
                foreach (($field['options'] ?? []) as $optVal => $optLabel) {
                    $optId = esc_attr($id . '_' . $optVal);
                    echo '<label class="taw-option-label">';
                    printf(
                        '<input type="checkbox" id="%s" name="%s[]" value="%s" class="taw-check">',
                        $optId,
                        esc_attr($id),
                        esc_attr($optVal)
                    );
                    echo '<span>' . esc_html($optLabel) . '</span>';
                    echo '</label>';
                }
                echo '</div>';
                break;

            case 'checkbox':
                echo '<label class="taw-option-label">';
                printf(
                    '<input type="checkbox" id="%1$s" name="%1$s" value="1" class="taw-check">',
                    esc_attr($id)
                );
                if ($label) {
                    echo '<span>' . esc_html($label) . '</span>';
                }
                echo '</label>';
                // Outside the <label> — nesting the trigger inside would let
                // clicking "?" also toggle the checkbox it's paired with.
                $this->renderHelp($field);
                break;

            case 'date':
                $min = !empty($field['min_date']) ? ' min="' . esc_attr($field['min_date']) . '"' : '';
                $max = !empty($field['max_date']) ? ' max="' . esc_attr($field['max_date']) . '"' : '';
                printf(
                    '<input type="date" id="%1$s" name="%1$s" class="%2$s"%3$s%4$s%5$s>',
                    esc_attr($id),
                    $inputClass,
                    $min,
                    $max,
                    $this->autocompleteAttr($field)
                );
                break;

            case 'image':
                printf(
                    '<input type="file" id="%1$s" name="%1$s" class="%2$s" accept="image/*">',
                    esc_attr($id),
                    $inputClass
                );
                break;

            case 'wysiwyg':
                // media_buttons is off — this field type is meant for a
                // form's own body content, not a general media-embedding
                // surface; a form needing an image has the dedicated 'image'
                // field type for that. Everything else uses WP's default
                // classic-editor settings, which is what gives the built-in
                // paste-from-Word cleanup for free.
                wp_editor('', $id, [
                    'textarea_name' => $id,
                    'media_buttons' => false,
                    'quicktags'     => true,
                ]);
                break;

            default:
                // Covers: text, email, url, tel, number, password, and any valid HTML input type.
                printf(
                    '<input type="%1$s" id="%2$s" name="%2$s" class="%3$s" placeholder="%4$s"%5$s%6$s%7$s>',
                    esc_attr($type),
                    esc_attr($id),
                    $inputClass,
                    esc_attr($placeholder),
                    $this->lengthAttrs($field),
                    $type === 'number' ? $this->rangeAttrs($field) : '',
                    $this->autocompleteAttr($field)
                );
                break;
        }

        echo '<span class="taw-hidden taw-field-error" data-taw-field-error="' . esc_attr($id) . '" role="alert"></span>';
        echo '</div>';
    }

    /**
     * The `autocomplete` attribute from the field's 'autocomplete' key
     * (`given-name`, `email`, `organization`…; WCAG 2.2 1.3.5): never
     * inferred from the field's type or name. '' without the key.
     */
    private function autocompleteAttr(array $field): string
    {
        $value = $field['autocomplete'] ?? null;
        if (!is_string($value) || trim($value) === '') {
            return '';
        }

        return ' autocomplete="' . esc_attr(trim($value)) . '"';
    }

    /**
     * HTML attribute string for min_length/max_length/pattern — native
     * browser-level validation as a UX nicety. The authoritative check is
     * always server-side in process() via validateRules(); these attributes
     * can be removed from the DOM trivially, so they're a convenience, not
     * a security boundary.
     */
    private function lengthAttrs(array $field): string
    {
        $attrs = '';

        if (isset($field['min_length'])) {
            $attrs .= ' minlength="' . (int) $field['min_length'] . '"';
        }
        if (isset($field['max_length'])) {
            $attrs .= ' maxlength="' . (int) $field['max_length'] . '"';
        }
        if (!empty($field['pattern'])) {
            $attrs .= ' pattern="' . esc_attr($field['pattern']) . '"';
        }

        return $attrs;
    }

    /**
     * HTML attribute string for a number field's min/max — same
     * convenience-only caveat as lengthAttrs().
     */
    private function rangeAttrs(array $field): string
    {
        $attrs = '';

        if (isset($field['min'])) {
            $attrs .= ' min="' . esc_attr((string) $field['min']) . '"';
        }
        if (isset($field['max'])) {
            $attrs .= ' max="' . esc_attr((string) $field['max']) . '"';
        }

        return $attrs;
    }

    /* -------------------------------------------------------------------------
     * Script
     * ---------------------------------------------------------------------- */

    private function renderScript(): void
    {
        $formId       = esc_js($this->id);
        $isMultiStep  = $this->isMultiStep();
        $stepCount    = $isMultiStep ? count($this->config['steps']) : 0;
        $submitLabel  = esc_js($this->config['submit_label'] ?? ($isMultiStep ? __('Submit', 'taw-core') : __('Send Message', 'taw-core')));
        $loadingLabel = esc_js($this->config['submit_loading_label'] ?? __('Sending…', 'taw-core'));
        // messages.general, when set, is also what shows when the request
        // itself fails (no connection, a response that isn't the form's JSON).
        $networkError = esc_js($this->configuredMessage('general') ?? __('A network error occurred. Please try again.', 'taw-core'));
        $requiredMsg  = esc_js(__('This field is required.', 'taw-core'));

        $stepRequired = wp_json_encode($this->buildStepRequiredMap());
        $fieldToStep  = wp_json_encode($this->buildFieldToStepMap());

        $stepTitles = wp_json_encode(
            $isMultiStep
                ? array_values(array_map(fn($s) => $s['title'] ?? '', $this->config['steps']))
                : []
        );
        ?>
        <script>
        (function () {
            'use strict';

            // Not document.querySelector('[data-taw-form="..."]') — that only
            // ever matches the FIRST element with this id, and the same form
            // can legitimately appear more than once on one page (e.g. the
            // same block used in a header and a footer). Every extra instance
            // would render its own <script>, but all of them would find and
            // bind to that same first form — leaving every instance after
            // the first with no submit handler at all, so submitting one
            // falls through to the browser's native POST straight to
            // admin-ajax.php, landing on the raw JSON response instead of
            // showing the inline success message. This script always
            // immediately follows its own <form>, so referencing that
            // sibling directly is unambiguous regardless of how many
            // instances of this form exist on the page.
            var form = document.currentScript.previousElementSibling;
            if (!form || !form.matches('[data-taw-form="<?php echo $formId; ?>"]')) return;

            var submitBtn  = form.querySelector('[data-taw-submit]');
            var spinner    = form.querySelector('[data-taw-spinner]');
            var submitLbl  = form.querySelector('[data-taw-submit-label]');
            var successEl  = form.querySelector('[data-taw-success]');
            var generalEl  = form.querySelector('[data-taw-general-error]');

            var isMultiStep       = form.hasAttribute('data-taw-multistep');
            var stepCount         = <?php echo $stepCount; ?>;
            var currentStep       = 0;
            var stepRequiredMap   = <?php echo $stepRequired; ?>;
            var fieldToStepMap    = <?php echo $fieldToStep; ?>;
            var stepTitles        = <?php echo $stepTitles; ?>;

            // ── Conditions ──────────────────────────────────────────

            function getFieldValue(name) {
                // radio
                var radio = form.querySelector('[name="' + CSS.escape(name) + '"]:checked');
                if (radio && radio.type === 'radio') return radio.value;

                // checkbox_group (name ends with [])
                var checks = form.querySelectorAll('[name="' + CSS.escape(name) + '[]"]:checked');
                if (checks.length) {
                    return Array.from(checks).map(function(el) { return el.value; }).join(',');
                }

                // single checkbox
                var cb = form.querySelector('[name="' + CSS.escape(name) + '"][type="checkbox"]');
                if (cb) return cb.checked ? '1' : '0';

                var el = form.querySelector('[name="' + CSS.escape(name) + '"]');
                return el ? el.value : '';
            }

            function evalRule(rule) {
                var actual   = getFieldValue(rule.field);
                var expected = String(rule.value);
                switch (rule.operator) {
                    case '!=':       return actual !== expected;
                    case '>':        return parseFloat(actual) >  parseFloat(expected);
                    case '<':        return parseFloat(actual) <  parseFloat(expected);
                    case '>=':       return parseFloat(actual) >= parseFloat(expected);
                    case '<=':       return parseFloat(actual) <= parseFloat(expected);
                    case 'contains': return actual.indexOf(expected) !== -1;
                    default:         return actual === expected;
                }
            }

            // Shared by evaluateConditions()/evaluateRequiredIf() — 'defaultWhenEmpty'
            // differs between them: an empty 'conditions' means "always show" (true),
            // but an empty 'required_if' would be a no-op config and should never
            // itself make a field required (false).
            function rulesMet(cfg, defaultWhenEmpty) {
                var relation = cfg.relation || 'all';
                var rules    = Array.isArray(cfg.rules) ? cfg.rules
                             : Array.isArray(cfg)       ? cfg
                             : [];
                rules = rules.filter(function(r) { return r && r.field; });

                if (!rules.length) return defaultWhenEmpty;
                return relation === 'any' ? rules.some(evalRule) : rules.every(evalRule);
            }

            function evaluateConditions() {
                form.querySelectorAll('[data-taw-conditions]').forEach(function (wrap) {
                    var cfg;
                    try { cfg = JSON.parse(wrap.getAttribute('data-taw-conditions')); } catch (e) { return; }

                    var met = rulesMet(cfg, true);

                    wrap.hidden = !met;
                    wrap.querySelectorAll('input, select, textarea').forEach(function (el) {
                        el.disabled = !met;
                    });
                });
            }

            function evaluateRequiredIf() {
                form.querySelectorAll('[data-taw-required-if]').forEach(function (marker) {
                    var cfg;
                    try { cfg = JSON.parse(marker.getAttribute('data-taw-required-if')); } catch (e) { return; }

                    marker.hidden = !rulesMet(cfg, false);
                });
            }

            evaluateConditions();
            form.addEventListener('change', evaluateConditions);
            form.addEventListener('input',  evaluateConditions);

            evaluateRequiredIf();
            form.addEventListener('change', evaluateRequiredIf);
            form.addEventListener('input',  evaluateRequiredIf);

            // ── Click-triggered help popovers ────────────────────────
            // Fields with 'trigger_on_click' (or 'help_modal') => true
            // render a .taw-help--click wrapper instead of the default
            // hover/focus one; form.css keys the anchored popup's
            // visibility purely off the trigger's aria-expanded attribute,
            // which this toggles.
            //
            // 'help_modal' triggers are handled entirely separately, in
            // their own branch below — they render a native <dialog>
            // rather than a positioned <span>, opened/closed via
            // .showModal()/.close() rather than aria-expanded + CSS. See
            // renderHelp()'s doc comment for why: a <dialog>'s top layer
            // renders above the whole document regardless of ancestor
            // stacking contexts, which no fixed-position + z-index value
            // can guarantee (confirmed breaking in practice — trapped
            // behind a page's own header by an ancestor section wrapper
            // several levels up that happened to create its own stacking
            // context).

            var helpTriggers = form.querySelectorAll('.taw-help--click > .taw-help-trigger');
            var openHelpModals = 0; // locks body scroll while any modal <dialog> is open

            helpTriggers.forEach(function (trigger) {
                var popup = trigger.nextElementSibling; // .taw-help-popup
                if (!popup) return;

                var isModal = trigger.parentElement.classList.contains('taw-help--modal');

                if (isModal) {
                    trigger.addEventListener('click', function (e) {
                        e.stopPropagation();
                        trigger.setAttribute('aria-expanded', 'true');
                        openHelpModals += 1;
                        document.documentElement.style.overflow = 'hidden';
                        popup.showModal();
                    });

                    // Fires for every way a <dialog> closes — Escape (native,
                    // no listener needed for that part), the close button,
                    // and the backdrop click below — so this is the one
                    // place that needs to sync aria-expanded, unlock scroll,
                    // and return focus, regardless of which path triggered it.
                    popup.addEventListener('close', function () {
                        trigger.setAttribute('aria-expanded', 'false');
                        openHelpModals = Math.max(0, openHelpModals - 1);
                        if (openHelpModals === 0) document.documentElement.style.overflow = '';
                        trigger.focus();
                    });

                    var closeBtn = popup.querySelector('.taw-help-close');
                    if (closeBtn) {
                        closeBtn.addEventListener('click', function (e) {
                            e.stopPropagation();
                            popup.close();
                        });
                    }

                    // A <dialog>'s own element IS the backdrop's hit area —
                    // ::backdrop isn't part of the DOM and can't carry a
                    // listener, but a click that lands on the dialog element
                    // itself (not one of its children) can only have hit the
                    // backdrop, since the dialog's padding box is exactly
                    // its visible content area.
                    popup.addEventListener('click', function (e) {
                        if (e.target === popup) popup.close();
                    });

                    return;
                }

                trigger.addEventListener('click', function (e) {
                    e.stopPropagation();
                    var willOpen = trigger.getAttribute('aria-expanded') !== 'true';
                    helpTriggers.forEach(function (btn) {
                        if (btn !== trigger) btn.setAttribute('aria-expanded', 'false');
                    });
                    trigger.setAttribute('aria-expanded', willOpen ? 'true' : 'false');
                });
            });

            if (helpTriggers.length) {
                // Anchored (non-modal) popovers only: closes on a click
                // landing outside every trigger/popup. Guarded so a click
                // *inside* an open popup (selecting text, scrolling)
                // doesn't bubble up and close it out from under itself.
                // Modal <dialog>s aren't affected by this at all — a
                // top-layer dialog's own backdrop already catches every
                // click while it's open, so this handler never even sees
                // one to (mis)close.
                document.addEventListener('click', function (e) {
                    if (e.target.closest('.taw-help--click')) return;
                    helpTriggers.forEach(function (btn) {
                        if (!btn.parentElement.classList.contains('taw-help--modal')) {
                            btn.setAttribute('aria-expanded', 'false');
                        }
                    });
                });

                // Escape closes an open anchored popover too — a modal
                // <dialog> already gets this natively (its own 'cancel'/
                // 'close' events fire without any listener here), so this
                // only ever needs to act on the non-modal ones.
                document.addEventListener('keydown', function (e) {
                    if (e.key !== 'Escape') return;
                    var openTrigger = Array.prototype.find.call(helpTriggers, function (btn) {
                        return !btn.parentElement.classList.contains('taw-help--modal')
                            && btn.getAttribute('aria-expanded') === 'true';
                    });
                    if (!openTrigger) return;
                    openTrigger.setAttribute('aria-expanded', 'false');
                    openTrigger.focus();
                });
            }

            // ── Multi-step ──────────────────────────────────────────

            var updateStepUI = function() {}; // no-op for single-step forms

            if (isMultiStep) {
                var prevBtn       = form.querySelector('[data-taw-prev]');
                var nextBtn       = form.querySelector('[data-taw-next]');
                var submitWrap    = form.querySelector('[data-taw-submit-wrap]');
                var panels        = form.querySelectorAll('[data-taw-step-panel]');
                var dots          = form.querySelectorAll('[data-taw-step-dot]');
                var connectors    = form.querySelectorAll('[data-taw-step-connector]');
                var progressCount = form.querySelector('[data-taw-step-progress-count]');
                var progressTitle = form.querySelector('[data-taw-step-progress-title]');
                var progressFill  = form.querySelector('[data-taw-step-progress-fill]');

                updateStepUI = function () {
                    panels.forEach(function (p, i) { p.hidden = i !== currentStep; });

                    dots.forEach(function (dot, i) {
                        dot.classList.toggle('is-active', i === currentStep);
                        dot.classList.toggle('is-done',   i < currentStep);
                    });

                    connectors.forEach(function (c, i) {
                        c.classList.toggle('is-done', i < currentStep);
                    });

                    if (prevBtn)    prevBtn.hidden    = currentStep === 0;
                    if (nextBtn)    nextBtn.hidden    = currentStep === stepCount - 1;
                    if (submitWrap) submitWrap.hidden = currentStep !== stepCount - 1;

                    // Compact mobile progress
                    if (progressCount) progressCount.textContent = (currentStep + 1) + ' / ' + stepCount;
                    if (progressTitle) progressTitle.textContent = stepTitles[currentStep] || '';
                    if (progressFill)  progressFill.style.width  = ((currentStep + 1) / stepCount * 100) + '%';
                };

                function validateStep(index) {
                    var required = stepRequiredMap[index] || [];
                    var valid    = true;
                    clearErrors();

                    required.forEach(function (fieldId) {
                        var wrap = form.querySelector('[data-taw-field-wrap="' + fieldId + '"]');
                        if (wrap && wrap.hidden) return; // condition hid this field

                        if (!getFieldValue(fieldId).trim()) {
                            showFieldError(fieldId, '<?php echo $requiredMsg; ?>');
                            valid = false;
                        }
                    });

                    return valid;
                }

                if (nextBtn) {
                    nextBtn.addEventListener('click', function () {
                        if (!validateStep(currentStep)) return;
                        if (currentStep < stepCount - 1) {
                            currentStep++;
                            updateStepUI();
                            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                    });
                }

                if (prevBtn) {
                    prevBtn.addEventListener('click', function () {
                        if (currentStep > 0) {
                            clearErrors();
                            currentStep--;
                            updateStepUI();
                            form.scrollIntoView({ behavior: 'smooth', block: 'start' });
                        }
                    });
                }

                updateStepUI();
            }

            // ── Loading state ───────────────────────────────────────

            function setLoading(on) {
                if (submitBtn) submitBtn.disabled = on;
                if (spinner)   spinner.classList.toggle('taw-hidden', !on);
                if (submitLbl) submitLbl.textContent = on ? '<?php echo $loadingLabel; ?>' : '<?php echo $submitLabel; ?>';
            }

            // ── Error helpers ───────────────────────────────────────

            function clearErrors() {
                form.querySelectorAll('[data-taw-field-error]').forEach(function (el) {
                    el.textContent = '';
                    el.classList.add('taw-hidden');
                });
                if (generalEl) { generalEl.textContent = ''; generalEl.classList.add('taw-hidden'); }
                if (successEl) { successEl.textContent = ''; successEl.classList.add('taw-hidden'); }
            }

            function showFieldError(fieldId, message) {
                var el = form.querySelector('[data-taw-field-error="' + fieldId + '"]');
                if (!el) return;
                el.textContent = message;
                el.classList.remove('taw-hidden');
            }

            // ── Submission ──────────────────────────────────────────

            form.addEventListener('submit', function (e) {
                e.preventDefault();
                clearErrors();
                setLoading(true);

                // TinyMCE ('wysiwyg' fields) only syncs its visual-editor
                // content back into the underlying <textarea> on a *native*
                // form submit by default — this handler preventDefault()s
                // that and builds FormData manually instead, so without this
                // call any wysiwyg field would submit whatever stale value
                // the textarea had at page load (usually empty), regardless
                // of what the editor visibly shows.
                if (window.tinymce) {
                    window.tinymce.triggerSave();
                }

                fetch(form.getAttribute('action'), {
                    method:      'POST',
                    credentials: 'same-origin',
                    body:        new FormData(form),
                })
                .then(function (res) {
                    if (!res.ok) throw new Error('HTTP ' + res.status);
                    return res.json();
                })
                .then(function (json) {
                    setLoading(false);

                    if (json.success) {
                        form.reset();
                        evaluateConditions();
                        evaluateRequiredIf();

                        if (isMultiStep) {
                            form.querySelectorAll('[data-taw-step-panel], .taw-step-indicator, .taw-step-progress, [data-taw-form-actions]')
                                .forEach(function (el) { el.hidden = true; });
                        }

                        if (successEl) {
                            successEl.textContent = json.data && json.data.message ? json.data.message : '';
                            successEl.classList.remove('taw-hidden');
                        }

                        // 'redirect' in the form's config: the server checked the
                        // URL (this site, or an allowed host). The message above
                        // (role="status") is what assistive tech hears meanwhile.
                        if (json.data && typeof json.data.redirect === 'string' && json.data.redirect !== '') {
                            if (submitBtn) submitBtn.disabled = true;
                            window.location.assign(json.data.redirect);
                        }
                        return;
                    }

                    var payload = json.data || {};

                    if (payload.general && generalEl) {
                        generalEl.textContent = payload.general;
                        generalEl.classList.remove('taw-hidden');
                    }

                    if (payload.errors) {
                        Object.keys(payload.errors).forEach(function (fieldId) {
                            showFieldError(fieldId, payload.errors[fieldId]);
                        });

                        // Navigate to the step containing the first error.
                        if (isMultiStep) {
                            var earliest = null;
                            Object.keys(payload.errors).forEach(function (fieldId) {
                                var s = fieldToStepMap[fieldId];
                                if (s !== undefined && (earliest === null || s < earliest)) {
                                    earliest = s;
                                }
                            });
                            if (earliest !== null) {
                                currentStep = earliest;
                                updateStepUI();
                            }
                        }
                    }
                })
                .catch(function () {
                    setLoading(false);
                    if (generalEl) {
                        generalEl.textContent = '<?php echo $networkError; ?>';
                        generalEl.classList.remove('taw-hidden');
                    }
                });
            });
        })();
        </script>
        <?php
    }
}
