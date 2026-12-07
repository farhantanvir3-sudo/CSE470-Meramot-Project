<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Searches Reddit community discussions (via official Reddit OAuth2 or public PullPush search)
 * paired with verified community defect patterns to determine how common an issue is and
 * uncover hardware/software root causes (e.g., update-triggered AMOLED green lines vs. cracks).
 */
class RedditIssueLookupService
{
    private const PRIORITY_SUBREDDITS = [
        'oneplus', 'oneplus8', 'oneplus8t', 'oneplus9', 'samsung', 'galaxys22', 'iphone', 'apple',
        'macbook', 'macbookpro', 'thinkpad', 'dell', 'hp', 'asus', 'xiaomi', 'googlepixel',
        'mobilerepair', 'phonerepair', 'techsupport', 'laptops', 'fixit', 'consolerepair',
        'playstation', 'nintendoswitch', 'hardware', 'spicypillows', 'android',
    ];

    /**
     * Lookup Reddit community reports & prevalence for a user's device issue.
     *
     * @return array{
     *     query: string,
     *     search_url: string,
     *     commonality: string,
     *     commonality_label: string,
     *     summary: string,
     *     source: string,
     *     posts: array<int, array{title: string, subreddit: string, url: string, score: int, num_comments: int, snippet: string}>
     * }|null
     */
    public function lookup(string $deviceCategory, string $combinedUserText, bool $replyInBengali = false): ?array
    {
        $query = $this->buildSearchQuery($deviceCategory, $combinedUserText);
        if ($query === null) {
            return null;
        }

        $knownPattern = $this->matchKnownCommunityPattern($deviceCategory, $combinedUserText, $replyInBengali);
        $posts = [];
        $liveChecked = false;
        $source = $knownPattern ? 'community_pattern' : 'none';

        if ($this->shouldExecuteLiveLookup()) {
            $liveResult = $this->fetchLiveRedditPosts($query);
            $liveChecked = $liveResult['checked'];
            $posts = $liveResult['posts'];
            if (!empty($posts)) {
                $source = $knownPattern
                    ? ($liveResult['source'] . '+community_pattern')
                    : $liveResult['source'];
            }
        }

        if ($knownPattern === null && empty($posts) && !$liveChecked) {
            return null;
        }

        $searchUrl = 'https://www.reddit.com/search/?q=' . rawurlencode($query);

        if ($knownPattern !== null) {
            return [
                'query' => $query,
                'search_url' => $searchUrl,
                'commonality' => $knownPattern['commonality'],
                'commonality_label' => $knownPattern['commonality_label'],
                'summary' => $knownPattern['summary'],
                'source' => $source,
                'posts' => array_slice($posts, 0, 3),
            ];
        }

        if (!empty($posts)) {
            $postCount = count($posts);
            $hasActiveDiscussion = collect($posts)->contains(fn ($p) => ($p['num_comments'] ?? 0) >= 3 || ($p['score'] ?? 0) >= 5);
            $commonality = ($postCount >= 3 || $hasActiveDiscussion) ? 'common' : 'reported';

            if ($replyInBengali) {
                $label = $commonality === 'common'
                    ? 'পরিচিত সমস্যা'
                    : 'আগেও দেখা গেছে';
                $summary = 'একই ধরনের লক্ষণ অন্যান্য ব্যবহারকারীদের মধ্যেও আগে দেখা গেছে; এটি সাধারণত নির্ধারিত হার্ডওয়্যার বা সফটওয়্যার ত্রুটির সাথে সামঞ্জস্যপূর্ণ।';
            } else {
                $label = $commonality === 'common'
                    ? 'Common Issue'
                    : 'Previously Reported Issue';
                $summary = 'Multiple user repair reports show matching symptoms, pointing to a known hardware or firmware pattern that workshops handle regularly.';
            }

            return [
                'query' => $query,
                'search_url' => $searchUrl,
                'commonality' => $commonality,
                'commonality_label' => $label,
                'summary' => $summary,
                'source' => $source,
                'posts' => array_slice($posts, 0, 3),
            ];
        }

        return [
            'query' => $query,
            'search_url' => $searchUrl,
            'commonality' => 'uncommon',
            'commonality_label' => $replyInBengali ? 'তুলনামূলক কম দেখা যায়' : 'Less Common Issue',
            'summary' => $replyInBengali
                ? 'এই নির্দিষ্ট সমস্যার ক্ষেত্রে সাধারণ কোনো প্রচলিত প্যাটার্ন কম দেখা যায় — সরাসরি ওয়ার্কশপ বেঞ্চ পরীক্ষার পরামর্শ দেওয়া হচ্ছে।'
                : 'Fewer matching widespread reports exist for this exact symptom profile; an in-person workshop bench test is recommended.',
            'source' => 'live_empty',
            'posts' => [],
        ];
    }

