<?php
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

$driver  = 'mysql';
$db_host = 'localhost';
$db_port = '3306';
$db_name = 'u719787714_db_ifPb51SO';
$db_user = 'u719787714_usr_ifPb51SO';
$db_pass = 'B9zcWkm*jYa?';

try {
    $dsn = "{$driver}:host={$db_host};port={$db_port};dbname={$db_name};charset=utf8mb4";
    $pdo = new PDO($dsn, $db_user, $db_pass, [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);
    $db_connected = true;
} catch (PDOException $e) {
    $db_connected = false;
}

// ==============================================================================
// CSRF TOKEN PROTECTION HELPERS
// ==============================================================================
if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}

function csrfField(): string {
    return '<input type="hidden" name="csrf_token" value="' . htmlspecialchars($_SESSION['csrf_token'], ENT_QUOTES) . '">';
}

function verifyCsrf(): void {
    $token = $_POST['csrf_token'] ?? '';
    if (empty($token) or !hash_equals($_SESSION['csrf_token'], $token)) {
        http_response_code(403);
        die('Invalid or expired security token (CSRF). Please go back, refresh the page, and try again.');
    }
}

// ==============================================================================
// SESSION FALLBACK INITIALIZATION
// ==============================================================================
$_SESSION['fallback_categories'] ??= ['Laptops', 'Desktops', 'Monitors', 'Components', 'Accessories'];
$_SESSION['fallback_offers']     ??= [];
$_SESSION['fallback_watchlist']  ??= [];
$_SESSION['fallback_rmas']       ??= [];
$_SESSION['fallback_addresses']  ??= [];
$_SESSION['fallback_questions']  ??= [];
$_SESSION['fallback_reviews']    ??= [];
$_SESSION['fallback_emails']     ??= [];
$_SESSION['fallback_events']     ??= [];
$_SESSION['fallback_promos']     ??= [
    'PYRO10'    => ['code' => 'PYRO10', 'discount_type' => 'percent', 'discount_value' => 10, 'min_spend' => 100, 'expires_at' => '2027-12-31', 'active' => 1],
    'WELCOME25' => ['code' => 'WELCOME25', 'discount_type' => 'fixed', 'discount_value' => 25, 'min_spend' => 150, 'expires_at' => '2027-12-31', 'active' => 1],
];
$_SESSION['store_settings'] ??= [
    'time_away_enabled' => '0',
    'time_away_message' => 'Our bench technicians are away until Monday. Orders placed now will ship upon return.',
];

// ==============================================================================
// DYNAMIC CATEGORIES HELPER
// ==============================================================================
function getCategories($pdo, bool $db_connected): array {
    if ($db_connected) {
        try {
            $rows = $pdo->query("SELECT name FROM categories ORDER BY id ASC")->fetchAll(PDO::FETCH_COLUMN);
            if (!empty($rows)) {
                return $rows;
            }
        } catch (Exception $e) {}
    }
    return $_SESSION['fallback_categories'] ?? ['Laptops', 'Desktops', 'Monitors', 'Components', 'Accessories'];
}

// ==============================================================================
// TRANSACTIONAL EMAIL HELPER
// ==============================================================================
function sendTransactionalEmail(string $to, string $subject, string $body, $pdo, bool $db_connected): void {
    if (empty($to) or !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return;
    }

    $headers = "From: Pyro Electronics NJ <noreply@pyroelectronicsnj.com>\r\n" .
               "Reply-To: support@pyroelectronicsnj.com\r\n" .
               "Content-Type: text/plain; charset=UTF-8\r\n";

    $sent   = @mail($to, $subject, $body, $headers);
    $status = $sent ? 'Sent' : 'Logged (Local SMTP Off)';

    if ($db_connected) {
        try {
            $pdo->prepare("INSERT INTO notification_logs (recipient_email, subject, body, sent_status) VALUES (?, ?, ?, ?)")
                ->execute([$to, $subject, $body, $status]);
        } catch (Exception $e) {}
    } else {
        array_unshift($_SESSION['fallback_emails'], [
            'id'              => rand(1000, 9999),
            'recipient_email' => $to,
            'subject'         => $subject,
            'body'            => $body,
            'sent_status'     => $status,
            'created_at'      => date('Y-m-d H:i')
        ]);
    }
}

