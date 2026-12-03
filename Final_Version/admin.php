<?php
require __DIR__ . '/db.php';

if (!isset($_SESSION['user']) || $_SESSION['user']['role'] !== 'admin') {
    header('Location: login.php?mode=login');
    exit;
}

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
        ]
    ];
}

if (!isset($_SESSION['sales_history'])) {
    $_SESSION['sales_history'] = [
        ['id' => 'ORD-901', 'date' => '2026-11-08', 'product' => 'MacBook Pro 14" M1 Pro', 'price' => 1250, 'cogs' => 880, 'category' => 'Laptops', 'status' => 'Shipped', 'carrier' => 'UPS', 'tracking_number' => '1Z999AA10123456784', 'serial_number' => 'C02G8192MD6R'],
        ['id' => 'ORD-902', 'date' => '2026-11-09', 'product' => 'RTX 3070 Ti Founders Edition', 'price' => 380, 'cogs' => 240, 'category' => 'Components', 'status' => 'Packed', 'carrier' => '', 'tracking_number' => '', 'serial_number' => ''],
        ['id' => 'ORD-903', 'date' => '2026-11-10', 'product' => 'HP EliteDesk 800 G5 Mini', 'price' => 290, 'cogs' => 150, 'category' => 'Desktops', 'status' => 'Pending', 'carrier' => '', 'tracking_number' => '', 'serial_number' => '']
    ];
}

// CSV Export
if (isset($_GET['export_csv'])) {
    $rows = $db_connected ? $pdo->query("SELECT * FROM products")->fetchAll() : ($_SESSION['fallback_products'] ?? []);
    header('Content-Type: text/csv');
    header('Content-Disposition: attachment; filename="pyro_inventory_' . date('Y-m-d') . '.csv"');
    $out = fopen('php://output', 'w');
    fputcsv($out, ['ID', 'SKU', 'Title', 'Category', 'Grade', 'Price', 'COGS', 'Stock', 'OS', 'Accessories', 'Views', 'CPU', 'RAM', 'Storage', 'GPU']);
    foreach ($rows as $r) {
        fputcsv($out, [
            $r['id'], $r['sku'], $r['title'], $r['category'], $r['condition_grade'],
            $r['price'], $r['cogs'], $r['stock'], $r['os_installed'] ?? '', $r['accessories_included'] ?? '',
            $r['views'] ?? 0, $r['cpu'], $r['ram'], $r['storage'], $r['gpu']
        ]);
    }
    fclose($out);
    exit;
}