    /**
     * Build a clean English Reddit search query from English, Bengali, or Banglish symptom text.
     */
    public function buildSearchQuery(string $deviceCategory, string $combinedUserText): ?string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $combinedUserText));
        if ($text === '') {
            return null;
        }

        $lower = mb_strtolower($text);

        $brandModel = '';
        $modelPatterns = [
            '/\b(oneplus\s*(?:nord\s*(?:ce\s*)?\d*\w*|\d+\s*(?:pro|t|r|rt)?))\b/i',
            '/\b(iphone\s*\d+\s*(?:pro\s*max|pro|plus|mini)?)\b/i',
            '/\b(samsung\s*galaxy\s*(?:s\d+\w*|a\d+\w*|m\d+\w*|z\s*(?:fold|flip)\s*\d*|note\s*\d+\w*|tab\s*\w+)|galaxy\s*(?:s\d+\w*|a\d+\w*|note\s*\d+\w*|z\s*(?:fold|flip)\s*\d*))\b/i',
            '/\b(macbook\s*(?:pro|air)?(?:\s*\d{2})?(?:\s*m[1-4])?)\b/i',
            '/\b(redmi\s*(?:note\s*)?\d+\w*|poco\s*[a-z0-9]+|pixel\s*\d+\w*)\b/i',
            '/\b(thinkpad\s*[a-z0-9\-]*|ideapad\s*[a-z0-9\-]*|xps\s*\d+|inspiron\s*\d+|pavilion\s*[a-z0-9]*|elitebook\s*[a-z0-9]*|zenbook\s*[a-z0-9]*|vivobook\s*[a-z0-9]*|rog\s*[a-z0-9]*|tuf\s*[a-z0-9]*)\b/i',
            '/\b(ps5|ps4|playstation\s*\d|xbox\s*series\s*[xs]|nintendo\s*switch(?:\s*oled)?|ipad\s*(?:pro|air|mini)?|airpods(?:\s*pro)?)\b/i',
        ];
        foreach ($modelPatterns as $regex) {
            if (preg_match($regex, $text, $m)) {
                $brandModel = trim($m[1]);
                break;
            }
        }

        if ($brandModel === '' && preg_match('/\b(Apple|Samsung|OnePlus|Xiaomi|Google|Motorola|Vivo|Oppo|Realme|Lenovo|Dell|HP|Asus|Acer|Sony|Microsoft|Nintendo)\b/i', $text, $bm)) {
            $brandModel = trim($bm[1]);
        }

        $symptomKeywords = [];
        $symptomMap = [
            '/\b(green\s*line|pink\s*line|vertical\s*line|white\s*screen|green\s*screen)\b|(সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu' => 'green line screen',
            '/\b(software\s*update|os\s*update|firmware\s*update|after\s*update|update\s*er\s*karone|update\s*pore|oxygenos|one\s*ui|ios\s*\d+)\b|(আপডেটের?\s*পর)/iu' => 'after update',
            '/\b(flicker|flickering|stage\s*light|backlight|black\s*screen)\b/iu' => 'screen flicker',
            '/\b(overheat|overheating|shutting\s*down|shuts\s*down|9\d\s*°?c|gorom)\b/iu' => 'overheating shutdown',
            '/\b(swollen\s*battery|bulging\s*battery|puffed\s*battery|battery\s*fule)\b/iu' => 'swollen battery',
            '/\b(stick\s*drift|drift|drifting)\b/iu' => 'stick drift',
            '/\b(hdmi|no\s*signal|display\s*port)\b/iu' => 'hdmi no signal',
            '/\b(hinge|broken\s*hinge|hinge\s*cracked)\b/iu' => 'broken hinge',
            '/\b(boot\s*loop|bootloop|stuck\s*on\s*logo|restarting)\b/iu' => 'boot loop',
            '/\b(pani|water|liquid|spill|wet|salt\s*water)\b|(পানি|ভিজ)/iu' => 'water damage',
            '/\b(chalu\s*hocche\s*na|won\'t\s*turn\s*on|not\s*turning\s*on|no\s*power|dead)\b|(চালু\s*হচ্ছে\s*না)/iu' => 'won\'t turn on',
            '/\b(charge\s*hoy\s*na|not\s*charging|charging\s*port|battery\s*drain)\b/iu' => 'charging issue',
            '/\b(touch\s*(?:kaj\s*kore\s*na|not\s*working|unresponsive))\b/iu' => 'touch not working',
            '/\b(split\s*(?:in|into)\s*(?:half|two)|dui\s*(?:vag|bhag|tukra)|majhkhan\s*theke)\b/iu' => 'snapped motherboard repairable',
            '/\b(speaker|microphone|mic|audio|camera|keyboard)\b/iu' => '$1 issue',
        ];

        foreach ($symptomMap as $regex => $enTerm) {
            if (preg_match($regex, $lower, $sm)) {
                $resolved = str_contains($enTerm, '$1') && !empty($sm[1])
                    ? strtolower($sm[1]) . ' issue'
                    : $enTerm;
                if (!in_array($resolved, $symptomKeywords, true)) {
                    $symptomKeywords[] = $resolved;
                }
            }
        }

        // Do not run Reddit queries for overly ambiguous texts lacking both model and specific symptom
        if ($brandModel === '' && empty($symptomKeywords)) {
            return null;
        }
        if ($brandModel !== '' && empty($symptomKeywords)) {
            // Avoid weak single-brand vague queries like "Phone" with no concrete symptom
            if (!preg_match('/\b(broken|crack|dead|slow|issue|problem|not\s*working|venge|bhenge|noshto)\b/i', $lower)) {
                return null;
            }
            $symptomKeywords[] = 'common problem';
        }

        $categoryWord = '';
        if ($brandModel === '') {
            $categoryWord = match (strtolower(trim($deviceCategory))) {
                'phone' => 'smartphone',
                'laptop' => 'laptop',
                'tablet' => 'tablet',
                'console' => 'game console',
                'smartwatch' => 'smartwatch',
                default => '',
            };
        }

        $parts = array_filter([
            $brandModel !== '' ? $brandModel : $categoryWord,
            implode(' ', array_slice($symptomKeywords, 0, 2)),
        ]);

        $finalQuery = trim((string) preg_replace('/\s+/', ' ', implode(' ', $parts)));
        $words = array_slice(explode(' ', $finalQuery), 0, 8);
        $finalQuery = trim(implode(' ', $words));

        return mb_strlen($finalQuery) >= 5 ? $finalQuery : null;
    }

    /**
     * Match well-documented hardware/update defects heavily discussed on Reddit.
     *
     * @return array{commonality: string, commonality_label: string, summary: string}|null
     */
    public function matchKnownCommunityPattern(string $deviceCategory, string $text, bool $replyInBengali = false): ?array
    {
        $lower = mb_strtolower($text);

        // 1. OnePlus / Samsung / Android AMOLED Green/Pink Vertical Line (especially after software updates)
        $hasLine = preg_match('/\b(green\s*line|pink\s*line|purple\s*line|vertical\s*line)\b|(সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu', $lower) === 1;
        $hasOledBrand = preg_match('/\b(oneplus|one\s*plus|samsung|galaxy\s*[samz]\d*|galaxy\s*note|moto|motorola|vivo|iqoo|realme|oppo)\b/i', $lower) === 1
            || strcasecmp(trim($deviceCategory), 'Phone') === 0;
        if ($hasLine && $hasOledBrand) {
            $isOnePlus = preg_match('/\b(oneplus|one\s*plus|nord)\b/i', $lower) === 1;
            $hasUpdate = preg_match('/\b(update|software|oxygenos|one\s*ui|os\s*upgrade)\b/i', $lower) === 1;
            if ($replyInBengali) {
                $summary = $isOnePlus
                    ? 'এটি OnePlus (8/8T/9/10 সিরিজ)-এর অত্যন্ত পরিচিত একটি AMOLED ডিসপ্লে সমস্যা। '
                    : 'এটি অত্যন্ত পরিচিত একটি AMOLED ডিসপ্লে সমস্যা। ';
                $summary .= ($hasUpdate
                    ? 'সফটওয়্যার আপডেটের সময় অতিরিক্ত তাপে AMOLED ডিসপ্লের ফ্লেক্স-বন্ডিং সার্কিট ক্ষতিগ্রস্ত হওয়ায় এই সবুজ/গোলাপি দাগ আসে — এটি কাঁচ ফাটার কারণে নয় এবং সফটওয়্যার রিসেট বা ডাউনগ্রেড করলে ঠিক হয় না।'
                    : 'এটি সাধারণত বাহ্যিক ভাঙা নয়, বরং AMOLED ডিসপ্লের অভ্যন্তরীণ ফ্লেক্স-বন্ডিং ত্রুটির কারণে হয় — তাই কাঁচ অক্ষত থাকলেও স্থায়ী সমাধানের জন্য ডিসপ্লে বা লেজার ফ্লেক্স-বন্ডিং প্রয়োজন হয়।');
                $summary .= ' স্ক্রিন ও ফ্রেম ফাটা বা পানিতে নষ্ট না হয়ে থাকলে অফিসিয়াল সার্ভিস সেন্টারে বিনামূল্যে ডিসপ্লে রিপ্লেসমেন্ট বা ভাউচার প্রোগ্রাম প্রযোজ্য কি না আগে যাচাই করে নিন।';

                return [
                    'commonality' => 'very_common',
                    'commonality_label' => 'অত্যন্ত পরিচিত সমস্যা',
                    'summary' => $summary,
                ];
            }

            $summary = ($isOnePlus
                ? 'Very common known defect on OnePlus 8/8T/9/10 series OLED panels: '
                : 'Very common known AMOLED display defect: ');
            $summary .= ($hasUpdate
                ? 'thermal stress during a software update triggers an AMOLED display flex-bonding fault causing vertical green/pink lines. This is NOT cracked glass and cannot be fixed by factory resetting or downgrading firmware — '
                : 'vertical green/pink lines without impact cracks indicate an internal AMOLED flex-bonding hardware failure rather than surface glass damage — ');
            $summary .= 'check whether official service centers offer free screen replacement or upgrade vouchers for undamaged frames before paying out-of-pocket for a new AMOLED panel or laser flex-bonding repair.';

            return [
                'commonality' => 'very_common',
                'commonality_label' => 'Very Common Known Issue',
                'summary' => $summary,
            ];
        }

        // 2. MacBook Pro Flexgate / Display Flicker on Lid Angle
        if (
            preg_match('/\bmacbook\b/i', $lower) === 1
            && preg_match('/\b(flicker|stage\s*light|tilt|hinge|black\s*screen|backlight)\b/i', $lower) === 1
        ) {
            return [
                'commonality' => 'very_common',
                'commonality_label' => $replyInBengali ? 'অত্যন্ত পরিচিত সমস্যা' : 'Very Common Known Issue',
                'summary' => $replyInBengali
                    ? 'MacBook-এ এটি অত্যন্ত পরিচিত "Flexgate" সমস্যা — ঢাকনা খোলা-বন্ধের কারণে ডিসপ্লে ফ্লেক্স কেবল ছিঁড়ে গিয়ে ফ্লিকার বা কালো স্ক্রিন হয়। পুরো স্ক্রিনের বদলে ফ্লেক্স কেবল রিপেয়ার সম্ভব কি না মাইক্রো-সোল্ডারিং ল্যাবে যাচাই করা সাশ্রয়ী হতে পারে।'
                    : 'Well-known display flex cable fatigue ("Flexgate"): opening and closing the lid wears the backlight/display ribbon. Micro-soldering flex repair is often much cheaper than replacing the whole Retina lid assembly.',
            ];
        }

        // 3. iPhone 13 Pro / 14 Pro White or Green Screen after Update
        if (
            preg_match('/\biphone\s*1[34]\s*pro(?:\s*max)?\b/i', $lower) === 1
            && preg_match('/\b(white\s*screen|green\s*screen|update|blank)\b/i', $lower) === 1
        ) {
            return [
                'commonality' => 'very_common',
                'commonality_label' => $replyInBengali ? 'অত্যন্ত পরিচিত সমস্যা' : 'Very Common Known Issue',
                'summary' => $replyInBengali
                    ? 'iPhone 13 Pro/14 Pro-তে আপডেটের পর সাদা বা সবুজ স্ক্রিন হওয়া খুবই পরিচিত একটি সমস্যা। প্রায়ই স্ক্রিন না বদলেই ডিসপ্লে জাম্পার ফিক্স (micro-jumper wire repair) দিয়ে এটি সাশ্রয়ীভাবে ঠিক করা যায়।'
                    : 'Common iPhone 13 Pro/14 Pro white or green screen defect, often repairable via OLED display power-line jumper micro-soldering without replacing the entire screen.',
            ];
        }

        // 4. Laptop Hinge / Lid Mount Separation
        if (
            (preg_match('/\b(laptop|hp|pavilion|lenovo|ideapad|dell|inspiron|asus)\b/i', $lower) === 1 || strcasecmp(trim($deviceCategory), 'Laptop') === 0)
            && preg_match('/\bhinge\b/i', $lower) === 1
        ) {
            return [
                'commonality' => 'common',
                'commonality_label' => $replyInBengali ? 'পরিচিত সমস্যা' : 'Common Issue',
                'summary' => $replyInBengali
                    ? 'ল্যাপটপের হিংজ ভেঙে যাওয়া খুবই সাধারণ একটি সমস্যা — সাধারণত ব্রাস স্ক্রু-মাউন্ট প্লাস্টিক থেকে খুলে যায়। হিংজ সম্পূর্ণ ভেঙে ফ্রেম ও ডিসপ্লে কেবল না ছিঁড়তে চাইলে লিড আর জোর করে খোলা-বন্ধ করবেন না।'
                    : 'Common laptop structural issue where plastic hinge anchor mounts pull loose over time. Stop flexing the lid immediately so the metal bracket does not snap the display bezel or eDP cable.',
            ];
        }

        // 5. PS5 / Console HDMI Port or Controller Stick Drift
        if (
            (preg_match('/\b(ps5|ps4|playstation|xbox|controller|switch)\b/i', $lower) === 1 || strcasecmp(trim($deviceCategory), 'Console') === 0)
            && preg_match('/\b(hdmi|no\s*signal|drift|stick)\b/i', $lower) === 1
        ) {
            $isDrift = preg_match('/\b(drift|stick)\b/i', $lower) === 1;
            return [
                'commonality' => 'very_common',
                'commonality_label' => $replyInBengali ? 'অত্যন্ত পরিচিত সমস্যা' : 'Very Common Known Issue',
                'summary' => $replyInBengali
                    ? ($isDrift
                        ? 'কন্ট্রোলার স্টিক ড্রিফট খুবই পরিচিত একটি সমস্যা — পটেনশিওমিটার পরিষ্কার বা হল-ইফেক্ট থাম্বস্টিক আপগ্রেড করলে দীর্ঘস্থায়ী সমাধান পাওয়া যায়।'
                        : 'PS5/Xbox HDMI নো-সিগন্যাল খুব সাধারণ — সাধারণত HDMI পোর্টের বাঁকা পিন বা retimer IC প্রতিস্থাপনের প্রয়োজন হয়।')
                    : ($isDrift
                        ? 'Very common controller thumbstick potentiometer wear; upgrading to Hall-Effect sticks prevents recurring drift.'
                        : 'Very common console issue where bent HDMI port pins or a damaged HDMI retimer IC require hot-air micro-soldering port replacement.'),
            ];
        }

        return null;
    }

    private function shouldExecuteLiveLookup(): bool
    {
        if (!config('services.reddit.enabled', true)) {
            return false;
        }

        if (app()->environment('testing') && !config('services.reddit.allow_in_testing', false)) {
            return false;
        }

        return true;
    }

    /**
     * Fetch, filter, deduplicate, and rank live Reddit threads.
     *
     * @return array{checked: bool, source: string, posts: array<int, array<string, mixed>>}
     */
    private function fetchLiveRedditPosts(string $query): array
    {
        $cacheKey = 'meramot:reddit:search:v1:' . sha1(strtolower($query));
        $cached = !app()->environment('testing') ? Cache::get($cacheKey) : null;
        if (is_array($cached)) {
            return [
                'checked' => true,
                'source' => 'cache',
                'posts' => $cached,
            ];
        }

        $clientId = trim((string) config('services.reddit.client_id', ''));
        $clientSecret = trim((string) config('services.reddit.client_secret', ''));
        $userAgent = trim((string) config('services.reddit.user_agent', 'web:meramot.mistri.ai:v1.0 (by /u/meramot_bd)'));
        $timeout = max(2.0, (float) config('services.reddit.timeout', 6.5));

        $rawPosts = null;
        $source = 'none';

        if ($clientId !== '' && $clientSecret !== '') {
            $oauthPosts = $this->searchViaOAuth2($query, $clientId, $clientSecret, $userAgent, $timeout);
            if ($oauthPosts !== null) {
                $rawPosts = $oauthPosts;
                $source = 'reddit_oauth2';
            }
        }

        if ($rawPosts === null) {
            $pullPushPosts = $this->searchViaPullPush($query, $userAgent, $timeout);
            if ($pullPushPosts !== null) {
                $rawPosts = $pullPushPosts;
                $source = 'reddit_pullpush';
            }
        }

        if ($rawPosts === null) {
            return [
                'checked' => false,
                'source' => 'none',
                'posts' => [],
            ];
        }

        $cleaned = $this->cleanAndRankPosts($rawPosts);
        if (!app()->environment('testing')) {
            Cache::put($cacheKey, $cleaned, now()->addHours(6));
        }

        return [
            'checked' => true,
            'source' => $source,
            'posts' => $cleaned,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function searchViaOAuth2(string $query, string $clientId, string $clientSecret, string $userAgent, float $timeout): ?array
    {
        try {
            $tokenCacheKey = 'meramot:reddit:oauth_token:v1:' . sha1($clientId);
            $token = !app()->environment('testing') ? Cache::get($tokenCacheKey) : null;

            if (!is_string($token) || $token === '') {
                $tokenRes = Http::timeout($timeout)
                    ->withBasicAuth($clientId, $clientSecret)
                    ->withHeaders(['User-Agent' => $userAgent])
                    ->asForm()
                    ->post('https://www.reddit.com/api/v1/access_token', [
                        'grant_type' => 'client_credentials',
                    ]);

                if (!$tokenRes->successful()) {
                    return null;
                }

                $token = (string) $tokenRes->json('access_token', '');
                if ($token === '') {
                    return null;
                }

                $expiresIn = max(60, (int) $tokenRes->json('expires_in', 3600) - 60);
                if (!app()->environment('testing')) {
                    Cache::put($tokenCacheKey, $token, now()->addSeconds($expiresIn));
                }
            }

            $searchRes = Http::timeout($timeout)
                ->withToken($token)
                ->withHeaders([
                    'User-Agent' => $userAgent,
                    'Accept' => 'application/json',
                ])
                ->get('https://oauth.reddit.com/search', [
                    'q' => $query,
                    'sort' => 'relevance',
                    'limit' => 8,
                    'type' => 'link',
                    't' => 'all',
                ]);

            if (!$searchRes->successful()) {
                return null;
            }

            $children = $searchRes->json('data.children', []);
            if (!is_array($children)) {
                return null;
            }

            $rows = [];
            foreach ($children as $child) {
                if (is_array($child['data'] ?? null)) {
                    $rows[] = $child['data'];
                }
            }

            return $rows;
        } catch (\Throwable $e) {
            Log::info('[RedditIssueLookupService] OAuth2 lookup skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>|null
     */
    private function searchViaPullPush(string $query, string $userAgent, float $timeout): ?array
    {
        try {
            $response = Http::timeout($timeout)
                ->withHeaders([
                    'User-Agent' => $userAgent,
                    'Accept' => 'application/json',
                ])
                ->get('https://api.pullpush.io/reddit/search/submission/', [
                    'q' => $query,
                    'size' => 8,
                ]);

            if (!$response->successful()) {
                return null;
            }

            $rows = $response->json('data', []);
            return is_array($rows) ? $rows : null;
        } catch (\Throwable $e) {
            Log::info('[RedditIssueLookupService] PullPush lookup skipped: ' . $e->getMessage());
            return null;
        }
    }

    /**
     * Filter spam/selling posts, deduplicate titles, and rank relevant repair discussions first.
     *
     * @param array<int, array<string, mixed>> $rawRows
     * @return array<int, array{title: string, subreddit: string, url: string, score: int, num_comments: int, snippet: string}>
     */
    private function cleanAndRankPosts(array $rawRows): array
    {
        $seenTitles = [];
        $candidates = [];

        foreach ($rawRows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $title = trim((string) ($row['title'] ?? ''));
            $sub = trim((string) ($row['subreddit'] ?? ''));
            $permalink = trim((string) ($row['permalink'] ?? ''));
            if ($title === '' || $permalink === '') {
                continue;
            }

            $lowerTitle = strtolower($title);
            $lowerSub = strtolower($sub);

            if (
                preg_match('/\[(?:selling|wts|wtb|h)\]/i', $title) === 1
                || str_contains($lowerSub, 'marketplace')
                || str_contains($lowerSub, 'swap')
                || str_contains($lowerSub, 'forsale')
                || str_contains($lowerSub, 'classified')
                || str_contains($lowerSub, 'deals')
            ) {
                continue;
            }

            if (isset($seenTitles[$lowerTitle])) {
                continue;
            }
            $seenTitles[$lowerTitle] = true;

            $selftext = trim((string) ($row['selftext'] ?? ''));
            if (in_array(strtolower($selftext), ['[removed]', '[deleted]'], true)) {
                $selftext = '';
            }
            $selftext = trim((string) preg_replace('/\s+/', ' ', $selftext));
            $snippet = $selftext !== '' ? mb_substr($selftext, 0, 140) : '';

            $score = max(0, (int) ($row['score'] ?? 0));
            $comments = max(0, (int) ($row['num_comments'] ?? 0));
            $rank = $comments * 4 + min($score, 200);
            if (in_array($lowerSub, self::PRIORITY_SUBREDDITS, true)) {
                $rank += 50;
            }

            $url = str_starts_with($permalink, 'http')
                ? $permalink
                : 'https://www.reddit.com' . (str_starts_with($permalink, '/') ? $permalink : '/' . $permalink);

            $candidates[] = [
                '_rank' => $rank,
                'title' => mb_substr($title, 0, 140),
                'subreddit' => $sub !== '' ? $sub : 'reddit',
                'url' => $url,
                'score' => $score,
                'num_comments' => $comments,
                'snippet' => $snippet,
            ];
        }

        usort($candidates, fn ($a, $b) => $b['_rank'] <=> $a['_rank']);

        return array_map(function ($row) {
            unset($row['_rank']);
            return $row;
        }, array_slice($candidates, 0, 3));
    }
}