function getStoreSettings($pdo, $db_connected) {
    if ($db_connected) {
        try {
            $rows = $pdo->query("SELECT setting_key, setting_value FROM store_settings")->fetchAll();
            $out  = [];
            foreach ($rows as $r) {
                $out[$r['setting_key']] = $r['setting_value'];
            }
            return array_merge($_SESSION['store_settings'], $out);
        } catch (Exception $e) {}
    }
    return $_SESSION['store_settings'];
}

// ==============================================================================
// ACTIVE SALES EVENTS HELPER
// ==============================================================================
function getActiveSalesEvents($pdo, bool $db_connected): array {
    $today = date('Y-m-d');
    if ($db_connected) {
        try {
            $stmt = $pdo->prepare("SELECT * FROM sales_events WHERE active = 1 AND starts_at <= ? AND ends_at >= ? ORDER BY discount_pct DESC");
            $stmt->execute([$today, $today]);
            return $stmt->fetchAll();
        } catch (Exception $e) {}
    }
    return array_values(array_filter($_SESSION['fallback_events'] ?? [], function ($ev) use ($today) {
        return !empty($ev['active']) && $ev['starts_at'] <= $today && $ev['ends_at'] >= $today;
    }));
}

function getBestEventForProduct(array $product, array $active_events): ?array {
    $best = null;
    foreach ($active_events as $ev) {
        if ($ev['target_category'] === 'All' or $ev['target_category'] === ($product['category'] ?? '')) {
            if (!$best or floatval($ev['discount_pct']) > floatval($best['discount_pct'])) {
                $best = $ev;
            }
        }
    }
    return $best;
}

function calculateEffectiveUnitPrice($product, $qty, $user_id, $pdo, $db_connected) {
    $base_price = floatval($product['price']);

    if ($user_id) {
        if ($db_connected) {
            try {
                $stmt = $pdo->prepare("SELECT offer_price, counter_price, status FROM offers WHERE product_id = ? AND user_id = ? AND status = 'Accepted' ORDER BY id DESC LIMIT 1");
                $stmt->execute([$product['id'], $user_id]);
                if ($offer = $stmt->fetch()) {
                    return floatval($offer['counter_price'] ?: $offer['offer_price']);
                }
            } catch (Exception $e) {}
        } else {
            foreach (array_reverse($_SESSION['fallback_offers']) as $o) {
                if ($o['product_id'] === $product['id'] && $o['user_id'] == $user_id && $o['status'] === 'Accepted') {
                    return floatval($o['counter_price'] ?: $o['offer_price']);
                }
            }
        }
    }

    $best_pct      = 0.0;
    $active_events = getActiveSalesEvents($pdo, $db_connected);
    $matched_event = getBestEventForProduct($product, $active_events);
    if ($matched_event) {
        $best_pct = max($best_pct, floatval($matched_event['discount_pct']));
    }

    $min_qty  = intval($product['bulk_min_qty'] ?? 2);
    $disc_pct = floatval($product['bulk_discount_pct'] ?? 5.0);
    if ($min_qty > 1 && $qty >= $min_qty && $disc_pct > 0) {
        $best_pct = max($best_pct, $disc_pct);
    }

    if ($best_pct > 0) {
        return round($base_price * (1 - ($best_pct / 100)), 2);
    }

    return $base_price;
}

