<?php

declare(strict_types=1);

namespace App\Services\RAG;

/**
 * Deterministic, fast entity & location metadata extractor for KB chunks.
 * Runs at ingestion time (for Qdrant structural filtering) and dynamically
 * when indexing legacy chunks for location hierarchy / ambiguity awareness.
 */
class ChunkEntityExtractor
{
    /**
     * Common state <-> city canonical geographic relations used only as fallback
     * alongside associations learned dynamically from the bot's own documents.
     *
     * @var array<string, array<int, string>>
     */
    private const GEO_RELATIONS = [
        'uttarakhand' => ['lansdowne', 'silwar', 'dehradun', 'rishikesh', 'haridwar', 'nainital', 'mussoorie'],
        'uttar pradesh' => ['noida', 'greater noida', 'ghaziabad', 'lucknow', 'kanpur', 'agra', 'varanasi', 'indirapuram'],
        'haryana' => ['gurugram', 'gurgaon', 'faridabad', 'panchkula', 'sohna'],
        'maharashtra' => ['mumbai', 'pune', 'thane', 'navi mumbai', 'nagpur', 'worli', 'hinjawadi', 'mamurdi', 'chembur'],
        'gujarat' => ['dholera', 'ahmedabad', 'surat', 'vadodara', 'gandhinagar'],
        'delhi' => ['new delhi', 'okhla', 'chandni chowk', 'dwarka'],
        'karnataka' => ['bengaluru', 'bangalore', 'mysuru', 'mangaluru'],
        'telangana' => ['hyderabad'],
        'tamil nadu' => ['chennai', 'coimbatore'],
        'west bengal' => ['kolkata'],
        'rajasthan' => ['jaipur', 'udaipur', 'jodhpur'],
        'goa' => ['panaji', 'north goa', 'south goa'],
        'kerala' => ['kochi', 'thiruvananthapuram', 'kozhikode'],
        'himachal pradesh' => ['shimla', 'manali', 'dharamshala', 'kasauli', 'solan'],
        'punjab' => ['chandigarh', 'mohali', 'ludhiana', 'amritsar', 'zirakpur'],
        'uae' => ['dubai', 'abu dhabi', 'sharjah', 'business bay', 'soba hartland', 'sobha siniya island', 'silicon oasis'],
    ];

    /** @var array<string, string> */
    private const CITY_SYNONYMS = [
        'gurgaon' => 'gurugram',
        'gurugram' => 'gurgaon',
        'bangalore' => 'bengaluru',
        'bengaluru' => 'bangalore',
        'bombay' => 'mumbai',
        'up' => 'uttar pradesh',
    ];

