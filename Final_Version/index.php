<?php
require __DIR__ . '/db.php';

header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Cache-Control: post-check=0, pre-check=0", false);
header("Pragma: no-cache");

if (!isset($_SESSION['fallback_products'])) {
    $_SESSION['fallback_products'] = [
        [
            'id' => 'PRD-1001', 'sku' => 'MBP16-M1MAX-32-1TB-A', 'title' => 'MacBook Pro 16" (2021) - M1 Max',
            'category' => 'Laptops', 'condition_grade' => 'Grade A', 'price' => 1499.00, 'cogs' => 1050.00,
            'stock' => 4, 'bulk_min_qty' => 2, 'bulk_discount_pct' => 5, 'cpu' => 'Apple M1 Max (10-core)',
            'ram' => '32GB Unified', 'storage' => '1TB NVMe SSD', 'gpu' => '32-Core GPU',
            'os_installed' => 'macOS Sequoia (Clean)', 'accessories_included' => '140W MagSafe 3 Charger',
            'battery_health' => '94%',
            'diagnostics' => 'Passed 42-point hardware scan. New display rubber trim, fresh thermal paste.',
            'featured' => 1, 'views' => 48,
            'image_url' => 'https://images.unsplash.com/photo-1517336714731-489689fd1ca8?auto=format&fit=crop&w=600&q=80',
            'gallery_urls' => json_encode([])
        ],
        [
            'id' => 'PRD-1002', 'sku' => 'DELL-P340-i7-16-512', 'title' => 'Dell ThinkStation P340 Tiny PC',
            'category' => 'Desktops', 'condition_grade' => 'Grade B+', 'price' => 489.00, 'cogs' => 290.00,
            'stock' => 9, 'bulk_min_qty' => 2, 'bulk_discount_pct' => 7, 'cpu' => 'Intel Core i7-10700',
            'ram' => '16GB DDR4', 'storage' => '512GB NVMe SSD', 'gpu' => 'Intel UHD Graphics 630',
            'os_installed' => 'Windows 11 Pro (Activated)', 'accessories_included' => '135W OEM Power Brick + Wi-Fi Antenna',
            'battery_health' => 'N/A (Desktop)',
            'diagnostics' => 'Minor chassis scuffs. Cleaned chassis, fresh thermal paste, BIOS updated.',
            'featured' => 0, 'views' => 31,
            'image_url' => 'https://images.unsplash.com/photo-1587831990711-23ca6441447b?auto=format&fit=crop&w=600&q=80',
            'gallery_urls' => json_encode([])
        ],
        [
            'id' => 'PRD-1003', 'sku' => 'TP-X1C9-i7-16-512-A', 'title' => 'Lenovo ThinkPad X1 Carbon Gen 9',
            'category' => 'Laptops', 'condition_grade' => 'Grade A', 'price' => 829.00, 'cogs' => 540.00,
            'stock' => 6, 'bulk_min_qty' => 2, 'bulk_discount_pct' => 5, 'cpu' => 'Intel Core i7-1185G7',
            'ram' => '16GB LPDDR4X', 'storage' => '512GB PCIe Gen4 SSD', 'gpu' => 'Intel Iris Xe',
            'os_installed' => 'Windows 11 Pro (Activated)', 'accessories_included' => '65W USB-C OEM Charger',
            'battery_health' => '91%',
            'diagnostics' => 'Battery in excellent health. Keyboard replaced with genuine new assembly.',
            'featured' => 1, 'views' => 64,
            'image_url' => 'https://images.unsplash.com/photo-1541807084-5c52b6b3adef?auto=format&fit=crop&w=600&q=80',
            'gallery_urls' => json_encode([])
        ]
    ];
}

$_SESSION['cart'] ??= [];
$user_id = $_SESSION['user']['id'] ?? null;

$products = $db_connected
    ? $pdo->query("SELECT * FROM products ORDER BY created_at DESC")->fetchAll()
    : $_SESSION['fallback_products'];

