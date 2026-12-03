<?php
/**
 * Tokens and passwords, read from config/secrets.php (git-ignored).
 * See config/secrets.example.php. Falls back to the old built-in values so an
 * update never locks out the current apps; rh_secrets_are_default() tells you
 * when the fallback is in use.
 */
function rh_secrets(): array {
    static $s = null;
    if ($s !== null) return $s;
    $legacy = 'RallyHub2026!';   // old value, published in the repository - replace it (see tools/make_secrets.sh)
    $s = [
        'app_token'              => $legacy,
        'marshal_token'          => $legacy,
        'admin_password'         => $legacy,
        'remember_secret'        => $legacy,
        'allow_legacy_app_calls' => true,
        '_default'               => true,
    ];
    $f = __DIR__ . '/config/secrets.php';
    if (is_readable($f)) {
        $cfg = require $f;
        if (is_array($cfg)) { $s = array_merge($s, $cfg); $s['_default'] = false; }
    }
    return $s;
}
function rh_secret(string $key) { return rh_secrets()[$key] ?? null; }

/** The old shared token. Accepted only while allow_legacy_app_calls is true. */
const RH_LEGACY_TOKEN = 'RallyHub2026!';

/** True if $given matches the configured secret $key (or, in legacy mode, the old token). */
function rh_token_matches(string $key, string $given): bool {
    if ($given === '') return false;
    if (hash_equals((string)rh_secret($key), $given)) return true;
    return rh_secret('allow_legacy_app_calls') && hash_equals(RH_LEGACY_TOKEN, $given);
}

/** Marshal app token (header X-Marshal-Token, or ?token=). */
function rh_marshal_token_ok(): bool {
    return rh_token_matches('marshal_token', (string)($_SERVER['HTTP_X_MARSHAL_TOKEN'] ?? $_POST['token'] ?? $_GET['token'] ?? ''));
}
function rh_secrets_are_default(): bool { return !empty(rh_secrets()['_default']); }
