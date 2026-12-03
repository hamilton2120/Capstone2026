<?php
require __DIR__ . '/db.php';

$store_settings = getStoreSettings($pdo, $db_connected);
$cart_count     = isset($_SESSION['cart']) ? array_sum($_SESSION['cart']) : 0;
?>
<!DOCTYPE html>
<html lang="en" class="bg-black text-zinc-100 font-sans">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Store Policies, Warranty & Returns • Pyro Electronics NJ</title>
    <script src="https://cdn.tailwindcss.com"></script>
</head>
<body class="min-h-screen bg-black text-zinc-100 flex flex-col selection:bg-orange-500 selection:text-black">

    <!-- TIME AWAY BANNER -->
    <?php if (($store_settings['time_away_enabled'] ?? '0') === '1'): ?>
        <div class="bg-amber-500 text-black text-xs font-bold py-2 px-4 text-center">
            ⏸ STORE TIME AWAY NOTICE: <?= htmlspecialchars($store_settings['time_away_message']) ?>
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
                <?php if (isset($_SESSION['user'])): ?>
                    <?php if ($_SESSION['user']['role'] === 'admin'): ?>
                        <a href="admin.php" class="text-xs font-semibold text-orange-400 hover:underline">Admin Portal</a>
                    <?php endif; ?>
                    <a href="profile.php" class="text-xs font-medium text-zinc-300 hover:text-orange-400 transition">My Profile</a>
                <?php else: ?>
                    <a href="login.php" class="text-xs font-medium text-zinc-300 hover:text-orange-400 transition">Sign In / Register</a>
                <?php endif; ?>

                <a href="index.php?cart=open" class="relative flex items-center gap-2 px-3.5 py-2 rounded-lg bg-orange-500/10 hover:bg-orange-500/20 text-orange-500 border border-orange-500/30 transition text-xs font-bold">
                    Cart (<?= $cart_count ?>)
                </a>
            </div>
        </div>
    </header>

    <!-- MAIN POLICIES CONTENT -->
    <main class="flex-1 max-w-4xl w-full mx-auto px-4 sm:px-6 lg:px-8 py-10 space-y-6">

        <div class="flex items-center justify-between border-b border-zinc-800 pb-4">
            <div>
                <span class="text-xs font-mono uppercase tracking-wider text-orange-400">Buyer Protection & Terms</span>
                <h1 class="text-2xl sm:text-3xl font-extrabold text-white mt-1">Store Policies, Warranty & Returns</h1>
            </div>
            <a href="index.php" class="px-3.5 py-2 rounded-lg text-xs font-semibold bg-zinc-900 hover:bg-zinc-800 text-zinc-200 border border-zinc-800 transition">
                ← Back to Inventory
            </a>
        </div>

        <!-- 1. Warranty Policy -->
        <section class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-3">
            <div class="flex items-center justify-between">
                <h2 class="text-base font-bold text-orange-400">1. 1-Year Certified Hardware Warranty</h2>
                <span class="text-[11px] font-mono text-emerald-400 bg-emerald-950/50 border border-emerald-800/60 px-2.5 py-0.5 rounded-full">INCLUDED FREE</span>
            </div>
            <p class="text-xs sm:text-sm text-zinc-300 leading-relaxed">
                Every refurbished laptop, desktop, monitor, and discrete component sold by Pyro Electronics NJ includes a comprehensive <strong>1-Year Hardware Warranty</strong> starting from the date of delivery.
            </p>
            <ul class="text-xs text-zinc-400 space-y-1.5 list-disc pl-5">
                <li><strong>Covered:</strong> Motherboard failures, display/backlight defects, SSD/RAM faults, power delivery issues, and thermal system failures under normal operation.</li>
                <li><strong>Not Covered:</strong> Accidental drops, cracked panels post-delivery, liquid spills, unauthorized BIOS/firmware flashing, or physical tampering with OEM serial tags.</li>
                <li><strong>Resolution:</strong> At our bench discretion, we will repair the unit, replace it with an identical or higher-spec model, or issue a full refund.</li>
            </ul>
        </section>

        <!-- 2. Return & RMA Policy -->
        <section class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-3">
            <h2 class="text-base font-bold text-orange-400">2. 30-Day Return & RMA Policy</h2>
            <p class="text-xs sm:text-sm text-zinc-300 leading-relaxed">
                Orders may be returned within <strong>30 calendar days</strong> of delivery by opening an RMA ticket from your <a href="profile.php?tab=orders" class="text-orange-400 underline">Account Profile</a>.
            </p>
            <ul class="text-xs text-zinc-400 space-y-1.5 list-disc pl-5">
                <li><strong>Defective / DOA Items:</strong> We provide a prepaid insured return shipping label and issue a 100% refund or direct replacement upon bench verification.</li>
                <li><strong>Non-Defective / Remorse Returns:</strong> Items returned in original tested condition with all included chargers, stands, and accessories receive a full refund minus original outbound shipping costs (if applicable).</li>
                <li><strong>Serial Verification:</strong> All returned hardware must match the recorded OEM serial number and internal component configuration logged during our 42-point inspection.</li>
            </ul>
        </section>

        <!-- 3. Condition Grading Standards -->
        <section class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-3">
            <h2 class="text-base font-bold text-orange-400">3. Cosmetic Condition Grading Standards</h2>
            <div class="grid grid-cols-1 sm:grid-cols-3 gap-3 text-xs pt-1">
                <div class="bg-black p-4 rounded-xl border border-zinc-800 space-y-1">
                    <div class="font-bold text-white">Grade A (Mint / Prime)</div>
                    <p class="text-zinc-400">Near-new cosmetic appearance. Zero screen scratches or dead pixels. Minimal to no chassis wear. Battery health ≥ 85%.</p>
                </div>
                <div class="bg-black p-4 rounded-xl border border-zinc-800 space-y-1">
                    <div class="font-bold text-white">Grade B+ (Light Wear)</div>
                    <p class="text-zinc-400">Light surface scuffs on outer lid or base. Clean keyboard/palmrest and flawless display panel. 100% bench tested.</p>
                </div>
                <div class="bg-black p-4 rounded-xl border border-zinc-800 space-y-1">
                    <div class="font-bold text-white">Grade B (Standard Refurb)</div>
                    <p class="text-zinc-400">Visible cosmetic scratches, minor dings, or keyboard shine from enterprise deployment. Fully functional and stress-tested.</p>
                </div>
            </div>
        </section>

        <!-- 4. Shipping & Handling -->
        <section class="bg-zinc-950 border border-zinc-800 rounded-2xl p-6 space-y-3">
            <h2 class="text-base font-bold text-orange-400">4. Insured Shipping & Dispatch</h2>
            <p class="text-xs sm:text-sm text-zinc-300 leading-relaxed">
                All orders are packed in anti-static, high-density foam enclosures and dispatched within <strong>1 business day</strong> from Northern New Jersey via insured UPS Ground or USPS Priority Mail. Orders totaling <strong>$250 or more</strong> ship free with signature confirmation included.
            </p>
        </section>

    </main>

</body>
</html>