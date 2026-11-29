<?php
/**
 * Emergency admin password recovery (when the reset e-mail cannot be received).
 * Works ONLY while the file config/recovery-code.txt exists. Create that file in File Manager with any long
 * random text, open https://<your-server>/recover.php, enter that text, the admin e-mail and a new password.
 * After a successful reset the code file is deleted automatically, so the page stops working again.
 */
declare(strict_types=1);

$appRoot = getenv('GECKOX_APP_ROOT') ?: dirname(__DIR__);
if (is_file(__DIR__ . '/app-root.php')) {
    $appRoot = require __DIR__ . '/app-root.php';
}
require $appRoot . '/app/bootstrap.php';

use GeckoX\Auth;
use GeckoX\Db;
use GeckoX\Util;

header('Content-Type: text/html; charset=utf-8');
header("Content-Security-Policy: default-src 'self'; style-src 'self'; frame-ancestors 'none'");
header('X-Frame-Options: DENY');
header('Cache-Control: no-store');
$e = fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
$codeFile = GECKOX_APP_ROOT . '/config/recovery-code.txt';
$active = is_file($codeFile) && trim((string) file_get_contents($codeFile)) !== '';
$msg = '';
$done = false;

if ($active && ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
    $code = trim((string) file_get_contents($codeFile));
    $email = strtolower(trim((string) ($_POST['email'] ?? '')));
    $p1 = (string) ($_POST['password'] ?? '');
    $p2 = (string) ($_POST['password2'] ?? '');
    if (!Util::rateLimit('recover:' . Util::ip(), 10, 3600)) {
        $msg = 'Too many attempts. Wait an hour and try again.';
    } elseif (strlen($code) < 12 || !hash_equals($code, trim((string) ($_POST['code'] ?? '')))) {
        sleep(2);
        Util::security('warning', 'admin.recovery_bad_code', []);
        $msg = 'Recovery code is wrong. Copy it exactly from config/recovery-code.txt (at least 12 characters).';
    } elseif ($p1 !== $p2) {
        $msg = 'The two passwords are not the same.';
    } elseif ($problem = Auth::passwordProblem($p1)) {
        $msg = $problem;
    } else {
        $admin = Db::one('SELECT id, email FROM admins WHERE LOWER(email) = ?', [$email]);
        if (!$admin) {
            // The recovery code proves file access to this server, so it is safe to show which accounts exist.
            $list = array_column(Db::all('SELECT email FROM admins ORDER BY id'), 'email');
            $msg = 'No admin account has that e-mail address. Admin accounts on this server: ' . implode(', ', $list) . '.';
        } else {
            Db::update('admins', ['password_hash' => Auth::hash($p1), 'status' => 'active', 'failed_logins' => 0, 'locked_until' => 0,
                'reset_token_hash' => null, 'reset_expires' => 0, 'updated_at' => Util::now()], 'id = ?', [(int) $admin['id']]);
            Util::security('warning', 'admin.password_recovered', ['admin' => (int) $admin['id']], (int) $admin['id']);
            @unlink($codeFile);
            $done = true;
            $active = false;
        }
    }
}
?><!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1"><meta name="robots" content="noindex">
<title>Password recovery · GeckoX License Platform</title><link rel="stylesheet" href="assets/app.css?v=<?= substr(md5((string) @filemtime(__DIR__ . '/assets/app.css')), 0, 8) ?>"></head>
<body class="min-h-screen bg-slate-50 text-slate-800"><main class="mx-auto max-w-md p-6">
<h1 class="mb-4 text-2xl font-semibold">Admin password recovery</h1>
<?php if ($done): ?>
<div class="rounded-xl border border-emerald-200 bg-emerald-50 p-5 text-sm">
<p class="mb-2 font-semibold text-emerald-900">Password changed.</p>
<p class="mb-3">The recovery code file was deleted, so this page is switched off again.</p>
<a class="font-medium text-sky-700 underline" href="admin/login">Sign in</a></div>
<?php elseif (!$active): ?>
<div class="rounded-lg bg-amber-50 p-4 text-sm text-amber-900">Recovery is switched off. To use it, create the file <code>config/recovery-code.txt</code> in File Manager with a long random text (12+ characters), then reload this page.</div>
<?php else: ?>
<?php if ($msg): ?><div class="mb-4 rounded-lg bg-red-50 px-4 py-3 text-sm text-red-800"><?= $e($msg) ?></div><?php endif; ?>
<form method="post" class="space-y-4 rounded-xl border border-slate-200 bg-white p-6 shadow-sm" autocomplete="off">
<label class="block"><span class="mb-1 block text-sm font-medium text-slate-700">Recovery code (from config/recovery-code.txt)</span>
<input class="w-full rounded-md border border-slate-300 px-3 py-2 text-sm" name="code" required></label>
<label class="block"><span class="mb-1 block text-sm font-medium text-slate-700">Admin e-mail</span>
<input class="w-full rounded-md border border-slate-300 px-3 py-2 text-sm" type="email" name="email" value="<?= $e($_POST['email'] ?? '') ?>" required></label>
<label class="block"><span class="mb-1 block text-sm font-medium text-slate-700">New password (12+ characters, letters and numbers)</span>
<input class="w-full rounded-md border border-slate-300 px-3 py-2 text-sm" type="password" name="password" autocomplete="new-password" required></label>
<label class="block"><span class="mb-1 block text-sm font-medium text-slate-700">New password again</span>
<input class="w-full rounded-md border border-slate-300 px-3 py-2 text-sm" type="password" name="password2" autocomplete="new-password" required></label>
<button class="rounded-md bg-sky-700 px-5 py-2 text-sm font-medium text-white hover:bg-sky-800">Change password</button>
</form>
<?php endif; ?></main></body></html>
