<?php
declare(strict_types=1);

require_once __DIR__ . '/../../includes/auth.php';

if (is_logged_in()) {
    write_log('auth', 'LOGOUT user=' . (current_user()['username'] ?? '-') . ' ip=' . client_ip());
}
logout_user();
start_secure_session();
flash('success', 'Anda telah keluar. Sampai jumpa!');
redirect('modules/auth/login.php');