    /**
     * Extract structured locations, projects, item types, and parent/child location pairs from one chunk.
     *
     * @return array{
     *   locations: array<int, string>,
     *   projects: array<int, string>,
     *   item_types: array<int, string>,
     *   location_links: array<string, array<int, string>>
     * }
     */
    public static function extractFromChunk(string $chunkText, string $docTitle = '', ?string $section = null): array
    {
        $locations = [];
        $projects = [];
        $itemTypes = [];
        $locationLinks = [];

        $addLoc = static function (string $loc) use (&$locations): void {
            $norm = self::normalizeToken($loc);
            if ($norm !== '' && mb_strlen($norm, 'UTF-8') >= 2 && !preg_match('/^(not listed|price on request|on request|as listed|verify|project|city|location|type|configuration|size|price|name|source|page|section|n\/a|na|india|services)$/i', $norm)) {
                $locations[$norm] = true;
            }
        };

        $linkPair = static function (string $a, string $b) use (&$locationLinks): void {
            $na = self::normalizeToken($a);
            $nb = self::normalizeToken($b);
            if ($na !== '' && $nb !== '' && $na !== $nb) {
                $locationLinks[$na][$nb] = true;
                $locationLinks[$nb][$na] = true;
            }
        };

        // 1. Parse Markdown pipe tables (e.g. | Project | City | Location | Type | ... |)
        $lines = preg_split("/\r\n|\n|\r/", $chunkText) ?: [];
        $colMap = null;
        foreach ($lines as $line) {
            $trim = trim($line);
            if (!str_starts_with($trim, '|')) {
                $colMap = null;
                continue;
            }
            $cells = array_values(array_map('trim', explode('|', trim($trim, "| \t"))));
            if (empty($cells)) {
                continue;
            }
            if (preg_match('/^[-:\s]+$/', implode('', $cells))) {
                continue;
            }
            // Detect table header row
            $lowerCells = array_map(static fn(string $c): string => mb_strtolower($c, 'UTF-8'), $cells);
            $hasGeoHeader = false;
            foreach ($lowerCells as $lc) {
                if (in_array($lc, ['city', 'location', 'state', 'region', 'area', 'country', 'project', 'product', 'type', 'category'], true)) {
                    $hasGeoHeader = true;
                    break;
                }
            }
            if ($hasGeoHeader && $colMap === null) {
                $colMap = [];
                foreach ($lowerCells as $idx => $lc) {
                    $colMap[$lc] = $idx;
                }
                continue;
            }
            if ($colMap !== null) {
                $cityVal = '';
                foreach (['city', 'state', 'region', 'country'] as $ck) {
                    if (isset($colMap[$ck], $cells[$colMap[$ck]])) {
                        $cityVal = $cells[$colMap[$ck]];
                        $addLoc($cityVal);
                    }
                }
                $locVal = '';
                foreach (['location', 'area', 'address'] as $lk) {
                    if (isset($colMap[$lk], $cells[$colMap[$lk]])) {
                        $locVal = $cells[$colMap[$lk]];
                        foreach (preg_split('/\s*[,\/&]\s*/', $locVal) ?: [] as $part) {
                            $addLoc($part);
                            if ($cityVal !== '') {
                                $linkPair($cityVal, $part);
                            }
                        }
                    }
                }
                foreach (['project', 'product', 'plan', 'plan name', 'property'] as $pk) {
                    if (isset($colMap[$pk], $cells[$colMap[$pk]])) {
                        $pNorm = self::normalizeToken($cells[$colMap[$pk]]);
                        if ($pNorm !== '') {
                            $projects[$pNorm] = true;
                        }
                    }
                }
                foreach (['type', 'category'] as $tk) {
                    if (isset($colMap[$tk], $cells[$colMap[$tk]])) {
                        foreach (preg_split('/[\s,\/]+/', mb_strtolower($cells[$colMap[$tk]], 'UTF-8')) ?: [] as $tw) {
                            if (mb_strlen($tw, 'UTF-8') >= 3) {
                                $itemTypes[$tw] = true;
                            }
                        }
                    }
                }
            }
        }

        // 2. Parse "City (State/Region)" patterns e.g. "Lansdowne (Uttarakhand)", "Noida (Uttar Pradesh)", "Dubai (UAE)"
        if (preg_match_all('/\b([A-Z][a-zA-Z\-]{2,}(?:\s+[A-Z][a-zA-Z\-]{2,})?)\s*\(([A-Za-z][a-zA-Z\s\-]{1,30})\)/u', $chunkText, $parenMatches, PREG_SET_ORDER)) {
            foreach ($parenMatches as $pm) {
                $place = trim($pm[1]);
                $parent = trim($pm[2]);
                if (preg_match('/^(BHK|sq\.?\s*ft|as listed|verify|INR|AED|USD|plots?|commercial|residential|key points)/i', $parent)) {
                    continue;
                }
                if (preg_match('/^(?:BHK|E\.g|However|Although)$/i', $place)) {
                    continue;
                }
                $addLoc($place);
                if (!preg_match('/^(Sectors?|3.?4 BHK|2.?3 BHK|1.?4 BHK|land plots)/i', $parent)) {
                    // Split slash/comma parents like "Haryana" or "UP"
                    foreach (preg_split('/\s*[,\/]\s*/', $parent) ?: [] as $pp) {
                        $addLoc($pp);
                        $linkPair($place, $pp);
                    }
                }
            }
        }

        // 3. Parse known geographic cities & states appearing in text/title/section
        $combinedLow = mb_strtolower($chunkText . ' ' . $docTitle . ' ' . ($section ?? ''), 'UTF-8');
        foreach (self::GEO_RELATIONS as $state => $cities) {
            $statePresent = self::containsWholePhrase($combinedLow, $state);
            if ($statePresent) {
                $addLoc($state);
            }
            foreach ($cities as $city) {
                if (self::containsWholePhrase($combinedLow, $city)) {
                    $addLoc($city);
                    $linkPair($state, $city);
                }
            }
        }
        foreach (self::CITY_SYNONYMS as $k => $v) {
            if (isset($locations[$k])) {
                $addLoc($v);
                $linkPair($k, $v);
            }
        }

        // 4. Parse item/property type keywords
        foreach (['residential', 'commercial', 'apartment', 'apartments', 'flat', 'flats', 'villa', 'villas', 'plot', 'plots', 'land', 'office', 'retail', 'shop'] as $typeKw) {
            if (self::containsWholePhrase($combinedLow, $typeKw)) {
                $itemTypes[$typeKw] = true;
            }
        }

        // Link extracted canonical aliases bidirectionally
        $flatLinks = [];
        foreach ($locationLinks as $k => $targets) {
            $flatLinks[$k] = array_keys($targets);
        }

        return [
            'locations' => array_keys($locations),
            'projects' => array_keys($projects),
            'item_types' => array_keys($itemTypes),
            'location_links' => $flatLinks,
        ];
    }

