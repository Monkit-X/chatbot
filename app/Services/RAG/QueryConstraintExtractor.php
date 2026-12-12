<?php

declare(strict_types=1);

namespace App\Services\RAG;

/**
 * Lightweight pre-retrieval query understanding (< 2ms).
 * Extracts explicit location, project/SKU, item type, and budget constraints
 * and detects underspecified multi-location discovery queries so RAG filters strictly
 * instead of falling back to generic semantic similarity ("property", "buy").
 */
class QueryConstraintExtractor
{
    /** @var array<int, string> */
    private const NON_LOCATION_TAIL_WORDS = [
        'india', 'gcc', 'english', 'hindi', 'detail', 'details', 'general', 'total',
        'advance', 'advance?', 'cash', 'bitcoin', 'cryptocurrency', 'installment',
        'request', 'stock', 'warranty', 'support', 'minutes', 'hours', 'days', 'months',
        'years', 'percentage', 'order', 'terms', 'policy', 'privacy', 'email', 'phone',
    ];

    /**
     * Extract structured search constraints from user question + conversation history.
     *
     * @param array<int, array{role:string, content:string}> $history
     * @param array{
     *   locations: array<int, string>,
     *   major_locations: array<int, string>,
     *   projects: array<int, string>,
     *   location_links: array<string, array<int, string>>
     * } $botCatalog
     * @return array{
     *   locations: array<int, string>,
     *   expanded_locations: array<int, string>,
     *   projects: array<int, string>,
     *   item_types: array<int, string>,
     *   budget: ?string,
     *   is_ambiguous: bool,
     *   clarification_options: array<int, string>,
     *   has_hard_location: bool
     * }
     */
    public static function extract(string $question, array $history = [], array $botCatalog = []): array
    {
        $trimmed = trim($question);
        $low = mb_strtolower($trimmed, 'UTF-8');

        $locations = [];
        $projects = [];
        $itemTypes = [];
        $budget = null;

        $kbKnownLocations = $botCatalog['locations'] ?? [];
        $kbMajorLocations = $botCatalog['major_locations'] ?? [];
        $kbLocationLinks = $botCatalog['location_links'] ?? [];
        $kbProjects = $botCatalog['projects'] ?? [];

        // 1. Match known states & cities from ChunkEntityExtractor geo table
        foreach (ChunkEntityExtractor::getGeoRelations() as $state => $cities) {
            if (ChunkEntityExtractor::containsWholePhrase($low, $state)) {
                $locations[$state] = true;
            }
            foreach ($cities as $city) {
                if (ChunkEntityExtractor::containsWholePhrase($low, $city)) {
                    $locations[$city] = true;
                }
            }
        }

        // 2. Match known locations discovered dynamically in this bot's Knowledge Base
        foreach ($kbKnownLocations as $loc) {
            $locNorm = ChunkEntityExtractor::normalizeToken((string) $loc);
            if ($locNorm !== '' && mb_strlen($locNorm, 'UTF-8') >= 3 && ChunkEntityExtractor::containsWholePhrase($low, $locNorm)) {
                $locations[$locNorm] = true;
            }
        }

        // 3. Fallback preposition-based location phrase extraction for unseen states/cities
        //    e.g., "in Himachal Pradesh", "in Uttarakhand", "near Rishikesh", "at Austin"
        if (empty($locations)) {
            $prepPatterns = [
                '/\b(?:in|at|near|around|across|within)\s+([A-Z][a-zA-Z\-]{2,}(?:\s+[A-Z][a-zA-Z\-]{2,}){0,2})/u',
                '/\b(?:property|properties|projects?|flats?|apartments?|homes?|plots?|land|offices?|listings?|buying|buy|rent)\s+(?:in|at|near|around|for)\s+([a-zA-Z][a-zA-Z\-]{2,}(?:\s+[a-zA-Z][a-zA-Z\-]{2,}){0,2})/iu',
            ];
            foreach ($prepPatterns as $pat) {
                if (preg_match_all($pat, $trimmed, $m)) {
                    foreach ($m[1] as $rawCand) {
                        $cand = ChunkEntityExtractor::normalizeToken($rawCand);
                        // Strip trailing common non-location stop words (e.g. "gurugram today", "noida please")
                        $cand = trim((string) preg_replace('/\b(today|now|please|pls|right|option|options|projects?|propert(?:y|ies)|flats?|apartments?|only)\b/i', '', $cand));
                        $cand = ChunkEntityExtractor::normalizeToken($cand);
                        if ($cand === '' || mb_strlen($cand, 'UTF-8') < 3) {
                            continue;
                        }
                        if (in_array($cand, self::NON_LOCATION_TAIL_WORDS, true)) {
                            continue;
                        }
                        if (preg_match('/^(the|this|that|your|our|any|some|my|best|good|new|cheap|luxury|commercial|residential)$/i', $cand)) {
                            continue;
                        }
                        $locations[$cand] = true;
                    }
                }
            }
        }

        // 4. Inherit location from recent turn ONLY for anaphoric/follow-up queries that don't name a new location
        $isFollowUpNoNewLoc = empty($locations)
            && !empty($history)
            && preg_match('/\b(there|same location|that city|that place|it|its|those|what else|any other|more projects?|more options?|price|cost|size|configuration)\b/i', $low)
            && !preg_match('/\b(?:what about|how about)\s+/i', $low);
        if ($isFollowUpNoNewLoc) {
            for ($i = count($history) - 1; $i >= 0; $i--) {
                $histText = mb_strtolower((string) ($history[$i]['content'] ?? ''), 'UTF-8');
                foreach ($kbKnownLocations as $loc) {
                    $ln = ChunkEntityExtractor::normalizeToken((string) $loc);
                    if ($ln !== '' && ChunkEntityExtractor::containsWholePhrase($histText, $ln)) {
                        $locations[$ln] = true;
                    }
                }
                foreach (ChunkEntityExtractor::getGeoRelations() as $state => $cities) {
                    if (ChunkEntityExtractor::containsWholePhrase($histText, $state)) {
                        $locations[$state] = true;
                    }
                    foreach ($cities as $c) {
                        if (ChunkEntityExtractor::containsWholePhrase($histText, $c)) {
                            $locations[$c] = true;
                        }
                    }
                }
                if (!empty($locations)) {
                    break;
                }
            }
        }

        // 5. Named projects / SKUs from KB catalog or explicit alphanumeric codes
        foreach ($kbProjects as $proj) {
            $pNorm = ChunkEntityExtractor::normalizeToken((string) $proj);
            if ($pNorm !== '' && mb_strlen($pNorm, 'UTF-8') >= 3 && ChunkEntityExtractor::containsWholePhrase($low, $pNorm)) {
                $projects[$pNorm] = true;
            }
        }
        if (preg_match_all('/\b([A-Z]{2,}[A-Za-z]*\-\d+[A-Za-z0-9\-]*)\b/', $trimmed, $skuM)) {
            foreach ($skuM[1] as $sku) {
                $projects[mb_strtolower($sku, 'UTF-8')] = true;
            }
        }

        // 6. Property / item type
        foreach (['residential', 'commercial', 'apartment', 'apartments', 'flat', 'flats', 'villa', 'villas', 'plot', 'plots', 'land', 'office', 'retail', 'bhk'] as $t) {
            if (ChunkEntityExtractor::containsWholePhrase($low, $t)) {
                $itemTypes[$t] = true;
            }
        }

        // 7. Budget constraint
        if (preg_match('/(?:under|below|around|budget|max|upto|up to)?\s*(?:₹|rs\.?|inr|aed|\$)?\s*(\d+(?:\.\d+)?)\s*(cr|crore|lakh|lakhs|m|million|k)\b/i', $trimmed, $bm)) {
            $budget = trim($bm[0]);
        }

        $reqLocations = array_keys($locations);
        $expandedLocations = !empty($reqLocations)
            ? ChunkEntityExtractor::expandLocations($reqLocations, $kbLocationLinks)
            : [];

        // 8. Detect genuinely underspecified multi-location discovery queries
        //    e.g., "I want to buy property" or "suggest me a flat" when KB spans multiple cities and user gave zero location/project/budget
        $isBroadPropertyDiscovery = (bool) preg_match(
            '/\b(?:buy|purchase|invest|rent|lease|suggest|recommend|looking for|need|want|show me|find)\b.*\b(?:property|properties|home|homes|house|houses|flat|flats|apartment|apartments|plot|plots|land|real estate|project|projects)\b/i',
            $low
        );
        $isNotSpecificCompanyQuestion = !preg_match('/\b(about|contact|phone|email|office|address|hour|timing|service|services|policy|privacy|terms|loan|mortgage|cancellation|refund|who|how|process|fee)\b/i', $low);
        $isAmbiguous = empty($reqLocations)
            && empty($projects)
            && $budget === null
            && $isBroadPropertyDiscovery
            && $isNotSpecificCompanyQuestion
            && count($kbMajorLocations) >= 2;

        return [
            'locations' => $reqLocations,
            'expanded_locations' => $expandedLocations,
            'projects' => array_keys($projects),
            'item_types' => array_keys($itemTypes),
            'budget' => $budget,
            'is_ambiguous' => $isAmbiguous,
            'clarification_options' => $isAmbiguous ? array_slice($kbMajorLocations, 0, 10) : [],
            'has_hard_location' => !empty($reqLocations),
        ];
    }
}
