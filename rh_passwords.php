<?php
/**
 * Password storage: bcrypt (password_hash). Older accounts stored unsalted MD5;
 * those still sign in and are re-hashed to bcrypt on their next successful login.
 */
function rh_pw_hash(string $pw): string { return password_hash($pw, PASSWORD_DEFAULT); }

function rh_pw_is_legacy(string $stored): bool { return (bool)preg_match('/^[0-9a-f]{32}$/i', $stored); }

function rh_pw_verify(string $pw, string $stored): bool {
    if ($stored === '') return false;
    if (rh_pw_is_legacy($stored)) return hash_equals(strtolower($stored), md5($pw));
    return password_verify($pw, $stored);
}

/** Make sure a password column can hold a bcrypt hash (60+ chars). */
function rh_pw_widen(PDO $pdo, string $table, string $col): void {
    static $done = [];
    if (isset($done["$table.$col"])) return;
    $done["$table.$col"] = true;
    try {
        $st = $pdo->prepare("SELECT CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS
                             WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?");
        $st->execute([$table, $col]);
        $len = (int)$st->fetchColumn();
        if ($len && $len < 255) $pdo->exec("ALTER TABLE `$table` MODIFY `$col` VARCHAR(255) NOT NULL");
    } catch (Throwable $e) {}
}

/**
 * Check a password against $table.$col for the row with id $id; on success,
 * upgrade an MD5 hash (or an outdated bcrypt cost) to a current bcrypt hash.
 */
function rh_pw_check_and_upgrade(PDO $pdo, string $table, string $col, $id, string $pw, string $stored): bool {
    if (!rh_pw_verify($pw, $stored)) return false;
    if (rh_pw_is_legacy($stored) || password_needs_rehash($stored, PASSWORD_DEFAULT)) {
        rh_pw_widen($pdo, $table, $col);
        try { $pdo->prepare("UPDATE `$table` SET `$col` = ? WHERE id = ?")->execute([rh_pw_hash($pw), $id]); } catch (Throwable $e) {}
    }
    return true;
}
