<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

try {
    $htmlFile = __DIR__ . '/index.html';
    if (!file_exists($htmlFile)) {
        echo "Monk IT X AI Platform — Pricing";
        exit;
    }

    $html = file_get_contents($htmlFile);

    // Fetch dynamic plans from database
    $pdo = Database::getConnection();
    $plans = BillingService::getPlans($pdo);

    if (!empty($plans)) {
        $activePlans = array_values(array_filter($plans, static fn(array $p): bool => !empty($p['is_active'])));

        if (!empty($activePlans)) {
            // 1. Build Pricing Cards HTML
            $cardsHtml = '';
            foreach ($activePlans as $plan) {
                $rawPrice = (float) ($plan['price_inr'] ?? 0);
                $isFree = $rawPrice === 0.0 || ($plan['slug'] ?? '') === 'free';
                $displayPrice = $isFree ? '0' : number_format($rawPrice);
                $isFeatured = in_array($plan['slug'] ?? '', ['pro', 'growth'], true);

                $limitBullets = [
                    $plan['max_agents'] === -1 ? 'Unlimited AI Agents' : ($plan['max_agents'] . ' AI Agent' . ($plan['max_agents'] === 1 ? '' : 's')),
                    $plan['monthly_messages_quota'] === -1 ? 'Unlimited Messages / month' : (number_format($plan['monthly_messages_quota']) . ' Messages / month'),
                    $plan['max_team_members'] === -1 ? 'Unlimited Team Members' : ($plan['max_team_members'] . ' Team Member' . ($plan['max_team_members'] === 1 ? '' : 's')),
                    $plan['kb_storage_limit_mb'] === -1 ? 'Unlimited Knowledge Storage' : ($plan['kb_storage_limit_mb'] >= 1024 ? (($plan['kb_storage_limit_mb'] / 1024) . ' GB Knowledge Storage') : ($plan['kb_storage_limit_mb'] . ' MB Knowledge Storage'))
                ];

                $rawFeatures = $plan['features'] ?? [];
                if (is_string($rawFeatures)) {
                    $rawFeatures = json_decode($rawFeatures, true) ?: [];
                }

                $displayFeatures = $limitBullets;
                if (is_array($rawFeatures)) {
                    foreach ($rawFeatures as $f) {
                        $fStr = trim((string) $f);
                        if ($fStr === '') continue;
                        $fLower = strtolower($fStr);
                        if (str_contains($fLower, 'agent') || str_contains($fLower, 'message') || str_contains($fLower, 'storage') || str_contains($fLower, 'team member')) {
                            continue;
                        }
                        $displayFeatures[] = $fStr;
                    }
                }

                $featuresListHtml = '';
                foreach ($displayFeatures as $feat) {
                    $featuresListHtml .= '
                            <li><span class="check-icon" aria-hidden="true"><svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span> ' . htmlspecialchars($feat, ENT_QUOTES, 'UTF-8') . '</li>';
                }

                $featuredRibbon = $isFeatured ? '
                    <span class="featured-ribbon">Most Popular</span>' : '';
                $btnClass = $isFeatured ? 'btn btn-primary choose-plan-btn' : 'btn btn-outline choose-plan-btn';
                $btnText = $isFree ? 'Get Started Free' : 'Choose ' . htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8');
                $planSlug = htmlspecialchars($plan['slug'] ?? 'free', ENT_QUOTES, 'UTF-8');

                $cardsHtml .= '
                <!-- ' . htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8') . ' Plan -->
                <div class="pricing-card' . ($isFeatured ? ' featured' : '') . '">' . $featuredRibbon . '
                    <div>
                        <div class="pricing-header">
                            <h3>' . htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8') . '</h3>
                            <p>' . htmlspecialchars($plan['description'] ?? '', ENT_QUOTES, 'UTF-8') . '</p>
                        </div>
                        <div class="price-tag">
                            <span class="price-currency">₹</span>
                            <span class="price-amount" id="price' . ucfirst($planSlug) . '">' . $displayPrice . '</span>
                            <span class="price-period price-period-text">/month</span>
                        </div>
                        <ul class="pricing-features">' . $featuresListHtml . '
                        </ul>
                    </div>
                    <a href="/signup/?plan=' . urlencode($planSlug) . '&cycle=monthly" class="' . $btnClass . '" data-plan="' . $planSlug . '">' . $btnText . '</a>
                </div>';
            }

            // Replace pricing-grid
            $startMarker = '<div class="pricing-grid">';
            $endMarker = '<!-- Plan Comparison Table -->';
            $startPos = strpos($html, $startMarker);
            $endPos = strpos($html, $endMarker);

            if ($startPos !== false && $endPos !== false && $endPos > $startPos) {
                $before = substr($html, 0, $startPos);
                $after = substr($html, $endPos);

                $newPricingBlock = '<div class="pricing-grid">' . $cardsHtml . '
            </div>
        </div>
    </section>

    ';
                $html = $before . $newPricingBlock . $after;
            }

            // 2. Build Dynamic Comparison Table
            $tableHeadTh = '';
            foreach ($activePlans as $plan) {
                $isFeatured = in_array($plan['slug'] ?? '', ['pro', 'growth'], true);
                $style = $isFeatured ? 'padding:18px 20px; font-weight:700; color:var(--brand-primary); background:#faf5ff;' : 'padding:18px 20px; font-weight:700; color:var(--text-main);';
                $tableHeadTh .= '
                            <th style="' . $style . '">' . htmlspecialchars($plan['name'], ENT_QUOTES, 'UTF-8') . '</th>';
            }

            $checkSvg = '<span style="color:#10b981; display:inline-flex; align-items:center; justify-content:center;" aria-hidden="true"><svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><path d="M20 6 9 17l-5-5"/></svg></span>';
            $dashText = '—';

            $rows = [
                [
                    'title' => 'Active AI Agents',
                    'fn' => static fn(array $p): string => $p['max_agents'] < 0 ? 'Unlimited' : (string) $p['max_agents'],
                ],
                [
                    'title' => 'Monthly Messages',
                    'fn' => static fn(array $p): string => $p['monthly_messages_quota'] < 0 ? 'Unlimited' : number_format($p['monthly_messages_quota']),
                ],
                [
                    'title' => 'Team Members',
                    'fn' => static fn(array $p): string => $p['max_team_members'] < 0 ? 'Unlimited' : (string) $p['max_team_members'],
                ],
                [
                    'title' => 'Knowledge Vector Storage',
                    'fn' => static fn(array $p): string => $p['kb_storage_limit_mb'] < 0 ? 'Unlimited' : ($p['kb_storage_limit_mb'] >= 1024 ? (($p['kb_storage_limit_mb'] / 1024) . ' GB') : ($p['kb_storage_limit_mb'] . ' MB')),
                ],
                [
                    'title' => 'Vector RAG Search',
                    'fn' => static fn(array $p): string => $checkSvg,
                ],
                [
                    'title' => 'Domain Whitelisting',
                    'fn' => static fn(array $p): string => $checkSvg,
                ],
                [
                    'title' => 'Lead Qualification CRM',
                    'fn' => static fn(array $p): string => ($p['flags']['lead_crm'] ?? false) ? $checkSvg : $dashText,
                ],
                [
                    'title' => 'Automations & Business Hours',
                    'fn' => static fn(array $p): string => ($p['flags']['automations'] ?? false) ? $checkSvg : $dashText,
                ],
                [
                    'title' => 'REST API & Webhooks',
                    'fn' => static fn(array $p): string => (($p['flags']['webhooks'] ?? false) || ($p['flags']['api_access'] ?? false)) ? $checkSvg : $dashText,
                ],
                [
                    'title' => 'Custom Branding',
                    'fn' => static fn(array $p): string => ($p['flags']['custom_branding'] ?? false) ? $checkSvg : $dashText,
                ],
                [
                    'title' => 'Support Level',
                    'fn' => static function(array $p): string {
                        $price = (float) ($p['price_inr'] ?? 0);
                        if ($price === 0.0) return 'Community';
                        if ($price < 2000.0) return 'Standard Support';
                        if ($price < 5000.0) return 'Priority Email Support';
                        return '24/7 Dedicated SLA';
                    },
                ],
            ];

            $tbodyRowsHtml = '';
            $totalRows = count($rows);
            foreach ($rows as $idx => $rowDef) {
                $isLast = ($idx === $totalRows - 1);
                $trBorder = $isLast ? '' : 'border-bottom:1px solid var(--border-subtle);';
                $tbodyRowsHtml .= '
                        <tr style="' . $trBorder . '">
                            <td style="padding:16px 24px; font-weight:600;">' . htmlspecialchars($rowDef['title'], ENT_QUOTES, 'UTF-8') . '</td>';

                foreach ($activePlans as $plan) {
                    $isFeatured = in_array($plan['slug'] ?? '', ['pro', 'growth'], true);
                    $cellBg = $isFeatured ? ' background:#faf5ff;' : '';
                    $val = ($rowDef['fn'])($plan);
                    $tbodyRowsHtml .= '
                            <td style="padding:16px 20px;' . $cellBg . '">' . $val . '</td>';
                }

                $tbodyRowsHtml .= '
                        </tr>';
            }

            $tableMarkerStart = '<div style="background:#ffffff; border-radius:var(--radius-lg); border:1px solid var(--border-light); overflow-x:auto;">';
            $tableMarkerEnd = '<!-- Global Footer -->';
            $tStart = strpos($html, $tableMarkerStart);
            $tEnd = strpos($html, $tableMarkerEnd);

            if ($tStart !== false && $tEnd !== false && $tEnd > $tStart) {
                $bBefore = substr($html, 0, $tStart);
                $bAfter = substr($html, $tEnd);

                $newTableHtml = '<div style="background:#ffffff; border-radius:var(--radius-lg); border:1px solid var(--border-light); overflow-x:auto;">
                <table style="width:100%; border-collapse:collapse; text-align:left; font-size:14px;">
                    <thead>
                        <tr style="border-bottom:1px solid var(--border-light); background:#f8fafc;">
                            <th style="padding:18px 24px; font-weight:700; color:var(--text-main);">Features</th>' . $tableHeadTh . '
                        </tr>
                    </thead>
                    <tbody>' . $tbodyRowsHtml . '
                    </tbody>
                </table>
            </div>
        </div>
    </section>

    ';
                $html = $bBefore . $newTableHtml . $bAfter;
            }
        }
    }

    echo $html;
} catch (Throwable $e) {
    if (file_exists(__DIR__ . '/index.html')) {
        readfile(__DIR__ . '/index.html');
        exit;
    }
    echo "Monk IT X AI Platform — Pricing";
}

