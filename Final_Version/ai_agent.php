<?php
set_time_limit(60);
require __DIR__ . '/db.php';
header('Content-Type: application/json');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'Method not allowed']);
    exit;
}

$input        = json_decode(file_get_contents('php://input'), true);
$user_message = trim($input['message'] ?? '');
$history      = $input['history'] ?? [];

if (empty($user_message)) {
    echo json_encode([
        'reply'     => 'Tell me what you need a computer for and your budget, and I will match you with the best unit in stock!',
        'reply_raw' => 'Tell me what you need a computer for and your budget, and I will match you with the best unit in stock!'
    ]);
    exit;
}

$api_key = 'AQ.Ab8RN6Kflqc1zh4Dg_w6jA9i6_ou6VAFwhtc7hvj5TQo0ft-hg';
if (empty($api_key)) {
    $offline_msg = 'Our AI advisor is awaiting API key configuration. Browse our live catalog above or ask a question on any product page!';
    echo json_encode(['reply' => $offline_msg, 'reply_raw' => $offline_msg]);
    exit;
}

$endpoint = "https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent?key=" . urlencode($api_key);

// ==============================================================================
// TOOL IMPLEMENTATION: Query Live Inventory & Active Sales Events
// ==============================================================================
function fetchLiveInventoryForAgent($pdo, bool $db_connected, array $args): array {
    $category   = $args['category'] ?? 'All';
    $max_price  = isset($args['max_price']) ? floatval($args['max_price']) : null;
    $valid_cats = getCategories($pdo, $db_connected);

    if ($db_connected) {
        if ($category !== 'All' && in_array($category, $valid_cats)) {
            $stmt = $pdo->prepare("SELECT * FROM products WHERE stock > 0 AND category = ? ORDER BY featured DESC, views DESC");
            $stmt->execute([$category]);
            $rows = $stmt->fetchAll();
        } else {
            $rows = $pdo->query("SELECT * FROM products WHERE stock > 0 ORDER BY featured DESC, views DESC")->fetchAll();
        }
    } else {
        $rows = array_filter($_SESSION['fallback_products'] ?? [], function ($p) use ($category) {
            return intval($p['stock']) > 0 && ($category === 'All' || $p['category'] === $category);
        });
    }

    $active_events = getActiveSalesEvents($pdo, $db_connected);
    $inventory     = [];

    foreach ($rows as $p) {
        $ev         = getBestEventForProduct($p, $active_events);
        $sale_price = $ev ? round($p['price'] * (1 - ($ev['discount_pct'] / 100)), 2) : floatval($p['price']);

        if ($max_price !== null && $sale_price > $max_price) {
            continue;
        }

        $inventory[] = [
            'id'              => $p['id'],
            'sku'             => $p['sku'],
            'title'           => $p['title'],
            'category'        => $p['category'],
            'condition_grade' => $p['condition_grade'],
            'list_price'      => floatval($p['price']),
            'current_price'   => $sale_price,
            'on_sale'         => (bool)$ev,
            'sale_event_name' => $ev['title'] ?? null,
            'stock'           => intval($p['stock']),
            'bulk_min_qty'    => intval($p['bulk_min_qty'] ?? 2),
            'bulk_disc_pct'   => floatval($p['bulk_discount_pct'] ?? 0),
            'cpu'             => $p['cpu'],
            'ram'             => $p['ram'],
            'storage'         => $p['storage'],
            'gpu'             => $p['gpu'],
            'os_installed'    => $p['os_installed'],
            'accessories'     => $p['accessories_included'],
            'battery_health'  => $p['battery_health'],
            'diagnostics'     => $p['diagnostics'],
            'image_url'       => $p['image_url'],
            'product_url'     => 'product.php?id=' . urlencode($p['id'])
        ];
    }

    return $inventory;
}

