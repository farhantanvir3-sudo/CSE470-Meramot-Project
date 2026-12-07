<?php

namespace App\Services;

use App\Models\SparePartListing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-source gadget specification, release year, and compatible part lookup service.
 * Combines curated GSMArena & Notebookcheck benchmarks, open HTTP 200 public APIs
 * (iFixit REST API v2.0, Wikipedia Infobox API, Wikidata Entity API, GSMArena &
 * Notebookcheck public RSS 2.0 feeds), and the local Meramot spare parts catalog.
 */
class GadgetSpecLookupService
{
    private const BRAND_TYPOS = [
        'aple' => 'APPLE',
        'appl' => 'APPLE',
        'samsu' => 'SAMSUNG',
        'samsang' => 'SAMSUNG',
        'one plus' => 'ONEPLUS',
        'onne plus' => 'ONEPLUS',
        'xaomi' => 'XIAOMI',
        'xiami' => 'XIAOMI',
        'lnovo' => 'LENOVO',
        'leno' => 'LENOVO',
        'assu' => 'ASUS',
        'del' => 'DELL',
        'opop' => 'OPPO',
        'raelme' => 'REALME',
        'sont' => 'SONY',
        'noka' => 'NOKIA',
        'huwei' => 'HUAWEI',
        'micrsoft' => 'MICROSOFT',
        'gogle' => 'GOOGLE',
        'tosiba' => 'TOSHIBA',
    ];

    private const GENERIC_MODELS = [
        'phone', 'mobile', 'mobile phone', 'smartphone', 'android', 'android phone',
        'laptop', 'notebook', 'pc', 'desktop', 'computer', 'tablet', 'tab',
        'console', 'game console', 'smartwatch', 'watch', 'device', 'unknown',
        'n/a', 'na', 'none', 'model', 'generic', 'android smartphone', '15.6-inch laptop',
    ];

