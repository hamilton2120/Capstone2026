<?php
require __DIR__ . '/db.php';

$product_id = trim($_GET['id'] ?? '');
if (empty($product_id)) {
    header('Location: index.php');
    exit;
}

$user_id   = $_SESSION['user']['id'] ?? null;
$toast_msg = null;
$error_msg = null;

// Increment View Counter
if ($db_connected) {
    try {
        $pdo->prepare("UPDATE products SET views = COALESCE(views, 0) + 1 WHERE id = ?")->execute([$product_id]);
    } catch (Exception $e) {}
} else {
    foreach ($_SESSION['fallback_products'] as &$fp) {
        if ($fp['id'] === $product_id) $fp['views'] = ($fp['views'] ?? 0) + 1;
    }
    unset($fp);
}

// Fetch Product
$product = null;
if ($db_connected) {
    $stmt = $pdo->prepare("SELECT * FROM products WHERE id = ?");
    $stmt->execute([$product_id]);
    $product = $stmt->fetch();
} else {
    foreach ($_SESSION['fallback_products'] as $p) {
        if ($p['id'] === $product_id) { $product = $p; break; }
    }
}
if (!$product) {
    header('Location: index.php');
    exit;
}

$store_settings = getStoreSettings($pdo, $db_connected);
$active_events  = getActiveSalesEvents($pdo, $db_connected);
$matched_event  = getBestEventForProduct($product, $active_events);
$display_price  = $matched_event
    ? round(floatval($product['price']) * (1 - (floatval($matched_event['discount_pct']) / 100)), 2)
    : floatval($product['price']);

// ==============================================================================
// HANDLE POST ACTIONS: ADD TO CART, MAKE OFFER, ASK QUESTION, LEAVE REVIEW
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'add_to_cart') {
        $qty = max(1, intval($_POST['qty'] ?? 1));
        if ($product['stock'] > 0) {
            $_SESSION['cart'][$product_id] = min(intval($product['stock']), ($_SESSION['cart'][$product_id] ?? 0) + $qty);
        }
        header("Location: index.php?cart=open");
        exit;
    }

    if ($action === 'make_offer') {
        if (!$user_id) { header("Location: login.php?mode=login"); exit; }
        $offer_price = floatval($_POST['offer_price'] ?? 0);
        if ($offer_price <= 0 || $offer_price >= $display_price) {
            $error_msg = 'Offer must be greater than $0 and less than the current asking price ($' . number_format($display_price, 2) . ').';
        } else {
            // Auto-accept offers >= 92% of active asking price
            $status = ($offer_price >= ($display_price * 0.92)) ? 'Accepted' : 'Pending';
            if ($db_connected) {
                $pdo->prepare("INSERT INTO offers (product_id, user_id, offer_price, status) VALUES (?, ?, ?, ?)")
                    ->execute([$product_id, $user_id, $offer_price, $status]);
            } else {
                $_SESSION['fallback_offers'][] = [
                    'id' => rand(100, 999), 'product_id' => $product_id, 'product_title' => $product['title'],
                    'user_id' => $user_id, 'user_name' => $_SESSION['user']['full_name'],
                    'offer_price' => $offer_price, 'counter_price' => null, 'status' => $status
                ];
            }
            $toast_msg = $status === 'Accepted'
                ? 'Offer instantly accepted! Add item to cart to check out at $' . number_format($offer_price, 2)
                : 'Offer submitted to Pyro Electronics NJ for review.';
        }
    }

    if ($action === 'ask_question') {
        if (!$user_id) { header("Location: login.php?mode=login"); exit; }
        $q = trim($_POST['question'] ?? '');
        if (!empty($q)) {
            if ($db_connected) {
                $pdo->prepare("INSERT INTO product_questions (product_id, user_id, question) VALUES (?, ?, ?)")
                    ->execute([$product_id, $user_id, $q]);
            } else {
                $_SESSION['fallback_questions'][] = [
                    'id' => rand(100, 999), 'product_id' => $product_id, 'product_title' => $product['title'],
                    'question' => $q, 'answer' => null, 'created_at' => date('Y-m-d')
                ];
            }
            $toast_msg = 'Question submitted to the seller.';
        }
    }

    if ($action === 'submit_review') {
        if (!$user_id) { header("Location: login.php?mode=login"); exit; }
        $rating  = max(1, min(5, intval($_POST['rating'] ?? 5)));
        $comment = trim($_POST['comment'] ?? '');
        if (!empty($comment)) {
            if ($db_connected) {
                $pdo->prepare("INSERT INTO product_reviews (product_id, user_id, rating, comment) VALUES (?, ?, ?, ?)")
                    ->execute([$product_id, $user_id, $rating, $comment]);
            } else {
                $_SESSION['fallback_reviews'][] = [
                    'product_id' => $product_id, 'user_name' => $_SESSION['user']['full_name'],
                    'rating' => $rating, 'comment' => $comment, 'created_at' => date('Y-m-d')
                ];
            }
            $toast_msg = 'Thank you for your verified buyer review!';
        }
    }
}

