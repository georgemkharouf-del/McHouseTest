<?php

declare(strict_types=1);

function customerPasswordPolicyError(string $password): ?string
{
    $characterCount = mb_strlen($password, 'UTF-8');
    if ($characterCount < 12 || $characterCount > 1024 || strlen($password) > 1024
        || !preg_match('/[A-Z]/', $password)
        || !preg_match('/[a-z]/', $password)
        || !preg_match('/[0-9]/', $password)
        || !preg_match('/[^A-Za-z0-9\s]/', $password)) {
        return 'Use at least 12 characters, including an uppercase letter, a lowercase letter, a number, and a symbol.';
    }

    return null;
}

function loginThrottleWindowSeconds(): int
{
    return 900;
}

function loginClientIp(): string
{
    $ip = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    return filter_var($ip, FILTER_VALIDATE_IP) ? $ip : '0.0.0.0';
}

function loginSubject(string $subject): string
{
    return mb_strtolower(trim($subject), 'UTF-8');
}

function loginAttemptIsBlocked(string $scope, string $subject): bool
{
    $subject = loginSubject($subject);
    $ip = loginClientIp();

    $accountStatement = database()->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE scope = ? AND subject = ?
           AND failed_at >= (NOW() - INTERVAL 15 MINUTE)'
    );
    $accountStatement->execute([$scope, $subject]);
    if ((int) $accountStatement->fetchColumn() >= 5) {
        return true;
    }

    $statement = database()->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE scope = ? AND subject = ? AND ip_address = ?
           AND failed_at >= (NOW() - INTERVAL 15 MINUTE)'
    );
    $statement->execute([$scope, $subject, $ip]);
    if ((int) $statement->fetchColumn() >= 5) {
        return true;
    }

    $statement = database()->prepare(
        'SELECT COUNT(*) FROM login_attempts
         WHERE scope = ? AND ip_address = ?
           AND failed_at >= (NOW() - INTERVAL 15 MINUTE)'
    );
    $statement->execute([$scope, $ip]);
    return (int) $statement->fetchColumn() >= 20;
}

function recordLoginFailure(string $scope, string $subject): void
{
    $cleanup = database()->prepare(
        'DELETE FROM login_attempts
         WHERE failed_at < (NOW() - INTERVAL 24 HOUR)'
    );
    $cleanup->execute();

    $statement = database()->prepare(
        'INSERT INTO login_attempts (scope, subject, ip_address, failed_at)
         VALUES (?, ?, ?, NOW())'
    );
    $statement->execute([$scope, loginSubject($subject), loginClientIp()]);
}

function clearLoginFailures(string $scope, string $subject): void
{
    $statement = database()->prepare(
        'DELETE FROM login_attempts
         WHERE scope = ? AND subject = ?'
    );
    $statement->execute([$scope, loginSubject($subject)]);
}