    /**
     * Format brand name in ALL CAPITAL LETTERS with common typo normalization.
     */
    public function formatBrandUpper(string $brand): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $brand));
        if ($clean === '') {
            return '';
        }

        $lower = strtolower($clean);
        if (isset(self::BRAND_TYPOS[$lower])) {
            return self::BRAND_TYPOS[$lower];
        }

        return mb_strtoupper($clean, 'UTF-8');
    }

    /**
     * Format model name/number in ALL CAPITAL LETTERS while stripping redundant leading
     * brand prefixes on recognized product sub-lines (e.g. Samsung Galaxy S21 FE -> GALAXY S21 FE).
     */
    public function formatModelUpper(string $modelName, string $brand = ''): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $modelName));
        if ($clean === '') {
            return '';
        }

        $stripRules = [
            '/^samsung\s+(?=galaxy\b)/i',
            '/^apple\s+(?=(?:iphone|macbook|ipad|airpods|mac\s+(?:mini|studio|pro))\b)/i',
            '/^google\s+(?=pixel\b)/i',
            '/^lenovo\s+(?=(?:thinkpad|ideapad|legion|yoga|loq)\b)/i',
            '/^dell\s+(?=(?:xps|inspiron|latitude|vostro|alienware)\b)/i',
            '/^hp\s+(?=(?:pavilion|elitebook|probook|victus|omen|spectre|envy)\b)/i',
            '/^asus\s+(?=(?:rog|tuf|zenbook|vivobook)\b)/i',
            '/^acer\s+(?=(?:aspire|nitro|predator|swift)\b)/i',
            '/^sony\s+(?=(?:ps[45]|playstation|wh-|wf-|xperia|bravia)\b)/i',
            '/^microsoft\s+(?=(?:surface|xbox)\b)/i',
            '/^valve\s+(?=steam\s*deck\b)/i',
        ];

        foreach ($stripRules as $rule) {
            $clean = trim((string) preg_replace($rule, '', $clean));
        }

        // Handle explicit brand passed in where model starts with same brand prefix (except integrated brand-models)
        $cleanBrand = $this->formatBrandUpper($brand);
        if ($cleanBrand !== '' && !in_array($cleanBrand, ['ONEPLUS', 'XIAOMI', 'NOTHING', 'OPPO', 'VIVO', 'REALME', 'INFINIX', 'TECNO', 'NOKIA', 'HUAWEI', 'HONOR', 'NINTENDO', 'MOTOROLA', 'MSI'], true)) {
            $stripped = trim((string) preg_replace('/^' . preg_quote($cleanBrand, '/') . '\s+/i', '', $clean));
            if ($stripped !== '' && mb_strlen($stripped) >= 2 && !preg_match('/^\d{2,3}[a-z]?$/i', $stripped)) {
                if (preg_match('/^(galaxy|iphone|macbook|ipad|airpods|pixel|thinkpad|ideapad|legion|yoga|loq|xps|inspiron|latitude|vostro|alienware|pavilion|elitebook|probook|victus|omen|spectre|envy|rog|tuf|zenbook|vivobook|aspire|nitro|predator|swift|ps[45]|playstation|wh-|wf-|surface|xbox|steam\s*deck)\b/i', $stripped)) {
                    $clean = $stripped;
                }
            }
        }

        return mb_strtoupper($clean, 'UTF-8');
    }

    /**
     * Detect unreleased or commercially skipped numbered device models so Mistri AI
     * never invents specs, repair drafts, or fake quotes for non-existent hardware.
     *
     * @return array{
     *   display_name: string,
     *   reason: string,
     *   reply_en: string,
     *   reply_bn: string,
     *   prompt_warning: string
     * }|null
     */
    public function detectUnreleasedOrInvalidModel(string $rawText, string $brand = '', string $modelName = ''): ?array
    {
        $combined = trim($rawText . ' ' . $brand . ' ' . $modelName);
        if ($combined === '') {
            return null;
        }

        $displayName = null;
        $reason = null;
        $referenceEn = '';
        $referenceBn = '';

        $lower = mb_strtolower($combined);
        $asksDisplay = preg_match('/\b(display|screen|oled|amoled|lcd|glass|panel)\b|(ডিসপ্লে|স্ক্রিন)/iu', $lower) === 1;
        $asksBattery = !$asksDisplay && preg_match('/\b(battery|cell)\b|(ব্যাটারি)/iu', $lower) === 1;
        $compEn = $asksDisplay ? 'display replacement' : ($asksBattery ? 'battery replacement' : 'spare parts or repair');
        $compBn = $asksDisplay ? 'ডিসপ্লে' : ($asksBattery ? 'ব্যাটারি' : 'যন্ত্রাংশ বা রিপেয়ার');

        if (preg_match('/\b(iphone\s*(\d{1,2})(?:\s*(?:pro\s*max|pro|plus|mini|air|ultra|e))*)\b/i', $combined, $m)) {
            $num = (int) $m[2];
            if ($num === 9 || $num >= 18) {
                $displayName = trim((string) preg_replace('/\s+/', ' ', ucwords(strtolower($m[1]))));
                $displayName = str_ireplace('Iphone', 'iPhone', $displayName);
                $reason = $num === 9 ? 'skipped_model_number' : 'unreleased';
                $rangeEn = $asksDisplay ? '৳18,000 – ৳45,000 for Original/OEM and ৳8,500 – ৳16,500 for compatible OLED' : ($asksBattery ? '৳3,500 – ৳7,500' : '৳3,000 – ৳45,000');
                $rangeBn = $asksDisplay ? 'অরিজিনাল/OEM ডিসপ্লে সাধারণত প্রায় **৳১৮,০০০ – ৳৪৫,০০০** এবং কমপ্যাটিবল ডিসপ্লে তুলনামূলক কম খরচে' : ($asksBattery ? 'ব্যাটারি সাধারণত প্রায় **৳৩,৫০০ – ৳৭,৫০০**-এর মধ্যে' : 'যন্ত্রাংশ অনুযায়ী খরচ');
                $referenceEn = " If you meant a current released model (such as iPhone 15 or iPhone 16 series), {$compEn} typically costs {$rangeEn} depending on the exact variant.";
                $referenceBn = " আপনি যদি বর্তমান প্রজন্মের কোনো আইফোনের (যেমন **iPhone 15** বা **iPhone 16** সিরিজ) {$compBn}র দাম জানতে চান, তবে মডেলভেদে {$rangeBn} পাওয়া যায় — সঠিক মডেলটি জানালে নির্ভুল ধারণা দিতে পারব।";
            }
        } elseif (preg_match('/\b((?:samsung\s+)?galaxy\s*s\s*(\d{2,3})(?:\s*(?:fe|plus|\+|ultra))*)\b/i', $combined, $m)) {
            $num = (int) $m[2];
            if (($num >= 11 && $num <= 19) || $num >= 26) {
                $displayName = trim((string) preg_replace('/\s+/', ' ', ucwords(strtolower($m[1]))));
                $reason = ($num >= 11 && $num <= 19) ? 'skipped_model_number' : 'unreleased';
                $rangeEn = $asksDisplay ? '৳12,500 – ৳36,000 for Service-Pack OEM AMOLED' : '৳2,500 – ৳28,000';
                $rangeBn = $asksDisplay ? 'সার্ভিস-প্যাক OEM ডিসপ্লে সাধারণত **৳১২,৫০০ – ৳৩৬,০০০**-এর মধ্যে' : 'যন্ত্রাংশভেদে নির্ধারিত হয়';
                $referenceEn = " If you meant a released model like Galaxy S23, S24, or S25 series, {$compEn} typically runs {$rangeEn}.";
                $referenceBn = " আপনি যদি রিলিজ হওয়া **Galaxy S23 / S24 / S25** সিরিজের {$compBn}র দাম জানতে চান, তবে মডেলভেদে {$rangeBn} হয়ে থাকে — সঠিক মডেলটি লিখে জানান।";
            }
        } elseif (preg_match('/\b((?:samsung\s+)?galaxy\s*z\s*(?:fold|flip)\s*(\d{1,2}))\b/i', $combined, $m)) {
            $num = (int) $m[2];
            if ($num >= 8) {
                $displayName = trim((string) preg_replace('/\s+/', ' ', ucwords(strtolower($m[1]))));
                $reason = 'unreleased';
            }
        } elseif (preg_match('/\b((?:google\s+)?pixel\s*(\d{2,})(?:\s*(?:a|pro|xl|fold))*)\b/i', $combined, $m)) {
            $num = (int) $m[2];
            if ($num >= 11) {
                $displayName = trim((string) preg_replace('/\s+/', ' ', ucwords(strtolower($m[1]))));
                $reason = 'unreleased';
            }
        } elseif (preg_match('/\b(oneplus\s*(\d{2,})(?:\s*(?:r|t|pro))*)\b/i', $combined, $m)) {
            $num = (int) $m[2];
            if ($num === 14 || $num >= 16) {
                $displayName = trim((string) preg_replace('/\s+/', ' ', ucwords(strtolower($m[1]))));
                $displayName = str_ireplace('Oneplus', 'OnePlus', $displayName);
                $reason = $num === 14 ? 'skipped_model_number' : 'unreleased';
            }
        } elseif (preg_match('/\b((?:ps|playstation)\s*(\d+)(?:\s*pro)?)\b/i', $combined, $m)) {
            $num = (int) $m[2];
            if ($num >= 6) {
                $displayName = strtoupper(trim((string) preg_replace('/\s+/', ' ', $m[1])));
                $reason = 'unreleased';
            }
        } elseif (preg_match('/\b(macbook\s+(?:air|pro)[^\n,.]*?\bm([6-9]|\d{2})\b)/i', $combined, $m)) {
            $num = (int) $m[2];
            if ($num >= 6) {
                $displayName = trim((string) preg_replace('/\s+/', ' ', ucwords(strtolower($m[1]))));
                $displayName = str_ireplace('Macbook', 'MacBook', $displayName);
                $reason = 'unreleased';
            }
        }

        if ($displayName === null || $reason === null) {
            return null;
        }

        if ($reason === 'skipped_model_number') {
            $replyEn = "**{$displayName}** was skipped in the official lineup and does not exist commercially, so there are no verified {$compEn} prices for it.{$referenceEn}";
            $replyBn = "**{$displayName}** নামে কোনো অফিশিয়াল মডেল বাজারে রিলিজ হয়নি, তাই এর {$compBn} বা যন্ত্রাংশের কোনো বাজারমূল্য নেই।{$referenceBn}";
        } else {
            $replyEn = "**{$displayName}** has not been officially released yet, so replacement parts and local market pricing for {$compEn} are not available yet.{$referenceEn}";
            $replyBn = "**{$displayName}** এখনো বাজারে রিলিজ হয়নি, তাই এর {$compBn} বা যন্ত্রাংশের কোনো বাজারমূল্য এখনো নির্ধারিত নেই।{$referenceBn}";
        }

        $promptWarning = "**{$displayName}** is an {$reason} model (not commercially released yet). State clearly and concisely that it has not been released so parts/local prices do not exist yet (you may briefly note typical current-generation reference pricing in case of a typo). Do NOT assume the user's device is broken, do NOT list generic repair precautions, do NOT cite workshops, and output <MISTRI_DRAFT>{\"ready\":false,\"needs_more_info\":false}</MISTRI_DRAFT>.";

        return [
            'display_name' => $displayName,
            'reason' => $reason,
            'reply_en' => $replyEn,
            'reply_bn' => $replyBn,
            'prompt_warning' => $promptWarning,
        ];
    }

    /**
     * Resolve normalized uppercase identity, release year, screen/chipset specs,
     * and compatible parts information across curated + live open public APIs + local DB.
     *
     * @return array{
     *   brand: string,
     *   model_name: string,
     *   device_type: string,
     *   year: string,
     *   specs: string,
     *   part_info: string,
     *   prompt_context: string,
     *   sources: string[]
     * }|null
     */
    public function lookup(string $brand, string $modelName, ?string $deviceType = null): ?array
    {
        $fmtBrand = $this->formatBrandUpper($brand);
        $fmtModel = $this->formatModelUpper($modelName, $fmtBrand);

        if ($fmtModel === '' || in_array(strtolower($fmtModel), self::GENERIC_MODELS, true)) {
            return null;
        }

        $cacheKey = 'meramot:gadget_specs:v1:' . sha1($fmtBrand . '|' . $fmtModel . '|' . strtoupper(trim((string) $deviceType)));
        $cached = Cache::get($cacheKey);
        if (is_array($cached) && !empty($cached['model_name'])) {
            return $cached;
        }

        $sources = [];
        $resolvedYear = '';
        $resolvedSpecs = '';
        $resolvedType = trim((string) $deviceType);
        $partInfo = '';

        // Layer 1: Curated GSMArena & Notebookcheck index + series rules
        $catalogHit = $this->matchCuratedCatalog($fmtBrand, $fmtModel);
        if ($catalogHit !== null) {
            if ($fmtBrand === '') {
                $fmtBrand = $catalogHit['brand'];
            }
            $resolvedYear = $catalogHit['year'];
            $resolvedSpecs = $catalogHit['specs'];
            if ($resolvedType === '' || strcasecmp($resolvedType, 'Other') === 0 || strcasecmp($resolvedType, 'Auto') === 0) {
                $resolvedType = $catalogHit['device_type'];
            }
            $sources[] = 'gsmarena_notebookcheck_index';
        }

        if ($resolvedYear === '' && preg_match('/\b(201[5-9]|202[0-6])\b/', $fmtModel, $ym)) {
            $resolvedYear = $ym[1];
        }

        // Layer 2: Live open HTTP 200 public APIs (iFixit, Wikipedia Infobox, Wikidata, open GSMArena/Notebookcheck RSS)
        if (($resolvedYear === '' || $resolvedSpecs === '') && $this->shouldExecuteLiveLookup()) {
            $live = $this->fetchFromLivePublicSources($fmtBrand, $fmtModel);
            if ($fmtBrand === '' && !empty($live['brand'])) {
                $fmtBrand = $this->formatBrandUpper($live['brand']);
            }
            if ($resolvedYear === '' && !empty($live['year'])) {
                $resolvedYear = $live['year'];
            }
            if ($resolvedSpecs === '' && !empty($live['specs'])) {
                $resolvedSpecs = $live['specs'];
            }
            if (!empty($live['part_info'])) {
                $partInfo = $live['part_info'];
            }
            $sources = array_values(array_unique(array_merge($sources, $live['sources'] ?? [])));
        }

        // Fallback series year heuristic if live sources unavailable / testing
        if ($resolvedYear === '') {
            $resolvedYear = $this->inferSeriesReleaseYear($fmtBrand, $fmtModel);
            if ($resolvedYear !== '') {
                $sources[] = 'series_timeline';
            }
        }

        // Layer 3: Meramot local spare parts inventory compatible parts & panel notes
        $dbParts = $this->lookupLocalDatabaseParts($fmtBrand, $fmtModel);
        if ($dbParts !== '') {
            $partInfo = trim($partInfo !== '' ? ($partInfo . '; ' . $dbParts) : $dbParts);
            $sources[] = 'meramot_parts_db';
        }

        if ($fmtBrand === '') {
            $fmtBrand = $this->inferBrandFromModelUpper($fmtModel);
        }

        $summaryParts = [];
        if ($resolvedYear !== '') {
            $summaryParts[] = "Release Year: {$resolvedYear}";
        }
        if ($resolvedSpecs !== '') {
            $summaryParts[] = "Hardware Specs: {$resolvedSpecs}";
        }
        if ($partInfo !== '') {
            $summaryParts[] = "Compatible Replacement Parts: {$partInfo}";
        }

        $result = [
            'brand' => $fmtBrand,
            'model_name' => $fmtModel,
            'device_type' => $resolvedType !== '' ? $resolvedType : $this->inferDeviceTypeUpper($fmtBrand, $fmtModel),
            'year' => $resolvedYear,
            'specs' => mb_substr($resolvedSpecs, 0, 145),
            'part_info' => mb_substr($partInfo, 0, 240),
            'prompt_context' => !empty($summaryParts)
                ? trim("{$fmtBrand} {$fmtModel}: " . implode(' | ', $summaryParts))
                : '',
            'sources' => array_values(array_unique($sources)),
        ];

        Cache::put($cacheKey, $result, now()->addHours(24));

        return $result;
    }

    /**
     * Resolve brand, model name, release year, and specs for request form auto-fill.
     *
     * @return array{ok: bool, brand: string, model_name: string, device_type: string, year: string, specs: string, sources: string[]}
     */
    public function resolveForForm(string $brand, string $model, ?string $deviceType = null): array
    {
        $fmtBrand = $this->formatBrandUpper($brand);
        $fmtModel = $this->formatModelUpper($model, $fmtBrand);

        $spec = $this->lookup($fmtBrand, $fmtModel, $deviceType);
        if ($spec === null) {
            return [
                'ok' => $fmtBrand !== '' || $fmtModel !== '',
                'brand' => $fmtBrand,
                'model_name' => $fmtModel,
                'device_type' => $deviceType ? trim($deviceType) : '',
                'year' => '',
                'specs' => '',
                'sources' => [],
            ];
        }

        return [
            'ok' => true,
            'brand' => $spec['brand'] !== '' ? $spec['brand'] : $fmtBrand,
            'model_name' => $spec['model_name'] !== '' ? $spec['model_name'] : $fmtModel,
            'device_type' => $spec['device_type'],
            'year' => $spec['year'],
            'specs' => $spec['specs'],
            'sources' => $spec['sources'],
        ];
    }

    /**
     * Normalize an autocomplete suggestion item so brand & model are uppercase and year + hardwareSpecs exist.
     *
     * @param array<string, mixed> $item
     * @return array<string, mixed>
     */
    public function normalizeSuggestionItem(array $item, string $fallbackBrand = ''): array
    {
        $brand = $this->formatBrandUpper((string) ($item['brand'] ?? $fallbackBrand));
        $model = $this->formatModelUpper((string) ($item['model'] ?? ''), $brand);
        $deviceType = trim((string) ($item['deviceType'] ?? ''));
        $rawSpecs = trim((string) ($item['specs'] ?? ''));
        $year = preg_replace('/\D/', '', (string) ($item['year'] ?? '')) ?? '';
        if (strlen($year) !== 4) {
            $year = '';
        }

        if ($year === '' && preg_match('/\((19\d\d|20\d\d)\)/', $model, $ym)) {
            $year = $ym[1];
        }
        if ($year === '' && preg_match('/\b(199\d|20[0-2]\d)\b/', $rawSpecs, $sm)) {
            $year = $sm[1];
        }

        $hardwareSpecs = trim((string) ($item['hardwareSpecs'] ?? ''));
        if ($hardwareSpecs === '' && $rawSpecs !== '') {
            $cleanedSpec = trim((string) preg_replace('/^[^•]+•\s*(?:(?:19|20)\d{2}\s*•\s*)?/', '', $rawSpecs));
            $hardwareSpecs = $cleanedSpec;
        }

        if ($model !== '' && ($year === '' || $hardwareSpecs === '' || $brand === '')) {
            $enriched = $this->lookup($brand, $model, $deviceType !== '' ? $deviceType : null);
            if ($enriched !== null) {
                if ($brand === '' && $enriched['brand'] !== '') {
                    $brand = $enriched['brand'];
                }
                if ($year === '' && $enriched['year'] !== '') {
                    $year = $enriched['year'];
                }
                if ($hardwareSpecs === '' && $enriched['specs'] !== '') {
                    $hardwareSpecs = $enriched['specs'];
                }
                if ($deviceType === '' && $enriched['device_type'] !== '') {
                    $deviceType = $enriched['device_type'];
                }
            }
        }

        if ($deviceType === '') {
            $deviceType = $this->inferDeviceTypeUpper($brand, $model);
        }

        $displayParts = array_filter([
            $deviceType,
            $year !== '' ? $year : null,
            $hardwareSpecs !== '' ? $hardwareSpecs : null,
        ]);

        return [
            'brand' => $brand,
            'model' => $model,
            'deviceType' => $deviceType,
            'year' => $year,
            'hardwareSpecs' => $hardwareSpecs,
            'specs' => !empty($displayParts) ? implode(' • ', $displayParts) : $rawSpecs,
        ];
    }

    /**
     * Search curated index and local parts DB for uppercase autocomplete suggestions.
     *
     * @return array<int, array<string, mixed>>
     */
    public function searchSuggestions(string $brand, string $model, ?string $deviceTypeHint = null, int $limit = 5): array
    {
        $fmtBrand = $this->formatBrandUpper($brand);
        $normModel = mb_strtoupper(trim((string) preg_replace('/\s+/', ' ', $model)), 'UTF-8');
        $combined = trim($fmtBrand . ' ' . $normModel);
        if (mb_strlen($combined) < 2) {
            return [];
        }

        $tokens = array_values(array_filter(
            preg_split('/[\s\-]+/', $combined) ?: [],
            fn ($t) => mb_strlen($t) >= 2
        ));

        $scored = [];
        foreach ($this->catalog() as $entry) {
            $haystack = $entry['brand'] . ' ' . $entry['model_name'];
            $score = 0;

            if ($fmtBrand !== '') {
                if ($entry['brand'] === $fmtBrand) {
                    $score += 20;
                } elseif (str_starts_with($entry['brand'], $fmtBrand)) {
                    $score += 12;
                }
            }

            if ($normModel !== '') {
                if ($entry['model_name'] === $normModel) {
                    $score += 60;
                } elseif (str_starts_with($entry['model_name'], $normModel) || str_starts_with($haystack, $normModel)) {
                    $score += 38;
                } elseif (str_contains($haystack, $normModel)) {
                    $score += 24;
                }
            }

            foreach ($tokens as $tok) {
                if (str_contains($haystack, $tok)) {
                    $score += 10;
                }
            }

            if ($score >= 12) {
                if ($deviceTypeHint && strcasecmp($entry['device_type'], $deviceTypeHint) === 0) {
                    $score += 8;
                }
                $scored[] = ['score' => $score, 'entry' => $entry];
            }
        }

        usort($scored, fn ($a, $b) => $b['score'] <=> $a['score']);

        $results = [];
        $seen = [];
        foreach ($scored as $row) {
            $e = $row['entry'];
            $key = $e['brand'] . '|' . $e['model_name'];
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $results[] = $this->normalizeSuggestionItem([
                'brand' => $e['brand'],
                'model' => $e['model_name'],
                'deviceType' => $e['device_type'],
                'year' => $e['year'],
                'hardwareSpecs' => $e['specs'],
            ]);
            if (count($results) >= $limit) {
                break;
            }
        }

        return $results;
    }

    private function shouldExecuteLiveLookup(): bool
    {
        if (!config('services.gadget_specs.enabled', true)) {
            return false;
        }
        if (app()->runningUnitTests() && !config('services.gadget_specs.allow_in_testing', false)) {
            return false;
        }

        return true;
    }

    /**
     * Query iFixit REST API v2.0, Wikipedia MediaWiki API, Wikidata API, and cached open RSS feeds.
     * Strictly uses open HTTP 200 JSON/XML endpoints; never bypasses anti-bot/CAPTCHA gates.
     *
     * @return array{brand: string, year: string, specs: string, part_info: string, sources: string[]}
     */
    private function fetchFromLivePublicSources(string $brand, string $model): array
    {
        $query = trim(($brand !== '' && !str_starts_with($model, $brand) ? $brand . ' ' : '') . $model);
        $ua = (string) config('services.gadget_specs.user_agent', 'MeramotHardwareSpecService/1.0');
        $timeout = min(4.0, max(1.5, (float) config('services.gadget_specs.timeout', 3.5)));

        $out = [
            'brand' => $brand,
            'year' => '',
            'specs' => '',
            'part_info' => '',
            'sources' => [],
        ];

        // 1. iFixit Official Public REST API v2.0 (model_year, Device Brand, replacement parts)
        try {
            $searchUrl = 'https://www.ifixit.com/api/2.0/search/' . rawurlencode($query) . '?filter=category&limit=2';
            $searchRes = Http::withHeaders(['User-Agent' => $ua, 'Accept' => 'application/json'])
                ->connectTimeout(2.0)
                ->timeout($timeout)
                ->get($searchUrl);

            if ($searchRes->successful() && is_array($searchRes->json())) {
                $first = $searchRes->json()['results'][0] ?? null;
                if (is_array($first) && !empty($first['title'])) {
                    $summaryText = (string) ($first['summary'] ?? $first['text'] ?? '');
                    if (preg_match('/\b(199\d|20[0-2]\d)\b/', $summaryText, $ym)) {
                        $out['year'] = $ym[1];
                        $out['sources'][] = 'ifixit_api';
                    }

                    $wikiTitle = str_replace(' ', '_', (string) $first['title']);
                    $wikiRes = Http::withHeaders(['User-Agent' => $ua, 'Accept' => 'application/json'])
                        ->connectTimeout(2.0)
                        ->timeout($timeout)
                        ->get('https://www.ifixit.com/api/2.0/wikis/CATEGORY/' . rawurlencode($wikiTitle));

                    if ($wikiRes->successful() && is_array($wikiJson = $wikiRes->json())) {
                        $out['sources'][] = 'ifixit_api';
                        foreach ((array) ($wikiJson['info'] ?? []) as $infoRow) {
                            if (!is_array($infoRow)) {
                                continue;
                            }
                            $name = strtolower((string) ($infoRow['name'] ?? ''));
                            $val = trim((string) ($infoRow['value'] ?? ''));
                            if ($out['year'] === '' && $name === 'model_year' && preg_match('/^(199\d|20[0-2]\d)$/', $val)) {
                                $out['year'] = $val;
                            }
                            if ($out['brand'] === '' && $name === 'device brand' && $val !== '') {
                                $out['brand'] = $this->formatBrandUpper($val);
                            }
                        }

                        if ($out['year'] === '' && preg_match('/\b(199\d|20[0-2]\d)\b/', (string) ($wikiJson['description'] ?? ''), $dym)) {
                            $out['year'] = $dym[1];
                        }

                        $partNames = [];
                        foreach (array_slice((array) ($wikiJson['parts'] ?? []), 0, 3) as $p) {
                            if (is_array($p) && !empty($p['title'])) {
                                $partNames[] = trim((string) $p['title']);
                            }
                        }
                        if (!empty($partNames)) {
                            $out['part_info'] = implode(', ', $partNames);
                        }
                    }
                }
            }
        } catch (\Throwable $e) {
            // Skip failed external call silently
        }

        // 2. Wikipedia Official MediaWiki Infobox API (variant release year, SoC/CPU, Display)
        if ($out['year'] === '' || $out['specs'] === '') {
            try {
                $wpSearch = Http::withHeaders(['User-Agent' => $ua, 'Accept' => 'application/json'])
                    ->connectTimeout(2.0)
                    ->timeout($timeout)
                    ->get('https://en.wikipedia.org/w/api.php', [
                        'action' => 'query',
                        'list' => 'search',
                        'srsearch' => $query,
                        'srlimit' => 1,
                        'format' => 'json',
                    ]);

                $wpTitle = $wpSearch->successful() ? (string) ($wpSearch->json()['query']['search'][0]['title'] ?? '') : '';
                if ($wpTitle !== '') {
                    $wpPage = Http::withHeaders(['User-Agent' => $ua, 'Accept' => 'application/json'])
                        ->connectTimeout(2.0)
                        ->timeout($timeout)
                        ->get('https://en.wikipedia.org/w/api.php', [
                            'action' => 'query',
                            'prop' => 'revisions|extracts',
                            'titles' => $wpTitle,
                            'rvprop' => 'content',
                            'rvsection' => 0,
                            'rvslots' => 'main',
                            'exintro' => 1,
                            'explaintext' => 1,
                            'format' => 'json',
                        ]);

                    if ($wpPage->successful() && is_array($wpJson = $wpPage->json())) {
                        $pages = (array) ($wpJson['query']['pages'] ?? []);
                        $page = reset($pages);
                        if (is_array($page)) {
                            $out['sources'][] = 'wikipedia_api';
                            $extract = (string) ($page['extract'] ?? '');
                            $wikitext = (string) ($page['revisions'][0]['slots']['main']['*'] ?? '');

                            if ($out['year'] === '') {
                                $out['year'] = $this->extractYearFromWikipedia($model, $wikitext, $extract);
                            }
                            if ($out['specs'] === '') {
                                $out['specs'] = $this->extractSpecsFromWikipedia($wikitext);
                            }
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Skip failed external call silently
            }
        }

        // 3. Wikidata Official Entity API (P577 publication date)
        if ($out['year'] === '') {
            try {
                $wdSearch = Http::withHeaders(['User-Agent' => $ua, 'Accept' => 'application/json'])
                    ->connectTimeout(2.0)
                    ->timeout($timeout)
                    ->get('https://www.wikidata.org/w/api.php', [
                        'action' => 'wbsearchentities',
                        'search' => $query,
                        'language' => 'en',
                        'format' => 'json',
                        'limit' => 1,
                    ]);

                $qid = $wdSearch->successful() ? (string) ($wdSearch->json()['search'][0]['id'] ?? '') : '';
                if ($qid !== '') {
                    $wdEntity = Http::withHeaders(['User-Agent' => $ua, 'Accept' => 'application/json'])
                        ->connectTimeout(2.0)
                        ->timeout($timeout)
                        ->get('https://www.wikidata.org/w/api.php', [
                            'action' => 'wbgetentities',
                            'ids' => $qid,
                            'props' => 'claims',
                            'format' => 'json',
                        ]);
                    if ($wdEntity->successful()) {
                        $claims = $wdEntity->json()['entities'][$qid]['claims']['P577'] ?? [];
                        $timeStr = (string) ($claims[0]['mainsnak']['datavalue']['value']['time'] ?? '');
                        if (preg_match('/\b(199\d|20[0-2]\d)\b/', $timeStr, $wym)) {
                            $out['year'] = $wym[1];
                            $out['sources'][] = 'wikidata_api';
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Skip failed external call silently
            }
        }

        // 4. GSMArena & Notebookcheck Open Public RSS 2.0 XML Feeds (6h cache, strictly open feeds)
        if ($out['year'] === '' || $out['specs'] === '') {
            $rssHit = $this->searchOpenReviewRssFeeds($query, $ua, $timeout);
            if ($rssHit !== null) {
                if ($out['year'] === '' && !empty($rssHit['year'])) {
                    $out['year'] = $rssHit['year'];
                }
                if ($out['specs'] === '' && !empty($rssHit['specs'])) {
                    $out['specs'] = $rssHit['specs'];
                }
                if (!empty($rssHit['source'])) {
                    $out['sources'][] = $rssHit['source'];
                }
            }
        }

        return $out;
    }

    private function extractYearFromWikipedia(string $targetModel, string $wikitext, string $extract): string
    {
        $modelUpper = mb_strtoupper(trim($targetModel), 'UTF-8');
        $variantTokens = [];
        if (preg_match('/\b(S\d{2}\s*FE|FE|ULTRA|PLUS|PRO\s*MAX|PRO|MINI|LITE)\b/i', $modelUpper, $vm)) {
            $variantTokens[] = mb_strtoupper(trim($vm[1]), 'UTF-8');
        }

        // Check variant-specific line in infobox released field first
        if (preg_match('/\|\s*(?:released|available)\s*=\s*(.+?)(?=\n\|\s*[a-z_]+\s*=|\n\}\})/si', $wikitext, $relMatch)) {
            $lines = preg_split('/<br\s*\/?>|\r?\n/i', $relMatch[1]) ?: [];
            if (!empty($variantTokens)) {
                foreach ($lines as $line) {
                    $lineUpper = mb_strtoupper($line, 'UTF-8');
                    foreach ($variantTokens as $tok) {
                        if (str_contains($lineUpper, $tok) && preg_match('/\b(199\d|20[0-2]\d)\b/', $line, $ym)) {
                            return $ym[1];
                        }
                    }
                }
            }
            if (preg_match('/\b(199\d|20[0-2]\d)\b/', $relMatch[1], $ym)) {
                return $ym[1];
            }
        }

        if (!empty($variantTokens)) {
            foreach (preg_split('/(?<=[.!?])\s+/', $extract) ?: [] as $sentence) {
                $sUpper = mb_strtoupper($sentence, 'UTF-8');
                foreach ($variantTokens as $tok) {
                    if (str_contains($sUpper, $tok) && preg_match('/\b(199\d|20[0-2]\d)\b/', $sentence, $ym)) {
                        return $ym[1];
                    }
                }
            }
        }

        if (preg_match('/\b(199\d|20[0-2]\d)\b/', $extract, $ym)) {
            return $ym[1];
        }

        return '';
    }

    private function extractSpecsFromWikipedia(string $wikitext): string
    {
        $parts = [];

        if (preg_match('/\|\s*display\s*=\s*(.+?)(?=\n\|\s*[a-z_]+\s*=|\n\}\})/si', $wikitext, $dm)) {
            $disp = $this->cleanWikitext($dm[1]);
            if (preg_match('/(\d(?:\.\d)?(?:-inch|\s*in|")[^,;]{0,48})/i', $disp, $m)) {
                $parts[] = str_replace(['-inch', ' in'], '"', trim($m[1]));
            } elseif ($disp !== '') {
                $parts[] = mb_substr($disp, 0, 55);
            }
        }

        foreach (['soc', 'cpu'] as $chipField) {
            if (preg_match('/\|\s*' . $chipField . '\s*=\s*(.+?)(?=\n\|\s*[a-z_]+\s*=|\n\}\})/si', $wikitext, $cm)) {
                $chip = $this->cleanWikitext($cm[1]);
                if ($chip !== '') {
                    $parts[] = mb_substr($chip, 0, 65);
                    break;
                }
            }
        }

        return trim(implode(', ', array_filter($parts)));
    }

    private function cleanWikitext(string $raw): string
    {
        $text = preg_replace('/\{\{convert\|([\d\.]+)\|in\|[^}]+\}\}/i', '$1"', $raw) ?? $raw;
        $text = preg_replace('/\{\{ubl\|?/i', '', $text) ?? $text;
        $text = preg_replace('/\{\{[^}]+\}\}/', '', $text) ?? $text;
        $text = preg_replace('/\[\[(?:[^|\]]+\|)?([^\]]+)\]\]/', '$1', $text) ?? $text;
        $text = strip_tags($text);
        $text = preg_replace('/\'\'\'|\'\'/', '', $text) ?? $text;
        $text = preg_replace('/\s+/', ' ', $text) ?? $text;

        return trim($text, " \t\n\r\0\x0B|");
    }

    /**
     * Search cached GSMArena and Notebookcheck open RSS feeds (HTTP 200 XML feeds only).
     *
     * @return array{year: string, specs: string, source: string}|null
     */
    private function searchOpenReviewRssFeeds(string $query, string $ua, float $timeout): ?array
    {
        $feeds = [
            'gsmarena_rss' => 'https://www.gsmarena.com/rss-news-reviews.php3',
            'notebookcheck_rss' => 'https://www.notebookcheck.net/RSS-Feed-Notebook-Reviews.8156.0.html',
        ];

        $tokens = array_values(array_filter(
            preg_split('/\s+/', strtolower($query)) ?: [],
            fn ($t) => strlen($t) >= 2
        ));
        if (empty($tokens)) {
            return null;
        }

        foreach ($feeds as $sourceName => $feedUrl) {
            try {
                $items = Cache::remember("meramot:rss_feed:v1:{$sourceName}", now()->addHours(6), function () use ($feedUrl, $ua, $timeout) {
                    $res = Http::withHeaders(['User-Agent' => $ua, 'Accept' => 'application/rss+xml, application/xml, text/xml'])
                        ->connectTimeout(2.0)
                        ->timeout($timeout)
                        ->get($feedUrl);
                    if (!$res->successful()) {
                        return [];
                    }
                    $body = (string) $res->body();
                    if (!str_contains($body, '<rss') && !str_contains($body, '<channel')) {
                        return [];
                    }
                    libxml_use_internal_errors(true);
                    $xml = @simplexml_load_string($body);
                    libxml_clear_errors();
                    if (!$xml || !isset($xml->channel->item)) {
                        return [];
                    }
                    $list = [];
                    foreach ($xml->channel->item as $it) {
                        $list[] = [
                            'title' => trim((string) ($it->title ?? '')),
                            'pubDate' => trim((string) ($it->pubDate ?? '')),
                            'description' => trim(strip_tags((string) ($it->description ?? ''))),
                        ];
                    }
                    return $list;
                });

                foreach ((array) $items as $item) {
                    $titleLower = strtolower((string) ($item['title'] ?? ''));
                    if ($titleLower === '') {
                        continue;
                    }
                    $hits = 0;
                    foreach ($tokens as $tok) {
                        if (str_contains($titleLower, $tok)) {
                            $hits++;
                        }
                    }
                    if ($hits >= min(count($tokens), 2)) {
                        $year = '';
                        if (preg_match('/\b(202[0-6]|201\d)\b/', (string) ($item['pubDate'] ?? '') . ' ' . ($item['title'] ?? ''), $ym)) {
                            $year = $ym[1];
                        }
                        $desc = trim((string) preg_replace('/\s+/', ' ', (string) ($item['description'] ?? '')));
                        return [
                            'year' => $year,
                            'specs' => mb_substr($desc, 0, 120),
                            'source' => $sourceName,
                        ];
                    }
                }
            } catch (\Throwable $e) {
                continue;
            }
        }

        return null;
    }

    private function lookupLocalDatabaseParts(string $fmtBrand, string $fmtModel): string
    {
        if (!Schema::hasTable('spare_part_listings')) {
            return '';
        }

        try {
            $tokens = array_values(array_filter(
                preg_split('/[\s\-\/]+/', strtolower($fmtModel)) ?: [],
                fn ($t) => strlen($t) >= 2 && !in_array($t, ['5g', '4g', 'pro', 'plus', 'ultra'], true)
            ));
            if (empty($tokens)) {
                return '';
            }

            $query = SparePartListing::query()
                ->select(['title', 'part_category', 'brand', 'compatible_model'])
                ->where('is_active', true);

            if ($fmtBrand !== '') {
                $brandLike = '%' . strtolower($fmtBrand) . '%';
                $query->where(function ($q) use ($brandLike) {
                    $q->whereRaw('LOWER(brand) LIKE ?', [$brandLike])
                        ->orWhereRaw('LOWER(compatible_model) LIKE ?', [$brandLike])
                        ->orWhereRaw('LOWER(title) LIKE ?', [$brandLike]);
                });
            }

            $rows = $query->limit(25)->get();
            $matchedTitles = [];
            foreach ($rows as $row) {
                $blob = strtolower((string) $row->title . ' ' . (string) $row->compatible_model);
                foreach ($tokens as $tok) {
                    if (str_contains($blob, $tok)) {
                        $matchedTitles[] = trim((string) $row->title);
                        break;
                    }
                }
                if (count($matchedTitles) >= 3) {
                    break;
                }
            }

            return implode('; ', array_unique(array_filter($matchedTitles)));
        } catch (\Throwable $e) {
            return '';
        }
    }

    /**
     * Match against the curated GSMArena & Notebookcheck index (most specific key first).
     *
     * @return array{brand: string, model_name: string, device_type: string, year: string, specs: string}|null
     */
    private function matchCuratedCatalog(string $fmtBrand, string $fmtModel): ?array
    {
        $cleanTarget = trim((string) preg_replace('/\s*\((?:19|20)\d{2}\)\s*/', ' ', $fmtModel));
        $cleanTargetNo5g = trim((string) preg_replace('/\b5G\b/i', '', $cleanTarget));
        $cleanTargetNo5g = trim((string) preg_replace('/\s+/', ' ', $cleanTargetNo5g));

        $best = null;
        $bestScore = -1;

        foreach ($this->catalog() as $entry) {
            if ($fmtBrand !== '' && $entry['brand'] !== $fmtBrand && !str_contains($entry['model_name'], $fmtBrand)) {
                continue;
            }

            $key = $entry['model_name'];
            $score = 0;

            if ($fmtModel === $key || $cleanTarget === $key || $cleanTargetNo5g === $key) {
                $score = 1000 + strlen($key);
            } elseif (str_contains($fmtModel, $key) && preg_match('/\b' . preg_quote($key, '/') . '\b/', $fmtModel)) {
                $score = 500 + strlen($key);
            }

            if ($score > $bestScore) {
                $bestScore = $score;
                $best = $entry;
            }
        }

        return $bestScore > 0 ? $best : null;
    }

    private function inferSeriesReleaseYear(string $brand, string $model): string
    {
        $rules = [
            '/^GALAXY\s*S25\b/' => '2025',
            '/^GALAXY\s*S24\b/' => '2024',
            '/^GALAXY\s*S23\s*FE\b/' => '2023',
            '/^GALAXY\s*S23\b/' => '2023',
            '/^GALAXY\s*S22\b/' => '2022',
            '/^GALAXY\s*S21\s*FE\b/' => '2022',
            '/^GALAXY\s*S21\b/' => '2021',
            '/^GALAXY\s*S20\b/' => '2020',
            '/^GALAXY\s*S10\b/' => '2019',
            '/^GALAXY\s*A\d5\b/' => '2024',
            '/^GALAXY\s*A\d4\b/' => '2023',
            '/^GALAXY\s*A\d3\b/' => '2022',
            '/^GALAXY\s*A\d2\b/' => '2021',
            '/^GALAXY\s*A\d1\b/' => '2020',
            '/^GALAXY\s*Z\s*(?:FOLD|FLIP)\s*6\b/' => '2024',
            '/^GALAXY\s*Z\s*(?:FOLD|FLIP)\s*5\b/' => '2023',
            '/^GALAXY\s*Z\s*(?:FOLD|FLIP)\s*4\b/' => '2022',
            '/^GALAXY\s*Z\s*(?:FOLD|FLIP)\s*3\b/' => '2021',
            '/^IPHONE\s*16E\b/' => '2025',
            '/^IPHONE\s*16\b/' => '2024',
            '/^IPHONE\s*15\b/' => '2023',
            '/^IPHONE\s*14\b/' => '2022',
            '/^IPHONE\s*13\b/' => '2021',
            '/^IPHONE\s*12\b/' => '2020',
            '/^IPHONE\s*11\b/' => '2019',
            '/^MACBOOK\b.*\bM4\b/' => '2024',
            '/^MACBOOK\b.*\bM3\b/' => '2023',
            '/^MACBOOK\b.*\bM2\b/' => '2022',
            '/^MACBOOK\b.*\bM1\b/' => '2020',
            '/^ONEPLUS\s*13\b/' => '2025',
            '/^ONEPLUS\s*12\b/' => '2024',
            '/^ONEPLUS\s*11\b/' => '2023',
            '/^ONEPLUS\s*10\b/' => '2022',
            '/^ONEPLUS\s*9\b/' => '2021',
            '/^ONEPLUS\s*8\b/' => '2020',
            '/^PIXEL\s*9\b/' => '2024',
            '/^PIXEL\s*8\b/' => '2023',
            '/^PIXEL\s*7\b/' => '2022',
            '/^PIXEL\s*6\b/' => '2021',
            '/^THINKPAD\s*T14\s*GEN\s*5\b/' => '2024',
            '/^THINKPAD\s*T14\s*GEN\s*4\b/' => '2023',
            '/^THINKPAD\s*T14\s*GEN\s*3\b/' => '2022',
            '/^THINKPAD\s*T14\s*GEN\s*2\b/' => '2021',
            '/^THINKPAD\s*T14\b/' => '2020',
        ];

        foreach ($rules as $pattern => $year) {
            if (preg_match($pattern, $model)) {
                return $year;
            }
        }

        return '';
    }

    private function inferBrandFromModelUpper(string $model): string
    {
        return match (true) {
            preg_match('/^(GALAXY)\b/', $model) === 1 => 'SAMSUNG',
            preg_match('/^(IPHONE|MACBOOK|IPAD|AIRPODS|APPLE\s*WATCH)\b/', $model) === 1 => 'APPLE',
            preg_match('/^(ONEPLUS)\b/', $model) === 1 => 'ONEPLUS',
            preg_match('/^(REDMI|POCO|XIAOMI)\b/', $model) === 1 => 'XIAOMI',
            preg_match('/^(PIXEL)\b/', $model) === 1 => 'GOOGLE',
            preg_match('/^(THINKPAD|IDEAPAD|LEGION|YOGA|LOQ)\b/', $model) === 1 => 'LENOVO',
            preg_match('/^(XPS|INSPIRON|LATITUDE|VOSTRO|ALIENWARE)\b/', $model) === 1 => 'DELL',
            preg_match('/^(PAVILION|ELITEBOOK|PROBOOK|VICTUS|OMEN|ENVY|SPECTRE)\b/', $model) === 1 => 'HP',
            preg_match('/^(ROG|TUF|ZENBOOK|VIVOBOOK)\b/', $model) === 1 => 'ASUS',
            preg_match('/^(ASPIRE|NITRO|PREDATOR|SWIFT)\b/', $model) === 1 => 'ACER',
            preg_match('/^(SURFACE|XBOX)\b/', $model) === 1 => 'MICROSOFT',
            preg_match('/^(PS[45]|PLAYSTATION|WH-|WF-)\b/', $model) === 1 => 'SONY',
            preg_match('/^(NINTENDO|SWITCH)\b/', $model) === 1 => 'NINTENDO',
            preg_match('/^(NOTHING)\b/', $model) === 1 => 'NOTHING',
            preg_match('/^(OPPO)\b/', $model) === 1 => 'OPPO',
            preg_match('/^(VIVO|IQOO)\b/', $model) === 1 => 'VIVO',
            preg_match('/^(REALME)\b/', $model) === 1 => 'REALME',
            preg_match('/^(MOTO)\b/', $model) === 1 => 'MOTOROLA',
            preg_match('/^(INFINIX)\b/', $model) === 1 => 'INFINIX',
            preg_match('/^(TECNO)\b/', $model) === 1 => 'TECNO',
            default => '',
        };
    }

    private function inferDeviceTypeUpper(string $brand, string $model): string
    {
        return match (true) {
            preg_match('/\b(MACBOOK|THINKPAD|IDEAPAD|LEGION|YOGA|LOQ|XPS|INSPIRON|LATITUDE|VOSTRO|ALIENWARE|PAVILION|ELITEBOOK|PROBOOK|VICTUS|OMEN|ENVY|SPECTRE|ROG|TUF|ZENBOOK|VIVOBOOK|ASPIRE|NITRO|PREDATOR|SWIFT|SURFACE\s*(?:PRO|LAPTOP|BOOK))\b/', $model) === 1 => 'Laptop',
            preg_match('/\b(IPAD|GALAXY\s*TAB)\b/', $model) === 1 => 'Tablet',
            preg_match('/\b(PS[45]|PLAYSTATION|XBOX|SWITCH|STEAM\s*DECK)\b/', $model) === 1 => 'Game Console',
            preg_match('/\b(WATCH)\b/', $model) === 1 => 'Smartwatch',
            preg_match('/\b(AIRPODS|BUDS|WH-1000|WF-1000)\b/', $model) === 1 => 'Headphones/Earbuds',
            default => 'Mobile Phone',
        };
    }

    /**
     * Built-in GSMArena & Notebookcheck verified gadget catalog.
     *
     * @return array<int, array{brand: string, model_name: string, device_type: string, year: string, specs: string}>
     */
    private function catalog(): array
    {
        static $cachedCatalog = null;
        if ($cachedCatalog !== null) {
            return $cachedCatalog;
        }

        $items = [
            // Samsung Phones (GSMArena)
            ['SAMSUNG', 'GALAXY S25 ULTRA', 'Mobile Phone', '2025', '6.9" Dynamic LTPO AMOLED 2X, Snapdragon 8 Elite'],
            ['SAMSUNG', 'GALAXY S25+', 'Mobile Phone', '2025', '6.7" Dynamic LTPO AMOLED 2X, Snapdragon 8 Elite'],
            ['SAMSUNG', 'GALAXY S25', 'Mobile Phone', '2025', '6.2" Dynamic LTPO AMOLED 2X, Snapdragon 8 Elite'],
            ['SAMSUNG', 'GALAXY S24 FE', 'Mobile Phone', '2024', '6.7" Dynamic AMOLED 2X 120Hz, Exynos 2400e'],
            ['SAMSUNG', 'GALAXY S24 ULTRA', 'Mobile Phone', '2024', '6.8" Dynamic LTPO AMOLED 2X, Snapdragon 8 Gen 3'],
            ['SAMSUNG', 'GALAXY S24+', 'Mobile Phone', '2024', '6.7" Dynamic LTPO AMOLED 2X, Exynos 2400 / SD 8 Gen 3'],
            ['SAMSUNG', 'GALAXY S24', 'Mobile Phone', '2024', '6.2" Dynamic LTPO AMOLED 2X, Exynos 2400 / SD 8 Gen 3'],
            ['SAMSUNG', 'GALAXY S23 FE', 'Mobile Phone', '2023', '6.4" Dynamic AMOLED 2X 120Hz, Exynos 2200 / SD 8 Gen 1'],
            ['SAMSUNG', 'GALAXY S23 ULTRA', 'Mobile Phone', '2023', '6.8" Dynamic AMOLED 2X 120Hz, Snapdragon 8 Gen 2'],
            ['SAMSUNG', 'GALAXY S23+', 'Mobile Phone', '2023', '6.6" Dynamic AMOLED 2X 120Hz, Snapdragon 8 Gen 2'],
            ['SAMSUNG', 'GALAXY S23', 'Mobile Phone', '2023', '6.1" Dynamic AMOLED 2X 120Hz, Snapdragon 8 Gen 2'],
            ['SAMSUNG', 'GALAXY S22 ULTRA', 'Mobile Phone', '2022', '6.8" Dynamic AMOLED 2X, Snapdragon 8 Gen 1 / Exynos 2200'],
            ['SAMSUNG', 'GALAXY S22+', 'Mobile Phone', '2022', '6.6" Dynamic AMOLED 2X, Snapdragon 8 Gen 1 / Exynos 2200'],
            ['SAMSUNG', 'GALAXY S22', 'Mobile Phone', '2022', '6.1" Dynamic AMOLED 2X, Snapdragon 8 Gen 1 / Exynos 2200'],
            ['SAMSUNG', 'GALAXY S21 FE', 'Mobile Phone', '2022', '6.4" Dynamic AMOLED 2X 120Hz, Snapdragon 888 / Exynos 2100'],
            ['SAMSUNG', 'GALAXY S21 ULTRA', 'Mobile Phone', '2021', '6.8" Dynamic AMOLED 2X 120Hz, Exynos 2100 / SD 888'],
            ['SAMSUNG', 'GALAXY S21+', 'Mobile Phone', '2021', '6.7" Dynamic AMOLED 2X 120Hz, Exynos 2100 / SD 888'],
            ['SAMSUNG', 'GALAXY S21', 'Mobile Phone', '2021', '6.2" Dynamic AMOLED 2X 120Hz, Exynos 2100 / SD 888'],
            ['SAMSUNG', 'GALAXY S20 FE', 'Mobile Phone', '2020', '6.5" Super AMOLED 120Hz, Snapdragon 865 / Exynos 990'],
            ['SAMSUNG', 'GALAXY S20 ULTRA', 'Mobile Phone', '2020', '6.9" Dynamic AMOLED 2X 120Hz, Exynos 990 / SD 865'],
            ['SAMSUNG', 'GALAXY S20+', 'Mobile Phone', '2020', '6.7" Dynamic AMOLED 2X 120Hz, Exynos 990 / SD 865'],
            ['SAMSUNG', 'GALAXY S20', 'Mobile Phone', '2020', '6.2" Dynamic AMOLED 2X 120Hz, Exynos 990 / SD 865'],
            ['SAMSUNG', 'GALAXY S10+', 'Mobile Phone', '2019', '6.4" Dynamic AMOLED, Exynos 9820 / Snapdragon 855'],
            ['SAMSUNG', 'GALAXY S10', 'Mobile Phone', '2019', '6.1" Dynamic AMOLED, Exynos 9820 / Snapdragon 855'],
            ['SAMSUNG', 'GALAXY NOTE 20 ULTRA', 'Mobile Phone', '2020', '6.9" Dynamic AMOLED 2X 120Hz, Exynos 990 / SD 865+'],
            ['SAMSUNG', 'GALAXY NOTE 20', 'Mobile Phone', '2020', '6.7" Super AMOLED+, Exynos 990 / Snapdragon 865+'],
            ['SAMSUNG', 'GALAXY NOTE 10+', 'Mobile Phone', '2019', '6.8" Dynamic AMOLED, Exynos 9825 / Snapdragon 855'],
            ['SAMSUNG', 'GALAXY NOTE 10', 'Mobile Phone', '2019', '6.3" Dynamic AMOLED, Exynos 9825 / Snapdragon 855'],
            ['SAMSUNG', 'GALAXY Z FOLD 6', 'Mobile Phone', '2024', '7.6" Foldable Dynamic LTPO AMOLED 2X, SD 8 Gen 3'],
            ['SAMSUNG', 'GALAXY Z FOLD 5', 'Mobile Phone', '2023', '7.6" Foldable Dynamic AMOLED 2X, Snapdragon 8 Gen 2'],
            ['SAMSUNG', 'GALAXY Z FOLD 4', 'Mobile Phone', '2022', '7.6" Foldable Dynamic AMOLED 2X, Snapdragon 8+ Gen 1'],
            ['SAMSUNG', 'GALAXY Z FLIP 6', 'Mobile Phone', '2024', '6.7" Foldable Dynamic LTPO AMOLED 2X, SD 8 Gen 3'],
            ['SAMSUNG', 'GALAXY Z FLIP 5', 'Mobile Phone', '2023', '6.7" Foldable Dynamic AMOLED 2X, Snapdragon 8 Gen 2'],
            ['SAMSUNG', 'GALAXY Z FLIP 4', 'Mobile Phone', '2022', '6.7" Foldable Dynamic AMOLED 2X, Snapdragon 8+ Gen 1'],
            ['SAMSUNG', 'GALAXY A55', 'Mobile Phone', '2024', '6.6" Super AMOLED 120Hz, Exynos 1480'],
            ['SAMSUNG', 'GALAXY A35', 'Mobile Phone', '2024', '6.6" Super AMOLED 120Hz, Exynos 1380'],
            ['SAMSUNG', 'GALAXY A25', 'Mobile Phone', '2024', '6.5" Super AMOLED 120Hz, Exynos 1280'],
            ['SAMSUNG', 'GALAXY A15', 'Mobile Phone', '2024', '6.5" Super AMOLED 90Hz, Helio G99'],
            ['SAMSUNG', 'GALAXY A54', 'Mobile Phone', '2023', '6.4" Super AMOLED 120Hz, Exynos 1380'],
            ['SAMSUNG', 'GALAXY A34', 'Mobile Phone', '2023', '6.6" Super AMOLED 120Hz, Dimensity 1080'],
            ['SAMSUNG', 'GALAXY A24', 'Mobile Phone', '2023', '6.5" Super AMOLED 90Hz, Helio G99'],
            ['SAMSUNG', 'GALAXY A14', 'Mobile Phone', '2023', '6.6" PLS LCD 90Hz, Exynos 850 / Helio G80'],
            ['SAMSUNG', 'GALAXY A53', 'Mobile Phone', '2022', '6.5" Super AMOLED 120Hz, Exynos 1280'],
            ['SAMSUNG', 'GALAXY A33', 'Mobile Phone', '2022', '6.4" Super AMOLED 90Hz, Exynos 1280'],
            ['SAMSUNG', 'GALAXY A73', 'Mobile Phone', '2022', '6.7" Super AMOLED+ 120Hz, Snapdragon 778G'],
            ['SAMSUNG', 'GALAXY A52S', 'Mobile Phone', '2021', '6.5" Super AMOLED 120Hz, Snapdragon 778G'],
            ['SAMSUNG', 'GALAXY A52', 'Mobile Phone', '2021', '6.5" Super AMOLED 90Hz, Snapdragon 720G'],
            ['SAMSUNG', 'GALAXY A51', 'Mobile Phone', '2020', '6.5" Super AMOLED, Exynos 9611'],
            ['SAMSUNG', 'GALAXY M54', 'Mobile Phone', '2023', '6.7" Super AMOLED+ 120Hz, Exynos 1380'],
            ['SAMSUNG', 'GALAXY M34', 'Mobile Phone', '2023', '6.5" Super AMOLED 120Hz, Exynos 1280'],

            // Apple iPhones & iPads & MacBooks
            ['APPLE', 'IPHONE 16 PRO MAX', 'Mobile Phone', '2024', '6.9" LTPO Super Retina XDR OLED, A18 Pro'],
            ['APPLE', 'IPHONE 16 PRO', 'Mobile Phone', '2024', '6.3" LTPO Super Retina XDR OLED, A18 Pro'],
            ['APPLE', 'IPHONE 16 PLUS', 'Mobile Phone', '2024', '6.7" Super Retina XDR OLED, Apple A18'],
            ['APPLE', 'IPHONE 16E', 'Mobile Phone', '2025', '6.1" Super Retina XDR OLED, Apple A18'],
            ['APPLE', 'IPHONE 16', 'Mobile Phone', '2024', '6.1" Super Retina XDR OLED, Apple A18'],
            ['APPLE', 'IPHONE 15 PRO MAX', 'Mobile Phone', '2023', '6.7" LTPO Super Retina XDR OLED, A17 Pro'],
            ['APPLE', 'IPHONE 15 PRO', 'Mobile Phone', '2023', '6.1" LTPO Super Retina XDR OLED, A17 Pro'],
            ['APPLE', 'IPHONE 15 PLUS', 'Mobile Phone', '2023', '6.7" Super Retina XDR OLED, Apple A16 Bionic'],
            ['APPLE', 'IPHONE 15', 'Mobile Phone', '2023', '6.1" Super Retina XDR OLED, Apple A16 Bionic'],
            ['APPLE', 'IPHONE 14 PRO MAX', 'Mobile Phone', '2022', '6.7" LTPO Super Retina XDR OLED, A16 Bionic'],
            ['APPLE', 'IPHONE 14 PRO', 'Mobile Phone', '2022', '6.1" LTPO Super Retina XDR OLED, A16 Bionic'],
            ['APPLE', 'IPHONE 14 PLUS', 'Mobile Phone', '2022', '6.7" Super Retina XDR OLED, Apple A15 Bionic'],
            ['APPLE', 'IPHONE 14', 'Mobile Phone', '2022', '6.1" Super Retina XDR OLED, Apple A15 Bionic'],
            ['APPLE', 'IPHONE 13 PRO MAX', 'Mobile Phone', '2021', '6.7" Super Retina XDR OLED 120Hz, A15 Bionic'],
            ['APPLE', 'IPHONE 13 PRO', 'Mobile Phone', '2021', '6.1" Super Retina XDR OLED 120Hz, A15 Bionic'],
            ['APPLE', 'IPHONE 13 MINI', 'Mobile Phone', '2021', '5.4" Super Retina XDR OLED, A15 Bionic'],
            ['APPLE', 'IPHONE 13', 'Mobile Phone', '2021', '6.1" Super Retina XDR OLED, A15 Bionic'],
            ['APPLE', 'IPHONE 12 PRO MAX', 'Mobile Phone', '2020', '6.7" Super Retina XDR OLED, A14 Bionic'],
            ['APPLE', 'IPHONE 12 PRO', 'Mobile Phone', '2020', '6.1" Super Retina XDR OLED, A14 Bionic'],
            ['APPLE', 'IPHONE 12', 'Mobile Phone', '2020', '6.1" Super Retina XDR OLED, A14 Bionic'],
            ['APPLE', 'IPHONE 11 PRO MAX', 'Mobile Phone', '2019', '6.5" Super Retina XDR OLED, A13 Bionic'],
            ['APPLE', 'IPHONE 11 PRO', 'Mobile Phone', '2019', '5.8" Super Retina XDR OLED, A13 Bionic'],
            ['APPLE', 'IPHONE 11', 'Mobile Phone', '2019', '6.1" Liquid Retina IPS LCD, A13 Bionic'],
            ['APPLE', 'IPHONE SE', 'Mobile Phone', '2022', '4.7" Retina IPS LCD, Apple A15 Bionic'],
            ['APPLE', 'IPHONE XS MAX', 'Mobile Phone', '2018', '6.5" Super Retina OLED, A12 Bionic'],
            ['APPLE', 'IPHONE XR', 'Mobile Phone', '2018', '6.1" Liquid Retina IPS LCD, A12 Bionic'],
            ['APPLE', 'IPHONE X', 'Mobile Phone', '2017', '5.8" Super Retina OLED, A11 Bionic'],
            ['APPLE', 'MACBOOK PRO 16 M4', 'Laptop', '2024', '16.2" Liquid Retina XDR, Apple M4 Pro / Max'],
            ['APPLE', 'MACBOOK PRO 14 M4', 'Laptop', '2024', '14.2" Liquid Retina XDR, Apple M4 / M4 Pro'],
            ['APPLE', 'MACBOOK PRO 16 M3', 'Laptop', '2023', '16.2" Liquid Retina XDR, Apple M3 Pro / Max'],
            ['APPLE', 'MACBOOK PRO 14 M3', 'Laptop', '2023', '14.2" Liquid Retina XDR, Apple M3 / M3 Pro'],
            ['APPLE', 'MACBOOK PRO 14 M2', 'Laptop', '2023', '14.2" Liquid Retina XDR, Apple M2 Pro / Max'],
            ['APPLE', 'MACBOOK PRO 14 M1', 'Laptop', '2021', '14.2" Liquid Retina XDR, Apple M1 Pro / Max'],
            ['APPLE', 'MACBOOK PRO 14', 'Laptop', '2023', '14.2" Liquid Retina XDR 120Hz, Apple Silicon M-Series'],
            ['APPLE', 'MACBOOK PRO 13 M2', 'Laptop', '2022', '13.3" Retina IPS, Apple M2'],
            ['APPLE', 'MACBOOK PRO 13 M1', 'Laptop', '2020', '13.3" Retina IPS, Apple M1'],
            ['APPLE', 'MACBOOK AIR 15 M3', 'Laptop', '2024', '15.3" Liquid Retina IPS, Apple M3'],
            ['APPLE', 'MACBOOK AIR 13 M3', 'Laptop', '2024', '13.6" Liquid Retina IPS, Apple M3'],
            ['APPLE', 'MACBOOK AIR M2', 'Laptop', '2022', '13.6" Liquid Retina IPS, Apple M2'],
            ['APPLE', 'MACBOOK AIR M1', 'Laptop', '2020', '13.3" Retina IPS, Apple M1'],
            ['APPLE', 'IPAD PRO M4', 'Tablet', '2024', '11"/13" Ultra Retina XDR Tandem OLED, Apple M4'],
            ['APPLE', 'IPAD AIR M2', 'Tablet', '2024', '11"/13" Liquid Retina IPS, Apple M2'],
            ['APPLE', 'IPAD AIR M1', 'Tablet', '2022', '10.9" Liquid Retina IPS, Apple M1'],
            ['APPLE', 'AIRPODS PRO 2', 'Headphones/Earbuds', '2022', 'Active Noise Cancellation, Apple H2 Chip'],

            // OnePlus (GSMArena)
            ['ONEPLUS', 'ONEPLUS 13R', 'Mobile Phone', '2025', '6.78" LTPO AMOLED 120Hz, Snapdragon 8 Gen 3'],
            ['ONEPLUS', 'ONEPLUS 13', 'Mobile Phone', '2025', '6.82" LTPO AMOLED 120Hz, Snapdragon 8 Elite'],
            ['ONEPLUS', 'ONEPLUS 12R', 'Mobile Phone', '2024', '6.78" LTPO4 AMOLED 120Hz, Snapdragon 8 Gen 2'],
            ['ONEPLUS', 'ONEPLUS 12', 'Mobile Phone', '2024', '6.82" LTPO AMOLED 120Hz, Snapdragon 8 Gen 3'],
            ['ONEPLUS', 'ONEPLUS 11R', 'Mobile Phone', '2023', '6.74" Fluid AMOLED 120Hz, Snapdragon 8+ Gen 1'],
            ['ONEPLUS', 'ONEPLUS 11', 'Mobile Phone', '2023', '6.7" LTPO3 Fluid AMOLED 120Hz, Snapdragon 8 Gen 2'],
            ['ONEPLUS', 'ONEPLUS 10 PRO', 'Mobile Phone', '2022', '6.7" LTPO2 Fluid AMOLED 120Hz, Snapdragon 8 Gen 1'],
            ['ONEPLUS', 'ONEPLUS 10T', 'Mobile Phone', '2022', '6.7" Fluid AMOLED 120Hz, Snapdragon 8+ Gen 1'],
            ['ONEPLUS', 'ONEPLUS 10R', 'Mobile Phone', '2022', '6.7" Fluid AMOLED 120Hz, Dimensity 8100-Max'],
            ['ONEPLUS', 'ONEPLUS 9 PRO', 'Mobile Phone', '2021', '6.7" LTPO Fluid2 AMOLED 120Hz, Snapdragon 888'],
            ['ONEPLUS', 'ONEPLUS 9RT', 'Mobile Phone', '2021', '6.62" AMOLED 120Hz, Snapdragon 888'],
            ['ONEPLUS', 'ONEPLUS 9R', 'Mobile Phone', '2021', '6.55" Fluid AMOLED 120Hz, Snapdragon 870'],
            ['ONEPLUS', 'ONEPLUS 9', 'Mobile Phone', '2021', '6.55" Fluid AMOLED 120Hz, Snapdragon 888'],
            ['ONEPLUS', 'ONEPLUS 8T', 'Mobile Phone', '2020', '6.55" Fluid AMOLED 120Hz, Snapdragon 865'],
            ['ONEPLUS', 'ONEPLUS 8 PRO', 'Mobile Phone', '2020', '6.78" Fluid AMOLED 120Hz, Snapdragon 865'],
            ['ONEPLUS', 'ONEPLUS 8', 'Mobile Phone', '2020', '6.55" Fluid AMOLED 90Hz, Snapdragon 865'],
            ['ONEPLUS', 'ONEPLUS 7T', 'Mobile Phone', '2019', '6.55" Fluid AMOLED 90Hz, Snapdragon 855+'],
            ['ONEPLUS', 'ONEPLUS 7 PRO', 'Mobile Phone', '2019', '6.67" Fluid AMOLED 90Hz, Snapdragon 855'],
            ['ONEPLUS', 'ONEPLUS NORD 4', 'Mobile Phone', '2024', '6.74" Fluid AMOLED 120Hz, Snapdragon 7+ Gen 3'],
            ['ONEPLUS', 'ONEPLUS NORD CE 4', 'Mobile Phone', '2024', '6.7" Fluid AMOLED 120Hz, Snapdragon 7 Gen 3'],
            ['ONEPLUS', 'ONEPLUS NORD 3', 'Mobile Phone', '2023', '6.74" Fluid AMOLED 120Hz, Dimensity 9000'],
            ['ONEPLUS', 'ONEPLUS NORD CE 3 LITE', 'Mobile Phone', '2023', '6.72" IPS LCD 120Hz, Snapdragon 695'],
            ['ONEPLUS', 'ONEPLUS NORD CE 3', 'Mobile Phone', '2023', '6.7" Fluid AMOLED 120Hz, Snapdragon 782G'],
            ['ONEPLUS', 'ONEPLUS NORD 2T', 'Mobile Phone', '2022', '6.43" AMOLED 90Hz, Dimensity 1300'],
            ['ONEPLUS', 'ONEPLUS NORD 2', 'Mobile Phone', '2021', '6.43" Fluid AMOLED 90Hz, Dimensity 1200'],
            ['ONEPLUS', 'ONEPLUS NORD', 'Mobile Phone', '2020', '6.44" Fluid AMOLED 90Hz, Snapdragon 765G'],

            // Xiaomi / Redmi / Poco (GSMArena)
            ['XIAOMI', 'XIAOMI 14 ULTRA', 'Mobile Phone', '2024', '6.73" LTPO AMOLED 120Hz, Snapdragon 8 Gen 3'],
            ['XIAOMI', 'XIAOMI 14', 'Mobile Phone', '2024', '6.36" LTPO OLED 120Hz, Snapdragon 8 Gen 3'],
            ['XIAOMI', 'XIAOMI 13 PRO', 'Mobile Phone', '2023', '6.73" LTPO AMOLED 120Hz, Snapdragon 8 Gen 2'],
            ['XIAOMI', 'XIAOMI 13', 'Mobile Phone', '2023', '6.36" OLED 120Hz, Snapdragon 8 Gen 2'],
            ['XIAOMI', 'REDMI NOTE 14 PRO', 'Mobile Phone', '2024', '6.67" AMOLED 120Hz, Dimensity 7300 Ultra'],
            ['XIAOMI', 'REDMI NOTE 14', 'Mobile Phone', '2024', '6.67" AMOLED 120Hz, Helio G99 Ultra'],
            ['XIAOMI', 'REDMI NOTE 13 PRO+', 'Mobile Phone', '2024', '6.67" AMOLED 120Hz, Dimensity 7200 Ultra'],
            ['XIAOMI', 'REDMI NOTE 13 PRO', 'Mobile Phone', '2024', '6.67" AMOLED 120Hz, Snapdragon 7s Gen 2'],
            ['XIAOMI', 'REDMI NOTE 13', 'Mobile Phone', '2024', '6.67" AMOLED 120Hz, Snapdragon 685'],
            ['XIAOMI', 'REDMI NOTE 12 PRO', 'Mobile Phone', '2023', '6.67" AMOLED 120Hz, Dimensity 1080'],
            ['XIAOMI', 'REDMI NOTE 12', 'Mobile Phone', '2023', '6.67" AMOLED 120Hz, Snapdragon 685'],
            ['XIAOMI', 'REDMI NOTE 11 PRO', 'Mobile Phone', '2022', '6.67" Super AMOLED 120Hz, Helio G96 / SD 695'],
            ['XIAOMI', 'REDMI NOTE 11', 'Mobile Phone', '2022', '6.43" AMOLED 90Hz, Snapdragon 680'],
            ['XIAOMI', 'REDMI NOTE 10 PRO', 'Mobile Phone', '2021', '6.67" Super AMOLED 120Hz, Snapdragon 732G'],
            ['XIAOMI', 'POCO F6', 'Mobile Phone', '2024', '6.67" AMOLED 120Hz, Snapdragon 8s Gen 3'],
            ['XIAOMI', 'POCO X6 PRO', 'Mobile Phone', '2024', '6.67" AMOLED 120Hz, Dimensity 8300 Ultra'],
            ['XIAOMI', 'POCO F5', 'Mobile Phone', '2023', '6.67" AMOLED 120Hz, Snapdragon 7+ Gen 2'],
            ['XIAOMI', 'POCO X5 PRO', 'Mobile Phone', '2023', '6.67" AMOLED 120Hz, Snapdragon 778G'],

            // Google Pixel / Nothing / Oppo / Vivo / Realme / Moto / Infinix / Tecno
            ['GOOGLE', 'PIXEL 9 PRO XL', 'Mobile Phone', '2024', '6.8" LTPO OLED 120Hz, Google Tensor G4'],
            ['GOOGLE', 'PIXEL 9 PRO', 'Mobile Phone', '2024', '6.3" LTPO OLED 120Hz, Google Tensor G4'],
            ['GOOGLE', 'PIXEL 9', 'Mobile Phone', '2024', '6.3" OLED 120Hz, Google Tensor G4'],
            ['GOOGLE', 'PIXEL 8A', 'Mobile Phone', '2024', '6.1" OLED 120Hz, Google Tensor G3'],
            ['GOOGLE', 'PIXEL 8 PRO', 'Mobile Phone', '2023', '6.7" LTPO OLED 120Hz, Google Tensor G3'],
            ['GOOGLE', 'PIXEL 8', 'Mobile Phone', '2023', '6.2" OLED 120Hz, Google Tensor G3'],
            ['GOOGLE', 'PIXEL 7A', 'Mobile Phone', '2023', '6.1" OLED 90Hz, Google Tensor G2'],
            ['GOOGLE', 'PIXEL 7 PRO', 'Mobile Phone', '2022', '6.7" LTPO AMOLED 120Hz, Google Tensor G2'],
            ['GOOGLE', 'PIXEL 7', 'Mobile Phone', '2022', '6.3" AMOLED 90Hz, Google Tensor G2'],
            ['GOOGLE', 'PIXEL 6A', 'Mobile Phone', '2022', '6.1" OLED, Google Tensor'],
            ['GOOGLE', 'PIXEL 6 PRO', 'Mobile Phone', '2021', '6.7" LTPO AMOLED 120Hz, Google Tensor'],
            ['GOOGLE', 'PIXEL 6', 'Mobile Phone', '2021', '6.4" AMOLED 90Hz, Google Tensor'],
            ['NOTHING', 'NOTHING PHONE (2A)', 'Mobile Phone', '2024', '6.7" AMOLED 120Hz, Dimensity 7200 Pro'],
            ['NOTHING', 'NOTHING PHONE (2)', 'Mobile Phone', '2023', '6.7" LTPO OLED 120Hz, Snapdragon 8+ Gen 1'],
            ['NOTHING', 'NOTHING PHONE (1)', 'Mobile Phone', '2022', '6.55" OLED 120Hz, Snapdragon 778G+'],
            ['OPPO', 'OPPO RENO 12', 'Mobile Phone', '2024', '6.7" AMOLED 120Hz, Dimensity 7300 Energy'],
            ['OPPO', 'OPPO RENO 11', 'Mobile Phone', '2024', '6.7" AMOLED 120Hz, Dimensity 7050'],
            ['OPPO', 'OPPO RENO 8', 'Mobile Phone', '2022', '6.4" AMOLED 90Hz, Dimensity 1300'],
            ['VIVO', 'VIVO V30', 'Mobile Phone', '2024', '6.78" AMOLED 120Hz, Snapdragon 7 Gen 3'],
            ['VIVO', 'VIVO V29', 'Mobile Phone', '2023', '6.78" AMOLED 120Hz, Snapdragon 778G'],
            ['VIVO', 'VIVO V27', 'Mobile Phone', '2023', '6.78" AMOLED 120Hz, Dimensity 7200'],
            ['REALME', 'REALME 12 PRO', 'Mobile Phone', '2024', '6.7" AMOLED 120Hz, Snapdragon 6 Gen 1'],
            ['REALME', 'REALME 11 PRO', 'Mobile Phone', '2023', '6.7" AMOLED 120Hz, Dimensity 7050'],
            ['MOTOROLA', 'MOTO EDGE 50', 'Mobile Phone', '2024', '6.7" pOLED 120Hz, Snapdragon 7 Gen 1 AE'],
            ['MOTOROLA', 'MOTO G84', 'Mobile Phone', '2023', '6.5" pOLED 120Hz, Snapdragon 695'],
            ['INFINIX', 'INFINIX NOTE 40', 'Mobile Phone', '2024', '6.78" AMOLED 120Hz, Helio G99 Ultimate'],
            ['INFINIX', 'INFINIX NOTE 30', 'Mobile Phone', '2023', '6.78" IPS LCD 120Hz, Helio G99'],
            ['TECNO', 'TECNO CAMON 30', 'Mobile Phone', '2024', '6.78" AMOLED 120Hz, Helio G99 Ultimate'],
            ['TECNO', 'TECNO CAMON 20', 'Mobile Phone', '2023', '6.67" AMOLED, Helio G85'],
            ['NOKIA', 'NOKIA G42', 'Mobile Phone', '2023', '6.56" IPS LCD 90Hz, Snapdragon 480+'],
            ['HUAWEI', 'HUAWEI NOVA 11', 'Mobile Phone', '2023', '6.7" OLED 120Hz, Snapdragon 778G'],
            ['HONOR', 'HONOR X9B', 'Mobile Phone', '2023', '6.78" AMOLED 120Hz, Snapdragon 6 Gen 1'],

            // Laptops (Notebookcheck)
            ['LENOVO', 'THINKPAD T14 GEN 5', 'Laptop', '2024', '14" WUXGA IPS, Intel Core Ultra / Ryzen 8040U'],
            ['LENOVO', 'THINKPAD T14 GEN 4', 'Laptop', '2023', '14" WUXGA IPS, Intel Core 13th Gen / Ryzen 7040U'],
            ['LENOVO', 'THINKPAD T14 GEN 3', 'Laptop', '2022', '14" WUXGA IPS 16:10, Intel Core 12th Gen / Ryzen 6000'],
            ['LENOVO', 'THINKPAD T14 GEN 2', 'Laptop', '2021', '14" FHD IPS, Intel Core 11th Gen / Ryzen 5000 Pro'],
            ['LENOVO', 'THINKPAD T14', 'Laptop', '2020', '14" FHD IPS, Intel Core 10th Gen / Ryzen 4000 Pro'],
            ['LENOVO', 'THINKPAD X1 CARBON GEN 12', 'Laptop', '2024', '14" 2.8K OLED / IPS, Intel Core Ultra'],
            ['LENOVO', 'THINKPAD X1 CARBON GEN 11', 'Laptop', '2023', '14" WUXGA / OLED, Intel Core 13th Gen'],
            ['LENOVO', 'IDEAPAD SLIM 5', 'Laptop', '2023', '14"/16" WUXGA IPS / OLED, Core 13th Gen / Ryzen 7000'],
            ['LENOVO', 'IDEAPAD SLIM 3', 'Laptop', '2023', '15.6" FHD IPS, Intel Core i3/i5 13th Gen / Ryzen 7000'],
            ['LENOVO', 'LEGION 5', 'Laptop', '2023', '15.6" WQHD 165Hz, Ryzen 7 / Intel Core i7, RTX 4060'],
            ['LENOVO', 'LOQ 15', 'Laptop', '2023', '15.6" FHD 144Hz IPS, Core i5/i7 13th Gen, RTX 4050/4060'],
            ['DELL', 'XPS 13 9340', 'Laptop', '2024', '13.4" FHD+ / 3K OLED, Intel Core Ultra'],
            ['DELL', 'XPS 13', 'Laptop', '2022', '13.4" FHD+ / UHD+ InfinityEdge, Intel Core 12th/13th Gen'],
            ['DELL', 'XPS 15 9530', 'Laptop', '2023', '15.6" 3.5K OLED / FHD+, Intel Core i7/i9, RTX 4060/4070'],
            ['DELL', 'INSPIRON 15', 'Laptop', '2023', '15.6" FHD 120Hz WVA, Intel Core 13th Gen / Ryzen 5'],
            ['DELL', 'LATITUDE 5440', 'Laptop', '2023', '14" FHD IPS, Intel Core i5/i7 13th Gen'],
            ['HP', 'ELITEBOOK 840 G10', 'Laptop', '2023', '14" WUXGA IPS, Intel Core i5/i7 13th Gen'],
            ['HP', 'ELITEBOOK 840 G9', 'Laptop', '2022', '14" WUXGA IPS 16:10, Intel Core 12th Gen'],
            ['HP', 'ELITEBOOK 840 G8', 'Laptop', '2021', '14" FHD IPS, Intel Core 11th Gen'],
            ['HP', 'PROBOOK 450 G10', 'Laptop', '2023', '15.6" FHD IPS, Intel Core 13th Gen'],
            ['HP', 'PAVILION 15', 'Laptop', '2023', '15.6" FHD IPS, Intel Core i5/i7 13th Gen / Ryzen 5/7'],
            ['HP', 'VICTUS 15', 'Laptop', '2023', '15.6" FHD 144Hz IPS, Intel Core i5 / Ryzen 5, RTX 3050/4050'],
            ['HP', 'ENVY X360 15', 'Laptop', '2023', '15.6" FHD / OLED Touch, Intel Core 13th Gen / Ryzen 7'],
            ['HP', 'OMEN 16', 'Laptop', '2023', '16.1" QHD 165Hz, Core i7 / Ryzen 7, RTX 4060/4070'],
            ['ASUS', 'ROG ZEPHYRUS G14', 'Laptop', '2023', '14" QHD+ 165Hz Nebula, Ryzen 9 7940HS, RTX 4060/4070'],
            ['ASUS', 'TUF GAMING A15', 'Laptop', '2023', '15.6" FHD 144Hz IPS, Ryzen 7 7735HS, RTX 4050/4060'],
            ['ASUS', 'ZENBOOK 14 OLED', 'Laptop', '2024', '14" 3K 120Hz OLED, Intel Core Ultra 5/7'],
            ['ASUS', 'VIVOBOOK 15', 'Laptop', '2023', '15.6" FHD OLED / IPS, Intel Core 13th Gen / Ryzen 7'],
            ['ACER', 'ASPIRE 5', 'Laptop', '2023', '15.6" FHD IPS, Intel Core i5 13th Gen'],
            ['ACER', 'NITRO V 15', 'Laptop', '2023', '15.6" FHD 144Hz IPS, Core i5-13420H, RTX 4050'],
            ['ACER', 'NITRO 5', 'Laptop', '2022', '15.6" FHD 144Hz IPS, Core i5/i7 12th Gen, RTX 3050/3060'],
            ['ACER', 'SWIFT GO 14', 'Laptop', '2023', '14" 2.8K OLED, Intel Core i5/i7 13th Gen'],
            ['MICROSOFT', 'SURFACE PRO 11', 'Laptop', '2024', '13" PixelSense 120Hz OLED, Snapdragon X Elite/Plus'],
            ['MICROSOFT', 'SURFACE PRO 9', 'Laptop', '2022', '13" PixelSense 120Hz, Intel Core i5/i7 12th Gen'],

            // Consoles & Audio
            ['SONY', 'PS5 PRO', 'Game Console', '2024', 'AMD Ryzen Zen 2 + RDNA Pro 16.7 TFLOPS, 2TB SSD'],
            ['SONY', 'PS5 SLIM', 'Game Console', '2023', 'AMD Ryzen Zen 2 + RDNA 2, 1TB SSD'],
            ['SONY', 'PS5', 'Game Console', '2020', 'AMD Ryzen Zen 2 + RDNA 2 10.28 TFLOPS, 825GB SSD'],
            ['SONY', 'PS4 PRO', 'Game Console', '2016', 'AMD Jaguar 4.2 TFLOPS, 1TB HDD'],
            ['MICROSOFT', 'XBOX SERIES X', 'Game Console', '2020', 'AMD Zen 2 + RDNA 2 12 TFLOPS, 1TB NVMe SSD'],
            ['MICROSOFT', 'XBOX SERIES S', 'Game Console', '2020', 'AMD Zen 2 + RDNA 2 4 TFLOPS, 512GB NVMe SSD'],
            ['NINTENDO', 'NINTENDO SWITCH OLED', 'Game Console', '2021', '7.0" OLED Touchscreen, NVIDIA Tegra X1'],
            ['NINTENDO', 'NINTENDO SWITCH', 'Game Console', '2017', '6.2" IPS LCD, NVIDIA Tegra X1'],
            ['VALVE', 'STEAM DECK OLED', 'Game Console', '2023', '7.4" HDR OLED 90Hz, 6nm AMD Zen 2 APU'],
            ['VALVE', 'STEAM DECK', 'Game Console', '2022', '7.0" IPS LCD 60Hz, AMD Zen 2 + RDNA 2 APU'],
            ['SONY', 'WH-1000XM5', 'Headphones/Earbuds', '2022', '30mm Driver, Dual Noise Sensor HD Processor QN1'],
            ['SONY', 'WH-1000XM4', 'Headphones/Earbuds', '2020', '40mm Driver, QN1 Noise Canceling Processor'],
        ];

        $out = [];
        foreach ($items as [$b, $m, $t, $y, $s]) {
            $out[] = [
                'brand' => $b,
                'model_name' => $m,
                'device_type' => $t,
                'year' => $y,
                'specs' => $s,
            ];
        }

        return $cachedCatalog = $out;
    }
}
