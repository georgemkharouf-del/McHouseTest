<?php

declare(strict_types=1);

function isApprovedCustomerSession(): bool
{
    if (!isset($_SESSION['user_id'])) {
        return false;
    }

    $statement = database()->prepare('SELECT status FROM users WHERE id = ? LIMIT 1');
    $statement->execute([$_SESSION['user_id']]);
    if ($statement->fetchColumn() === 'approved') {
        return true;
    }

    unset($_SESSION['user_id'], $_SESSION['user_email'], $_SESSION['user_username']);
    return false;
}