// ==============================================================================
// POST ACTIONS (CSRF PROTECTED + STOCK CAPPED)
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action  = $_POST['action'] ?? '';
    $prod_id = $_POST['product_id'] ?? '';

    if ($action === 'add_to_cart') {
        $avail_stock = 0;
        foreach ($products as $p) {
            if ((string)$p['id'] === (string)$prod_id) {
                $avail_stock = intval($p['stock']);
                break;
            }
        }
        if ($avail_stock > 0) {
            $current = $_SESSION['cart'][$prod_id] ?? 0;
            $_SESSION['cart'][$prod_id] = min($avail_stock, $current + 1);
        }

        if (!empty($_POST['ajax'])) {
            header('Content-Type: application/json');
            echo json_encode([
                'success'    => true,
                'cart_count' => array_sum($_SESSION['cart'])
            ]);
            exit;
        }

        header("Location: index.php?cart=open");
        exit;
    }

    if ($action === 'remove_from_cart') {
        unset($_SESSION['cart'][$prod_id]);
        header("Location: index.php?cart=open");
        exit;
    }

    if ($action === 'toggle_watch') {
        if (!$user_id) {
            header("Location: login.php?mode=login");
            exit;
        }
        if ($db_connected) {
            $chk = $pdo->prepare("SELECT id FROM watchlist WHERE user_id = ? AND product_id = ?");
            $chk->execute([$user_id, $prod_id]);
            if ($chk->fetch()) {
                $pdo->prepare("DELETE FROM watchlist WHERE user_id = ? AND product_id = ?")->execute([$user_id, $prod_id]);
            } else {
                $pdo->prepare("INSERT INTO watchlist (user_id, product_id, price_dropped) VALUES (?, ?, 0)")->execute([$user_id, $prod_id]);
            }
        } else {
            $key = $user_id . '_' . $prod_id;
            if (isset($_SESSION['fallback_watchlist'][$key])) {
                unset($_SESSION['fallback_watchlist'][$key]);
            } else {
                $_SESSION['fallback_watchlist'][$key] = ['user_id' => $user_id, 'product_id' => $prod_id, 'price_dropped' => 0];
            }
        }
        header("Location: " . ($_SERVER['HTTP_REFERER'] ?? 'index.php'));
        exit;
    }
}

// ==============================================================================
// STORE SETTINGS, ACTIVE EVENTS, WATCHLIST & PERSONALIZED RECOMMENDATIONS
// ==============================================================================
$store_settings       = getStoreSettings($pdo, $db_connected);
$active_events        = getActiveSalesEvents($pdo, $db_connected);
$recommended_products = getRecommendedProducts($pdo, $db_connected, $user_id, 3);
$watched_ids          = [];
$price_drop_alerts    = [];

if ($user_id) {
    if ($db_connected) {
        try {
            $stmt = $pdo->prepare("SELECT w.product_id, w.price_dropped, p.title, p.price FROM watchlist w JOIN products p ON w.product_id = p.id WHERE w.user_id = ?");
            $stmt->execute([$user_id]);
            foreach ($stmt->fetchAll() as $w) {
                $watched_ids[] = $w['product_id'];
                if (!empty($w['price_dropped'])) {
                    $price_drop_alerts[] = $w;
                }
            }
        } catch (Exception $e) {}
    } else {
        foreach ($_SESSION['fallback_watchlist'] as $w) {
            if ($w['user_id'] == $user_id) {
                $watched_ids[] = $w['product_id'];
                if (!empty($w['price_dropped'])) {
                    foreach ($products as $p) {
                        if ((string)$p['id'] === (string)$w['product_id']) {
                            $price_drop_alerts[] = ['product_id' => $p['id'], 'title' => $p['title'], 'price' => $p['price']];
                        }
                    }
                }
            }
        }
    }
}

// ==============================================================================
// FILTERING & SORTING
// ==============================================================================
$cart_open      = isset($_GET['cart']) && $_GET['cart'] === 'open';
$categories     = array_merge(['All'], getCategories($pdo, $db_connected));
$search         = trim($_GET['search'] ?? '');
$cat_filter     = $_GET['category'] ?? 'All';
$grade_filter   = $_GET['grade'] ?? 'All';
$ram_filter     = $_GET['ram'] ?? 'All';
$storage_filter = $_GET['storage'] ?? 'All';
$gpu_filter     = $_GET['gpu'] ?? 'All';
$sort_by        = $_GET['sort'] ?? 'newest';
$max_price      = isset($_GET['max_price']) && $_GET['max_price'] !== '' ? floatval($_GET['max_price']) : 2000;

$filtered_products = array_filter($products, function($p) use ($search, $cat_filter, $grade_filter, $ram_filter, $storage_filter, $gpu_filter, $max_price, $active_events) {
    $ev         = getBestEventForProduct($p, $active_events);
    $disp_price = $ev ? round($p['price'] * (1 - ($ev['discount_pct'] / 100)), 2) : floatval($p['price']);

    $match_search  = empty($search) || stripos($p['title'], $search) !== false || stripos($p['cpu'], $search) !== false || stripos($p['sku'], $search) !== false;
    $match_cat     = ($cat_filter === 'All') || ($p['category'] === $cat_filter);
    $match_grade   = ($grade_filter === 'All') || (stripos($p['condition_grade'], $grade_filter) !== false);
    $match_ram     = ($ram_filter === 'All') || (stripos($p['ram'], $ram_filter) !== false);
    $match_storage = ($storage_filter === 'All') || (stripos($p['storage'], $storage_filter) !== false);
    $match_gpu     = ($gpu_filter === 'All') || ($gpu_filter === 'Dedicated' && !in_array($p['gpu'], ['N/A', 'Intel UHD Graphics 630', 'Intel Iris Xe']));
    $match_price   = $disp_price <= $max_price;
    return $match_search && $match_cat && $match_grade && $match_ram && $match_storage && $match_gpu && $match_price;
});

