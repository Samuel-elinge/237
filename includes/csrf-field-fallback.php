<?php
// Defines csrfField() only if config.php / partner-helpers.php haven't. Prevents blank-page fatals.
if (!function_exists('csrfField')) {
    function csrfField(): string {
        return '<input type="hidden" name="csrf" value="' . htmlspecialchars((string)csrf(), ENT_QUOTES, 'UTF-8') . '">';
    }
}