    /**
     * Expand a list of requested locations using KB-learned links + static geo hierarchy + synonyms.
     *
     * @param array<int, string> $requestedLocations
     * @param array<string, array<int, string>> $kbLocationLinks
     * @return array<int, string>
     */
    public static function expandLocations(array $requestedLocations, array $kbLocationLinks = []): array
    {
        $expanded = [];
        $queue = [];
        foreach ($requestedLocations as $loc) {
            $n = self::normalizeToken($loc);
            if ($n !== '' && !isset($expanded[$n])) {
                $expanded[$n] = true;
                $queue[] = $n;
            }
        }

        $maxExpand = 18;
        while (!empty($queue) && count($expanded) < $maxExpand) {
            $cur = array_shift($queue);

            // Synonym expansion (e.g. gurgaon <-> gurugram)
            if (isset(self::CITY_SYNONYMS[$cur])) {
                $syn = self::CITY_SYNONYMS[$cur];
                if (!isset($expanded[$syn])) {
                    $expanded[$syn] = true;
                    $queue[] = $syn;
                }
            }

            // Static state -> child cities ONLY (never expand a specific city like "Noida" upward to all of Uttar Pradesh!)
            if (isset(self::GEO_RELATIONS[$cur])) {
                foreach (self::GEO_RELATIONS[$cur] as $child) {
                    if (!isset($expanded[$child]) && count($expanded) < $maxExpand) {
                        $expanded[$child] = true;
                        $queue[] = $child;
                    }
                }
            }

            // KB-learned state/city/sub-area links (one hop when $cur is a parent/linked region in KB)
            if (isset($kbLocationLinks[$cur])) {
                foreach ($kbLocationLinks[$cur] as $linked) {
                    $nl = self::normalizeToken((string) $linked);
                    // Guard: if querying a city (e.g. "Noida"), avoid expanding up to broad "India" or sibling cities unless $cur is a state or linked sub-area like "Silwar"
                    if ($nl !== '' && !isset($expanded[$nl]) && !self::isStateName($nl) && !self::isDistinctMajorCityConflict($cur, $nl) && count($expanded) < $maxExpand) {
                        $expanded[$nl] = true;
                    }
                }
            }
        }

        return array_keys($expanded);
    }

    public static function containsWholePhrase(string $lowerHaystack, string $phrase): bool
    {
        $phrase = trim(mb_strtolower($phrase, 'UTF-8'));
        if ($phrase === '') {
            return false;
        }
        return (bool) preg_match('/(?<![\p{L}\p{N}])' . preg_quote($phrase, '/') . '(?![\p{L}\p{N}])/u', $lowerHaystack);
    }

    public static function normalizeToken(string $val): string
    {
        $clean = trim(preg_replace('/\s+/', ' ', mb_strtolower($val, 'UTF-8')) ?? '');
        return trim($clean, " \t\n\r\0\x0B.,;:!?*`\"'()[]|");
    }

    private static function isStateName(string $tok): bool
    {
        return isset(self::GEO_RELATIONS[$tok]);
    }

    private static function isDistinctMajorCityConflict(string $requested, string $candidate): bool
    {
        if (isset(self::GEO_RELATIONS[$requested])) {
            return false;
        }
        foreach (self::GEO_RELATIONS as $cities) {
            if (in_array($requested, $cities, true) && in_array($candidate, $cities, true) && $requested !== $candidate) {
                return true;
            }
        }
        return false;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public static function getGeoRelations(): array
    {
        return self::GEO_RELATIONS;
    }
}
