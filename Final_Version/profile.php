<?php
require __DIR__ . '/db.php';

if (!isset($_SESSION['user'])) { header('Location: login.php?mode=login'); exit; }

$user_id   = $_SESSION['user']['id'];
$toast_msg = null;
$error_msg = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    if ($action === 'submit_rma') {
        $order_id = trim($_POST['order_id'] ?? '');
        $reason   = trim($_POST['reason'] ?? '');
        $notes    = trim($_POST['notes'] ?? '');
        if ($db_connected) {
            $pdo->prepare("INSERT INTO rma_requests (order_id, user_id, reason, notes) VALUES (?, ?, ?, ?)")
                ->execute([$order_id, $user_id, $reason, $notes]);
        } else {
            $_SESSION['fallback_rmas'][] = [
                'id' => 'RMA-' . rand(100, 999), 'order_id' => $order_id, 'user_id' => $user_id,
                'reason' => $reason, 'notes' => $notes, 'status' => 'Open', 'created_at' => date('Y-m-d')
            ];
        }
        $toast_msg = "RMA ticket opened for Order $order_id. Our technicians will respond within 1 business day.";
    }
}

// Fetch Orders
$customer_orders = [];
if ($db_connected) {
    $stmt = $pdo->prepare("SELECT s.*, p.sku, p.condition_grade FROM sales s LEFT JOIN products p ON s.product_id = p.id WHERE s.user_id = ? ORDER BY s.sale_date DESC");
    $stmt->execute([$user_id]);
    $customer_orders = $stmt->fetchAll();
} else {
    $customer_orders = array_filter($_SESSION['sales_history'] ?? [], fn($s) => ($s['user_id'] ?? $user_id) == $user_id);
}

// Fetch Watchlist
$watched_products = [];
$all_products = $db_connected ? $pdo->query("SELECT * FROM products")->fetchAll() : ($_SESSION['fallback_products'] ?? []);
if ($db_connected) {
    try {
        $stmt = $pdo->prepare("SELECT p.* FROM watchlist w JOIN products p ON w.product_id = p.id WHERE w.user_id = ?");
        $stmt->execute([$user_id]);
        $watched_products = $stmt->fetchAll();
    } catch (Exception $e) {}
} else {
    $wids = array_column(array_filter($_SESSION['fallback_watchlist'], fn($w) => $w['user_id'] == $user_id), 'product_id');
    $watched_products = array_filter($all_products, fn($p) => in_array($p['id'], $wids));
}

// Fetch RMAs
$user_rmas = [];
if ($db_connected) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM rma_requests WHERE user_id = ? ORDER BY id DESC");
        $stmt->execute([$user_id]);
        $user_rmas = $stmt->fetchAll();
    } catch (Exception $e) {}
} else {
    $user_rmas = array_filter($_SESSION['fallback_rmas'], fn($r) => $r['user_id'] == $user_id);
}