// Gallery Images
$gallery = [$product['image_url']];
if (!empty($product['gallery_urls'])) {
    $extra = json_decode($product['gallery_urls'], true);
    if (is_array($extra)) $gallery = array_values(array_unique(array_merge($gallery, $extra)));
}

// User's Latest Offer Status
$user_offer = null;
if ($user_id) {
    if ($db_connected) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM offers WHERE product_id = ? AND user_id = ? AND status != 'Used' ORDER BY id DESC LIMIT 1");
            $stmt->execute([$product_id, $user_id]);
            $user_offer = $stmt->fetch();
        } catch (Exception $e) {}
    } else {
        foreach (array_reverse($_SESSION['fallback_offers']) as $o) {
            if ($o['product_id'] === $product_id && $o['user_id'] == $user_id && ($o['status'] ?? '') !== 'Used') {
                $user_offer = $o;
                break;
            }
        }
    }
}

// Fetch Q&A and Reviews
$questions     = [];
$reviews       = [];
$has_purchased = false;

if ($db_connected) {
    try {
        $stmt = $pdo->prepare("SELECT * FROM product_questions WHERE product_id = ? ORDER BY id DESC");
        $stmt->execute([$product_id]);
        $questions = $stmt->fetchAll();

        $stmt = $pdo->prepare("SELECT r.*, u.full_name as user_name FROM product_reviews r JOIN users u ON r.user_id = u.id WHERE r.product_id = ? ORDER BY r.id DESC");
        $stmt->execute([$product_id]);
        $reviews = $stmt->fetchAll();

        if ($user_id) {
            $chk = $pdo->prepare("SELECT id FROM sales WHERE user_id = ? AND product_id = ?");
            $chk->execute([$user_id, $product_id]);
            $has_purchased = (bool)$chk->fetch();
        }
    } catch (Exception $e) {}
} else {
    $questions     = array_filter($_SESSION['fallback_questions'], fn($q) => $q['product_id'] === $product_id);
    $reviews       = array_filter($_SESSION['fallback_reviews'], fn($r) => $r['product_id'] === $product_id);
    $has_purchased = (bool)$user_id;
}