// ==============================================================================
// CSRF-PROTECTED POST ACTIONS
// ==============================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $action = $_POST['action'] ?? '';

    if ($action === 'add_category') {
        $cat_name = trim($_POST['category_name'] ?? '');
        if (!empty($cat_name)) {
            if ($db_connected) {
                $pdo->prepare("INSERT IGNORE INTO categories (name) VALUES (?)")->execute([$cat_name]);
            } elseif (!in_array($cat_name, $_SESSION['fallback_categories'])) {
                $_SESSION['fallback_categories'][] = $cat_name;
            }
        }
        header("Location: admin.php?sub=inventory&msg=cat_saved");
        exit;
    }

    if ($action === 'delete_category') {
        $cat_name = trim($_POST['category_name'] ?? '');
        if (!empty($cat_name)) {
            if ($db_connected) {
                $pdo->prepare("DELETE FROM categories WHERE name = ?")->execute([$cat_name]);
            } else {
                $_SESSION['fallback_categories'] = array_values(array_filter($_SESSION['fallback_categories'], fn($c) => $c !== $cat_name));
            }
        }
        header("Location: admin.php?sub=inventory&msg=cat_deleted");
        exit;
    }

    if ($action === 'save_product') {
        $id          = $_POST['product_id'] ?: 'PRD-' . rand(1000, 9999);
        $sku         = trim($_POST['sku']);
        $title       = trim($_POST['title']);
        $category    = $_POST['category'];
        $grade       = $_POST['condition_grade'];
        $price       = floatval($_POST['price']);
        $cogs        = floatval($_POST['cogs']);
        $stock       = intval($_POST['stock']);
        $bulk_qty    = max(2, intval($_POST['bulk_min_qty'] ?? 2));
        $bulk_pct    = floatval($_POST['bulk_discount_pct'] ?? 5);
        $cpu         = trim($_POST['cpu']) ?: 'N/A';
        $ram         = trim($_POST['ram']) ?: 'N/A';
        $storage     = trim($_POST['storage']) ?: 'N/A';
        $gpu         = trim($_POST['gpu']) ?: 'N/A';
        $os_inst     = trim($_POST['os_installed']) ?: 'N/A';
        $accessories = trim($_POST['accessories_included']) ?: 'N/A';
        $battery     = trim($_POST['battery_health']) ?: 'N/A';
        $diagnostics = trim($_POST['diagnostics']);

        $old_price = null;
        if (!empty($_POST['product_id'])) {
            if ($db_connected) {
                $st = $pdo->prepare("SELECT price FROM products WHERE id = ?");
                $st->execute([$id]);
                if ($prev = $st->fetch()) $old_price = floatval($prev['price']);
            } else {
                foreach ($_SESSION['fallback_products'] as $fp) {
                    if ($fp['id'] === $id) $old_price = floatval($fp['price']);
                }
            }
        }

        $uploaded_urls = [];
        if (!empty($_FILES['photos']['name'][0])) {
            $upload_dir = __DIR__ . '/uploads/';
            if (!is_dir($upload_dir)) mkdir($upload_dir, 0755, true);
            foreach ($_FILES['photos']['tmp_name'] as $i => $tmp) {
                if (is_uploaded_file($tmp)) {
                    $ext  = pathinfo($_FILES['photos']['name'][$i], PATHINFO_EXTENSION) ?: 'jpg';
                    $dest = 'uploads/' . uniqid('hw_') . '.' . $ext;
                    if (move_uploaded_file($tmp, __DIR__ . '/' . $dest)) $uploaded_urls[] = $dest;
                }
            }
        }

        $existing_gallery = !empty($_POST['existing_gallery']) ? (json_decode($_POST['existing_gallery'], true) ?: []) : [];
        $final_gallery    = !empty($uploaded_urls) ? $uploaded_urls : $existing_gallery;
        $main_img         = $uploaded_urls[0] ?? ($_POST['existing_image'] ?: 'https://images.unsplash.com/photo-1526738549149-8e07eca6c147?auto=format&fit=crop&w=600&q=80');
        $gallery_json     = json_encode($final_gallery);

        if ($db_connected) {
            if (!empty($_POST['product_id'])) {
                $stmt = $pdo->prepare("UPDATE products SET sku=?, title=?, category=?, condition_grade=?, price=?, cogs=?, stock=?, bulk_min_qty=?, bulk_discount_pct=?, cpu=?, ram=?, storage=?, gpu=?, os_installed=?, accessories_included=?, battery_health=?, diagnostics=?, image_url=?, gallery_urls=? WHERE id=?");
                $stmt->execute([$sku, $title, $category, $grade, $price, $cogs, $stock, $bulk_qty, $bulk_pct, $cpu, $ram, $storage, $gpu, $os_inst, $accessories, $battery, $diagnostics, $main_img, $gallery_json, $id]);
            } else {
                $stmt = $pdo->prepare("INSERT INTO products (id, sku, title, category, condition_grade, price, cogs, stock, bulk_min_qty, bulk_discount_pct, cpu, ram, storage, gpu, os_installed, accessories_included, battery_health, diagnostics, image_url, gallery_urls) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
                $stmt->execute([$id, $sku, $title, $category, $grade, $price, $cogs, $stock, $bulk_qty, $bulk_pct, $cpu, $ram, $storage, $gpu, $os_inst, $accessories, $battery, $diagnostics, $main_img, $gallery_json]);
            }
        } else {
            $updated = false;
            foreach ($_SESSION['fallback_products'] as &$p) {
                if ($p['id'] === $id) {
                    $p = array_merge($p, [
                        'sku' => $sku, 'title' => $title, 'category' => $category, 'condition_grade' => $grade,
                        'price' => $price, 'cogs' => $cogs, 'stock' => $stock, 'bulk_min_qty' => $bulk_qty,
                        'bulk_discount_pct' => $bulk_pct, 'cpu' => $cpu, 'ram' => $ram, 'storage' => $storage,
                        'gpu' => $gpu, 'os_installed' => $os_inst, 'accessories_included' => $accessories,
                        'battery_health' => $battery, 'diagnostics' => $diagnostics, 'image_url' => $main_img, 'gallery_urls' => $gallery_json
                    ]);
                    $updated = true;
                }
            }
            unset($p);
            if (!$updated) {
                array_unshift($_SESSION['fallback_products'], [
                    'id' => $id, 'sku' => $sku, 'title' => $title, 'category' => $category,
                    'condition_grade' => $grade, 'price' => $price, 'cogs' => $cogs, 'stock' => $stock,
                    'bulk_min_qty' => $bulk_qty, 'bulk_discount_pct' => $bulk_pct, 'cpu' => $cpu,
                    'ram' => $ram, 'storage' => $storage, 'gpu' => $gpu, 'os_installed' => $os_inst,
                    'accessories_included' => $accessories, 'battery_health' => $battery, 'diagnostics' => $diagnostics,
                    'featured' => 0, 'views' => 0, 'image_url' => $main_img, 'gallery_urls' => $gallery_json
                ]);
            }
        }

        if ($old_price !== null && $price < $old_price) {
            if ($db_connected) {
                try {
                    $pdo->prepare("UPDATE watchlist SET price_dropped = 1 WHERE product_id = ?")->execute([$id]);
                    $watchers = $pdo->prepare("SELECT u.email, u.full_name FROM watchlist w JOIN users u ON w.user_id = u.id WHERE w.product_id = ?");
                    $watchers->execute([$id]);
                    foreach ($watchers->fetchAll() as $w) {
                        sendTransactionalEmail($w['email'], "Price Drop Alert: $title • Pyro Electronics NJ", "Hi {$w['full_name']},\n\nAn item on your watchlist ($title) just dropped from $" . number_format($old_price, 2) . " to $" . number_format($price, 2) . "!", $pdo, $db_connected);
                    }
                } catch (Exception $e) {}
            } else {
                foreach ($_SESSION['fallback_watchlist'] as &$fw) {
                    if ($fw['product_id'] === $id) $fw['price_dropped'] = 1;
                }
                unset($fw);
            }
        }

        header("Location: admin.php?sub=inventory&msg=saved");
        exit;
    }

    if ($action === 'delete_product') {
        $del_id = $_POST['product_id'] ?? '';
        if ($db_connected) {
            $pdo->prepare("DELETE FROM products WHERE id = ?")->execute([$del_id]);
        } else {
            $_SESSION['fallback_products'] = array_values(array_filter($_SESSION['fallback_products'], fn($p) => $p['id'] !== $del_id));
        }
        header("Location: admin.php?sub=inventory&msg=deleted");
        exit;
    }

    // ==========================================================================
    // SALES EVENTS ACTIONS (CREATE, TOGGLE, DELETE)
    // ==========================================================================
    if ($action === 'save_sales_event') {
        $title      = trim($_POST['title'] ?? '');
        $disc_pct   = max(1, min(90, floatval($_POST['discount_pct'] ?? 10)));
        $target_cat = $_POST['target_category'] ?? 'All';
        $starts_at  = $_POST['starts_at'] ?: date('Y-m-d');
        $ends_at    = $_POST['ends_at'] ?: date('Y-m-d', strtotime('+7 days'));
        $active     = isset($_POST['active']) ? 1 : 0;

        if (!empty($title)) {
            if ($db_connected) {
                $pdo->prepare("INSERT INTO sales_events (title, discount_pct, target_category, starts_at, ends_at, active) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$title, $disc_pct, $target_cat, $starts_at, $ends_at, $active]);
            } else {
                array_unshift($_SESSION['fallback_events'], [
                    'id'              => rand(100, 999),
                    'title'           => $title,
                    'discount_pct'    => $disc_pct,
                    'target_category' => $target_cat,
                    'starts_at'       => $starts_at,
                    'ends_at'         => $ends_at,
                    'active'          => $active,
                ]);
            }
        }
        header("Location: admin.php?sub=events&msg=event_saved");
        exit;
    }

    if ($action === 'toggle_sales_event') {
        $ev_id = intval($_POST['event_id'] ?? 0);
        if ($db_connected) {
            $pdo->prepare("UPDATE sales_events SET active = 1 - active WHERE id = ?")->execute([$ev_id]);
        } else {
            foreach ($_SESSION['fallback_events'] as &$ev) {
                if ($ev['id'] == $ev_id) $ev['active'] = empty($ev['active']) ? 1 : 0;
            }
            unset($ev);
        }
        header("Location: admin.php?sub=events&msg=event_updated");
        exit;
    }

    if ($action === 'delete_sales_event') {
        $ev_id = intval($_POST['event_id'] ?? 0);
        if ($db_connected) {
            $pdo->prepare("DELETE FROM sales_events WHERE id = ?")->execute([$ev_id]);
        } else {
            $_SESSION['fallback_events'] = array_values(array_filter($_SESSION['fallback_events'], fn($ev) => $ev['id'] != $ev_id));
        }
        header("Location: admin.php?sub=events&msg=event_deleted");
        exit;
    }

    if ($action === 'update_fulfillment') {
        $oid      = $_POST['order_id'];
        $status   = $_POST['status'];
        $carrier  = trim($_POST['carrier']);
        $tracking = trim($_POST['tracking_number']);
        $serial   = trim($_POST['serial_number'] ?? '');

        if ($db_connected) {
            $pdo->prepare("UPDATE sales SET status = ?, carrier = ?, tracking_number = ?, serial_number = ? WHERE id = ?")
                ->execute([$status, $carrier, $tracking, $serial, $oid]);

            if ($status === 'Shipped') {
                $st = $pdo->prepare("SELECT s.product_title, u.email, u.full_name FROM sales s JOIN users u ON s.user_id = u.id WHERE s.id = ?");
                $st->execute([$oid]);
                if ($buyer = $st->fetch()) {
                    sendTransactionalEmail($buyer['email'], "Your Order $oid Has Shipped! • Pyro Electronics NJ", "Hi {$buyer['full_name']},\n\nYour hardware ({$buyer['product_title']}) has shipped via $carrier.\nTracking Number: $tracking\nRegistered Serial #: $serial\n\nThank you for shopping with Pyro Electronics NJ!", $pdo, $db_connected);
                }
            }
        } else {
            foreach ($_SESSION['sales_history'] as &$s) {
                if ($s['id'] === $oid) {
                    $s['status']          = $status;
                    $s['carrier']         = $carrier;
                    $s['tracking_number'] = $tracking;
                    $s['serial_number']   = $serial;
                }
            }
            unset($s);
        }
        header("Location: admin.php?sub=orders&msg=fulfilled");
        exit;
    }

    if ($action === 'respond_offer') {
        $offer_id = $_POST['offer_id'];
        $decision = $_POST['decision'];
        $counter  = floatval($_POST['counter_price'] ?? 0) ?: null;
        if ($db_connected) {
            $pdo->prepare("UPDATE offers SET status = ?, counter_price = ? WHERE id = ?")->execute([$decision, $counter, $offer_id]);
            $st = $pdo->prepare("SELECT o.offer_price, p.title, u.email, u.full_name FROM offers o JOIN products p ON o.product_id = p.id JOIN users u ON o.user_id = u.id WHERE o.id = ?");
            $st->execute([$offer_id]);
            if ($row = $st->fetch()) {
                sendTransactionalEmail($row['email'], "Offer Update ($decision): {$row['title']}", "Hi {$row['full_name']},\n\nYour offer of $" . number_format($row['offer_price'], 2) . " on {$row['title']} has been marked: $decision" . ($counter ? " (Counteroffer: $" . number_format($counter, 2) . ")" : "") . ".", $pdo, $db_connected);
            }
        } else {
            foreach ($_SESSION['fallback_offers'] as &$o) {
                if ($o['id'] == $offer_id) {
                    $o['status']        = $decision;
                    $o['counter_price'] = $counter;
                }
            }
            unset($o);
        }
        header("Location: admin.php?sub=offers&msg=offer_updated");
        exit;
    }

    if ($action === 'save_promo') {
        $code   = strtoupper(trim($_POST['code'] ?? ''));
        $type   = $_POST['discount_type'] === 'fixed' ? 'fixed' : 'percent';
        $val    = floatval($_POST['discount_value'] ?? 0);
        $min    = floatval($_POST['min_spend'] ?? 0);
        $exp    = !empty($_POST['expires_at']) ? $_POST['expires_at'] : null;
        $active = isset($_POST['active']) ? 1 : 0;

        if (!empty($code) && $val > 0) {
            if ($db_connected) {
                $pdo->prepare("REPLACE INTO promo_codes (code, discount_type, discount_value, min_spend, expires_at, active) VALUES (?, ?, ?, ?, ?, ?)")
                    ->execute([$code, $type, $val, $min, $exp, $active]);
            } else {
                $_SESSION['fallback_promos'][$code] = [
                    'code' => $code, 'discount_type' => $type, 'discount_value' => $val,
                    'min_spend' => $min, 'expires_at' => $exp, 'active' => $active
                ];
            }
        }
        header("Location: admin.php?sub=promos&msg=promo_saved");
        exit;
    }

    if ($action === 'answer_question') {
        $qid = $_POST['question_id'];
        $ans = trim($_POST['answer']);
        if ($db_connected) {
            $pdo->prepare("UPDATE product_questions SET answer = ? WHERE id = ?")->execute([$ans, $qid]);
        } else {
            foreach ($_SESSION['fallback_questions'] as &$q) {
                if ($q['id'] == $qid) $q['answer'] = $ans;
            }
            unset($q);
        }
        header("Location: admin.php?sub=support&msg=answered");
        exit;
    }

    if ($action === 'update_rma') {
        $rid = $_POST['rma_id'];
        $st  = $_POST['status'];
        if ($db_connected) {
            $pdo->prepare("UPDATE rma_requests SET status = ? WHERE id = ?")->execute([$st, $rid]);
        } else {
            foreach ($_SESSION['fallback_rmas'] as &$r) {
                if ($r['id'] == $rid) $r['status'] = $st;
            }
            unset($r);
        }
        header("Location: admin.php?sub=support&msg=rma_updated");
        exit;
    }

    if ($action === 'save_store_settings') {
        $enabled = isset($_POST['time_away_enabled']) ? '1' : '0';
        $message = trim($_POST['time_away_message']);
        if ($db_connected) {
            $pdo->prepare("REPLACE INTO store_settings (setting_key, setting_value) VALUES ('time_away_enabled', ?), ('time_away_message', ?)")->execute([$enabled, $message]);
        } else {
            $_SESSION['store_settings'] = ['time_away_enabled' => $enabled, 'time_away_message' => $message];
        }
        header("Location: admin.php?sub=settings&msg=settings_saved");
        exit;
    }
}

// ==============================================================================
// FETCH DATA & PRESERVED KPI METRICS
// ==============================================================================
$store_settings = getStoreSettings($pdo, $db_connected);
$products       = $db_connected ? $pdo->query("SELECT * FROM products ORDER BY created_at DESC")->fetchAll() : ($_SESSION['fallback_products'] ?? []);
$all_orders     = $db_connected ? $pdo->query("SELECT * FROM sales ORDER BY sale_date DESC")->fetchAll() : ($_SESSION['sales_history'] ?? []);
$sales_history  = array_map(fn($s) => [
    'id' => $s['id'], 'date' => $s['sale_date'] ?? $s['date'], 'product' => $s['product_title'] ?? $s['product'],
    'price' => $s['sale_price'] ?? $s['price'], 'cogs' => $s['cogs'], 'category' => $s['category']
], $all_orders);

$offers       = $db_connected ? $pdo->query("SELECT o.*, p.title as product_title, u.full_name as user_name FROM offers o JOIN products p ON o.product_id = p.id JOIN users u ON o.user_id = u.id ORDER BY o.id DESC")->fetchAll() : ($_SESSION['fallback_offers'] ?? []);
$rmas         = $db_connected ? $pdo->query("SELECT * FROM rma_requests ORDER BY id DESC")->fetchAll() : ($_SESSION['fallback_rmas'] ?? []);
$qas          = $db_connected ? $pdo->query("SELECT q.*, p.title as product_title FROM product_questions q JOIN products p ON q.product_id = p.id ORDER BY q.id DESC")->fetchAll() : ($_SESSION['fallback_questions'] ?? []);
$promos       = $db_connected ? $pdo->query("SELECT * FROM promo_codes ORDER BY code ASC")->fetchAll() : array_values($_SESSION['fallback_promos'] ?? []);
$email_logs   = $db_connected ? $pdo->query("SELECT * FROM notification_logs ORDER BY id DESC LIMIT 20")->fetchAll() : ($_SESSION['fallback_emails'] ?? []);
$sales_events = $db_connected ? $pdo->query("SELECT * FROM sales_events ORDER BY starts_at DESC, id DESC")->fetchAll() : ($_SESSION['fallback_events'] ?? []);
$live_events  = getActiveSalesEvents($pdo, $db_connected);

$admin_sub  = $_GET['sub'] ?? 'inventory';
$categories = getCategories($pdo, $db_connected);

$toast_map = [
    'saved'          => 'Inventory record saved successfully.',
    'deleted'        => 'Inventory item removed.',
    'cat_saved'      => 'New category created.',
    'cat_deleted'    => 'Category removed.',
    'event_saved'    => 'Sales event created and published.',
    'event_updated'  => 'Sales event status toggled.',
    'event_deleted'  => 'Sales event removed.',
    'fulfilled'      => 'Order status, serial #, and tracking updated.',
    'offer_updated'  => 'Buyer offer response saved & emailed.',
    'promo_saved'    => 'Promo code saved.',
    'answered'       => 'Public Q&A answer posted.',
    'rma_updated'    => 'RMA warranty ticket status updated.',
    'settings_saved' => 'Store settings saved.',
];
$toast_msg = isset($_GET['msg']) ? ($toast_map[$_GET['msg']] ?? null) : null;

// Preserved Executive KPI Summary Calculations
$total_valuation   = array_reduce($products, fn($acc, $i) => $acc + ($i['price'] * $i['stock']), 0);
$total_cogs        = array_reduce($products, fn($acc, $i) => $acc + ($i['cogs'] * $i['stock']), 0);
$projected_profit  = $total_valuation - $total_cogs;
$avg_margin        = $total_valuation > 0 ? number_format(($projected_profit / $total_valuation) * 100, 1) : '0.0';
$historical_rev    = array_reduce($sales_history, fn($acc, $s) => $acc + $s['price'], 0);
$historical_profit = array_reduce($sales_history, fn($acc, $s) => $acc + ($s['price'] - $s['cogs']), 0);
$active_units      = array_reduce($products, fn($a, $b) => $a + $b['stock'], 0);
$total_views       = array_reduce($products, fn($a, $b) => $a + intval($b['views'] ?? 0), 0);

$inventory_rows = array_map(function($item) {
    $profit = $item['price'] - $item['cogs'];
    $margin = $item['price'] > 0 ? number_format(($profit / $item['price']) * 100, 1) : '0.0';
    return array_merge($item, ['profit' => $profit, 'margin' => $margin]);
}, $products);

$category_metrics = [];
foreach ($categories as $cat) {
    $cat_items  = array_filter($products, fn($p) => $p['category'] === $cat);
    $cat_rev    = array_reduce($cat_items, fn($a, $b) => $a + ($b['price'] * $b['stock']), 0);
    $cat_cogs   = array_reduce($cat_items, fn($a, $b) => $a + ($b['cogs'] * $b['stock']), 0);
    $cat_profit = $cat_rev - $cat_cogs;
    $cat_margin = $cat_rev > 0 ? ($cat_profit / $cat_rev) * 100 : 0;

    $category_metrics[] = [
        'name'       => $cat,
        'item_count' => count($cat_items),
        'profit'     => $cat_profit,
        'margin'     => $cat_margin,
        'bar_width'  => min(100, $cat_margin),
    ];
}

$pending_orders_count = count(array_filter($all_orders, fn($o) => ($o['status'] ?? 'Pending') === 'Pending'));
$pending_offers_count = count(array_filter($offers, fn($o) => ($o['status'] ?? '') === 'Pending'));
$open_support_count   = count(array_filter($rmas, fn($r) => ($r['status'] ?? '') === 'Open')) + count(array_filter($qas, fn($q) => empty($q['answer'])));
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Admin Portal • Pyro Electronics NJ</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex flex-col selection:bg-orange-500 selection:text-black">

    <?php if ($toast_msg): ?>
        <div id="toast" class="fixed bottom-5 right-5 z-50 bg-zinc-900 border border-orange-500 text-orange-400 px-4 py-3 rounded-xl shadow-2xl text-xs font-bold flex items-center gap-3">
            <span><?= htmlspecialchars($toast_msg) ?></span>
            <button onclick="document.getElementById('toast').remove()" class="text-zinc-400 hover:text-white">✕</button>
        </div>
    <?php endif; ?>

    <header class="sticky top-0 z-40 bg-zinc-950/90 backdrop-blur-md border-b border-zinc-800/80">
        <div class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8 h-16 flex items-center justify-between">
            <a href="admin.php" class="flex items-center gap-3">
                <div class="bg-gradient-to-tr from-orange-600 to-amber-500 p-2 rounded-xl text-black shadow-lg shadow-orange-500/20">
                    <svg class="w-6 h-6" fill="none" stroke="currentColor" stroke-width="2.5" viewBox="0 0 24 24">
                        <path stroke-linecap="round" stroke-linejoin="round" d="M13 10V3L4 14h7v7l9-11h-7z"/>
                    </svg>
                </div>
                <span class="font-extrabold text-xl tracking-tight bg-gradient-to-r from-white via-zinc-200 to-zinc-400 bg-clip-text text-transparent">
                    PYRO ELECTRONICS <span class="text-orange-500 font-light">ADMIN</span>
                </span>
            </a>

            <div class="flex items-center gap-2.5">
                <span class="hidden md:inline-flex items-center gap-1.5 text-xs px-2.5 py-1 rounded-full border <?= $db_connected ? 'bg-emerald-950/40 text-emerald-400 border-emerald-800/60' : 'bg-amber-950/40 text-amber-400 border-amber-800/60' ?>">
                    <span class="w-1.5 h-1.5 rounded-full <?= $db_connected ? 'bg-emerald-400' : 'bg-amber-400' ?>"></span>
                    <?= $db_connected ? 'DB Connected' : 'Session Mode' ?>
                </span>
                <a href="admin.php?export_csv=1" class="px-3 py-1.5 rounded-lg text-xs font-semibold bg-zinc-900 hover:bg-zinc-800 text-emerald-400 border border-emerald-800/60 transition">⬇ Export CSV</a>
                <a href="index.php" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-800 transition">← Storefront</a>
                <a href="logout.php" class="px-3.5 py-1.5 rounded-lg text-xs font-semibold bg-rose-950/50 hover:bg-rose-900/60 text-rose-300 border border-rose-800/60 transition">Sign Out</a>
            </div>
        </div>
    </header>

    <main class="flex-1 max-w-7xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-8 flex flex-col gap-6">
        
        <div class="flex flex-col lg:flex-row items-start lg:items-center justify-between gap-4 pb-4 border-b border-zinc-800">
            <div>
                <h1 class="text-2xl font-bold text-white">Pyro Electronics NJ • Internal Operations</h1>
                <p class="text-zinc-400 text-xs sm:text-sm">Manage stock levels, serial numbers, sales events, margins, fulfillment, and analytics.</p>
            </div>

            <div class="flex flex-wrap items-center gap-1.5 bg-zinc-950 p-1 rounded-xl border border-zinc-800 text-xs">
                <a href="admin.php?sub=inventory" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'inventory' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">Inventory (<?= count($products) ?>)</a>
                <a href="admin.php?sub=analytics" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'analytics' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">Financial Analytics</a>
                <a href="admin.php?sub=events" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'events' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">Sales Events <?= count($live_events) > 0 ? '(' . count($live_events) . ' Live)' : '' ?></a>
                <a href="admin.php?sub=orders" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'orders' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">Fulfillment <?= $pending_orders_count > 0 ? "($pending_orders_count)" : '' ?></a>
                <a href="admin.php?sub=offers" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'offers' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">Offers <?= $pending_offers_count > 0 ? "($pending_offers_count)" : '' ?></a>
                <a href="admin.php?sub=promos" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'promos' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">Promos & Emails</a>
                <a href="admin.php?sub=support" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'support' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">RMAs & Q&A <?= $open_support_count > 0 ? "($open_support_count)" : '' ?></a>
                <a href="admin.php?sub=settings" class="px-3 py-1.5 rounded-lg font-medium transition <?= $admin_sub === 'settings' ? 'bg-zinc-900 text-orange-500 border border-orange-500/30' : 'text-zinc-400 hover:text-zinc-200' ?>">Time Away</a>
            </div>
        </div>

        <!-- PRESERVED EXECUTIVE KPI SUMMARY CARDS -->
        <div class="grid grid-cols-2 lg:grid-cols-4 gap-4">
            <div class="bg-zinc-950 border border-zinc-800 p-4 rounded-xl">
                <div class="text-xs text-zinc-400">TOTAL REVENUE (SALES)</div>
                <div class="text-2xl font-bold text-white font-mono mt-1">$<?= number_format($historical_rev, 2) ?></div>
                <div class="text-[11px] text-amber-400 mt-1">Profit Realized: $<?= number_format($historical_profit, 2) ?></div>
            </div>

            <div class="bg-zinc-950 border border-zinc-800 p-4 rounded-xl">
                <div class="text-xs text-zinc-400">INVENTORY VALUATION</div>
                <div class="text-2xl font-bold text-white font-mono mt-1">$<?= number_format($total_valuation, 2) ?></div>
                <div class="text-[11px] text-zinc-400 mt-1">Total Cost (COGS): $<?= number_format($total_cogs, 2) ?></div>
            </div>

            <div class="bg-zinc-950 border border-zinc-800 p-4 rounded-xl">
                <div class="text-xs text-zinc-400">AVG GROSS MARGIN</div>
                <div class="text-2xl font-bold text-white font-mono mt-1"><?= $avg_margin ?>%</div>
                <div class="text-[11px] text-orange-400 mt-1">Projected Profit: $<?= number_format($projected_profit, 2) ?></div>
            </div>

            <div class="bg-zinc-950 border border-zinc-800 p-4 rounded-xl">
                <div class="text-xs text-zinc-400">ACTIVE STOCK UNITS</div>
                <div class="text-2xl font-bold text-white font-mono mt-1"><?= $active_units ?></div>
                <div class="text-[11px] text-zinc-400 mt-1"><?= count($products) ?> SKUs • <?= number_format($total_views) ?> total views</div>
            </div>
        </div>

        <!-- SUB-TAB 1: INVENTORY MANAGEMENT -->
        <?php if ($admin_sub === 'inventory'): ?>
        <div class="space-y-4">
            <div class="flex justify-between items-center">
                <h3 class="font-semibold text-zinc-200">Refurbished Master Inventory</h3>
                <button onclick="openProductFormModal(null)" class="bg-orange-500 hover:bg-orange-400 text-black font-bold px-4 py-2 rounded-lg text-sm transition">+ Add Inventory Item</button>
            </div>

            <!-- MANAGE CATEGORIES BAR -->
            <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-4 flex flex-wrap items-center justify-between gap-4 text-xs">
                <div class="flex flex-wrap items-center gap-2">
                    <span class="text-zinc-400 font-semibold mr-1">Categories:</span>
                    <?php foreach ($categories as $cat): ?>
                        <span class="inline-flex items-center gap-1.5 bg-black border border-zinc-800 text-zinc-200 px-2.5 py-1 rounded-lg">
                            <?= htmlspecialchars($cat) ?>
                            <form method="POST" action="admin.php" class="inline" onsubmit="return confirm('Delete category <?= htmlspecialchars($cat, ENT_QUOTES) ?>?')">
                                <?= csrfField() ?>
                                <input type="hidden" name="action" value="delete_category">
                                <input type="hidden" name="category_name" value="<?= htmlspecialchars($cat) ?>">
                                <button type="submit" class="text-zinc-500 hover:text-rose-400 font-bold ml-1" title="Remove category">✕</button>
                            </form>
                        </span>
                    <?php endforeach; ?>
                </div>

                <form method="POST" action="admin.php" class="flex items-center gap-2">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="add_category">
                    <input type="text" name="category_name" required placeholder="New category (e.g. Servers)" class="bg-black border border-zinc-800 rounded-lg px-3 py-1.5 text-white focus:border-orange-500 focus:outline-none">
                    <button type="submit" class="bg-zinc-900 hover:bg-zinc-800 text-orange-400 border border-orange-500/40 font-bold px-3 py-1.5 rounded-lg transition">+ Add Category</button>
                </form>
            </div>

            <div class="bg-zinc-950 rounded-xl border border-zinc-800 overflow-x-auto">
                <table class="w-full text-left text-xs text-zinc-300">
                    <thead class="bg-black text-zinc-400 font-mono text-[11px] border-b border-zinc-800 uppercase">
                        <tr>
                            <th class="p-3">SKU / Item</th>
                            <th class="p-3">Category</th>
                            <th class="p-3">Grade</th>
                            <th class="p-3">Retail Price</th>
                            <th class="p-3">COGS</th>
                            <th class="p-3">Est. Profit</th>
                            <th class="p-3">Margin</th>
                            <th class="p-3">Views</th>
                            <th class="p-3">Stock</th>
                            <th class="p-3 text-right">Actions</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-zinc-800/60">
                        <?php foreach ($inventory_rows as $item): ?>
                            <tr class="hover:bg-zinc-900/50 transition">
                                <td class="p-3 font-medium text-zinc-100">
                                    <div><?= htmlspecialchars($item['title']) ?></div>
                                    <div class="text-[10px] font-mono text-zinc-500"><?= htmlspecialchars($item['sku']) ?></div>
                                </td>
                                <td class="p-3 text-orange-400"><?= htmlspecialchars($item['category']) ?></td>
                                <td class="p-3"><span class="bg-zinc-900 text-zinc-300 text-[10px] px-2 py-0.5 rounded border border-zinc-800"><?= htmlspecialchars($item['condition_grade']) ?></span></td>
                                <td class="p-3 font-mono font-semibold text-white">$<?= number_format($item['price'], 2) ?></td>
                                <td class="p-3 font-mono text-zinc-400">$<?= number_format($item['cogs'], 2) ?></td>
                                <td class="p-3 font-mono text-amber-400 font-semibold">+$<?= number_format($item['profit'], 2) ?></td>
                                <td class="p-3 font-mono text-orange-300"><?= $item['margin'] ?>%</td>
                                <td class="p-3 font-mono text-zinc-400">👁 <?= intval($item['views'] ?? 0) ?></td>
                                <td class="p-3 font-mono">
                                    <span class="px-2 py-0.5 rounded font-bold <?= $item['stock'] > 0 ? 'bg-orange-950/60 text-orange-400 border border-orange-800' : 'bg-rose-950 text-rose-400' ?>"><?= $item['stock'] ?></span>
                                </td>
                                <td class="p-3 text-right space-x-2 whitespace-nowrap">
                                    <button onclick='openProductFormModal(<?= json_encode($item, JSON_HEX_APOS | JSON_HEX_QUOT) ?>)' class="text-zinc-400 hover:text-orange-400 text-xs font-semibold">Edit</button>
                                    <form method="POST" action="admin.php" class="inline" onsubmit="return confirm('Remove this inventory item?')">
                                        <?= csrfField() ?>
                                        <input type="hidden" name="action" value="delete_product">
                                        <input type="hidden" name="product_id" value="<?= htmlspecialchars($item['id']) ?>">
                                        <button type="submit" class="text-zinc-400 hover:text-rose-400 text-xs font-semibold">Delete</button>
                                    </form>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>

        <!-- SUB-TAB 2: PRESERVED FINANCIAL ANALYTICS -->
        <?php if ($admin_sub === 'analytics'): ?>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div class="bg-zinc-950 p-5 rounded-xl border border-zinc-800 space-y-4">
                <h3 class="font-semibold text-zinc-200 text-sm">Projected Margin Breakdown by Category</h3>
                <div class="space-y-3">
                    <?php foreach ($category_metrics as $cat): ?>
                        <div class="space-y-1">
                            <div class="flex justify-between text-xs text-zinc-300 font-mono">
                                <span><?= htmlspecialchars($cat['name']) ?> (<?= $cat['item_count'] ?> items)</span>
                                <span class="text-amber-400">+$<?= number_format($cat['profit'], 0) ?> (<?= number_format($cat['margin'], 1) ?>%)</span>
                            </div>
                            <div class="w-full bg-black h-2 rounded-full overflow-hidden border border-zinc-900">
                                <div class="bg-gradient-to-r from-orange-600 to-amber-500 h-full rounded-full" style="width: <?= $cat['bar_width'] ?>%"></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="bg-zinc-950 p-5 rounded-xl border border-zinc-800 space-y-4">
                <h3 class="font-semibold text-zinc-200 text-sm">Recent Sales Activity Log</h3>
                <div class="space-y-2 max-h-72 overflow-y-auto pr-1">
                    <?php foreach ($sales_history as $sale): ?>
                        <div class="bg-black p-3 rounded-lg border border-zinc-800/80 flex items-center justify-between text-xs">
                            <div>
                                <div class="font-medium text-zinc-200"><?= htmlspecialchars($sale['product']) ?></div>
                                <div class="text-[10px] text-zinc-500"><?= htmlspecialchars($sale['date']) ?> • <?= htmlspecialchars($sale['id']) ?></div>
                            </div>
                            <div class="text-right font-mono">
                                <div class="text-amber-400 font-bold">+$<?= number_format($sale['price'] - $sale['cogs'], 2) ?> Net</div>
                                <div class="text-zinc-500 text-[10px]">Rev: $<?= number_format($sale['price'], 2) ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- SUB-TAB 3: SALES EVENTS MANAGER -->
        <?php if ($admin_sub === 'events'): ?>
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-6 text-xs">
            <div class="lg:col-span-5 bg-zinc-950 border border-zinc-800 rounded-xl p-5 space-y-4 h-fit">
                <div>
                    <h3 class="font-bold text-white text-sm">Create Promotional Sales Event</h3>
                    <p class="text-zinc-400 text-[11px] mt-0.5">Automatically discounts eligible products on the storefront, product pages, and checkout.</p>
                </div>

                <form method="POST" action="admin.php?sub=events" class="space-y-3">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_sales_event">

                    <div>
                        <label class="text-zinc-400 block mb-1">Event Title / Banner Headline</label>
                        <input type="text" name="title" required placeholder="e.g. Black Friday Workstation Sale" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white focus:border-orange-500 focus:outline-none">
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="text-zinc-400 block mb-1">Discount Percentage (%)</label>
                            <input type="number" step="0.5" min="1" max="90" name="discount_pct" required value="15" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white font-mono">
                        </div>
                        <div>
                            <label class="text-zinc-400 block mb-1">Target Category</label>
                            <select name="target_category" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white">
                                <option value="All">All Categories (Sitewide)</option>
                                <?php foreach ($categories as $cat): ?>
                                    <option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>

                    <div class="grid grid-cols-2 gap-3">
                        <div>
                            <label class="text-zinc-400 block mb-1">Start Date</label>
                            <input type="date" name="starts_at" required value="<?= date('Y-m-d') ?>" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white">
                        </div>
                        <div>
                            <label class="text-zinc-400 block mb-1">End Date</label>
                            <input type="date" name="ends_at" required value="<?= date('Y-m-d', strtotime('+7 days')) ?>" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white">
                        </div>
                    </div>

                    <label class="flex items-center gap-2 text-zinc-300 pt-1">
                        <input type="checkbox" name="active" value="1" checked class="accent-orange-500"> Activate event immediately when within date range
                    </label>

                    <button type="submit" class="w-full bg-orange-500 hover:bg-orange-400 text-black font-bold py-2.5 rounded-lg transition">
                        ⚡ Launch Sales Event
                    </button>
                </form>
            </div>

            <div class="lg:col-span-7 bg-zinc-950 border border-zinc-800 rounded-xl p-5 space-y-3">
                <h3 class="font-bold text-white text-sm">Scheduled & Active Sales Events</h3>
                <?php if (empty($sales_events)): ?>
                    <div class="bg-black border border-zinc-800 rounded-xl p-8 text-center text-zinc-500">
                        No sales events created yet. Use the form on the left to launch a storewide or category markdown.
                    </div>
                <?php endif; ?>

                <div class="space-y-2.5">
                    <?php
                    $today = date('Y-m-d');
                    foreach ($sales_events as $ev):
                        $is_live = !empty($ev['active']) && $ev['starts_at'] <= $today && $ev['ends_at'] >= $today;
                        $is_sched = !empty($ev['active']) && $ev['starts_at'] > $today;
                    ?>
                        <div class="bg-black border border-zinc-800 rounded-xl p-4 flex flex-wrap justify-between items-center gap-3">
                            <div class="space-y-1">
                                <div class="flex items-center gap-2">
                                    <span class="font-bold text-white text-sm"><?= htmlspecialchars($ev['title']) ?></span>
                                    <?php if ($is_live): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-emerald-950 text-emerald-400 border border-emerald-700">● LIVE NOW</span>
                                    <?php elseif ($is_sched): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-amber-950 text-amber-400 border border-amber-700">SCHEDULED</span>
                                    <?php elseif (empty($ev['active'])): ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-zinc-900 text-zinc-400 border border-zinc-700">PAUSED</span>
                                    <?php else: ?>
                                        <span class="px-2 py-0.5 rounded-full text-[10px] font-bold bg-rose-950 text-rose-400 border border-rose-800">ENDED</span>
                                    <?php endif; ?>
                                </div>
                                <div class="text-zinc-400 font-mono text-[11px]">
                                    <strong class="text-orange-400"><?= rtrim(rtrim(number_format($ev['discount_pct'], 2), '0'), '.') ?>% OFF</strong> •
                                    Target: <span class="text-zinc-200"><?= htmlspecialchars($ev['target_category']) ?></span> •
                                    <?= htmlspecialchars($ev['starts_at']) ?> → <?= htmlspecialchars($ev['ends_at']) ?>
                                </div>
                            </div>

                            <div class="flex items-center gap-2">
                                <form method="POST" action="admin.php?sub=events">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="toggle_sales_event">
                                    <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-700 font-semibold">
                                        <?= !empty($ev['active']) ? 'Pause' : 'Resume' ?>
                                    </button>
                                </form>
                                <form method="POST" action="admin.php?sub=events" onsubmit="return confirm('Delete this sales event?')">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="delete_sales_event">
                                    <input type="hidden" name="event_id" value="<?= $ev['id'] ?>">
                                    <button type="submit" class="px-3 py-1.5 rounded-lg bg-rose-950/60 hover:bg-rose-900/70 text-rose-300 border border-rose-800/60 font-semibold">
                                        Delete
                                    </button>
                                </form>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- SUB-TAB 4: ORDER FULFILLMENT -->
        <?php if ($admin_sub === 'orders'): ?>
        <div class="bg-zinc-950 rounded-xl border border-zinc-800 overflow-x-auto">
            <table class="w-full text-left text-xs text-zinc-300">
                <thead class="bg-black text-zinc-400 font-mono uppercase border-b border-zinc-800">
                    <tr>
                        <th class="p-3">Order / Date</th>
                        <th class="p-3">Item & Ship Address</th>
                        <th class="p-3">Fulfillment, Serial # & Tracking</th>
                        <th class="p-3 text-right">Slip</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-800/60">
                    <?php foreach ($all_orders as $o): ?>
                        <tr>
                            <td class="p-3 font-mono">
                                <div class="text-orange-400 font-bold"><?= htmlspecialchars($o['id']) ?></div>
                                <div class="text-zinc-500"><?= htmlspecialchars($o['sale_date'] ?? $o['date']) ?></div>
                            </td>
                            <td class="p-3">
                                <div class="font-bold text-white"><?= htmlspecialchars($o['product_title'] ?? $o['product']) ?></div>
                                <div class="text-[11px] text-zinc-400"><?= htmlspecialchars($o['shipping_address'] ?? 'Address on file') ?></div>
                            </td>
                            <td class="p-3">
                                <form method="POST" action="admin.php?sub=orders" class="flex flex-wrap gap-2 items-center">
                                    <?= csrfField() ?>
                                    <input type="hidden" name="action" value="update_fulfillment">
                                    <input type="hidden" name="order_id" value="<?= htmlspecialchars($o['id']) ?>">
                                    <select name="status" class="bg-black border border-zinc-800 rounded p-1.5 text-white">
                                        <?php foreach (['Pending', 'Packed', 'Shipped', 'Delivered'] as $st): ?>
                                            <option value="<?= $st ?>" <?= ($o['status'] ?? 'Pending') === $st ? 'selected' : '' ?>><?= $st ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                    <input type="text" name="serial_number" placeholder="Serial / Asset Tag" value="<?= htmlspecialchars($o['serial_number'] ?? '') ?>" class="w-36 bg-black border border-zinc-800 rounded p-1.5 text-amber-300 font-mono">
                                    <input type="text" name="carrier" placeholder="UPS / USPS" value="<?= htmlspecialchars($o['carrier'] ?? '') ?>" class="w-24 bg-black border border-zinc-800 rounded p-1.5 text-white">
                                    <input type="text" name="tracking_number" placeholder="Tracking #" value="<?= htmlspecialchars($o['tracking_number'] ?? '') ?>" class="w-40 bg-black border border-zinc-800 rounded p-1.5 text-white font-mono">
                                    <button type="submit" class="bg-orange-500 hover:bg-orange-400 text-black font-bold px-3 py-1.5 rounded">Save</button>
                                </form>
                            </td>
                            <td class="p-3 text-right whitespace-nowrap">
                                <a href="packing_slip.php?order_id=<?= urlencode($o['id']) ?>" target="_blank" class="px-2.5 py-1.5 rounded bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-700 font-semibold">🖨 Slip</a>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php endif; ?>

        <!-- SUB-TAB 5: BEST OFFERS -->
        <?php if ($admin_sub === 'offers'): ?>
        <div class="space-y-3">
            <?php if (empty($offers)): ?><div class="bg-zinc-950 border border-zinc-800 rounded-xl p-8 text-center text-xs text-zinc-500">No buyer offers submitted yet.</div><?php endif; ?>
            <?php foreach ($offers as $of): ?>
                <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-4 flex flex-wrap justify-between items-center gap-4 text-xs">
                    <div>
                        <div class="font-bold text-white"><?= htmlspecialchars($of['product_title']) ?></div>
                        <div class="text-zinc-400">Buyer: <?= htmlspecialchars($of['user_name']) ?> • Offer: <strong class="text-orange-400 font-mono">$<?= number_format($of['offer_price'], 2) ?></strong> • Status: <strong><?= htmlspecialchars($of['status']) ?></strong></div>
                    </div>
                    <form method="POST" action="admin.php?sub=offers" class="flex gap-2 items-center">
                        <?= csrfField() ?>
                        <input type="hidden" name="action" value="respond_offer">
                        <input type="hidden" name="offer_id" value="<?= $of['id'] ?>">
                        <input type="number" step="0.01" name="counter_price" placeholder="Counter $" class="w-24 bg-black border border-zinc-800 rounded p-1.5 text-white font-mono">
                        <button type="submit" name="decision" value="Accepted" class="bg-emerald-600 text-white font-bold px-3 py-1.5 rounded">Accept</button>
                        <button type="submit" name="decision" value="Countered" class="bg-amber-500 text-black font-bold px-3 py-1.5 rounded">Counter</button>
                        <button type="submit" name="decision" value="Declined" class="bg-rose-700 text-white font-bold px-3 py-1.5 rounded">Decline</button>
                    </form>
                </div>
            <?php endforeach; ?>
        </div>
        <?php endif; ?>

        <!-- SUB-TAB 6: PROMO CODES & EMAIL LOGS -->
        <?php if ($admin_sub === 'promos'): ?>
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-5 space-y-4 text-xs">
                <h3 class="font-bold text-white text-sm">Promo & Coupon Codes</h3>
                <form method="POST" action="admin.php?sub=promos" class="grid grid-cols-2 gap-2.5 bg-black p-3.5 rounded-xl border border-zinc-800">
                    <?= csrfField() ?>
                    <input type="hidden" name="action" value="save_promo">
                    <input type="text" name="code" required placeholder="CODE (e.g. FALL15)" class="bg-zinc-950 border border-zinc-800 rounded p-2 text-white uppercase font-mono">
                    <select name="discount_type" class="bg-zinc-950 border border-zinc-800 rounded p-2 text-white">
                        <option value="percent">Percent Off (%)</option>
                        <option value="fixed">Fixed Amount ($)</option>
                    </select>
                    <input type="number" step="0.01" name="discount_value" required placeholder="Value (15 or 25)" class="bg-zinc-950 border border-zinc-800 rounded p-2 text-white font-mono">
                    <input type="number" step="0.01" name="min_spend" placeholder="Min Spend ($)" value="0" class="bg-zinc-950 border border-zinc-800 rounded p-2 text-white font-mono">
                    <input type="date" name="expires_at" class="bg-zinc-950 border border-zinc-800 rounded p-2 text-white">
                    <label class="flex items-center gap-2 text-zinc-300 px-2"><input type="checkbox" name="active" value="1" checked class="accent-orange-500"> Active</label>
                    <button type="submit" class="col-span-2 bg-orange-500 text-black font-bold py-2 rounded-lg">Save Promo Code</button>
                </form>

                <div class="space-y-2">
                    <?php foreach ($promos as $pr): ?>
                        <div class="bg-black p-3 rounded-lg border border-zinc-800 flex justify-between items-center">
                            <div>
                                <span class="font-mono font-bold text-orange-400"><?= htmlspecialchars($pr['code']) ?></span>
                                <span class="text-zinc-300 ml-2"><?= $pr['discount_type'] === 'percent' ? intval($pr['discount_value']) . '% Off' : '$' . number_format($pr['discount_value'], 2) . ' Off' ?></span>
                                <div class="text-[10px] text-zinc-500">Min Spend: $<?= number_format($pr['min_spend'] ?? 0, 2) ?> • Exp: <?= htmlspecialchars($pr['expires_at'] ?: 'Never') ?></div>
                            </div>
                            <span class="px-2 py-0.5 rounded text-[10px] font-bold <?= !empty($pr['active']) ? 'bg-emerald-950 text-emerald-400' : 'bg-zinc-900 text-zinc-500' ?>">
                                <?= !empty($pr['active']) ? 'ACTIVE' : 'DISABLED' ?>
                            </span>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-5 space-y-3 text-xs">
                <h3 class="font-bold text-white text-sm">Transactional Email Notification Log</h3>
                <?php if (empty($email_logs)): ?><p class="text-zinc-500">No transactional emails generated yet.</p><?php endif; ?>
                <div class="space-y-2 max-h-96 overflow-y-auto">
                    <?php foreach ($email_logs as $em): ?>
                        <div class="bg-black p-3 rounded-lg border border-zinc-800 space-y-1">
                            <div class="flex justify-between">
                                <span class="font-bold text-zinc-200"><?= htmlspecialchars($em['subject']) ?></span>
                                <span class="text-[10px] font-mono text-emerald-400"><?= htmlspecialchars($em['sent_status']) ?></span>
                            </div>
                            <div class="text-[11px] font-mono text-orange-400">To: <?= htmlspecialchars($em['recipient_email']) ?></div>
                            <p class="text-[11px] text-zinc-400 whitespace-pre-line"><?= htmlspecialchars($em['body']) ?></p>
                        </div>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
        <?php endif; ?>

        <!-- SUB-TAB 7: RMAs & BUYER Q&A -->
        <?php if ($admin_sub === 'support'): ?>
        <div class="grid grid-cols-1 md:grid-cols-2 gap-6">
            <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-5 space-y-3">
                <h3 class="font-bold text-white text-sm">RMA & Warranty Tickets</h3>
                <?php foreach ($rmas as $r): ?>
                    <div class="bg-black p-3 rounded-lg border border-zinc-800 text-xs space-y-2">
                        <div class="font-bold text-orange-400">Order <?= htmlspecialchars($r['order_id']) ?> • <?= htmlspecialchars($r['reason']) ?></div>
                        <p class="text-zinc-300"><?= htmlspecialchars($r['notes']) ?></p>
                        <form method="POST" action="admin.php?sub=support" class="flex gap-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="update_rma">
                            <input type="hidden" name="rma_id" value="<?= $r['id'] ?>">
                            <select name="status" class="bg-zinc-900 border border-zinc-700 rounded p-1 text-white">
                                <?php foreach (['Open', 'Approved', 'Label Sent', 'Resolved', 'Rejected'] as $st): ?>
                                    <option value="<?= $st ?>" <?= $r['status'] === $st ? 'selected' : '' ?>><?= $st ?></option>
                                <?php endforeach; ?>
                            </select>
                            <button type="submit" class="bg-orange-500 text-black font-bold px-3 py-1 rounded">Update</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>

            <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-5 space-y-3">
                <h3 class="font-bold text-white text-sm">Pre-Sale Buyer Questions</h3>
                <?php foreach ($qas as $q): ?>
                    <div class="bg-black p-3 rounded-lg border border-zinc-800 text-xs space-y-2">
                        <div class="text-orange-400 font-semibold"><?= htmlspecialchars($q['product_title']) ?></div>
                        <div class="text-white">Q: <?= htmlspecialchars($q['question']) ?></div>
                        <form method="POST" action="admin.php?sub=support" class="flex gap-2">
                            <?= csrfField() ?>
                            <input type="hidden" name="action" value="answer_question">
                            <input type="hidden" name="question_id" value="<?= $q['id'] ?>">
                            <input type="text" name="answer" value="<?= htmlspecialchars($q['answer'] ?? '') ?>" placeholder="Type public reply..." class="flex-1 bg-zinc-900 border border-zinc-700 rounded p-1.5 text-white">
                            <button type="submit" class="bg-orange-500 text-black font-bold px-3 py-1 rounded">Reply</button>
                        </form>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
        <?php endif; ?>

        <!-- SUB-TAB 8: TIME AWAY MODE -->
        <?php if ($admin_sub === 'settings'): ?>
        <div class="bg-zinc-950 border border-zinc-800 rounded-xl p-6 max-w-xl space-y-4 text-xs">
            <h3 class="font-bold text-white text-base">Store Time Away / Vacation Mode</h3>
            <form method="POST" action="admin.php?sub=settings" class="space-y-4">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_store_settings">
                <label class="flex items-center gap-2 text-zinc-200 font-semibold">
                    <input type="checkbox" name="time_away_enabled" value="1" <?= ($store_settings['time_away_enabled'] ?? '0') === '1' ? 'checked' : '' ?> class="accent-orange-500">
                    Enable Store-Wide "Time Away" Dispatch Banner
                </label>
                <div>
                    <label class="text-zinc-400 block mb-1">Banner Message</label>
                    <textarea name="time_away_message" rows="2" class="w-full bg-black border border-zinc-800 rounded-lg p-2.5 text-white"><?= htmlspecialchars($store_settings['time_away_message']) ?></textarea>
                </div>
                <button type="submit" class="bg-orange-500 text-black font-bold px-4 py-2 rounded-lg">Save Store Settings</button>
            </form>
        </div>
        <?php endif; ?>

    </main>

    <!-- ADD / EDIT PRODUCT MODAL -->
    <div id="productFormModal" class="hidden fixed inset-0 z-50 bg-black/80 backdrop-blur-sm items-center justify-center p-4">
        <div class="bg-zinc-950 w-full max-w-xl rounded-2xl border border-zinc-800 p-6 space-y-4 max-h-[90vh] overflow-y-auto">
            <div class="flex justify-between items-center border-b border-zinc-800 pb-3">
                <h3 id="formModalTitle" class="font-bold text-lg text-white">Add New Refurbished Item</h3>
                <button onclick="closeProductFormModal()" class="text-zinc-400 hover:text-white text-lg">✕</button>
            </div>

            <form method="POST" action="admin.php" enctype="multipart/form-data" class="space-y-3 text-xs">
                <?= csrfField() ?>
                <input type="hidden" name="action" value="save_product">
                <input type="hidden" id="formProdId" name="product_id">
                <input type="hidden" id="formExistingImg" name="existing_image">
                <input type="hidden" id="formExistingGallery" name="existing_gallery">

                <div class="grid grid-cols-2 gap-3">
                    <div><label class="text-zinc-400 block mb-1">Title / Name</label><input type="text" id="formTitle" name="title" required class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                    <div><label class="text-zinc-400 block mb-1">SKU Code</label><input type="text" id="formSku" name="sku" required class="w-full bg-black border border-zinc-800 rounded p-2 text-white font-mono"></div>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div><label class="text-zinc-400 block mb-1">Category</label><select id="formCategory" name="category" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"><?php foreach ($categories as $cat): ?><option value="<?= htmlspecialchars($cat) ?>"><?= htmlspecialchars($cat) ?></option><?php endforeach; ?></select></div>
                    <div><label class="text-zinc-400 block mb-1">Grade</label><select id="formGrade" name="condition_grade" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"><option value="Grade A">Grade A</option><option value="Grade B+">Grade B+</option><option value="Grade B">Grade B</option></select></div>
                    <div><label class="text-zinc-400 block mb-1">Stock</label><input type="number" id="formStock" name="stock" min="0" value="1" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                </div>

                <div class="grid grid-cols-4 gap-3">
                    <div><label class="text-zinc-400 block mb-1">Price ($)</label><input type="number" step="0.01" id="formPrice" name="price" required class="w-full bg-black border border-zinc-800 rounded p-2 text-white font-mono"></div>
                    <div><label class="text-zinc-400 block mb-1">COGS ($)</label><input type="number" step="0.01" id="formCogs" name="cogs" required class="w-full bg-black border border-zinc-800 rounded p-2 text-white font-mono"></div>
                    <div><label class="text-zinc-400 block mb-1">Bulk Min Qty</label><input type="number" id="formBulkQty" name="bulk_min_qty" min="2" value="2" class="w-full bg-black border border-zinc-800 rounded p-2 text-white font-mono"></div>
                    <div><label class="text-zinc-400 block mb-1">Bulk Disc %</label><input type="number" step="0.5" id="formBulkPct" name="bulk_discount_pct" min="0" value="5" class="w-full bg-black border border-zinc-800 rounded p-2 text-white font-mono"></div>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <div><label class="text-zinc-400 block mb-1">CPU</label><input type="text" id="formCpu" name="cpu" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                    <div><label class="text-zinc-400 block mb-1">RAM</label><input type="text" id="formRam" name="ram" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                    <div><label class="text-zinc-400 block mb-1">Storage</label><input type="text" id="formStorage" name="storage" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div><label class="text-zinc-400 block mb-1">Graphics (GPU)</label><input type="text" id="formGpu" name="gpu" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                    <div><label class="text-zinc-400 block mb-1">Battery Health</label><input type="text" id="formBattery" name="battery_health" placeholder="e.g. 94% or N/A" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                </div>

                <div class="grid grid-cols-2 gap-3">
                    <div><label class="text-zinc-400 block mb-1">OS / COA Status</label><input type="text" id="formOs" name="os_installed" placeholder="Windows 11 Pro (Activated)" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                    <div><label class="text-zinc-400 block mb-1">Included Accessories</label><input type="text" id="formAcc" name="accessories_included" placeholder="OEM 65W USB-C Charger" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></div>
                </div>

                <div><label class="text-zinc-400 block mb-1">Upload Hardware Photos (Multiple Allowed)</label><input type="file" name="photos[]" multiple accept="image/*" class="w-full bg-black border border-zinc-800 rounded p-2 text-zinc-300"></div>
                <div><label class="text-zinc-400 block mb-1">Diagnostic Log Notes</label><textarea rows="2" id="formDiagnostics" name="diagnostics" class="w-full bg-black border border-zinc-800 rounded p-2 text-white"></textarea></div>

                <div class="pt-2 flex justify-end gap-2">
                    <button type="button" onclick="closeProductFormModal()" class="px-4 py-2 rounded bg-zinc-900 text-zinc-300">Cancel</button>
                    <button type="submit" class="px-4 py-2 rounded bg-orange-500 hover:bg-orange-400 text-black font-bold">Save Record</button>
                </div>
            </form>
        </div>
    </div>

    <script>
        const defaultCategory = <?= json_encode($categories[0] ?? 'Laptops') ?>;

        function openProductFormModal(product) {
            document.getElementById('formModalTitle').textContent     = product ? 'Edit Inventory Item' : 'Add New Refurbished Item';
            document.getElementById('formProdId').value          = product ? product.id : '';
            document.getElementById('formExistingImg').value     = product ? (product.image_url || '') : '';
            document.getElementById('formExistingGallery').value = product ? (product.gallery_urls || '[]') : '[]';
            document.getElementById('formTitle').value           = product ? product.title : '';
            document.getElementById('formSku').value             = product ? product.sku : 'SKU-' + Math.floor(1000 + Math.random() * 9000);
            document.getElementById('formCategory').value        = product ? product.category : defaultCategory;
            document.getElementById('formGrade').value           = product ? product.condition_grade : 'Grade A';
            document.getElementById('formStock').value           = product ? product.stock : 1;
            document.getElementById('formPrice').value           = product ? product.price : '';
            document.getElementById('formCogs').value            = product ? product.cogs : '';
            document.getElementById('formBulkQty').value         = product ? (product.bulk_min_qty || 2) : 2;
            document.getElementById('formBulkPct').value         = product ? (product.bulk_discount_pct || 5) : 5;
            document.getElementById('formCpu').value             = product ? product.cpu : '';
            document.getElementById('formRam').value             = product ? product.ram : '';
            document.getElementById('formStorage').value         = product ? product.storage : '';
            document.getElementById('formGpu').value             = product ? product.gpu : '';
            document.getElementById('formOs').value              = product ? (product.os_installed || 'Windows 11 Pro (Activated)') : 'Windows 11 Pro (Activated)';
            document.getElementById('formAcc').value             = product ? (product.accessories_included || 'OEM AC Power Adapter') : 'OEM AC Power Adapter';
            document.getElementById('formBattery').value         = product ? product.battery_health : 'N/A';
            document.getElementById('formDiagnostics').value     = product ? product.diagnostics : '';

            const modal = document.getElementById('productFormModal');
            modal.classList.remove('hidden');
            modal.classList.add('flex');
        }

        function closeProductFormModal() {
            const modal = document.getElementById('productFormModal');
            modal.classList.add('hidden');
            modal.classList.remove('flex');
        }
    </script>
</body>
</html>