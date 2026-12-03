<?php
require __DIR__ . '/db.php';

// Enforce Authentication & Verify Receipt Exists
if (!isset($_SESSION['user'])) {
    header('Location: login.php?mode=login');
    exit;
}

if (empty($_SESSION['last_receipt'])) {
    header('Location: profile.php?tab=orders');
    exit;
}

$receipt       = $_SESSION['last_receipt'];
$shipping_cost = floatval($receipt['shipping_cost'] ?? 0);
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Order Receipt • Pyro Electronics NJ</title>
    <script src="https://cdn.tailwindcss.com"></script>
    <style>
        @media print {
            body { background: #ffffff !important; color: #000000 !important; }
            .no-print { display: none !important; }
            .print-card { background: #ffffff !important; border: 1px solid #d4d4d8 !important; color: #000000 !important; box-shadow: none !important; }
            .print-muted { color: #52525b !important; }
            .print-dark-text { color: #09090b !important; }
            .print-box { background: #f4f4f5 !important; border-color: #e4e4e7 !important; }
        }
    </style>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex flex-col selection:bg-orange-500 selection:text-black">

    <!-- TOP NAVIGATION HEADER -->
    <header class="no-print sticky top-0 z-40 bg-zinc-950/90 backdrop-blur-md border-b border-zinc-800/80">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between">
            <a href="index.php" class="flex items-center gap-3">
                <div class="bg-gradient-to-tr from-orange-600 to-amber-500 p-2 rounded-xl text-black shadow-lg shadow-orange-500/20">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                    </svg>
                </div>
                <span class="font-extrabold text-xl tracking-tight bg-gradient-to-r from-white via-zinc-200 to-zinc-400 bg-clip-text text-transparent">
                    PYRO ELECTRONICS <span class="text-orange-500 font-light">NJ</span>
                </span>
            </a>

            <div class="flex items-center gap-3">
                <button onclick="window.print()" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-800 transition">
                    🖨 Print / Save PDF
                </button>
                <a href="profile.php?tab=orders" class="px-3.5 py-1.5 rounded-lg text-xs font-bold bg-orange-500 hover:bg-orange-400 text-black transition">
                    View All Orders →
                </a>
            </div>
        </div>
    </header>

    <!-- RECEIPT CONTAINER -->
    <main class="flex-1 max-w-3xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">

        <!-- Confirmation Banner -->
        <div class="no-print bg-emerald-950/40 border border-emerald-800/60 rounded-2xl p-5 flex items-center justify-between gap-4">
            <div class="flex items-center gap-3.5">
                <div class="w-10 h-10 rounded-full bg-emerald-500/20 border border-emerald-500/40 text-emerald-400 flex items-center justify-center font-bold text-lg shrink-0">
                    ✓
                </div>
                <div>
                    <h1 class="text-base sm:text-lg font-bold text-white">Order Confirmed & Payment Processed</h1>
                    <p class="text-xs text-zinc-400">Your hardware is queued for final bench verification and insured dispatch.</p>
                </div>
            </div>
            <button onclick="window.print()" class="hidden sm:inline-flex items-center gap-1.5 px-3 py-2 rounded-xl bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-700 text-xs font-semibold transition">
                Print Receipt
            </button>
        </div>

        <!-- Printable Invoice / Receipt Card -->
        <div class="print-card bg-zinc-950 border border-zinc-800 rounded-2xl p-6 sm:p-8 shadow-2xl space-y-6">
            
            <!-- Merchant & Receipt Header -->
            <div class="flex flex-col sm:flex-row justify-between items-start gap-4 border-b border-zinc-800 pb-6">
                <div>
                    <div class="font-extrabold text-xl tracking-tight text-white print-dark-text">
                        PYRO ELECTRONICS <span class="text-orange-500 font-light">NJ</span>
                    </div>
                    <p class="text-xs text-zinc-400 print-muted mt-1">Certified ITAD & Bench-Tested Refurbished Hardware</p>
                    <p class="text-xs text-zinc-500 print-muted">Northern New Jersey • 1-Year Hardware Warranty Included</p>
                </div>

                <div class="sm:text-right font-mono text-xs space-y-1">
                    <div class="text-zinc-400 print-muted uppercase">Official Receipt</div>
                    <div class="text-orange-400 font-bold text-sm"><?= htmlspecialchars($receipt['receipt_ref']) ?></div>
                    <div class="text-zinc-300 print-dark-text">Date: <?= htmlspecialchars($receipt['date']) ?></div>
                </div>
            </div>

            <!-- Shipping & Payment Summary Grid -->
            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4 text-xs">
                <div class="print-box bg-black p-4 rounded-xl border border-zinc-800/80 space-y-1">
                    <div class="text-[10px] font-mono uppercase tracking-wider text-zinc-500 print-muted">Shipped To</div>
                    <div class="font-bold text-zinc-100 print-dark-text text-sm"><?= htmlspecialchars($receipt['shipping']['full_name']) ?></div>
                    <div class="text-zinc-300 print-dark-text"><?= htmlspecialchars($receipt['shipping']['address']) ?></div>
                    <div class="text-zinc-300 print-dark-text">
                        <?= htmlspecialchars($receipt['shipping']['city']) ?>, <?= htmlspecialchars($receipt['shipping']['state']) ?> <?= htmlspecialchars($receipt['shipping']['zip']) ?>
                    </div>
                    <div class="text-zinc-500 print-muted pt-1"><?= htmlspecialchars($receipt['customer_email']) ?></div>
                </div>

                <div class="print-box bg-black p-4 rounded-xl border border-zinc-800/80 space-y-1">
                    <div class="text-[10px] font-mono uppercase tracking-wider text-zinc-500 print-muted">Payment & Warranty</div>
                    <div class="font-bold text-zinc-100 print-dark-text text-sm">Card Ending in •••• <?= htmlspecialchars($receipt['payment_last4']) ?></div>
                    <div class="text-zinc-400 print-muted">Cardholder: <?= htmlspecialchars($receipt['card_name']) ?></div>
                    <div class="text-emerald-400 font-semibold pt-1">✓ 1-Year Warranty Active</div>
                    <div class="text-zinc-500 print-muted">Coverage valid through <?= htmlspecialchars($receipt['warranty_expires']) ?></div>
                </div>
            </div>

            <!-- Line Items Table -->
            <div class="overflow-x-auto">
                <table class="w-full text-left text-xs">
                    <thead class="border-b border-zinc-800 text-zinc-400 print-muted font-mono text-[11px] uppercase">
                        <tr>
                            <th class="py-3">Order ID</th>
                            <th class="py-3">Hardware Description</th>
                            <th class="py-3 text-center">Qty</th>
                            <th class="py-3 text-right">Unit Price</th>
                            <th class="py-3 text-right">Amount</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800/70">
                        <?php foreach ($receipt['items'] as $item): ?>
                            <tr>
                                <td class="py-3.5 font-mono font-bold text-orange-400 whitespace-nowrap pr-3">
                                    <?= htmlspecialchars($item['order_id']) ?>
                                </td>
                                <td class="py-3.5 pr-3">
                                    <div class="font-semibold text-zinc-100 print-dark-text"><?= htmlspecialchars($item['title']) ?></div>
                                    <div class="text-[11px] font-mono text-zinc-500 print-muted">
                                        SKU: <?= htmlspecialchars($item['sku']) ?> • <?= htmlspecialchars($item['condition_grade']) ?>
                                    </div>
                                </td>
                                <td class="py-3.5 text-center font-mono text-zinc-300 print-dark-text">
                                    <?= intval($item['qty']) ?>
                                </td>
                                <td class="py-3.5 text-right font-mono text-zinc-400 print-muted whitespace-nowrap">
                                    $<?= number_format($item['unit_price'], 2) ?>
                                </td>
                                <td class="py-3.5 text-right font-mono font-bold text-white print-dark-text whitespace-nowrap">
                                    $<?= number_format($item['line_total'], 2) ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>

            <!-- Totals Breakdown -->
            <div class="border-t border-zinc-800 pt-4 flex justify-end">
                <div class="w-full sm:w-64 space-y-2 text-xs">
                    <div class="flex justify-between text-zinc-400 print-muted">
                        <span>Subtotal</span>
                        <span class="font-mono text-zinc-200 print-dark-text">$<?= number_format($receipt['subtotal'], 2) ?></span>
                    </div>
                    <div class="flex justify-between text-zinc-400 print-muted">
                        <span>Insured Shipping</span>
                        <span class="font-mono <?= $shipping_cost == 0 ? 'text-emerald-400' : 'text-zinc-200 print-dark-text' ?>">
                            <?= $shipping_cost == 0 ? 'FREE' : '$' . number_format($shipping_cost, 2) ?>
                        </span>
                    </div>
                    <div class="flex justify-between text-zinc-400 print-muted">
                        <span>NJ Sales Tax (6.625%)</span>
                        <span class="font-mono text-zinc-200 print-dark-text">$<?= number_format($receipt['tax'], 2) ?></span>
                    </div>
                    <div class="flex justify-between text-base font-bold text-white print-dark-text border-t border-zinc-800 pt-3">
                        <span>Total Paid</span>
                        <span class="font-mono text-orange-400">$<?= number_format($receipt['total'], 2) ?></span>
                    </div>
                </div>
            </div>

            <!-- Footer Note -->
            <div class="border-t border-zinc-800/80 pt-4 text-[11px] text-zinc-500 print-muted text-center">
                Thank you for choosing Pyro Electronics NJ. Retain this receipt for warranty service and serial verification.
            </div>
        </div>

        <!-- Bottom Action Buttons -->
        <div class="no-print flex flex-col sm:flex-row justify-between items-center gap-3">
            <a href="index.php" class="w-full sm:w-auto text-center px-5 py-2.5 rounded-xl bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-800 text-xs font-semibold transition">
                ← Continue Shopping
            </a>
            <a href="profile.php?tab=orders" class="w-full sm:w-auto text-center px-5 py-2.5 rounded-xl bg-orange-500 hover:bg-orange-400 text-black text-xs font-bold transition">
                Go to My Profile & Order History
            </a>
        </div>

    </main>
</body>
</html>