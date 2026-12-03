<?php
require __DIR__ . '/db.php';

if (isset($_SESSION['user'])) {
    header('Location: ' . ($_SESSION['user']['role'] === 'admin' ? 'admin.php' : 'index.php'));
    exit;
}

$error = '';
$mode = $_GET['mode'] ?? 'login';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action   = $_POST['action'] ?? 'login';
    $email    = strtolower(trim($_POST['email'] ?? ''));
    $password = $_POST['password'] ?? '';

    if (!$db_connected) {
        $error = 'Database offline. Authentication requires an active MySQL connection.';
    } elseif ($action === 'register') {
        $full_name = trim($_POST['full_name'] ?? '');
        if (empty($full_name) || empty($email) || strlen($password) < 8) {
            $error = 'Please enter your name, a valid email, and a password of at least 8 characters.';
        } else {
            $stmt = $pdo->prepare("SELECT id FROM users WHERE email = ?");
            $stmt->execute([$email]);
            if ($stmt->fetch()) {
                $error = 'An account with this email already exists.';
            } else {
                $hash = password_hash($password, PASSWORD_DEFAULT);
                $stmt = $pdo->prepare("INSERT INTO users (full_name, email, password_hash, role) VALUES (?, ?, ?, 'customer')");
                $stmt->execute([$full_name, $email, $hash]);

                session_regenerate_id(true);
                $_SESSION['user'] = [
                    'id'        => $pdo->lastInsertId(),
                    'full_name' => $full_name,
                    'email'     => $email,
                    'role'      => 'customer'
                ];
                header('Location: index.php');
                exit;
            }
        }
    } elseif ($action === 'login') {
        $stmt = $pdo->prepare("SELECT * FROM users WHERE email = ?");
        $stmt->execute([$email]);
        $user = $stmt->fetch();

        if ($user && password_verify($password, $user['password_hash'])) {
            session_regenerate_id(true);
            $_SESSION['user'] = [
                'id'        => $user['id'],
                'full_name' => $user['full_name'],
                'email'     => $user['email'],
                'role'      => $user['role']
            ];
            header('Location: ' . ($user['role'] === 'admin' ? 'admin.php' : 'index.php'));
            exit;
        } else {
            $error = 'Invalid email or password.';
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Sign In • Pyro Electronics NJ</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex items-center justify-center p-4 selection:bg-orange-500 selection:text-black">
    <div class="w-full max-w-md bg-zinc-950 border border-zinc-800 rounded-2xl p-6 sm:p-8 shadow-2xl space-y-6">
        
        <div class="text-center space-y-2">
            <a href="index.php" class="inline-flex items-center gap-2">
                <span class="font-extrabold text-xl tracking-tight text-white">
                    PYRO ELECTRONICS <span class="text-orange-500 font-light">NJ</span>
                </span>
            </a>
            <p class="text-xs text-zinc-400">
                <?= $mode === 'register' ? 'Create a customer account to track orders & warranties' : 'Sign in to your account or Admin Portal' ?>
            </p>
        </div>

        <div class="grid grid-cols-2 bg-black p-1 rounded-xl border border-zinc-800 text-xs font-semibold">
            <a href="login.php?mode=login" class="py-2 text-center rounded-lg transition <?= $mode === 'login' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-white' ?>">
                Sign In
            </a>
            <a href="login.php?mode=register" class="py-2 text-center rounded-lg transition <?= $mode === 'register' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-white' ?>">
                Create Account
            </a>
        </div>

        <?php if ($error): ?>
            <div class="bg-rose-950/50 border border-rose-800 text-rose-300 text-xs p-3 rounded-xl">
                <?= htmlspecialchars($error) ?>
            </div>
        <?php endif; ?>

        <form method="POST" action="login.php?mode=<?= htmlspecialchars($mode) ?>" class="space-y-4 text-xs">
            <?= csrfField() ?>
            <input type="hidden" name="action" value="<?= $mode === 'register' ? 'register' : 'login' ?>">

            <?php if ($mode === 'register'): ?>
                <div>
                    <label class="text-zinc-400 block mb-1">Full Name</label>
                    <input type="text" name="full_name" required class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white focus:border-orange-500 focus:outline-none">
                </div>
            <?php endif; ?>

            <div>
                <label class="text-zinc-400 block mb-1">Email Address</label>
                <input type="email" name="email" required class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white focus:border-orange-500 focus:outline-none">
            </div>

            <div>
                <label class="text-zinc-400 block mb-1">Password</label>
                <input type="password" name="password" required class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white focus:border-orange-500 focus:outline-none">
            </div>

            <button type="submit" class="w-full bg-orange-500 hover:bg-orange-400 text-black font-bold py-2.5 rounded-xl transition text-sm">
                <?= $mode === 'register' ? 'Create Account' : 'Sign In' ?>
            </button>
        </form>

        <div class="text-center">
            <a href="index.php" class="text-xs text-zinc-500 hover:text-zinc-300">← Back to Storefront</a>
        </div>
    </div>
</body>
</html>