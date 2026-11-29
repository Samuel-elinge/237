<?php
/**
 * includes/return-url.php — safe "return to" URL helper.
 * Accepts a relative path ("/listing/foo#review-form") or an absolute URL on
 * this site. Anything else (other hosts, //evil.com, javascript:) is rejected.
 */
if (!defined('IN_237BIZ')) { /* config.php defines it; helper is harmless without */ }

if (!function_exists('safeReturnUrl')) {
    function safeReturnUrl(?string $raw, string $default = ''): string {
        $raw = trim((string)$raw);
        if ($raw === '') return $default;
        if (preg_match('#^/(?![/\\\\])#', $raw)) return SITE_URL . $raw;          // relative path
        if (str_starts_with($raw, SITE_URL . '/') || $raw === SITE_URL) return $raw; // same-site absolute
        return $default;
    }
}
