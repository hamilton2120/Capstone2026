<?php
require __DIR__ . '/db.php';

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['user'])) { header('Location: login.php?mode=login'); exit; }
if (empty($_SESSION['cart'])) { header('Location: index.php'); exit; }

$user_id   = $_SESSION['user']['id'];
$error_msg = null;
$products  = $db_connected ? $pdo->query("SELECT * FROM products")->fetchAll() : ($_SESSION['fallback_products'] ?? []);

$saved_addresses = [];
if ($db_connected) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM user_addresses WHERE user_id = ?");
        $stmt->execute([$user_id]);
        $saved_addresses = $stmt->fetchAll();
    } catch (Exception $e) {}
} else {
    $saved_addresses = array_values(array_filter($_SESSION['fallback_addresses'], fn($a) => $a['user_id'] == $user_id));
}

$cart_items_detailed = [];
$cart_subtotal       = 0;

foreach ($_SESSION['cart'] as $pid => $qty) {
    foreach ($products as $p) {
        if ((string)$p['id'] === (string)$pid) {
            $safe_qty = min($qty, max(0, intval($p['stock'])));
            if ($safe_qty <= 0) {
                unset($_SESSION['cart'][$pid]);
                continue;
            }
            $eff_price  = calculateEffectiveUnitPrice($p, $safe_qty, $user_id, $pdo, $db_connected);
            $line_total = $eff_price * $safe_qty;
            $cart_subtotal += $line_total;
            $cart_items_detailed[] = array_merge($p, ['qty' => $safe_qty, 'eff_price' => $eff_price, 'line_total' => $line_total]);
        }
    }
}

if (empty($cart_items_detailed)) {
    header('Location: index.php');
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'apply_promo') {
    verifyCsrf();
    $code  = strtoupper(trim($_POST['promo_code'] ?? ''));
    $found = null;
    if ($db_connected) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM promo_codes WHERE code = ? AND active = 1");
            $stmt->execute([$code]);
            $found = $stmt->fetch();
        } catch (Exception $e) {}
    } else {
        $found = ($_SESSION['fallback_promos'][$code] ?? null);
        if ($found && empty($found['active'])) $found = null;
    }

    if (!$found) {
        unset($_SESSION['applied_promo']);
        $error_msg = 'Invalid or inactive promo code.';
    } elseif (!empty($found['expires_at']) && strtotime($found['expires_at']) < strtotime(date('Y-m-d'))) {
        unset($_SESSION['applied_promo']);
        $error_msg = 'This promo code has expired.';
    } elseif ($cart_subtotal < floatval($found['min_spend'] ?? 0)) {
        unset($_SESSION['applied_promo']);
        $error_msg = 'Promo code requires a minimum subtotal of $' . number_format($found['min_spend'], 2) . '.';
    } else {
        $_SESSION['applied_promo'] = $found;
    }
}

$applied_promo   = $_SESSION['applied_promo'] ?? null;
$discount_amount = 0.00;
if ($applied_promo && $cart_subtotal >= floatval($applied_promo['min_spend'] ?? 0)) {
    $discount_amount = $applied_promo['discount_type'] === 'percent'
        ? round($cart_subtotal * ($applied_promo['discount_value'] / 100), 2)
        : min($cart_subtotal, floatval($applied_promo['discount_value']));
}