function callGemini(string $endpoint, array $payload): ?array {
    $context = stream_context_create([
        'http' => [
            'method'        => 'POST',
            'header'        => "Content-Type: application/json\r\n",
            'content'       => json_encode($payload),
            'timeout'       => 25,
            'ignore_errors' => true
        ],
        'ssl' => [
            'verify_peer'      => false,
            'verify_peer_name' => false
        ]
    ]);
    $res = file_get_contents($endpoint, false, $context);
    if ($res === false) {
        $err = error_get_last();
        return ['error' => ['message' => 'PHP Stream Error: ' . ($err['message'] ?? 'Unknown network failure')]];
    }
    return json_decode($res, true);
}

function extractTextFromParts(array $parts): string {
    $chunks = [];
    foreach ($parts as $part) {
        if (!empty($part['text']) && empty($part['thought'])) {
            $chunks[] = $part['text'];
        }
    }
    return trim(implode("\n", $chunks));
}

// ==============================================================================
// SYSTEM INSTRUCTIONS & FUNCTION DECLARATION
// ==============================================================================
$available_cat_list = implode(', ', array_merge(['All'], getCategories($pdo, $db_connected)));

$system_instruction = "You are the Pyro Electronics NJ Hardware Advisor. Your job is to inspect live refurbished inventory and recommend the best matching options tailored to the customer's exact use case, workload, budget, and requested quantity.\n\n"
    . "WORKFLOW:\n"
    . "1. ALWAYS call `get_available_inventory` first whenever a user asks for recommendations, specs, pricing, or what is in stock.\n"
    . "2. Determine how many products to recommend based on the customer's prompt:\n"
    . "   - If they ask for a specific number (e.g., 'top 3 laptops', '4 options', 'show me everything under $300'), recommend up to that exact count (capped at 6 max).\n"
    . "   - If they ask for a single best pick ('what's the best laptop for...'), recommend 1–2 options (Top Pick + optional Runner-Up).\n"
    . "   - If they are browsing broadly ('what ThinkPads do you have?', 'compare your workstations'), recommend 3–5 strong options.\n"
    . "3. Evaluate the returned hardware specs (CPU generation/cores, RAM capacity, SSD size, GPU, battery health, and condition grade) against their stated use case (e.g., 4K video editing needs high RAM/GPU like M1 Max; office/school work fits 16GB i7 laptops or Tiny PCs; bulk buyers qualify for volume discounts).\n"
    . "4. Explain *why* each recommended unit fits their workload (referencing its actual CPU, RAM, GPU, Grade, and diagnostic notes).\n"
    . "5. Mention current sale pricing if `on_sale` is true, and remind them about the included 1-Year Certified Hardware Warranty and 'Make an Offer' option.\n"
    . "6. NEVER invent products or specs not returned by `get_available_inventory`. If nothing fits their budget, recommend the closest in-stock alternative and suggest using 'Make an Offer'.\n"
    . "7. At the very end of your response, on a new line, output the exact database `id` values of every product you recommended, ordered from best match to last, in this exact format: [RECOMMENDED_IDS: 12, 34, 56]. Do not include any text after this tag.";
    
$tools = [[
    'functionDeclarations' => [[
        'name'        => 'get_available_inventory',
        'description' => 'Queries Pyro Electronics NJ live MySQL database for all currently in-stock refurbished hardware, specs, grades, diagnostic logs, and active sales event prices.',
        'parameters'  => [
            'type'       => 'OBJECT',
            'properties' => [
                'category' => [
                    'type'        => 'STRING',
                    'description' => "Optional category filter ({$available_cat_list}). Default to All if unsure."
                ],
                'max_price' => [
                    'type'        => 'NUMBER',
                    'description' => 'Optional maximum budget in USD.'
                ]
            ]
        ]
    ]]
]];

$contents = [];
foreach (array_slice($history, -6) as $turn) {
    if (!empty($turn['role']) && !empty($turn['text'])) {
        $contents[] = [
            'role'  => $turn['role'] === 'user' ? 'user' : 'model',
            'parts' => [['text' => strip_tags($turn['text'])]]
        ];
    }
}
$contents[] = [
    'role'  => 'user',
    'parts' => [['text' => $user_message]]
];

