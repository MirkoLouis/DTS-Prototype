<?php

if (!function_exists('e')) {
    /**
     * Escape HTML special characters in a string for safe output rendering (XSS mitigation).
     *
     * @param string|null $value
     * @param bool $doubleEncode
     * @return string
     */
    function e(?string $value, bool $doubleEncode = true): string
    {
        if ($value === null) {
            return '';
        }
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8', $doubleEncode);
    }
}

if (!function_exists('has_error')) {
    /**
     * Check if a specific form field triggered a validation or authentication error.
     * This allows UI components to conditionally render error messages and apply error styling.
     *
     * @param string $key
     * @return bool
     */
    function has_error(string $key): bool
    {
        return isset($_SESSION['field_errors'][$key]);
    }
}

if (!function_exists('old')) {
    /**
     * Retrieve flashed user input for form state retention.
     * If the field contains a validation error, an empty string is returned so the user
     * can re-enter fresh data without submitting invalid state again.
     *
     * @param string $key
     * @param string $default
     * @return string
     */
    function old(string $key, string $default = ''): string
    {
        // If the field triggered an error constraint, clear it out so user re-types fresh
        if (has_error($key)) {
            return '';
        }
        $val = $_SESSION['old'][$key] ?? $default;
        return htmlspecialchars((string)$val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('error_msg')) {
    /**
     * Retrieve the sanitized error message associated with a form field.
     *
     * @param string $key
     * @return string
     */
    function error_msg(string $key): string
    {
        return htmlspecialchars($_SESSION['field_errors'][$key] ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}

if (!function_exists('field_error_class')) {
    /**
     * Generate dynamic CSS classes for form inputs based on validation status.
     * Provides visual feedback by switching to red highlight styles when a field fails validation.
     *
     * @param string $key
     * @param string $defaultClass
     * @param string $errorClass
     * @return string
     */
    function field_error_class(
        string $key,
        string $defaultClass = 'border-gray-300 dark:border-gray-600',
        string $errorClass = 'border-red-500 ring-2 ring-red-500/20 dark:border-red-500'
    ): string {
        return has_error($key) ? $errorClass : $defaultClass;
    }
}

if (!function_exists('field_error_id')) {
    /**
     * The id of the element that shows a field's error message (the field points at it with aria-describedby).
     *
     * @param string $key
     * @return string
     */
    function field_error_id(string $key): string
    {
        return preg_replace('/[^A-Za-z0-9_-]/', '_', $key) . '-error';
    }
}

if (!function_exists('field_error_attributes')) {
    /**
     * Accessibility attributes of a field that failed validation: aria-invalid plus aria-describedby pointing at its
     * error message (rendered with id field_error_id($key)). Empty when the field has no error. Echo inside the input tag.
     *
     * @param string $key
     * @return string
     */
    function field_error_attributes(string $key): string
    {
        if (!has_error($key)) {
            return '';
        }
        return 'aria-invalid="true" aria-describedby="' . field_error_id($key) . '"';
    }
}

if (!function_exists('clear_form_flash')) {
    /**
     * Clear form state retention and error flash data from the session.
     * Called after form views render to prevent old input/errors from bleeding into subsequent requests.
     *
     * @return void
     */
    function clear_form_flash(): void
    {
        unset($_SESSION['old'], $_SESSION['field_errors']);
    }
}

if (!function_exists('document_message')) {
    /**
     * Prefix a toast message with the document's tracking code, unless the message already names it.
     *
     * Toasts are escaped when rendered (components/notification-alert.php), so the code is inserted as plain text.
     *
     * @param string $trackingCode
     * @param string $message
     * @return string
     */
    function document_message(string $trackingCode, string $message): string
    {
        // Leave messages without a known code, or that already name the document, unchanged
        if ($trackingCode === '' || str_contains($message, $trackingCode)) {
            return $message;
        }
        return "Document {$trackingCode}: {$message}";
    }
}

if (!function_exists('request_expects_json')) {
    /**
     * Whether the current request wants a JSON answer instead of an HTML page or redirect:
     * XHR/fetch calls that say so, clients that accept JSON, and every /api/ endpoint.
     */
    function request_expects_json(): bool
    {
        // Explicit XHR marker or an Accept header asking for JSON
        if (strtolower($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') === 'xmlhttprequest' || str_contains($_SERVER['HTTP_ACCEPT'] ?? '', 'application/json')) {
            return true;
        }

        // API endpoints are always consumed by scripts
        $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?? '/';
        return str_starts_with($path, '/api/');
    }
}

if (!function_exists('request_is_pjax')) {
    /**
     * Whether the request comes from the in-app navigation script (pjax-router.js), which sends "X-PJAX: true".
     *
     * That script fetches the page and swaps its content; a redirect would be followed inside fetch(), so a
     * flash message shown on the target page would be consumed before the browser loads it for real.
     */
    function request_is_pjax(): bool
    {
        return strtolower($_SERVER['HTTP_X_PJAX'] ?? '') === 'true';
    }
}

if (!function_exists('role_home_path')) {
    /**
     * Landing page of a role: admin dashboard, Records Officer intake, staff tasks (any other role gets the staff page).
     */
    function role_home_path(?string $role): string
    {
        return match ($role) {
            'admin' => '/admin-dashboard',
            'officer' => '/intake',
            default => '/tasks',
        };
    }
}

if (!function_exists('redirect_to_role_home')) {
    /**
     * Redirect to the landing page of a role and stop.
     */
    function redirect_to_role_home(?string $role): never
    {
        header('Location: ' . role_home_path($role));
        exit;
    }
}

if (!function_exists('render_error_page')) {
    /**
     * Answer the request with an error page (a JSON body for scripts) and stop.
     *
     * @param int         $status            HTTP status (403, 404, 405, 419, 429, 500, 503 have their own wording)
     * @param string|null $message           sentence shown instead of the default one; never exception text
     * @param int|null    $retryAfterSeconds sent as Retry-After (for 429 and 503)
     */
    function render_error_page(int $status, ?string $message = null, ?int $retryAfterSeconds = null): never
    {
        \App\Common\Http\ErrorPage::render($status, $message, $retryAfterSeconds);
    }
}

if (!function_exists('validation_error_message')) {
    /**
     * Join validation errors into one plain-text message for a flash error.
     *
     * Every place that shows a flash message escapes it, so markup such as <br> would be printed literally.
     *
     * @param array $errors
     * @return string
     */
    function validation_error_message(array $errors): string
    {
        // One space between sentences; an empty list gives an empty message
        return implode(' ', $errors);
    }
}

if (!function_exists('copy_button')) {
    /**
     * A button that copies a text to the clipboard (behaviour: public/js/components/copy-button.js, found by data-copy-text).
     *
     * The text travels as an escaped data attribute, so it never becomes script code.
     *
     * @param string $textToCopy   the text placed on the clipboard
     * @param string $label        accessible name and tooltip, e.g. "Copy Email"
     * @param string $iconSize     Tailwind size classes of the two icons
     * @param string $extraClasses colors and spacing of the button
     * @return string
     */
    function copy_button(string $textToCopy, string $label, string $iconSize = 'h-4 w-4', string $extraClasses = 'text-gray-400 hover:text-accent-1 focus:ring-accent-1'): string
    {
        // Copy icon (shown) and check icon (shown for two seconds after a copy)
        return '<button type="button" data-copy-text="' . e($textToCopy) . '" class="transition-colors rounded focus:outline-none focus:ring-2 ' . e($extraClasses) . '" aria-label="' . e($label) . '" title="' . e($label) . '">'
            . '<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" class="copy-icon ' . e($iconSize) . '" fill="none" viewBox="0 0 24 24" stroke="currentColor">'
            . '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 16H6a2 2 0 01-2-2V6a2 2 0 012-2h8a2 2 0 012 2v2m-6 12h8a2 2 0 002-2v-8a2 2 0 00-2-2h-8a2 2 0 00-2 2v8a2 2 0 002 2z" /></svg>'
            . '<svg xmlns="http://www.w3.org/2000/svg" aria-hidden="true" class="check-icon ' . e($iconSize) . ' text-green-500" style="display: none;" fill="none" viewBox="0 0 24 24" stroke="currentColor">'
            . '<path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" /></svg>'
            . '</button>';
    }
}

if (!function_exists('asset')) {
    /**
     * URL of a file under public/ with its modification time as ?v=, escaped for an HTML attribute (cache busting).
     *
     * Static files are served without Cache-Control, so a browser may reuse a cached copy for a while; a new URL per
     * change means the page never runs an old script against new markup.
     */
    function asset(string $path): string
    {
        $file = (defined('BASE_PATH') ? BASE_PATH : dirname(__DIR__, 3)) . '/public' . $path;
        $version = is_file($file) ? dechex((int) filemtime($file)) : '0';

        return e($path . '?v=' . $version);
    }
}
