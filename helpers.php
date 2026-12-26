<?php
// helpers.php — Shared normalization, validation, and upload helpers

if (!function_exists('normalizeNicOrReg')) {
    function normalizeNicOrReg(?string $val): ?string {
        $clean = strtoupper(trim((string)($val ?? '')));
        return $clean !== '' ? $clean : null;
    }
}

if (!function_exists('normalizeMobile')) {
    function normalizeMobile(?string $val): ?string {
        $clean = preg_replace('/[\s\-]+/', '', trim((string)($val ?? '')));
        return $clean !== '' ? $clean : null;
    }
}

if (!function_exists('csrfToken')) {
    function csrfToken(): string {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        if (empty($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }
        return $_SESSION['csrf_token'];
    }
}

if (!function_exists('verifyCsrf')) {
    function verifyCsrf(?string $token): bool {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        return is_string($token)
            && !empty($_SESSION['csrf_token'])
            && hash_equals($_SESSION['csrf_token'], $token);
    }
}