$discounted_subtotal = max(0, $cart_subtotal - $discount_amount);
$shipping_cost       = $discounted_subtotal >= 250 ? 0.00 : 14.99;
$tax_amount          = round($discounted_subtotal * 0.06625, 2);
$order_total         = $discounted_subtotal + $shipping_cost + $tax_amount;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'place_order') {
    verifyCsrf();
    $full_name = trim($_POST['full_name'] ?? '');
    $address   = trim($_POST['address'] ?? '');
    $city      = trim($_POST['city'] ?? '');
    $state     = strtoupper(trim($_POST['state'] ?? ''));
    $zip       = trim($_POST['zip'] ?? '');
    $card_name = trim($_POST['card_name'] ?? '');
    $card_num  = preg_replace('/\D/', '', $_POST['card_number'] ?? '');

    if (empty($full_name) || empty($address) || empty($city) || empty($state) || empty($zip) || strlen($card_num) < 13) {
        $error_msg = 'Please complete all shipping and valid payment fields.';
    } else {
        try {
            if ($db_connected) {
                $pdo->beginTransaction();
                foreach ($cart_items_detailed as $item) {
                    $chk = $pdo->prepare("SELECT stock, title FROM products WHERE id = ? FOR UPDATE");
                    $chk->execute([$item['id']]);
                    $live = $chk->fetch();
                    if (!$live || intval($live['stock']) < $item['qty']) {
                        throw new Exception("Insufficient stock for {$item['title']}. Available: " . ($live['stock'] ?? 0));
                    }
                }
            }

            if (!empty($_POST['save_address'])) {
                $already_saved = false;
                foreach ($saved_addresses as $sa) {
                    if (strcasecmp($sa['address'], $address) === 0 && strcasecmp($sa['city'], $city) === 0 && strcasecmp($sa['zip'], $zip) === 0) {
                        $already_saved = true;
                        break;
                    }
                }
                if (!$already_saved) {
                    if ($db_connected) {
                        $pdo->prepare("INSERT INTO user_addresses (user_id, full_name, address, city, state, zip) VALUES (?, ?, ?, ?, ?, ?)")
                            ->execute([$user_id, $full_name, $address, $city, $state, $zip]);
                    } else {
                        $_SESSION['fallback_addresses'][] = compact('user_id', 'full_name', 'address', 'city', 'state', 'zip');
                    }
                }
            }

            $today         = date('Y-m-d');
            $last_four     = substr($card_num, -4);
            $receipt_items = [];
            $full_addr_str = "$full_name, $address, $city, $state $zip";
            $promo_str     = $applied_promo['code'] ?? null;

            foreach ($cart_items_detailed as $idx => $item) {
                $pid       = $item['id'];
                $qty       = $item['qty'];
                $order_id  = 'ORD-' . rand(1000, 9999);
                $item_disc = ($idx === 0) ? $discount_amount : 0;
                $rev       = max(0, $item['line_total'] - $item_disc);
                $cost      = floatval($item['cogs']) * $qty;

                if ($db_connected) {
                    $pdo->prepare("UPDATE products SET stock = stock - ? WHERE id = ?")->execute([$qty, $pid]);
                    $pdo->prepare("INSERT INTO sales (id, user_id, product_id, product_title, sale_price, cogs, category, sale_date, status, promo_code, discount_amount, shipping_address) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 'Pending', ?, ?, ?)")
                        ->execute([$order_id, $user_id, $pid, $item['title'], $rev, $cost, $item['category'], $today, $promo_str, $item_disc, $full_addr_str]);
                    // Consume any Accepted offer on this SKU so it cannot be reused infinitely
                    $pdo->prepare("UPDATE offers SET status = 'Used' WHERE product_id = ? AND user_id = ? AND status = 'Accepted'")
                        ->execute([$pid, $user_id]);
                } else {
                    foreach ($_SESSION['fallback_products'] as &$fp) {
                        if ((string)$fp['id'] === (string)$pid) {
                            if ($fp['stock'] < $qty) throw new Exception("Insufficient stock for {$item['title']}.");
                            $fp['stock'] -= $qty;
                        }
                    }
                    unset($fp);
                    foreach ($_SESSION['fallback_offers'] as &$fo) {
                        if ((string)$fo['product_id'] === (string)$pid && $fo['user_id'] == $user_id && ($fo['status'] ?? '') === 'Accepted') {
                            $fo['status'] = 'Used';
                        }
                    }
                    unset($fo);
                    $_SESSION['sales_history'][] = [
                        'id' => $order_id, 'user_id' => $user_id, 'product_id' => $pid, 'date' => $today,
                        'product' => $item['title'], 'product_title' => $item['title'], 'price' => $rev, 'sale_price' => $rev,
                        'cogs' => $cost, 'category' => $item['category'], 'status' => 'Pending',
                        'carrier' => '', 'tracking_number' => '', 'serial_number' => '', 'shipping_address' => $full_addr_str
                    ];
                }

                $receipt_items[] = [
                    'order_id' => $order_id, 'title' => $item['title'], 'sku' => $item['sku'],
                    'condition_grade' => $item['condition_grade'], 'qty' => $qty,
                    'unit_price' => $item['eff_price'], 'line_total' => $item['line_total'],
                ];
            }

            if ($db_connected) {
                $pdo->commit();
            }

            $receipt_ref = 'REC-' . strtoupper(substr(uniqid(), -6));
            $_SESSION['last_receipt'] = [
                'receipt_ref'      => $receipt_ref,
                'date'             => $today,
                'warranty_expires' => date('Y-m-d', strtotime('+1 year')),
                'customer_email'   => $_SESSION['user']['email'],
                'shipping'         => compact('full_name', 'address', 'city', 'state', 'zip'),
                'card_name'        => $card_name,
                'payment_last4'    => $last_four,
                'items'            => $receipt_items,
                'subtotal'         => $cart_subtotal,
                'discount'         => $discount_amount,
                'promo_code'       => $promo_str,
                'shipping_cost'    => $shipping_cost,
                'tax'              => $tax_amount,
                'total'            => $order_total,
            ];

            $email_body = "Hi $full_name,\n\nThank you for your order ($receipt_ref) with Pyro Electronics NJ!\n" .
                          "Total Paid: $" . number_format($order_total, 2) . "\n" .
                          "Shipping To: $full_addr_str\n" .
                          "Includes 1-Year Certified Hardware Warranty.\n\nWe will email your carrier tracking & serial number once dispatched.";
            sendTransactionalEmail($_SESSION['user']['email'], "Order Confirmed ($receipt_ref) • Pyro Electronics NJ", $email_body, $pdo, $db_connected);

            $_SESSION['cart'] = [];
            unset($_SESSION['applied_promo']);
            header("Location: receipt.php");
            exit;
        } catch (Exception $e) {
            if ($db_connected && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $error_msg = $e->getMessage();
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Secure Checkout • Pyro Electronics NJ</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex flex-col selection:bg-orange-500 selection:text-black">
    <header class="sticky top-0 z-40 bg-zinc-950/90 backdrop-blur-md border-b border-zinc-800/80">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between">
            <a href="index.php" class="font-extrabold text-xl text-white">PYRO ELECTRONICS <span class="text-orange-500 font-light">CHECKOUT</span></a>
            <a href="index.php?cart=open" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-zinc-900 text-zinc-200 border border-zinc-800">← Edit Cart</a>
        </div>
    </header>

    <main class="flex-1 max-w-6xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-6">
        <?php if ($error_msg): ?>
            <div class="bg-rose-950/50 border border-rose-800 text-rose-300 text-xs font-semibold p-4 rounded-xl"><?= htmlspecialchars($error_msg) ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8">
            <form method="POST" action="checkout.php" class="lg:col-span-7 space-y-6">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="place_order">

                <?php if (!empty($saved_addresses)): ?>
                    <div class="bg-zinc-950 border border-zinc-800 rounded-2xl p-4 space-y-2">
                        <label class="text-xs font-bold text-orange-400">Saved Shipping Addresses</label>
                        <div class="flex flex-wrap gap-2">
                            <?php foreach ($saved_addresses as $sa): ?>
                                <button type="button" onclick='fillAddress(<?= json_encode($sa, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="text-left bg-black hover:border-orange-500 border border-zinc-800 rounded-lg p-2.5 text-xs">
                                    <div class="font-bold text-white"><?= htmlspecialchars($sa['full_name']) ?></div>
                                    <div class="text-zinc-400"><?= htmlspecialchars($sa['address']) ?>, <?= htmlspecialchars($sa['city']) ?></div>
                                </button>
                            <?php endforeach; ?>
                        </div>
                    </div>
                <?php endif; ?>

                <div class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-4 text-xs">
                    <h2 class="text-base font-bold text-white border-b border-zinc-800 pb-3">1. Insured Shipping Address</h2>
                    <div><label class="text-zinc-400 block mb-1">Recipient Full Name</label><input type="text" id="shipName" name="full_name" required value="<?= htmlspecialchars($_SESSION['user']['full_name'] ?? '') ?>" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white"></div>
                    <div><label class="text-zinc-400 block mb-1">Street Address</label><input type="text" id="shipAddr" name="address" required class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white"></div>
                    <div class="grid grid-cols-6 gap-3">
                        <div class="col-span-3"><label class="text-zinc-400 block mb-1">City</label><input type="text" id="shipCity" name="city" required class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white"></div>
                        <div class="col-span-1"><label class="text-zinc-400 block mb-1">State</label><input type="text" id="shipState" name="state" required maxlength="2" value="NJ" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white uppercase"></div>
                        <div class="col-span-2"><label class="text-zinc-400 block mb-1">ZIP</label><input type="text" id="shipZip" name="zip" required class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white font-mono"></div>
                    </div>
                    <label class="flex items-center gap-2 text-zinc-400 pt-1">
                        <input type="checkbox" name="save_address" value="1" checked class="accent-orange-500"> Save address to my account
                    </label>
                </div>

                <div class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-4 text-xs">
                    <h2 class="text-base font-bold text-white border-b border-zinc-800 pb-3">2. Payment Information</h2>
                    <div><label class="text-zinc-400 block mb-1">Name on Card</label><input type="text" name="card_name" required value="<?= htmlspecialchars($_SESSION['user']['full_name'] ?? '') ?>" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white"></div>
                    <div><label class="text-zinc-400 block mb-1">Card Number</label><input type="text" name="card_number" required maxlength="19" placeholder="4532 •••• •••• 8890" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white font-mono"></div>
                    <div class="grid grid-cols-2 gap-3">
                        <div><label class="text-zinc-400 block mb-1">Expiry (MM/YY)</label><input type="text" name="expiry" required maxlength="5" placeholder="09/29" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white font-mono"></div>
                        <div><label class="text-zinc-400 block mb-1">CVV</label><input type="password" name="cvv" required maxlength="4" placeholder="•••" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white font-mono"></div>
                    </div>
                </div>

                <button type="submit" class="w-full bg-orange-500 hover:bg-orange-400 text-black font-bold py-3.5 rounded-xl text-sm">
                    ✓ Place Order • $<?= number_format($order_total, 2) ?>
                </button>
            </form>

            <div class="lg:col-span-5">
                <div class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-5 sticky top-24">
                    <h2 class="text-base font-bold text-white border-b border-zinc-800 pb-3">Order Summary</h2>
                    <div class="space-y-2.5 max-h-60 overflow-y-auto">
                        <?php foreach ($cart_items_detailed as $item): ?>
                            <div class="flex justify-between bg-black p-3 rounded-xl border border-zinc-800 text-xs">
                                <div>
                                    <div class="font-semibold text-zinc-100"><?= htmlspecialchars($item['title']) ?></div>
                                    <div class="text-[10px] font-mono text-zinc-500">Qty: <?= $item['qty'] ?> × $<?= number_format($item['eff_price'], 2) ?></div>
                                </div>
                                <div class="font-mono font-bold text-white">$<?= number_format($item['line_total'], 2) ?></div>
                            </div>
                        <?php endforeach; ?>
                    </div>

                    <form method="POST" action="checkout.php" class="flex gap-2">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="apply_promo">
                        <input type="text" name="promo_code" placeholder="Promo code (e.g. PYRO10)" value="<?= htmlspecialchars($applied_promo['code'] ?? '') ?>" class="flex-1 bg-black border border-zinc-800 rounded-lg px-3 py-2 text-xs text-white uppercase font-mono">
                        <button type="submit" class="bg-zinc-900 hover:bg-zinc-800 text-orange-400 border border-zinc-700 font-bold px-3 py-2 rounded-lg text-xs">Apply</button>
                    </form>

                    <div class="border-t border-zinc-800 pt-4 space-y-2 text-xs">
                        <div class="flex justify-between text-zinc-400"><span>Subtotal</span><span class="font-mono text-white">$<?= number_format($cart_subtotal, 2) ?></span></div>
                        <?php if ($discount_amount > 0): ?>
                            <div class="flex justify-between text-emerald-400"><span>Promo (<?= htmlspecialchars($applied_promo['code']) ?>)</span><span class="font-mono">-$<?= number_format($discount_amount, 2) ?></span></div>
                        <?php endif; ?>
                        <div class="flex justify-between text-zinc-400"><span>Shipping</span><span class="font-mono text-emerald-400"><?= $shipping_cost == 0 ? 'FREE' : '$' . number_format($shipping_cost, 2) ?></span></div>
                        <div class="flex justify-between text-zinc-400"><span>NJ Sales Tax</span><span class="font-mono text-white">$<?= number_format($tax_amount, 2) ?></span></div>
                        <div class="border-t border-zinc-800 pt-3 flex justify-between text-base font-bold">
                            <span class="text-white">Total</span>
                            <span class="font-mono text-orange-500 text-xl">$<?= number_format($order_total, 2) ?></span>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </main>

    <script>
        function fillAddress(a) {
            document.getElementById('shipName').value  = a.full_name;
            document.getElementById('shipAddr').value  = a.address;
            document.getElementById('shipCity').value  = a.city;
            document.getElementById('shipState').value = a.state;
            document.getElementById('shipZip').value   = a.zip;
        }
    </script>
</body>
</html>