$active_tab = $_GET['tab'] ?? 'orders';
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>My Profile • Pyro Electronics NJ</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex flex-col">
    <?php if ($toast_msg): ?>
        <div class="fixed bottom-5 right-5 z-50 bg-zinc-900 border border-orange-500 text-orange-400 px-4 py-3 rounded-xl text-xs font-bold"><?= htmlspecialchars($toast_msg) ?></div>
    <?php endif; ?>

    <header class="sticky top-0 z-40 bg-zinc-950/90 border-b border-zinc-800/80">
        <div class="max-w-7xl mx-auto px-4 h-16 flex items-center justify-between">
            <a href="index.php" class="font-extrabold text-xl text-white">PYRO ELECTRONICS <span class="text-orange-500 font-light">NJ</span></a>
            <div class="flex items-center gap-3">
                <a href="index.php" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-zinc-900 text-zinc-200 border border-zinc-800">← Storefront</a>
                <a href="logout.php" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-rose-950/50 text-rose-300 border border-rose-800/60">Sign Out</a>
            </div>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 py-8 space-y-6">
        <div class="flex flex-wrap items-center justify-between gap-4 bg-zinc-950 border border-zinc-800 rounded-2xl p-6">
            <div>
                <h1 class="text-2xl font-bold text-white"><?= htmlspecialchars($_SESSION['user']['full_name']) ?></h1>
                <p class="text-xs text-zinc-400 font-mono"><?= htmlspecialchars($_SESSION['user']['email']) ?></p>
            </div>
            <div class="flex gap-2 bg-black p-1 rounded-xl border border-zinc-800 text-xs font-semibold">
                <a href="profile.php?tab=orders" class="px-4 py-2 rounded-lg <?= $active_tab === 'orders' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400' ?>">Orders & Tracking (<?= count($customer_orders) ?>)</a>
                <a href="profile.php?tab=watchlist" class="px-4 py-2 rounded-lg <?= $active_tab === 'watchlist' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400' ?>">Watchlist (<?= count($watched_products) ?>)</a>
                <a href="profile.php?tab=rmas" class="px-4 py-2 rounded-lg <?= $active_tab === 'rmas' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400' ?>">RMA Claims (<?= count($user_rmas) ?>)</a>
            </div>
        </div>

        <?php if ($active_tab === 'orders'): ?>
            <div class="bg-zinc-950 rounded-xl border border-zinc-800 overflow-x-auto">
                <table class="w-full text-left text-xs text-zinc-300">
                    <thead class="bg-black text-zinc-400 font-mono uppercase border-b border-zinc-800">
                        <tr>
                            <th class="p-4">Order ID</th>
                            <th class="p-4">Hardware</th>
                            <th class="p-4">Fulfillment & Tracking</th>
                            <th class="p-4">Total</th>
                            <th class="p-4 text-right">Warranty / RMA</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800/60">
                        <?php foreach ($customer_orders as $o): ?>
                            <tr>
                                <td class="p-4 font-mono font-bold text-orange-400"><?= htmlspecialchars($o['id']) ?></td>
                                <td class="p-4 font-semibold text-white"><?= htmlspecialchars($o['product_title'] ?? $o['product']) ?></td>
                                <td class="p-4">
                                    <span class="px-2 py-0.5 rounded bg-zinc-900 border border-zinc-700 text-amber-400 font-semibold">
                                        <?= htmlspecialchars($o['status'] ?? 'Pending') ?>
                                    </span>
                                    <?php if (!empty($o['tracking_number'])): ?>
                                        <div class="font-mono text-[11px] text-emerald-400 mt-1">
                                            <?= htmlspecialchars($o['carrier'] ?? 'Carrier') ?>: <?= htmlspecialchars($o['tracking_number']) ?>
                                        </div>
                                    <?php endif; ?>
                                </td>
                                <td class="p-4 font-mono text-white">$<?= number_format($o['sale_price'] ?? $o['price'], 2) ?></td>
                                <td class="p-4 text-right">
                                    <button onclick="openRmaModal('<?= htmlspecialchars($o['id']) ?>')" class="px-3 py-1.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-700">
                                        Request RMA / Return
                                    </button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php elseif ($active_tab === 'watchlist'): ?>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-5">
                <?php foreach ($watched_products as $wp): ?>
                    <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-4 space-y-3">
                        <a href="product.php?id=<?= urlencode($wp['id']) ?>" class="font-bold text-white hover:text-orange-400 block"><?= htmlspecialchars($wp['title']) ?></a>
                        <div class="flex justify-between items-center text-xs">
                            <span class="font-mono font-bold text-orange-400">$<?= number_format($wp['price'], 2) ?></span>
                            <span class="text-zinc-400">Stock: <?= $wp['stock'] ?></span>
                        </div>
                        <div class="flex gap-2">
                            <a href="product.php?id=<?= urlencode($wp['id']) ?>" class="flex-1 text-center bg-orange-500 text-black font-bold py-2 rounded-lg text-xs">View Listing</a>
                            <form method="POST" action="index.php">
                                <input type="hidden" name="action" value="toggle_watch">
                                <input type="hidden" name="product_id" value="<?= htmlspecialchars($wp['id']) ?>">
                                <button type="submit" class="px-3 py-2 rounded-lg bg-zinc-900 text-rose-400 text-xs">Remove</button>
                            </form>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php elseif ($active_tab === 'rmas'): ?>
            <div class="space-y-3">
                <?php foreach ($user_rmas as $rma): ?>
                    <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-4 flex justify-between items-center text-xs">
                        <div>
                            <div class="font-bold text-white">Order <?= htmlspecialchars($rma['order_id']) ?> • <?= htmlspecialchars($rma['reason']) ?></div>
                            <div class="text-zinc-400 mt-1"><?= htmlspecialchars($rma['notes']) ?></div>
                        </div>
                        <span class="px-3 py-1 rounded-full bg-orange-500/15 text-orange-400 border border-orange-500/30 font-bold"><?= htmlspecialchars($rma['status']) ?></span>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </main>

    <!-- RMA MODAL -->
    <div id="rmaModal" class="hidden fixed inset-0 z-50 bg-black/80 items-center justify-center p-4">
        <div class="bg-zinc-950 w-full max-w-md rounded-2xl border border-zinc-800 p-6 space-y-4">
            <div class="flex justify-between items-center border-b border-zinc-800 pb-3">
                <h3 class="font-bold text-white">Open Warranty / Return Ticket</h3>
                <button onclick="document.getElementById('rmaModal').classList.add('hidden')" class="text-zinc-400">✕</button>
            </div>
            <form method="POST" action="profile.php?tab=rmas" class="space-y-4 text-xs">
                <input type="hidden" name="action" value="submit_rma">
                <input type="hidden" id="rmaOrderId" name="order_id">
                <div>
                    <label class="text-zinc-400 block mb-1">Issue / Return Reason</label>
                    <select name="reason" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white">
                        <option value="Hardware Defect (1-Yr Warranty)">Hardware Defect (1-Yr Warranty)</option>
                        <option value="Shipping Damage">Shipping Damage</option>
                        <option value="Ordered Wrong Spec / Return">Ordered Wrong Spec / Return</option>
                    </select>
                </div>
                <div>
                    <label class="text-zinc-400 block mb-1">Diagnostic Details</label>
                    <textarea name="notes" rows="3" required placeholder="Describe symptoms or serial number..." class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white"></textarea>
                </div>
                <button type="submit" class="w-full bg-orange-500 text-black font-bold py-2.5 rounded-xl">Submit RMA Ticket</button>
            </form>
        </div>
    </div>

    <script>
        function openRmaModal(orderId) {
            document.getElementById('rmaOrderId').value = orderId;
            document.getElementById('rmaModal').classList.remove('hidden');
            document.getElementById('rmaModal').classList.add('flex');
        }
    </script>
</body>
</html>