usort($filtered_products, function($a, $b) use ($sort_by) {
    return match ($sort_by) {
        'price_asc'  => $a['price'] <=> $b['price'],
        'price_desc' => $b['price'] <=> $a['price'],
        'popular'    => ($b['views'] ?? 0) <=> ($a['views'] ?? 0),
        default      => 0,
    };
});

// ==============================================================================
// CART CALCULATIONS
// ==============================================================================
$cart_count          = array_sum($_SESSION['cart']);
$cart_items_detailed = [];
$cart_subtotal       = 0;

foreach ($_SESSION['cart'] as $pid => $qty) {
    foreach ($products as $p) {
        if ((string)$p['id'] === (string)$pid) {
            $safe_qty = min($qty, max(0, intval($p['stock'])));
            if ($safe_qty <= 0) continue;
            $eff_price  = calculateEffectiveUnitPrice($p, $safe_qty, $user_id, $pdo, $db_connected);
            $line_total = $eff_price * $safe_qty;
            $cart_subtotal += $line_total;
            $cart_items_detailed[] = array_merge($p, ['qty' => $safe_qty, 'eff_price' => $eff_price, 'line_total' => $line_total]);
        }
    }
}
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Pyro Electronics NJ • Certified Refurbished Hardware</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex flex-col selection:bg-orange-500 selection:text-black">

    <!-- STORE TIME AWAY BANNER -->
    <?php if (($store_settings['time_away_enabled'] ?? '0') === '1'): ?>
        <div class="bg-amber-500 text-black text-xs font-bold py-2 px-4 text-center">
            ⏸ STORE TIME AWAY NOTICE: <?= htmlspecialchars($store_settings['time_away_message']) ?>
        </div>
    <?php endif; ?>

    <!-- ACTIVE SALES EVENT BANNER -->
    <?php if (!empty($active_events)): $top_ev = $active_events[0]; ?>
        <div class="bg-gradient-to-r from-orange-600 via-amber-500 to-orange-600 text-black text-xs font-extrabold py-2 px-4 text-center tracking-wide">
            ⚡ <?= htmlspecialchars(strtoupper($top_ev['title'])) ?> — SAVE <?= rtrim(rtrim(number_format($top_ev['discount_pct'], 2), '0'), '.') ?>% ON <?= $top_ev['target_category'] === 'All' ? 'ALL HARDWARE' : strtoupper(htmlspecialchars($top_ev['target_category'])) ?> THROUGH <?= htmlspecialchars($top_ev['ends_at']) ?>!
        </div>
    <?php endif; ?>

    <!-- WATCHLIST PRICE DROP ALERT BANNER -->
    <?php if (!empty($price_drop_alerts)): ?>
        <div class="bg-emerald-950/90 border-b border-emerald-700 text-emerald-300 text-xs py-2 px-4 text-center">
            📉 <strong>Watchlist Price Drop Alert:</strong>
            <?php foreach ($price_drop_alerts as $pda): ?>
                <a href="product.php?id=<?= urlencode($pda['product_id']) ?>" class="underline font-bold ml-2">
                    <?= htmlspecialchars($pda['title']) ?> is now $<?= number_format($pda['price'], 2) ?>!
                </a>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <!-- TOP NAVIGATION HEADER -->
    <header class="sticky top-0 z-40 bg-zinc-950/90 backdrop-blur-md border-b border-zinc-800/80">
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

            <div class="flex items-center gap-4">
                <a href="policies.php" class="hidden md:inline text-xs text-zinc-400 hover:text-orange-400 transition">Warranty & Returns</a>
                <?php if (isset($_SESSION['user'])): ?>
                    <?php if ($_SESSION['user']['role'] === 'admin'): ?>
                        <a href="admin.php" class="text-xs font-semibold text-orange-400 hover:underline">Admin Portal</a>
                    <?php endif; ?>
                    <a href="profile.php?tab=watchlist" class="text-xs font-medium text-zinc-300 hover:text-orange-400 transition">
                        Watchlist (<?= count($watched_ids) ?>)
                    </a>
                    <a href="profile.php" class="text-xs font-medium text-zinc-300 hover:text-orange-400 transition">My Profile</a>
                    <a href="logout.php" class="text-xs text-zinc-500 hover:text-rose-400 transition">Sign Out</a>
                <?php else: ?>
                    <a href="login.php" class="text-xs font-medium text-zinc-300 hover:text-orange-400 transition">Sign In / Register</a>
                <?php endif; ?>

                <button id="headerCartBtn" onclick="toggleCart(true)" class="relative flex items-center gap-2 px-3.5 py-2 rounded-lg bg-orange-500/10 hover:bg-orange-500/20 text-orange-500 border border-orange-500/30 transition">
                    <span class="text-sm font-semibold">Cart</span>
                    <?php if ($cart_count > 0): ?>
                        <span id="headerCartBadge" class="bg-orange-500 text-black font-extrabold text-xs rounded-full w-5 h-5 flex items-center justify-center"><?= $cart_count ?></span>
                    <?php endif; ?>
                </button>
            </div>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 flex flex-col gap-6">
        
        <!-- HERO BANNER -->
        <div class="relative overflow-hidden rounded-2xl bg-gradient-to-r from-zinc-950 via-zinc-900 to-orange-950/50 p-6 md:p-8 border border-zinc-800 shadow-2xl">
            <div class="relative z-10 max-w-2xl">
                <span class="px-3 py-1 rounded-full text-xs font-semibold bg-orange-500/10 text-orange-400 border border-orange-500/20 inline-block mb-3">
                    Pyro Electronics NJ • Certified Hardware Diagnostics
                </span>
                <h1 class="text-3xl md:text-4xl font-extrabold tracking-tight text-white mb-2">
                    Certified Refurbished Tech. <br />
                    <span class="text-orange-500">Bench-Tested. Guaranteed.</span>
                </h1>
                <p class="text-zinc-400 text-sm mb-4">
                    Make an Offer on any unit, save automatically on multi-unit orders, and buy with our 1-year hardware warranty.
                </p>
            </div>
        </div>

        <!-- PERSONALIZED CUSTOMER RECOMMENDATIONS SHELF -->
        <?php if ($user_id && !empty($recommended_products)): ?>
        <section class="bg-zinc-950/90 border border-zinc-800 rounded-2xl p-5 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2">
                <div>
                    <span class="text-[11px] font-mono uppercase tracking-wider text-orange-400">Personalized Picks</span>
                    <h2 class="text-base font-bold text-white">Recommended For You, <?= htmlspecialchars($_SESSION['user']['full_name'] ?? 'Customer') ?></h2>
                </div>
                <span class="text-xs text-zinc-500">Based on your orders & watchlist</span>
            </div>

            <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
                <?php foreach ($recommended_products as $rec):
                    $rec_ev    = getBestEventForProduct($rec, $active_events);
                    $rec_price = $rec_ev ? round($rec['price'] * (1 - ($rec_ev['discount_pct'] / 100)), 2) : floatval($rec['price']);
                ?>
                    <div class="bg-black border border-zinc-800 hover:border-orange-500/50 rounded-xl p-3.5 flex items-center gap-3.5 transition">
                        <a href="product.php?id=<?= urlencode($rec['id']) ?>" class="w-20 h-16 rounded-lg overflow-hidden bg-zinc-900 shrink-0">
                            <img src="<?= htmlspecialchars($rec['image_url']) ?>" alt="<?= htmlspecialchars($rec['title']) ?>" class="w-full h-full object-cover">
                        </a>
                        <div class="min-w-0 flex-1">
                            <div class="text-[10px] font-mono text-orange-400"><?= htmlspecialchars($rec['category']) ?> • <?= htmlspecialchars($rec['condition_grade']) ?></div>
                            <a href="product.php?id=<?= urlencode($rec['id']) ?>" class="block text-xs font-bold text-zinc-100 truncate hover:text-orange-400">
                                <?= htmlspecialchars($rec['title']) ?>
                            </a>
                            <div class="mt-1 flex items-center justify-between">
                                <span class="font-mono font-bold text-sm text-white">$<?= number_format($rec_price, 2) ?></span>
                                <a href="product.php?id=<?= urlencode($rec['id']) ?>" class="text-[11px] font-semibold text-orange-400 hover:underline">View →</a>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>
        <?php endif; ?>

        <!-- SEARCH & SORT BAR -->
        <div class="flex flex-col md:flex-row gap-4 items-center justify-between">
            <form method="GET" action="index.php" class="relative w-full md:w-96 flex gap-2">
                <input type="text" name="search" placeholder="Search CPU, RAM, Model, SKU..." value="<?= htmlspecialchars($search) ?>" class="w-full bg-zinc-950 border border-zinc-800 rounded-xl px-4 py-2.5 text-sm text-zinc-100 focus:outline-none focus:border-orange-500">
                <button type="submit" class="bg-orange-500 hover:bg-orange-400 text-black font-bold px-4 py-2 rounded-xl text-xs transition">Search</button>
            </form>

            <div class="flex items-center gap-3">
                <span class="text-xs text-zinc-400"><strong class="text-orange-500"><?= count($filtered_products) ?></strong> units</span>
                <form method="GET" action="index.php">
                    <select name="sort" onchange="this.form.submit()" class="bg-zinc-950 border border-zinc-800 rounded-xl px-3 py-2 text-xs text-zinc-200">
                        <option value="newest" <?= $sort_by === 'newest' ? 'selected' : '' ?>>Sort: Newly Listed</option>
                        <option value="price_asc" <?= $sort_by === 'price_asc' ? 'selected' : '' ?>>Price: Low to High</option>
                        <option value="price_desc" <?= $sort_by === 'price_desc' ? 'selected' : '' ?>>Price: High to Low</option>
                        <option value="popular" <?= $sort_by === 'popular' ? 'selected' : '' ?>>Most Viewed</option>
                    </select>
                </form>
            </div>
        </div>

        <!-- FILTERS & PRODUCT GRID -->
        <div class="grid grid-cols-1 lg:grid-cols-4 gap-8">
            <form method="GET" action="index.php" class="lg:col-span-1 space-y-5 bg-zinc-950/90 p-5 rounded-xl border border-zinc-800/80 h-fit">
                <div class="flex items-center justify-between border-b border-zinc-800 pb-3">
                    <span class="font-semibold text-zinc-200 text-sm">Hardware Filters</span>
                    <a href="index.php" class="text-xs text-orange-500 hover:underline">Reset</a>
                </div>
                <div>
                    <label class="text-xs font-semibold uppercase text-zinc-400 block mb-2">Device Type</label>
                    <?php foreach ($categories as $cat): ?>
                        <label class="flex items-center gap-2 px-3 py-1.5 rounded-lg text-xs cursor-pointer <?= $cat_filter === $cat ? 'bg-orange-500/15 text-orange-400 font-semibold border border-orange-500/40' : 'text-zinc-400 hover:bg-zinc-900' ?>">
                            <input type="radio" name="category" value="<?= htmlspecialchars($cat) ?>" <?= $cat_filter === $cat ? 'checked' : '' ?> onchange="this.form.submit()" class="accent-orange-500">
                            <?= htmlspecialchars($cat) ?>
                        </label>
                    <?php endforeach; ?>
                </div>
                <div>
                    <label class="text-xs font-semibold uppercase text-zinc-400 block mb-1.5">Condition Grade</label>
                    <select name="grade" onchange="this.form.submit()" class="w-full bg-black border border-zinc-800 rounded-lg px-3 py-2 text-xs text-zinc-200">
                        <option value="All" <?= $grade_filter === 'All' ? 'selected' : '' ?>>All Grades</option>
                        <option value="Grade A" <?= $grade_filter === 'Grade A' ? 'selected' : '' ?>>Grade A</option>
                        <option value="Grade B" <?= $grade_filter === 'Grade B' ? 'selected' : '' ?>>Grade B</option>
                    </select>
                </div>
                <div>
                    <label class="text-xs font-semibold uppercase text-zinc-400 block mb-1.5">Memory (RAM)</label>
                    <select name="ram" onchange="this.form.submit()" class="w-full bg-black border border-zinc-800 rounded-lg px-3 py-2 text-xs text-zinc-200">
                        <option value="All" <?= $ram_filter === 'All' ? 'selected' : '' ?>>Any RAM</option>
                        <option value="16GB" <?= $ram_filter === '16GB' ? 'selected' : '' ?>>16GB</option>
                        <option value="32GB" <?= $ram_filter === '32GB' ? 'selected' : '' ?>>32GB</option>
                    </select>
                </div>
                <div>
                    <div class="flex justify-between items-center text-xs font-semibold text-zinc-400 mb-2">
                        <span>MAX PRICE</span>
                        <span id="priceLabel" class="text-orange-500 font-mono">$<?= number_format($max_price, 0) ?></span>
                    </div>
                    <input type="range" name="max_price" min="100" max="2000" step="50" value="<?= $max_price ?>" oninput="document.getElementById('priceLabel').textContent = '$' + this.value" onchange="this.form.submit()" class="w-full accent-orange-500 bg-zinc-800 rounded-lg h-2">
                </div>
            </form>

            <div class="lg:col-span-3 grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 gap-5">
                <?php foreach ($filtered_products as $product):
                    $is_watched  = in_array($product['id'], $watched_ids);
                    $in_cart_qty = $_SESSION['cart'][$product['id']] ?? 0;
                    $can_add     = ($product['stock'] > 0) && ($in_cart_qty < $product['stock']);
                    $ev          = getBestEventForProduct($product, $active_events);
                    $sale_price  = $ev ? round($product['price'] * (1 - ($ev['discount_pct'] / 100)), 2) : floatval($product['price']);
                ?>
                    <div class="group bg-zinc-950 border border-zinc-800/90 hover:border-orange-500/50 rounded-xl overflow-hidden flex flex-col justify-between transition-all">
                        <div>
                            <div class="relative aspect-video bg-black overflow-hidden">
                                <a href="product.php?id=<?= urlencode($product['id']) ?>">
                                    <img src="<?= htmlspecialchars($product['image_url']) ?>" alt="<?= htmlspecialchars($product['title']) ?>" class="w-full h-full object-cover group-hover:scale-105 transition-transform duration-300">
                                </a>
                                <div class="absolute top-2 left-2 flex gap-1.5 flex-wrap">
                                    <span class="bg-black/90 text-orange-400 text-[10px] font-bold px-2 py-0.5 rounded border border-orange-500/40">
                                        <?= htmlspecialchars($product['condition_grade']) ?>
                                    </span>
                                    <?php if ($ev): ?>
                                        <span class="bg-orange-500 text-black text-[10px] font-extrabold px-2 py-0.5 rounded">
                                            -<?= rtrim(rtrim(number_format($ev['discount_pct'], 2), '0'), '.') ?>% SALE
                                        </span>
                                    <?php endif; ?>
                                </div>
                                <form method="POST" action="index.php" class="absolute top-2 right-2">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_watch">
                                    <input type="hidden" name="product_id" value="<?= htmlspecialchars($product['id']) ?>">
                                    <button type="submit" class="w-7 h-7 rounded-full bg-black/80 border border-zinc-700 flex items-center justify-center text-xs <?= $is_watched ? 'text-rose-500' : 'text-zinc-400' ?>">
                                        <?= $is_watched ? '♥' : '♡' ?>
                                    </button>
                                </form>
                            </div>

                            <div class="p-4 space-y-2">
                                <div class="flex items-center justify-between text-xs text-zinc-400">
                                    <span class="text-orange-500 font-medium"><?= htmlspecialchars($product['category']) ?></span>
                                    <span>Stock: <strong class="<?= $product['stock'] > 0 ? 'text-amber-400' : 'text-rose-400' ?>"><?= $product['stock'] ?></strong></span>
                                </div>
                                <a href="product.php?id=<?= urlencode($product['id']) ?>" class="block font-semibold text-zinc-100 line-clamp-1 group-hover:text-orange-400 transition">
                                    <?= htmlspecialchars($product['title']) ?>
                                </a>
                                <div class="flex flex-wrap gap-1.5 text-[11px] text-zinc-300">
                                    <?php if (!empty($product['os_installed']) && $product['os_installed'] !== 'N/A'): ?>
                                        <span class="bg-emerald-950/50 text-emerald-300 px-2 py-0.5 rounded border border-emerald-800/50">💿 <?= htmlspecialchars($product['os_installed']) ?></span>
                                    <?php endif; ?>
                                    <?php if (!empty($product['accessories_included']) && $product['accessories_included'] !== 'N/A'): ?>
                                        <span class="bg-zinc-900 text-zinc-300 px-2 py-0.5 rounded border border-zinc-800">🔌 <?= htmlspecialchars($product['accessories_included']) ?></span>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>

                        <div class="p-4 pt-3 border-t border-zinc-800/80 mt-3 flex items-center justify-between">
                            <div>
                                <?php if ($ev): ?>
                                    <div class="text-[10px] text-zinc-500 line-through font-mono">$<?= number_format($product['price'], 2) ?></div>
                                    <div class="text-lg font-bold text-orange-400 font-mono">$<?= number_format($sale_price, 2) ?></div>
                                <?php else: ?>
                                    <div class="text-[10px] text-zinc-500">Buy It Now / Offer</div>
                                    <div class="text-lg font-bold text-white font-mono">$<?= number_format($product['price'], 2) ?></div>
                                <?php endif; ?>
                            </div>
                            <div class="flex items-center gap-1.5">
                                <a href="product.php?id=<?= urlencode($product['id']) ?>" class="px-2.5 py-2 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-zinc-300 border border-zinc-800 text-xs">Specs</a>
                                <form method="POST" action="index.php">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="add_to_cart">
                                    <input type="hidden" name="product_id" value="<?= htmlspecialchars($product['id']) ?>">
                                    <button type="submit" <?= !$can_add ? 'disabled' : '' ?> class="px-3 py-2 rounded-lg text-xs font-bold <?= $can_add ? 'bg-orange-500 hover:bg-orange-400 text-black' : 'bg-zinc-900 text-zinc-600 cursor-not-allowed' ?>">
                                        <?= $product['stock'] <= 0 ? 'Sold Out' : ($can_add ? '+ Cart' : 'Max in Cart') ?>
                                    </button>
                                </form>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </main>

    <!-- CART DRAWER -->
    <div id="cartDrawer" class="<?= $cart_open ? 'flex' : 'hidden' ?> fixed inset-0 z-50 bg-black/80 backdrop-blur-sm justify-end">
        <div class="bg-zinc-950 w-full max-w-md h-full p-6 flex flex-col justify-between border-l border-zinc-800">
            <div>
                <div class="flex items-center justify-between border-b border-zinc-800 pb-4 mb-4">
                    <h2 class="text-lg font-bold text-white">Shopping Cart</h2>
                    <button onclick="toggleCart(false)" class="text-zinc-400 hover:text-white text-lg">✕</button>
                </div>
                <?php if (empty($cart_items_detailed)): ?>
                    <div class="text-center py-12 text-zinc-500 text-sm">Your cart is empty.</div>
                <?php else: ?>
                    <div class="space-y-3 max-h-[60vh] overflow-y-auto pr-1">
                        <?php foreach ($cart_items_detailed as $citem): ?>
                            <div class="flex items-center justify-between bg-black p-3 rounded-lg border border-zinc-800">
                                <div>
                                    <div class="text-xs font-semibold text-zinc-200"><?= htmlspecialchars($citem['title']) ?></div>
                                    <div class="text-[10px] text-orange-500 font-mono">$<?= number_format($citem['eff_price'], 2) ?> × <?= $citem['qty'] ?></div>
                                </div>
                                <div class="flex items-center gap-3">
                                    <span class="font-mono font-bold text-white text-sm">$<?= number_format($citem['line_total'], 2) ?></span>
                                    <form method="POST" action="index.php">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="remove_from_cart">
                                        <input type="hidden" name="product_id" value="<?= htmlspecialchars($citem['id']) ?>">
                                        <button type="submit" class="text-zinc-500 hover:text-rose-400 text-xs">✕</button>
                                    </form>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
            <?php if (!empty($cart_items_detailed)): ?>
                <div class="border-t border-zinc-800 pt-4 space-y-4">
                    <div class="flex justify-between text-sm">
                        <span class="text-zinc-400">Subtotal</span>
                        <span class="font-mono font-bold text-white text-base">$<?= number_format($cart_subtotal, 2) ?></span>
                    </div>
                    <a href="checkout.php" class="block text-center w-full bg-orange-500 hover:bg-orange-400 text-black font-bold py-3 rounded-xl text-sm">Proceed to Checkout →</a>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <script>
        let cartNeedsRefresh = false;

        function toggleCart(open) {
            if (open && cartNeedsRefresh) {
                window.location.href = 'index.php?cart=open';
                return;
            }
            const drawer = document.getElementById('cartDrawer');
            drawer.classList.toggle('hidden', !open);
            drawer.classList.toggle('flex', open);
        }
    </script>

    <!-- AI SHOPPING AGENT WIDGET -->
    <div id="pyroAiWidget" class="fixed bottom-5 right-5 z-40 flex flex-col items-end">
        <div id="pyroAiWindow" class="hidden w-80 sm:w-96 bg-zinc-950 border border-zinc-800 rounded-2xl shadow-2xl overflow-hidden flex-col mb-3">
            <div class="bg-gradient-to-r from-orange-600 to-amber-500 px-4 py-3 flex items-center justify-between text-black">
                <div class="flex items-center gap-2 font-extrabold text-xs">
                    <span>⚡ PYRO HARDWARE ADVISOR</span>
                </div>
                <button onclick="toggleAiChat()" class="text-black/80 hover:text-black font-bold text-sm">✕</button>
            </div>

            <div id="pyroAiMessages" class="p-4 h-80 overflow-y-auto space-y-3 text-xs">
                <div class="bg-zinc-900 border border-zinc-800 text-zinc-200 p-3 rounded-xl leading-relaxed">
                    Tell me what you'll be using the system for (e.g., <span class="text-orange-400">"video editing"</span>, <span class="text-orange-400">"CS college labs & VMs"</span>, or <span class="text-orange-400">"office workstation under $600"</span>) and I'll pick the best bench-tested unit from our live stock.
                </div>
            </div>

            <form onsubmit="sendAiMessage(event)" class="p-2.5 bg-black border-t border-zinc-800 flex gap-2">
                <input type="text" id="pyroAiInput" placeholder="Describe your use case & budget..." required
                       class="flex-1 bg-zinc-950 border border-zinc-800 rounded-lg px-3 py-2 text-xs text-white focus:border-orange-500 focus:outline-none">
                <button type="submit" id="pyroAiBtn" class="bg-orange-500 hover:bg-orange-400 text-black font-bold px-3 py-2 rounded-lg text-xs">
                    Ask
                </button>
            </form>
        </div>

        <button onclick="toggleAiChat()" class="bg-orange-500 hover:bg-orange-400 text-black font-extrabold px-4 py-3 rounded-full shadow-lg shadow-orange-500/20 text-xs flex items-center gap-2 transition">
            <span>⚡ Find My Best Setup</span>
        </button>
    </div>

    <script>
    const aiHistory = [];
    const csrfToken = <?= json_encode($_SESSION['csrf_token']) ?>;

    function toggleAiChat() {
        const win = document.getElementById('pyroAiWindow');
        win.classList.toggle('hidden');
        win.classList.toggle('flex');
    }

    async function addAdvisorItemToCart(btn, productId) {
        const originalText = btn.textContent.trim();
        btn.disabled = true;
        btn.textContent = 'Adding...';

        try {
            const formData = new URLSearchParams();
            formData.append('csrf_token', csrfToken);
            formData.append('action', 'add_to_cart');
            formData.append('product_id', productId);
            formData.append('ajax', '1');

            const res  = await fetch('index.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
                body: formData.toString()
            });
            const data = await res.json();

            if (data.success) {
                cartNeedsRefresh = true;

                const cartBtn = document.getElementById('headerCartBtn');
                if (cartBtn) {
                    let badge = document.getElementById('headerCartBadge');
                    if (!badge) {
                        badge = document.createElement('span');
                        badge.id = 'headerCartBadge';
                        badge.className = 'bg-orange-500 text-black font-extrabold text-xs rounded-full w-5 h-5 flex items-center justify-center';
                        cartBtn.appendChild(badge);
                    }
                    badge.textContent = data.cart_count;
                }

                btn.textContent = '✓ Added';
                btn.classList.remove('bg-orange-500', 'hover:bg-orange-400', 'text-black');
                btn.classList.add('bg-emerald-600', 'text-white');

                setTimeout(() => {
                    btn.textContent = originalText;
                    btn.classList.remove('bg-emerald-600', 'text-white');
                    btn.classList.add('bg-orange-500', 'hover:bg-orange-400', 'text-black');
                    btn.disabled = false;
                }, 1500);
            }
        } catch (err) {
            btn.textContent = 'Error';
            setTimeout(() => {
                btn.textContent = originalText;
                btn.disabled = false;
            }, 1500);
        }
    }

    async function sendAiMessage(e) {
        e.preventDefault();
        const input = document.getElementById('pyroAiInput');
        const box   = document.getElementById('pyroAiMessages');
        const btn   = document.getElementById('pyroAiBtn');
        const msg   = input.value.trim();
        if (!msg) return;

        box.innerHTML += `<div class="bg-orange-500/15 border border-orange-500/30 text-orange-200 p-2.5 rounded-xl ml-8">${msg.replace(/</g, '&lt;')}</div>`;
        input.value = '';
        btn.disabled = true;

        const typingId = 'typing-' + Date.now();
        box.innerHTML += `<div id="${typingId}" class="text-zinc-500 italic text-[11px] px-2">Checking live inventory & specs...</div>`;
        box.scrollTop = box.scrollHeight;

        try {
            const res  = await fetch('ai_agent.php', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({ message: msg, history: aiHistory })
            });
            const data = await res.json();
            document.getElementById(typingId)?.remove();

            aiHistory.push({ role: 'user', text: msg }, { role: 'model', text: data.reply });

            let cardsHtml = '';
            if (Array.isArray(data.products) && data.products.length > 0) {
                cardsHtml = data.products.map(p => `
                    <div class="mt-2 bg-black border border-zinc-800 rounded-xl p-2.5 flex items-center justify-between gap-2">
                        <div class="min-w-0">
                            <div class="text-[10px] font-mono text-orange-400">${p.condition_grade} • ${p.stock} in stock</div>
                            <a href="${p.product_url}" class="font-bold text-white hover:text-orange-400 block truncate">${p.title}</a>
                            <div class="font-mono text-emerald-400 font-bold">$${Number(p.current_price).toFixed(2)}</div>
                        </div>
                        <button type="button" onclick="addAdvisorItemToCart(this, '${p.id}')" class="shrink-0 bg-orange-500 hover:bg-orange-400 text-black font-bold px-2.5 py-1.5 rounded-lg text-[11px] transition">
                            + Cart
                        </button>
                    </div>
                `).join('');
            }

            box.innerHTML += `
                <div class="bg-zinc-900 border border-zinc-800 text-zinc-200 p-3 rounded-xl mr-4 leading-relaxed">
                    <div>${data.reply}</div>
                    ${cardsHtml}
                </div>`;
        } catch (err) {
            document.getElementById(typingId)?.remove();
            box.innerHTML += `<div class="bg-rose-950/50 border border-rose-800 text-rose-300 p-2.5 rounded-xl">Connection error. Please try again.</div>`;
        } finally {
            btn.disabled = false;
            box.scrollTop = box.scrollHeight;
        }
    }
    </script>
</body>
</html>