// ==============================================================================
// PERSONALIZED PRODUCT RECOMMENDATIONS
// ==============================================================================
function getRecommendedProducts($pdo, $db_connected, $user_id = null, $limit = 3) {
    $recommended    = [];
    $interacted_ids = [];
    $top_categories = [];

    if ($user_id) {
        if ($db_connected) {
            try {
                $stmt = $pdo->prepare("
                    SELECT product_id, category FROM sales WHERE user_id = ?
                    UNION ALL
                    SELECT w.product_id, p.category FROM watchlist w JOIN products p ON w.product_id = p.id WHERE w.user_id = ?
                    UNION ALL
                    SELECT o.product_id, p.category FROM offers o JOIN products p ON o.product_id = p.id WHERE o.user_id = ?
                ");
                $stmt->execute([$user_id, $user_id, $user_id]);
                $signals = $stmt->fetchAll();

                if (!empty($signals)) {
                    $interacted_ids = array_values(array_unique(array_filter(array_column($signals, 'product_id'))));
                    $cat_counts     = array_count_values(array_filter(array_column($signals, 'category')));
                    arsort($cat_counts);
                    $top_categories = array_keys($cat_counts);
                }

                if (!empty($top_categories)) {
                    $cat_placeholders = implode(',', array_fill(0, count($top_categories), '?'));
                    $params = $top_categories;
                    $sql    = "SELECT * FROM products WHERE stock > 0 AND category IN ($cat_placeholders)";

                    if (!empty($interacted_ids)) {
                        $id_placeholders = implode(',', array_fill(0, count($interacted_ids), '?'));
                        $sql .= " AND id NOT IN ($id_placeholders)";
                        $params = array_merge($params, $interacted_ids);
                    }

                    $sql .= " ORDER BY views DESC, created_at DESC LIMIT " . intval($limit);
                    $stmt = $pdo->prepare($sql);
                    $stmt->execute($params);
                    $recommended = $stmt->fetchAll();
                }
            } catch (Exception $e) {}
        } else {
            $all_prods = $_SESSION['fallback_products'] ?? [];
            $prod_map  = array_column($all_prods, null, 'id');
            $cats      = [];

            foreach ($_SESSION['sales_history'] ?? [] as $s) {
                if (($s['user_id'] ?? null) == $user_id) {
                    if (!empty($s['product_id'])) $interacted_ids[] = $s['product_id'];
                    if (!empty($s['category']))   $cats[] = $s['category'];
                }
            }
            foreach ($_SESSION['fallback_watchlist'] ?? [] as $w) {
                if (($w['user_id'] ?? null) == $user_id && isset($prod_map[$w['product_id']])) {
                    $interacted_ids[] = $w['product_id'];
                    $cats[]           = $prod_map[$w['product_id']]['category'];
                }
            }

            if (!empty($cats)) {
                $cat_counts = array_count_values($cats);
                arsort($cat_counts);
                $top_categories = array_keys($cat_counts);

                $matches = array_filter($all_prods, fn($p) =>
                    $p['stock'] > 0 &&
                    in_array($p['category'], $top_categories) &&
                    !in_array($p['id'], $interacted_ids)
                );
                $recommended = array_slice(array_values($matches), 0, $limit);
            }
        }
    }

    if (count($recommended) < $limit) {
        $needed      = $limit - count($recommended);
        $exclude_ids = array_merge(array_column($recommended, 'id'), $interacted_ids);

        if ($db_connected) {
            try {
                if (!empty($exclude_ids)) {
                    $placeholders = implode(',', array_fill(0, count($exclude_ids), '?'));
                    $stmt = $pdo->prepare("SELECT * FROM products WHERE stock > 0 AND id NOT IN ($placeholders) ORDER BY views DESC, created_at DESC LIMIT " . intval($needed));
                    $stmt->execute($exclude_ids);
                } else {
                    $stmt = $pdo->query("SELECT * FROM products WHERE stock > 0 ORDER BY views DESC, created_at DESC LIMIT " . intval($needed));
                }
                $recommended = array_merge($recommended, $stmt->fetchAll());
            } catch (Exception $e) {}
        } else {
            $fallback  = $_SESSION['fallback_products'] ?? [];
            $available = array_filter($fallback, fn($p) => $p['stock'] > 0 && !in_array($p['id'], $exclude_ids));
            $recommended = array_merge($recommended, array_slice(array_values($available), 0, $needed));
        }
    }

    return $recommended;
}