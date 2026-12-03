<?php
require __DIR__ . '/db.php';

if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
    header('Location: login.php?mode=login');
    exit;
}

$order_id = trim($_GET['order_id'] ?? '');
$order    = null;

if ($db_connected) {
    try {
        $stmt = $pdo->prepare("
            SELECT s.*, 
                   p.sku, p.condition_grade, p.os_installed, 
                   p.accessories_included, p.cpu, p.ram, p.storage, p.gpu
            FROM sales s 
            LEFT JOIN products p 
                ON (s.product_id = p.id OR s.product_title = p.title)
            WHERE s.id = ?
            LIMIT 1
        ");
        $stmt->execute([$order_id]);
        $order = $stmt->fetch();
    } catch (PDOException $e) {
        // Fallback if product_id column doesn't exist in sales
        $stmt = $pdo->prepare("SELECT * FROM sales WHERE id = ? LIMIT 1");
        $stmt->execute([$order_id]);
        $order = $stmt->fetch();
    }
} else {
    foreach ($_SESSION['sales_history'] ?? [] as $s) {
        if ($s['id'] === $order_id) {
            $order = $s;
            foreach ($_SESSION['fallback_products'] ?? [] as $fp) {
                if (($fp['id'] ?? '') === ($s['product_id'] ?? '') || ($fp['title'] ?? '') === ($s['product_title'] ?? $s['product'] ?? '')) {
                    $order = array_merge([
                        'sku'                  => $fp['sku'],
                        'condition_grade'      => $fp['condition_grade'],
                        'os_installed'         => $fp['os_installed'],
                        'accessories_included' => $fp['accessories_included'],
                        'cpu'                  => $fp['cpu'] ?? '',
                        'ram'                  => $fp['ram'] ?? '',
                        'storage'              => $fp['storage'] ?? '',
                    ], $order);
                    break;
                }
            }
            break;
        }
    }
}

if (!$order) {
    die('Order not found.');
}

$item_title = $order['product_title'] ?? $order['product'] ?? 'Refurbished Hardware';
$order_date = $order['sale_date'] ?? $order['date'] ?? date('Y-m-d');
$ship_addr  = $order['shipping_address'] ?? 'Address on file';
$sku        = $order['sku'] ?? 'N/A';
$grade      = $order['condition_grade'] ?? 'Refurbished';
$serial     = !empty($order['serial_number']) ? $order['serial_number'] : 'Pending Assignment';
$carrier    = $order['carrier'] ?? 'Standard';
$tracking   = $order['tracking_number'] ?? '';
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Packing Slip • <?= htmlspecialchars($order['id']) ?></title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @media print {
            .no-print { display: none !important; }
            body { background: #fff !important; color: #000 !important; }
        }
    </style>
</head>
<body class="bg-zinc-100 text-zinc-900 font-sans p-6 sm:p-10">

    <!-- Top Print Action Bar -->
    <div class="max-w-3xl mx-auto mb-4 flex justify-between items-center no-print">
        <a href="admin.php?sub=orders" class="text-xs font-semibold text-zinc-600 hover:text-black">← Back to Fulfillment</a>
        <button onclick="window.print()" class="bg-orange-600 hover:bg-orange-500 text-white font-bold text-xs px-4 py-2 rounded-lg shadow">
            🖨 Print Packing Slip
        </button>
    </div>

    <!-- Printable Packing Slip Sheet -->
    <div class="max-w-3xl mx-auto bg-white border border-zinc-300 rounded-xl p-8 shadow-sm space-y-6">
        
        <!-- Header -->
        <div class="flex justify-between items-start border-b-2 border-zinc-900 pb-5">
            <div>
                <h1 class="text-2xl font-black tracking-tight text-zinc-900">PYRO ELECTRONICS NJ</h1>
                <p class="text-xs text-zinc-500 mt-0.5">Enterprise IT Asset Disposition & Refurbished Hardware</p>
                <p class="text-xs text-zinc-500">Morristown, NJ • (973) 349-0433</p>
            </div>
            <div class="text-right font-mono">
                <span class="inline-block bg-zinc-900 text-white text-xs font-bold px-2.5 py-1 rounded uppercase tracking-wider">Packing Slip</span>
                <div class="text-lg font-bold text-zinc-900 mt-1"><?= htmlspecialchars($order['id']) ?></div>
                <div class="text-xs text-zinc-500">Order Date: <?= htmlspecialchars($order_date) ?></div>
            </div>
        </div>

        <!-- Ship To & Fulfillment Info -->
        <div class="grid grid-cols-1 sm:grid-cols-2 gap-6 text-xs">
            <div class="bg-zinc-50 border border-zinc-200 rounded-lg p-4">
                <div class="font-bold uppercase tracking-wider text-zinc-400 text-[10px] mb-1">Ship To</div>
                <div class="font-semibold text-zinc-900 text-sm whitespace-pre-line"><?= htmlspecialchars($ship_addr) ?></div>
            </div>

            <div class="bg-zinc-50 border border-zinc-200 rounded-lg p-4 space-y-1.5 font-mono">
                <div class="font-sans font-bold uppercase tracking-wider text-zinc-400 text-[10px] mb-1">Shipment Metadata</div>
                <div><span class="text-zinc-500">Status:</span> <strong><?= htmlspecialchars($order['status'] ?? 'Pending') ?></strong></div>
                <div><span class="text-zinc-500">Carrier:</span> <strong><?= htmlspecialchars($carrier ?: 'Unassigned') ?></strong></div>
                <?php if ($tracking): ?>
                    <div><span class="text-zinc-500">Tracking:</span> <strong><?= htmlspecialchars($tracking) ?></strong></div>
                <?php endif; ?>
                <div><span class="text-zinc-500">Serial / Asset #:</span> <strong class="text-orange-700"><?= htmlspecialchars($serial) ?></strong></div>
            </div>
        </div>

        <!-- Item Table -->
        <div class="border border-zinc-300 rounded-lg overflow-hidden">
            <table class="w-full text-left text-xs">
                <thead class="bg-zinc-900 text-white uppercase font-mono text-[11px]">
                    <tr>
                        <th class="p-3">SKU</th>
                        <th class="p-3">Hardware Description & Specs</th>
                        <th class="p-3 text-center">Grade</th>
                        <th class="p-3 text-right">Qty</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-200">
                    <tr>
                        <td class="p-3 font-mono font-semibold text-zinc-700 align-top"><?= htmlspecialchars($sku) ?></td>
                        <td class="p-3 space-y-1">
                            <div class="font-bold text-sm text-zinc-900"><?= htmlspecialchars($item_title) ?></div>
                            <?php if (!empty($order['cpu']) || !empty($order['ram']) || !empty($order['storage'])): ?>
                                <div class="text-zinc-600">
                                    Specs: <?= htmlspecialchars(implode(' • ', array_filter([$order['cpu'] ?? '', $order['ram'] ?? '', $order['storage'] ?? '', $order['gpu'] ?? '']))) ?>
                                </div>
                            <?php endif; ?>
                            <?php if (!empty($order['os_installed'])): ?>
                                <div class="text-zinc-600">OS / Software: <?= htmlspecialchars($order['os_installed']) ?></div>
                            <?php endif; ?>
                            <?php if (!empty($order['accessories_included'])): ?>
                                <div class="text-zinc-600">Included Accessories: <?= htmlspecialchars($order['accessories_included']) ?></div>
                            <?php endif; ?>
                        </td>
                        <td class="p-3 text-center align-top font-semibold"><?= htmlspecialchars($grade) ?></td>
                        <td class="p-3 text-right align-top font-mono font-bold">1</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <!-- QC Checklist & Footer -->
        <div class="border-t border-zinc-200 pt-4 flex flex-col sm:flex-row justify-between items-start sm:items-center gap-4 text-[11px] text-zinc-500">
            <div class="space-y-1">
                <div class="font-bold text-zinc-700 uppercase">Pre-Shipment QC Verification</div>
                <div>[ ✓ ] Multi-Point Hardware Diagnostics Passed &nbsp;&nbsp; [ ✓ ] Data Sanitization Verified &nbsp;&nbsp; [ ✓ ] Accessories Packed</div>
            </div>
            <div class="text-right">
                Thank you for choosing <strong>Pyro Electronics NJ</strong>!
            </div>
        </div>

    </div>

</body>
</html>