<?php

namespace App\Helpers;

/**
 * Validation Helper
 * Input validation and sanitization
 */
class ValidationHelper
{
    /**
     * Validate email format
     */
    public static function validateEmail(string $email): bool
    {
        return filter_var($email, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * Sanitize string input
     * Trims whitespace and escapes HTML
     */
    public static function sanitizeString(string $input): string
    {
        return htmlspecialchars(trim($input), ENT_QUOTES, 'UTF-8');
    }

    /**
     * Build a LIKE pattern that matches the search term anywhere in the value.
     * Collapses runs of whitespace and escapes LIKE wildcards (%, _ and \)
     * so they are matched literally. Case-insensitivity comes from the
     * column collation (utf8mb4_unicode_ci).
     */
    public static function likeContains(string $term): string
    {
        $term = trim(preg_replace('/\s+/u', ' ', $term) ?? $term);
        $term = addcslashes($term, '\\%_');
        return '%' . $term . '%';
    }
}
