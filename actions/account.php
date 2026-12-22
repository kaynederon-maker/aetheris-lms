<?php

const DUMMY_HASH = '$2y$12$mHk3PYMV47iPO57hhDy5H.5ivTsPQcHgwwKXttoXhz.tx.0eKUvxW';
const BCRYPT_COST = ['cost' => 12];
const RESERVED_NAME_WORDS = ['admin', 'administrator', 'aetheris', 'dosen', 'lecturer', 'staff', 'support', 'moderator', 'system', 'sistem'];
const TAKEN_MESSAGE = 'This email or student number is already registered. Try signing in.';

function name_words(string $name): array
{
    return preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
}

// Students may not pose as staff: no reserved words, and no copy of a lecturer or admin name
// (compared without case, dots or extra spaces, so "dr rina anggraini" is caught too).
function display_name_input(string $label, string $role): string
{
    $name = text_input('name', $label, 2, 80);
    if ($role !== 'STUDENT') {
        return $name;
    }
    $words = name_words($name);
    $staff = array_map(fn ($n) => implode(' ', name_words($n)), array_column(all("SELECT name FROM users WHERE role IN ('LECTURER', 'ADMIN')"), 'name'));
    if (array_intersect($words, RESERVED_NAME_WORDS) || in_array(implode(' ', $words), $staff, true)) {
        fail('That name is reserved for staff accounts. Use your own name.', 422);
    }
    return $name;
}

function action_login(): void
{
    $email = strtolower(text_input('email', 'Email', 3, 254));
    $password = (string) (input('password') ?? '');
    $ip = client_ip();
    $pairKey = "login:$email:$ip";
    $wait = 'Too many sign-in attempts. Wait 15 minutes and try again.';
    limit_or_fail($pairKey, 5, 900, $wait);
    limit_or_fail("login-ip:$ip", 100, 900, $wait);

    $user = one('SELECT * FROM users WHERE email = ?', [$email]);
    if (!is_known_device($user)) {
        limit_or_fail("login-account:$email", 30, 900, $wait);
    }
    $valid = password_verify($password, $user['password_hash'] ?? DUMMY_HASH);
    if (!$user || !$valid) {
        audit('login_failed', $email);
        fail('Email or password is incorrect.', 401);
    }
    if (!$user['active']) {
        audit('login_blocked_inactive', $email, (int) $user['id']);
        fail('This account has been deactivated. Contact the academic administrator.', 403);
    }
    clear_rate_limit($pairKey);
    log_in($user);
    remember_device($user);
    audit('login', null, (int) $user['id']);
    done('Welcome back, ' . $user['name'] . '.', url('dashboard'), ['role' => $user['role']]);
}

function action_register(): void
{
    limit_or_fail('register:' . client_ip(), 20, 3600, 'Too many sign-ups from this network. Try again later.');
    $name = display_name_input('Full name', 'STUDENT');
    $email = strtolower(text_input('email', 'Email', 3, 254));
    if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
        fail('Enter a valid email address.', 422);
    }
    $studentNumber = text_input('student_number', 'Student number', 10, 10);
    if (!ctype_digit($studentNumber)) {
        fail('The student number is 10 digits.', 422);
    }
    $password = (string) (input('password') ?? '');
    if ($problem = password_problem($password)) {
        fail($problem, 422);
    }
    // One message for both conflicts, so sign-up cannot be used to test which emails / student numbers exist.
    if (value('SELECT 1 FROM users WHERE email = ? OR student_number = ?', [$email, $studentNumber])) {
        audit('register_conflict', $email);
        fail(TAKEN_MESSAGE, 409);
    }
    $id = insert_ignore('users', [
        'email' => $email, 'name' => $name, 'student_number' => $studentNumber, 'role' => 'STUDENT',
        'password_hash' => password_hash($password, PASSWORD_BCRYPT, BCRYPT_COST), 'created_at' => now(),
    ]);
    if (!$id) {
        fail(TAKEN_MESSAGE, 409); // a parallel sign-up with the same email or student number won the UNIQUE key
    }
    $new = one('SELECT * FROM users WHERE id = ?', [$id]);
    log_in($new);
    remember_device($new);
    audit('register', $email, $id);
    done('Your account is ready. Join your first class with the code from your lecturer.', url('courses'), ['role' => 'STUDENT']);
}

function action_logout(): void
{
    if ($user = current_user()) {
        audit('logout', null, (int) $user['id']);
    }
    log_out();
    redirect('index.php');
}

function action_update_profile(): void
{
    $user = action_user();
    limit_or_fail('profile:' . $user['id'], 10, 3600, 'Too many profile changes. Try again later.');
    $name = display_name_input('Display name', $user['role']);
    $avatar = choice_input('avatar', 'avatar', [...AVATARS, 'none']);
    update('users', (int) $user['id'], ['name' => $name, 'avatar' => $avatar === 'none' ? null : $avatar]);
    if ($name !== $user['name']) {
        audit('name_changed', mb_substr($user['name'] . ' -> ' . $name, 0, 250));
    }
    done('Profile saved.');
}

function action_set_theme(): void
{
    $theme = choice_input('theme', 'theme', array_keys(THEMES));
    setcookie('aetheris_theme', $theme, ['expires' => time() + 31536000, 'path' => '/', 'samesite' => 'Strict', 'secure' => cookie_secure()]);
    if ($user = current_user()) {
        update('users', (int) $user['id'], ['theme' => $theme]);
    }
    done('Theme saved.');
}

function action_change_password(): void
{
    $user = action_user();
    limit_or_fail('password:' . $user['id'], 5, 900, 'Too many attempts. Wait a few minutes and try again.');
    $current = (string) (input('current_password') ?? '');
    $new = (string) (input('new_password') ?? '');
    if (!password_verify($current, $user['password_hash'])) {
        audit('password_change_failed');
        fail('Your current password is incorrect.', 400);
    }
    if ($problem = password_problem($new)) {
        fail($problem, 422);
    }
    if ($new === $current) {
        fail('Choose a password you have not used here before.', 422);
    }
    update('users', (int) $user['id'], ['password_hash' => password_hash($new, PASSWORD_BCRYPT, BCRYPT_COST), 'must_change_password' => 0]);
    end_all_sessions((int) $user['id']);
    $fresh = one('SELECT * FROM users WHERE id = ?', [$user['id']]);
    log_in($fresh);
    remember_device($fresh); // old device cookies no longer match the new password hash
    audit('password_changed');
    done('Password changed. You have been signed out on your other devices.', url('profile'));
}
