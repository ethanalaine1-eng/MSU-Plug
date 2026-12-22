<?php
/**
 * Logout Endpoint (CSRF-protected POST)
 */

declare(strict_types=1);

require_once __DIR__ . '/../includes/auth.php';
require_once __DIR__ . '/../includes/helpers.php';

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    redirect_to('index.php');
}

verify_csrf();
logout_user();
set_flash('info', 'You have been logged out.');
redirect_to('index.php');
