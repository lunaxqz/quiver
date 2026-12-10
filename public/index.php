<?php
declare(strict_types=1);

require_once __DIR__ . '/../app/bootstrap.php';

// The front door: send each person to the right place.
$user = current_user();
if ($user !== null && (int) ($user['must_change_password'] ?? 0) === 1) {
    redirect('/change_password.php');
}
redirect($user ? home_path($user['role']) : '/login.php');