$avg_rating = count($reviews) > 0
    ? number_format(array_sum(array_column($reviews, 'rating')) / count($reviews), 1)
    : '5.0';
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars($product['title']) ?> • Pyro Electronics NJ</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex flex-col selection:bg-orange-500 selection:text-black">

    <?php if (($store_settings['time_away_enabled'] ?? '0') === '1'): ?>
        <div class="bg-amber-500 text-black text-xs font-bold py-2 px-4 text-center">
            ⏸ STORE TIME AWAY NOTICE: <?= htmlspecialchars($store_settings['time_away_message']) ?>
        </div>
    <?php endif; ?>

    <?php if ($toast_msg): ?>
        <div class="fixed bottom-5 right-5 z-50 bg-zinc-900 border border-orange-500 text-orange-400 px-4 py-3 rounded-xl text-xs font-bold shadow-2xl">
            <?= htmlspecialchars($toast_msg) ?>
        </div>
    <?php endif; ?>

    <!-- HEADER -->
    <header class="sticky top-0 z-40 bg-zinc-950/90 backdrop-blur-md border-b border-zinc-800/80">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between">
            <a href="index.php" class="font-extrabold text-xl tracking-tight text-white">
                PYRO ELECTRONICS <span class="text-orange-500 font-light">NJ</span>
            </a>
            <div class="flex items-center gap-4">
                <a href="index.php" class="text-xs text-zinc-400 hover:text-white">← Back to Catalog</a>
                <a href="index.php?cart=open" class="px-3.5 py-2 rounded-lg bg-orange-500/10 text-orange-500 border border-orange-500/30 text-xs font-bold">
                    Cart (<?= array_sum($_SESSION['cart'] ?? []) ?>)
                </a>
            </div>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 space-y-10">

        <?php if ($error_msg): ?>
            <div class="bg-rose-950/50 border border-rose-800 text-rose-300 text-xs p-3 rounded-xl"><?= htmlspecialchars($error_msg) ?></div>
        <?php endif; ?>

        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-start">
            
            <!-- LEFT: MULTI-IMAGE GALLERY & DIAGNOSTICS -->
            <div class="lg:col-span-7 space-y-4">
                <div class="relative aspect-video bg-zinc-950 rounded-2xl overflow-hidden border border-zinc-800">
                    <img id="mainGalleryImg" src="<?= htmlspecialchars($gallery[0]) ?>" alt="<?= htmlspecialchars($product['title']) ?>" class="w-full h-full object-cover">
                    <div class="absolute top-4 left-4 flex gap-2">
                        <span class="bg-black/90 text-orange-400 text-xs font-bold px-3 py-1 rounded-lg border border-orange-500/40">
                            <?= htmlspecialchars($product['condition_grade']) ?>
                        </span>
                        <?php if ($matched_event): ?>
                            <span class="bg-orange-500 text-black text-xs font-extrabold px-3 py-1 rounded-lg">
                                -<?= rtrim(rtrim(number_format($matched_event['discount_pct'], 2), '0'), '.') ?>% <?= htmlspecialchars(strtoupper($matched_event['title'])) ?>
                            </span>
                        <?php endif; ?>
                    </div>
                    <span class="absolute bottom-4 right-4 bg-black/80 text-zinc-300 text-[11px] font-mono px-2.5 py-1 rounded border border-zinc-800">
                        👁 <?= intval($product['views'] ?? 1) ?> views
                    </span>
                </div>

                <?php if (count($gallery) > 1): ?>
                    <div class="flex gap-3 overflow-x-auto pb-1">
                        <?php foreach ($gallery as $gurl): ?>
                            <button type="button" onclick="document.getElementById('mainGalleryImg').src='<?= htmlspecialchars($gurl, ENT_QUOTES) ?>'" class="w-20 h-14 rounded-lg overflow-hidden border border-zinc-800 hover:border-orange-500 shrink-0">
                                <img src="<?= htmlspecialchars($gurl) ?>" class="w-full h-full object-cover">
                            </button>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

                <!-- Diagnostic Report -->
                <div class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-3">
                    <div class="flex items-center justify-between border-b border-zinc-800 pb-3">
                        <h3 class="text-sm font-bold text-orange-400">⚡ Pyro Lab Bench Test & Diagnostic Log</h3>
                        <span class="text-[11px] font-mono text-emerald-400 bg-emerald-950/50 border border-emerald-800/60 px-2.5 py-0.5 rounded-full">42-POINT QC PASSED</span>
                    </div>
                    <p class="text-xs sm:text-sm text-zinc-300"><?= htmlspecialchars($product['diagnostics']) ?></p>
                </div>
            </div>

            <!-- RIGHT: PRICING, MAKE AN OFFER, VOLUME DISCOUNTS & SPECS -->
            <div class="lg:col-span-5 bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-5">
                <div class="space-y-1 border-b border-zinc-800 pb-4">
                    <div class="flex justify-between text-xs">
                        <span class="text-orange-500 font-semibold uppercase"><?= htmlspecialchars($product['category']) ?></span>
                        <span class="text-amber-400 font-semibold">★ <?= $avg_rating ?> (<?= count($reviews) ?> reviews)</span>
                    </div>
                    <h1 class="text-2xl font-extrabold text-white"><?= htmlspecialchars($product['title']) ?></h1>
                    <div class="flex items-baseline gap-3 pt-2">
                        <?php if ($matched_event): ?>
                            <span class="text-3xl font-bold text-orange-400 font-mono">$<?= number_format($display_price, 2) ?></span>
                            <span class="text-base text-zinc-500 line-through font-mono">$<?= number_format($product['price'], 2) ?></span>
                        <?php else: ?>
                            <span class="text-3xl font-bold text-white font-mono">$<?= number_format($display_price, 2) ?></span>
                        <?php endif; ?>
                        <span class="text-xs font-semibold <?= $product['stock'] > 0 ? 'text-emerald-400' : 'text-rose-400' ?>">
                            <?= $product['stock'] > 0 ? "● {$product['stock']} in stock" : '● Sold Out' ?>
                        </span>
                    </div>

                    <?php if (($product['bulk_discount_pct'] ?? 0) > 0 && $product['stock'] >= 2): ?>
                        <div class="mt-2 bg-emerald-950/40 border border-emerald-800/60 rounded-lg px-3 py-1.5 text-xs text-emerald-300">
                            📦 <strong>Volume Pricing:</strong> Buy <?= $product['bulk_min_qty'] ?? 2 ?>+ units and save <strong><?= intval($product['bulk_discount_pct']) ?>%</strong> automatically in cart!
                        </div>
                    <?php endif; ?>

                    <?php if ($user_offer): ?>
                        <div class="mt-2 bg-orange-950/40 border border-orange-500/40 rounded-lg px-3 py-2 text-xs text-orange-300">
                            🤝 Your Offer of <strong>$<?= number_format($user_offer['offer_price'], 2) ?></strong> is currently: <strong><?= htmlspecialchars($user_offer['status']) ?></strong>
                            <?php if ($user_offer['status'] === 'Countered' && $user_offer['counter_price']): ?>
                                — Seller Countered: <strong>$<?= number_format($user_offer['counter_price'], 2) ?></strong>
                            <?php endif; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- Specs Grid -->
                <div class="grid grid-cols-2 gap-2 font-mono text-xs">
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">CPU</span><?= htmlspecialchars($product['cpu']) ?></div>
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">RAM</span><?= htmlspecialchars($product['ram']) ?></div>
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">STORAGE</span><?= htmlspecialchars($product['storage']) ?></div>
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">GPU</span><?= htmlspecialchars($product['gpu']) ?></div>
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">BATTERY</span><span class="text-amber-400"><?= htmlspecialchars($product['battery_health']) ?></span></div>
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">SKU</span><?= htmlspecialchars($product['sku']) ?></div>
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">OS / COA</span><?= htmlspecialchars($product['os_installed'] ?? 'N/A') ?></div>
                    <div class="bg-black p-2.5 rounded-xl border border-zinc-800"><span class="text-zinc-500 block text-[10px]">INCLUDED</span><?= htmlspecialchars($product['accessories_included'] ?? 'N/A') ?></div>
                </div>

                <!-- Buy It Now & Make Offer Buttons -->
                <?php if ($product['stock'] > 0): ?>
                    <form method="POST" action="product.php?id=<?= urlencode($product['id']) ?>" class="space-y-3 pt-2 border-t border-zinc-800">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="add_to_cart">
                        <div class="flex gap-3">
                            <input type="number" name="qty" min="1" max="<?= intval($product['stock']) ?>" value="1" class="w-20 bg-black border border-zinc-800 rounded-xl px-3 py-2.5 text-sm font-mono text-white">
                            <button type="submit" class="flex-1 bg-orange-500 hover:bg-orange-400 text-black font-bold py-3 rounded-xl text-sm transition">
                                Buy It Now • Add to Cart
                            </button>
                        </div>
                    </form>

                    <button type="button" onclick="document.getElementById('offerModal').classList.remove('hidden');document.getElementById('offerModal').classList.add('flex')" class="w-full bg-zinc-900 hover:bg-zinc-800 text-orange-400 border border-orange-500/40 font-bold py-2.5 rounded-xl text-xs transition">
                        🤝 Make an Offer
                    </button>
                <?php endif; ?>
            </div>
        </div>

        <!-- PRE-SALE Q&A AND VERIFIED REVIEWS -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-8 pt-6 border-t border-zinc-800">
            
            <!-- Listing Q&A -->
            <div class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-4">
                <h2 class="text-base font-bold text-white">Questions & Answers (<?= count($questions) ?>)</h2>
                <form method="POST" action="product.php?id=<?= urlencode($product['id']) ?>" class="flex gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="ask_question">
                    <input type="text" name="question" required placeholder="Ask about charger, ports, BIOS status..." class="flex-1 bg-black border border-zinc-800 rounded-lg px-3 py-2 text-xs text-white focus:border-orange-500 focus:outline-none">
                    <button type="submit" class="bg-orange-500 text-black font-bold px-4 py-2 rounded-lg text-xs">Ask</button>
                </form>
                <div class="space-y-3 max-h-60 overflow-y-auto">
                    <?php foreach ($questions as $q): ?>
                        <div class="bg-black p-3 rounded-xl border border-zinc-800/80 text-xs space-y-1">
                            <div class="font-semibold text-zinc-200">Q: <?= htmlspecialchars($q['question']) ?></div>
                            <div class="text-orange-400">
                                A: <?= !empty($q['answer']) ? htmlspecialchars($q['answer']) : '<span class="text-zinc-500 italic">Awaiting technician reply...</span>' ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <!-- Verified Buyer Reviews -->
            <div class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-4">
                <h2 class="text-base font-bold text-white">Verified Buyer Reviews (<?= count($reviews) ?>)</h2>
                <?php if ($has_purchased): ?>
                    <form method="POST" action="product.php?id=<?= urlencode($product['id']) ?>" class="space-y-2 bg-black p-3 rounded-xl border border-zinc-800">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="submit_review">
                        <div class="flex items-center gap-2 text-xs">
                            <span class="text-zinc-400">Rating:</span>
                            <select name="rating" class="bg-zinc-900 border border-zinc-700 rounded px-2 py-1 text-amber-400">
                                <option value="5">★★★★★ (5/5)</option>
                                <option value="4">★★★★☆ (4/5)</option>
                                <option value="3">★★★☆☆ (3/5)</option>
                                <option value="2">★★☆☆☆ (2/5)</option>
                                <option value="1">★☆☆☆☆ (1/5)</option>
                            </select>
                        </div>
                        <div class="flex gap-2">
                            <input type="text" name="comment" required placeholder="Share feedback on condition & packaging..." class="flex-1 bg-zinc-950 border border-zinc-800 rounded-lg px-3 py-2 text-xs text-white">
                            <button type="submit" class="bg-orange-500 text-black font-bold px-3 py-2 rounded-lg text-xs">Post</button>
                        </div>
                    </form>
                <?php endif; ?>
                <div class="space-y-3 max-h-60 overflow-y-auto">
                    <?php if (empty($reviews)): ?>
                        <p class="text-xs text-zinc-500">No reviews yet for this SKU.</p>
                    <?php endif; ?>
                    <?php foreach ($reviews as $rev): ?>
                        <div class="bg-black p-3 rounded-xl border border-zinc-800/80 text-xs space-y-1">
                            <div class="flex justify-between">
                                <span class="font-bold text-zinc-200"><?= htmlspecialchars($rev['user_name'] ?? 'Verified Buyer') ?></span>
                                <span class="text-amber-400"><?= str_repeat('★', intval($rev['rating'])) ?></span>
                            </div>
                            <p class="text-zinc-400"><?= htmlspecialchars($rev['comment']) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </main>

    <!-- MAKE AN OFFER MODAL -->
    <div id="offerModal" class="hidden fixed inset-0 z-50 bg-black/80 backdrop-blur-sm items-center justify-center p-4">
        <div class="bg-zinc-950 w-full max-w-md rounded-2xl border border-zinc-800 p-6 space-y-4">
            <div class="flex justify-between items-center border-b border-zinc-800 pb-3">
                <h3 class="font-bold text-white">Make an Offer</h3>
                <button onclick="document.getElementById('offerModal').classList.add('hidden')" class="text-zinc-400 hover:text-white">✕</button>
            </div>
            <p class="text-xs text-zinc-400">Asking Price: <strong class="text-white font-mono">$<?= number_format($display_price, 2) ?></strong></p>
            <form method="POST" action="product.php?id=<?= urlencode($product['id']) ?>" class="space-y-4 text-xs">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="make_offer">
                <div>
                    <label class="text-zinc-400 block mb-1">Your Offer Price ($)</label>
                    <input type="number" step="0.01" name="offer_price" required max="<?= number_format(max(1, $display_price - 0.01), 2, '.', '') ?>" value="<?= number_format($display_price * 0.90, 2, '.', '') ?>" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white font-mono text-base focus:border-orange-500 focus:outline-none">
                </div>
                <button type="submit" class="w-full bg-orange-500 hover:bg-orange-400 text-black font-bold py-2.5 rounded-xl text-sm">Submit Offer</button>
            </form>
        </div>
    </div>
</body>
</html>