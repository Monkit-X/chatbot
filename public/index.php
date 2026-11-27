<?php

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use App\Database\Database;
use App\Services\BillingService;
use App\Services\SystemSettingsService;

header('Cache-Control: no-cache, no-store, must-revalidate');
header('Pragma: no-cache');
header('Expires: 0');

SystemSettingsService::enforceMaintenance(false, true);

try {
    $htmlFile = __DIR__ . '/index.html';
    if (!file_exists($htmlFile)) {
        echo "Monk IT X AI Platform";
        exit;
    }

    $html = file_get_contents($htmlFile);

    // Fetch dynamic plans from database
    $pdo = Database::getConnection();
    $plans = BillingService::getPlans($pdo);

    if (!empty($plans)) {
        $cardsHtml = '';
        foreach ($plans as $plan) {
            if (empty($plan['is_active'])) {
                continue;
            }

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

        // Overwrite the pricing-grid section in index.html
        $startMarker = '<div class="pricing-grid">';
        $endMarker = '<!-- FAQ Section -->';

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
    }

    echo $html;
} catch (Throwable $e) {
    if (file_exists(__DIR__ . '/index.html')) {
        readfile(__DIR__ . '/index.html');
        exit;
    }
    echo "Monk IT X AI Platform";
}