$payload = [
    'systemInstruction' => ['parts' => [['text' => $system_instruction]]],
    'contents'          => $contents,
    'tools'             => $tools,
    'toolConfig'        => [
        'functionCallingConfig' => ['mode' => 'AUTO']
    ],
    'generationConfig'  => [
        'thinkingConfig' => ['thinkingLevel' => 'LOW']
    ]
];

$response_data = callGemini($endpoint, $payload);

if (!$response_data) {
    $err_msg = 'Sorry, our AI advisor is temporarily offline. Browse our live catalog above or ask a question on any product page!';
    echo json_encode(['reply' => $err_msg, 'reply_raw' => $err_msg]);
    exit;
}

if (isset($response_data['error'])) {
    $api_err = $response_data['error']['message'] ?? 'Unknown Gemini API error';
    error_log('Gemini API Error: ' . $api_err);
    echo json_encode([
        'reply'     => 'API Configuration Error: ' . htmlspecialchars($api_err, ENT_QUOTES, 'UTF-8'),
        'reply_raw' => 'API Configuration Error: ' . $api_err
    ]);
    exit;
}

$candidate        = $response_data['candidates'][0]['content'] ?? [];
$parts            = $candidate['parts'] ?? [];
$matched_products = [];

$function_call = null;
foreach ($parts as $part) {
    if (isset($part['functionCall'])) {
        $function_call = $part['functionCall'];
        break;
    }
}

if ($function_call && $function_call['name'] === 'get_available_inventory') {
    $args       = $function_call['args'] ?? [];
    $live_items = fetchLiveInventoryForAgent($pdo, $db_connected, $args);

    if (empty($live_items)) {
        $live_items = fetchLiveInventoryForAgent($pdo, $db_connected, ['category' => 'All']);
    }

    $contents[] = $candidate;
    $contents[] = [
        'role'  => 'user',
        'parts' => [[
            'functionResponse' => [
                'name'     => 'get_available_inventory',
                'response' => ['items' => $live_items]
            ]
        ]]
    ];

    $payload['contents'] = $contents;
    unset($payload['toolConfig']);

    $final_data = callGemini($endpoint, $payload);
    if (isset($final_data['error'])) {
        $api_err = $final_data['error']['message'] ?? 'Unknown Gemini API error on follow-up';
        echo json_encode([
            'reply'     => 'API Error: ' . htmlspecialchars($api_err, ENT_QUOTES, 'UTF-8'),
            'reply_raw' => 'API Error: ' . $api_err
        ]);
        exit;
    }

    $final_parts = $final_data['candidates'][0]['content']['parts'] ?? [];
    $reply_text  = extractTextFromParts($final_parts) ?: 'Here are the best matches from our current inventory.';

    // Extract [RECOMMENDED_IDS: 12, 34] and remove the tag from the visible reply
    $recommended_ids = [];
    if (preg_match('/\[RECOMMENDED_IDS:\s*([^\]]+)\]/i', $reply_text, $matches)) {
        $recommended_ids = array_map('intval', explode(',', $matches[1]));
        $reply_text      = trim(str_replace($matches[0], '', $reply_text));
    }

    // Index live_items by ID for fast lookup while preserving the AI's ranking order
    $items_by_id = [];
    foreach ($live_items as $item) {
        $items_by_id[intval($item['id'])] = $item;
    }

    foreach ($recommended_ids as $rec_id) {
        if (isset($items_by_id[$rec_id])) {
            $matched_products[] = $items_by_id[$rec_id];
        }
    }
} else {
    $reply_text = extractTextFromParts($parts) ?: 'How can I help you choose the right hardware today?';
}

$formatted_reply = preg_replace('/\*\*(.*?)\*\*/', '<strong class="text-white">$1</strong>', htmlspecialchars($reply_text, ENT_QUOTES, 'UTF-8'));
$formatted_reply = nl2br($formatted_reply);

echo json_encode([
    'reply'     => $formatted_reply,
    'reply_raw' => $reply_text,
    'products'  => array_slice($matched_products, 0, 6)
]);
