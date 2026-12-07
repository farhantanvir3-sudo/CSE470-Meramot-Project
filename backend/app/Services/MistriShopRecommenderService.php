<?php

namespace App\Services;

use App\Models\RepairShop;

/**
 * Queries verified, active RepairShop storefronts & their active services
 * and ranks the best workshops for a user's device, issue, and distance.
 */
class MistriShopRecommenderService
{
    /**
     * Extract an explicitly mentioned Bangladesh neighborhood or city from user chat text.
     * Bare "Dhaka" is intentionally omitted as an exact coordinate pin so Dhaka users
     * are still asked for GPS permission or their specific neighborhood.
     *
     * @return array{area: string, city: string, lat: float, lng: float}|null
     */
    public function extractLocationFromText(string $text): ?array
    {
        $clean = trim($text);
        if ($clean === '') {
            return null;
        }

        $areaMap = [
            'mirpur' => ['Mirpur', 'Dhaka'],
            'মিরপুর' => ['Mirpur', 'Dhaka'],
            'uttara' => ['Uttara', 'Dhaka'],
            'উত্তরা' => ['Uttara', 'Dhaka'],
            'dhanmondi' => ['Dhanmondi', 'Dhaka'],
            'ধানমন্ডি' => ['Dhanmondi', 'Dhaka'],
            'gulshan' => ['Gulshan', 'Dhaka'],
            'গুলশান' => ['Gulshan', 'Dhaka'],
            'banani' => ['Banani', 'Dhaka'],
            'বনানী' => ['Banani', 'Dhaka'],
            'bashundhara' => ['Bashundhara', 'Dhaka'],
            'বসুন্ধরা' => ['Bashundhara', 'Dhaka'],
            'mohammadpur' => ['Mohammadpur', 'Dhaka'],
            'মোহাম্মদপুর' => ['Mohammadpur', 'Dhaka'],
            'farmgate' => ['Farmgate', 'Dhaka'],
            'ফার্মগেট' => ['Farmgate', 'Dhaka'],
            'tejgaon' => ['Tejgaon', 'Dhaka'],
            'তেজগাঁও' => ['Tejgaon', 'Dhaka'],
            'mohakhali' => ['Mohakhali', 'Dhaka'],
            'মহাখালী' => ['Mohakhali', 'Dhaka'],
            'badda' => ['Badda', 'Dhaka'],
            'বাড্ডা' => ['Badda', 'Dhaka'],
            'rampura' => ['Rampura', 'Dhaka'],
            'রামপুরা' => ['Rampura', 'Dhaka'],
            'new market' => ['New Market', 'Dhaka'],
            'নিউ মার্কেট' => ['New Market', 'Dhaka'],
            'motijheel' => ['Motijheel', 'Dhaka'],
            'মতিঝিল' => ['Motijheel', 'Dhaka'],
            'wari' => ['Wari', 'Dhaka'],
            'ওয়ারী' => ['Wari', 'Dhaka'],
            'panthapath' => ['Panthapath', 'Dhaka'],
            'পান্থপথ' => ['Panthapath', 'Dhaka'],
            'shahbag' => ['Shahbag', 'Dhaka'],
            'শাহবাগ' => ['Shahbag', 'Dhaka'],
            'khilgaon' => ['Khilgaon', 'Dhaka'],
            'খিলগাঁও' => ['Khilgaon', 'Dhaka'],
            'malibagh' => ['Malibagh', 'Dhaka'],
            'মালিবাগ' => ['Malibagh', 'Dhaka'],
            'banasree' => ['Banasree', 'Dhaka'],
            'বনশ্রী' => ['Banasree', 'Dhaka'],
            'hatirpool' => ['Hatirpool', 'Dhaka'],
            'হাতিরপুল' => ['Hatirpool', 'Dhaka'],
            'kalabagan' => ['Kalabagan', 'Dhaka'],
            'tongi' => ['Tongi', 'Gazipur'],
            'টঙ্গী' => ['Tongi', 'Gazipur'],
            'gazipur' => ['Gazipur', 'Gazipur'],
            'গাজীপুর' => ['Gazipur', 'Gazipur'],
            'narayanganj' => ['Narayanganj', 'Narayanganj'],
            'নারায়ণগঞ্জ' => ['Narayanganj', 'Narayanganj'],
            'agrabad' => ['Agrabad', 'Chattogram'],
            'আগ্রাবাদ' => ['Agrabad', 'Chattogram'],
            'chattogram' => ['Chattogram', 'Chattogram'],
            'chittagong' => ['Chattogram', 'Chattogram'],
            'চট্টগ্রাম' => ['Chattogram', 'Chattogram'],
            'চিটাগাং' => ['Chattogram', 'Chattogram'],
            'sylhet' => ['Sylhet', 'Sylhet'],
            'সিলেট' => ['Sylhet', 'Sylhet'],
            'rajshahi' => ['Rajshahi', 'Rajshahi'],
            'রাজশাহী' => ['Rajshahi', 'Rajshahi'],
            'khulna' => ['Khulna', 'Khulna'],
            'খুলনা' => ['Khulna', 'Khulna'],
            'cumilla' => ['Cumilla', 'Cumilla'],
            'কুমিল্লা' => ['Cumilla', 'Cumilla'],
            'rangpur' => ['Rangpur', 'Rangpur'],
            'রংপুর' => ['Rangpur', 'Rangpur'],
            'barishal' => ['Barishal', 'Barishal'],
            'বরিশাল' => ['Barishal', 'Barishal'],
            'jashore' => ['Jashore', 'Jashore'],
            'যশোর' => ['Jashore', 'Jashore'],
            'mymensingh' => ['Mymensingh', 'Mymensingh'],
            'ময়মনসিংহ' => ['Mymensingh', 'Mymensingh'],
            'bogura' => ['Bogura', 'Bogura'],
            'বগুড়া' => ['Bogura', 'Bogura'],
        ];

        $lower = mb_strtolower($clean);
        foreach ($areaMap as $needle => [$area, $city]) {
            $isAscii = preg_match('/^[a-z0-9\s]+$/', $needle) === 1;
            $matched = $isAscii
                ? (preg_match('/\b' . preg_quote($needle, '/') . '\b/iu', $lower) === 1)
                : str_contains($clean, $needle);
            if ($matched) {
                $coords = GeolocationService::getAreaCoordinates($area) ?? GeolocationService::getAreaCoordinates($city);
                if (is_array($coords)) {
                    return [
                        'area' => $area,
                        'city' => $city,
                        'lat' => (float) $coords['lat'],
                        'lng' => (float) $coords['lng'],
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Recommend top workshops from the database ordered by combined distance (when user
     * location is known), device specialty, service catalog match, and rating.
     *
     * @return array<int, array<string, mixed>>
     */
    public function recommend(
        string $deviceCategory,
        string $issueCategory,
        string $symptomsText,
        ?float $userLat = null,
        ?float $userLng = null,
        ?string $userArea = null,
        ?string $userCity = null,
        int $limit = 3
    ): array {
        $hasExactCoords = $userLat !== null && $userLng !== null;
        $normCity = strtolower(trim((string) $userCity));
        $normArea = strtolower(trim((string) $userArea));

        $areaLookup = null;
        if (!$hasExactCoords && ($normArea !== '' || ($normCity !== '' && $normCity !== 'dhaka'))) {
            if ($normArea !== '') {
                $areaLookup = GeolocationService::getAreaCoordinates((string) $userArea);
            }
            if ($areaLookup === null && $normCity !== '' && $normCity !== 'dhaka') {
                $areaLookup = GeolocationService::getAreaCoordinates((string) $userCity);
            }
        }

        $refLat = $hasExactCoords ? $userLat : (isset($areaLookup['lat']) ? (float) $areaLookup['lat'] : null);
        $refLng = $hasExactCoords ? $userLng : (isset($areaLookup['lng']) ? (float) $areaLookup['lng'] : null);
        $hasReferenceCoords = $refLat !== null && $refLng !== null;

        $shops = RepairShop::where('is_active', true)
            ->where('is_public', true)
            ->with(['services' => fn ($q) => $q->where('is_active', true), 'vendorProfile'])
            ->get()
            ->filter(fn (RepairShop $shop) => !$shop->isPureSparePartsWholesaler());

        if ($shops->isEmpty()) {
            return [];
        }

        $deviceKeywords = $this->deviceKeywords($deviceCategory, $symptomsText);
        $issueKeywords = $this->issueKeywords($issueCategory, $symptomsText);

        $scored = [];
        foreach ($shops as $shop) {
            $shopLat = $shop->latitude !== null ? (float) $shop->latitude : null;
            $shopLng = $shop->longitude !== null ? (float) $shop->longitude : null;
            $distanceKm = ($hasReferenceCoords && $shopLat !== null && $shopLng !== null)
                ? round($this->haversineKm($refLat, $refLng, $shopLat, $shopLng), 1)
                : null;

            $score = 0.0;
            $reasons = [];

            // 1. Proximity & explicit user city/area match (only when user location is provided)
            if ($distanceKm !== null) {
                $score += max(0.0, 45.0 - min(45.0, $distanceKm * 2.2));
                if ($distanceKm <= 4.0) {
                    $areaLabel = trim((string) ($userArea ?: $userCity));
                    $reasons[] = $hasExactCoords
                        ? "{$distanceKm} km away"
                        : ($areaLabel !== '' ? "~{$distanceKm} km from {$areaLabel}" : "~{$distanceKm} km away");
                }
            } elseif ($hasReferenceCoords) {
                $score -= 5.0;
            }

            $shopCity = strtolower(trim((string) $shop->city));
            $shopArea = strtolower(trim((string) $shop->area));
            if ($normCity !== '' && $shopCity !== '') {
                if ($shopCity === $normCity) {
                    $score += 10.0;
                } else {
                    $score -= 18.0;
                }
            }
            if ($normArea !== '' && $shopArea !== '' && str_contains($shopArea, $normArea)) {
                $score += 12.0;
            }

            // 2. Workshop specialty & device match
            $shopBlob = strtolower(implode(' ', array_filter([
                $shop->name,
                $shop->description,
                is_array($shop->categories) ? implode(' ', $shop->categories) : '',
                is_array($shop->specialties) ? implode(' ', $shop->specialties) : '',
            ])));

            $deviceHits = 0;
            foreach ($deviceKeywords as $kw) {
                if (str_contains($shopBlob, $kw)) {
                    $deviceHits++;
                }
            }
            if ($deviceHits > 0) {
                $score += min(24.0, 12.0 + ($deviceHits - 1) * 4.0);
                $reasons[] = 'Matches ' . ($deviceCategory ?: 'device') . ' specialty';
            }

            // 3. Matching active workshop service for the reported issue
            $bestServiceName = null;
            $bestServicePrice = null;
            $bestServiceScore = 0.0;

            foreach ($shop->services as $service) {
                $svcScore = 0.0;
                $svcIssue = strtolower((string) ($service->issue_category ?? ''));
                $svcDevice = strtolower((string) ($service->device_type ?? ''));
                $svcBlob = strtolower(implode(' ', array_filter([
                    $service->name,
                    $service->short_description,
                    $service->description,
                    $svcIssue,
                    $svcDevice,
                ])));

                if ($issueCategory !== '' && $svcIssue !== '' && str_contains($svcIssue, strtolower(explode(' ', $issueCategory)[0]))) {
                    $svcScore += 18.0;
                }
                foreach ($issueKeywords as $ikw) {
                    if (str_contains($svcBlob, $ikw)) {
                        $svcScore += 7.0;
                    }
                }
                foreach ($deviceKeywords as $dkw) {
                    if (str_contains($svcBlob, $dkw)) {
                        $svcScore += 5.0;
                    }
                }

                if ($svcScore > $bestServiceScore) {
                    $bestServiceScore = $svcScore;
                    $bestServiceName = (string) $service->name;
                    $bestServicePrice = ($service->deal_enabled && $service->deal_price)
                        ? (float) $service->deal_price
                        : ($service->base_price !== null ? (float) $service->base_price : null);
                }
            }

            if ($bestServiceScore > 0.0 && $bestServiceName !== null) {
                $score += min(35.0, $bestServiceScore);
                $reasons[] = "Offers {$bestServiceName}";
            } else {
                // Check shop-level issue keyword match even if no specific service row matched
                $shopIssueHits = 0;
                foreach ($issueKeywords as $ikw) {
                    if (str_contains($shopBlob, $ikw)) {
                        $shopIssueHits++;
                    }
                }
                if ($shopIssueHits > 0) {
                    $score += min(16.0, $shopIssueHits * 6.0);
                }
            }

            // 4. Reputation & fulfillment convenience
            $rating = (float) ($shop->rating ?? 0);
            $reviewCount = (int) ($shop->review_count ?? 0);
            $score += min(18.0, $rating * 3.5);
            $score += min(6.0, $reviewCount * 0.2);

            $supportsPickup = $shop->supportsCourierPickup();
            if ($supportsPickup) {
                $score += 3.0;
            }
            if ($shop->has_voucher) {
                $score += 2.0;
            }

            if (empty($reasons)) {
                $reasons[] = $rating > 0
                    ? number_format($rating, 1) . '★ verified workshop'
                    : ($shop->area || $shop->city
                        ? 'Verified workshop in ' . ($shop->area ?: $shop->city)
                        : 'Verified workshop');
            }

            $scored[] = [
                '_score' => $score,
                'id' => (int) $shop->id,
                'name' => (string) $shop->name,
                'slug' => (string) $shop->slug,
                'area' => (string) ($shop->area ?? ''),
                'city' => (string) ($shop->city ?? ''),
                'public_address' => $shop->public_address,
                'rating' => round($rating, 1),
                'review_count' => $reviewCount,
                'distance_km' => $distanceKm,
                'distance_estimated' => ($distanceKm !== null && !$hasExactCoords),
                'matched_service' => $bestServiceName,
                'matched_price' => $bestServicePrice,
                'supports_pickup' => $supportsPickup,
                'has_voucher' => (bool) $shop->has_voucher,
                'reason' => implode(' • ', array_slice($reasons, 0, 2)),
            ];
        }

        usort($scored, function (array $a, array $b) {
            $cmp = $b['_score'] <=> $a['_score'];
            if ($cmp !== 0) {
                return $cmp;
            }
            if ($a['distance_km'] !== null || $b['distance_km'] !== null) {
                return ($a['distance_km'] ?? 9999.0) <=> ($b['distance_km'] ?? 9999.0);
            }
            return ($b['rating'] <=> $a['rating']) ?: ($b['review_count'] <=> $a['review_count']);
        });

        return array_map(function (array $row) {
            unset($row['_score']);
            return $row;
        }, array_slice($scored, 0, max(1, $limit)));
    }

    private function haversineKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earthKm * (2 * atan2(sqrt($a), sqrt(1 - $a)));
    }

    /**
     * @return string[]
     */
    private function deviceKeywords(string $deviceCategory, string $symptomsText): array
    {
        $blob = strtolower($deviceCategory . ' ' . $symptomsText);
        $keywords = [];

        $groups = [
            ['laptop', 'macbook', 'thinkpad', 'notebook', 'ultrabook', 'pc', 'xps', 'elitebook', 'pavilion'],
            ['phone', 'mobile', 'smartphone', 'iphone', 'galaxy', 'pixel', 'redmi', 'xiaomi', 'oneplus', 'oppo', 'vivo', 'realme'],
            ['tablet', 'ipad', 'tab'],
            ['apple', 'macbook', 'iphone', 'ipad', 'airpods'],
            ['console', 'playstation', 'ps5', 'ps4', 'xbox', 'nintendo', 'switch'],
            ['watch', 'smartwatch', 'audio', 'earbuds', 'airpods', 'headphone', 'speaker'],
            ['monitor', 'tv', 'display'],
            ['camera', 'dslr', 'lens'],
        ];

        foreach ($groups as $grp) {
            foreach ($grp as $term) {
                if (str_contains($blob, $term)) {
                    $keywords = array_merge($keywords, $grp);
                    break;
                }
            }
        }

        return array_values(array_unique($keywords));
    }

    /**
     * @return string[]
     */
    private function issueKeywords(string $issueCategory, string $symptomsText): array
    {
        $blob = strtolower($issueCategory . ' ' . $symptomsText);
        $keywords = [];

        $groups = [
            ['screen', 'display', 'oled', 'lcd', 'glass', 'touch', 'crack', 'flicker', 'flex', 'backlight', 'green line', 'bhengeche'],
            ['battery', 'charging', 'charge', 'port', 'usb-c', 'power', 'drain', 'pmic', 'swollen'],
            ['water', 'liquid', 'spill', 'pani', 'ultrasonic', 'corrosion', 'wet'],
            ['overheat', 'heat', 'thermal', 'fan', 'garam', 'paste', 'cooling', 'shut'],
            ['keyboard', 'key', 'trackpad', 'touchpad', 'hinge'],
            ['speaker', 'mic', 'audio', 'sound', 'awaz'],
            ['camera', 'lens', 'face id', 'focus'],
            ['software', 'os', 'windows', 'macos', 'bios', 'boot', 'data', 'ssd', 'recovery'],
            ['motherboard', 'board', 'ic', 'short', 'microsoldering', 'logic board'],
        ];

        foreach ($groups as $grp) {
            foreach ($grp as $term) {
                if (str_contains($blob, $term)) {
                    $keywords = array_merge($keywords, $grp);
                    break;
                }
            }
        }

        return array_values(array_unique($keywords));
    }
}
