<?php

namespace App\Services;

use App\Models\ServicePackage;
use App\Models\ShopService;
use App\Models\SparePartListing;
use Illuminate\Support\Facades\Schema;

/**
 * Handles structured Mistri AI draft preparation, exact model-number gating
 * (with photo identification and sibling-device fallback), and database +
 * community-informed repair cost estimation in BDT.
 */
class MistriDraftAndCostService
{
    private const GENERIC_MODELS = [
        'phone', 'mobile', 'mobile phone', 'smartphone', 'android', 'android phone',
        'laptop', 'notebook', 'pc', 'desktop', 'computer',
        'tablet', 'tab', 'console', 'game console', 'smartwatch', 'watch',
        'device', 'unknown', 'n/a', 'na', 'none', 'model', 'generic',
    ];

    /**
     * Strip UI meta-action prompts so they never pollute extracted titles/descriptions.
     */
    public function stripMetaPrompts(string $text): string
    {
        $lines = preg_split('/\r?\n/', trim($text)) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $trim = trim($line);
            if ($trim === '') {
                continue;
            }
            if ($this->isMetaControlMessage($trim)) {
                continue;
            }
            $kept[] = $trim;
        }

        return trim(implode("\n", $kept));
    }

    public function isMetaControlMessage(string $message): bool
    {
        $clean = trim($message);
        if ($clean === '') {
            return true;
        }

        if (preg_match('/^prepare\s+a\s+repair\s+request\s+draft\b/i', $clean) === 1) {
            return true;
        }

        if (preg_match('/^(i\s+don\'t\s+know\s+the\s+(exact\s+)?model(\s+number)?\.?|i\s+cannot\s+upload\s+a\s+photo\s+right\s+now.*|মডেল\s*নম্বর\s*জানি\s*না[।.]?|ছবি\s*ছাড়া\s*নিকটবর্তী\s*মডেল\s*ম্যাচ\s*করুন[।.]?)$/iu', $clean) === 1) {
            return true;
        }

        return false;
    }

    /**
     * Extract normalized device category, brand, specific model, year, and specs
     * from user turns merged with optional AI-detected draft fields.
     *
     * @param array<string, mixed>|null $aiDraft
     * @return array{
     *   device_type: string,
     *   brand: string,
     *   model_name: string,
     *   year: string,
     *   specs: string,
     *   has_specific_model: bool,
     *   cleaned_conversation: string
     * }
     */
    public function extractDeviceIdentity(string $conversationText, string $deviceCategory, ?array $aiDraft = null): array
    {
        $cleanedText = $this->stripMetaPrompts($conversationText);
        $scanText = $cleanedText !== '' ? $cleanedText : trim($conversationText);

        $brand = '';
        $modelName = '';
        $year = '';
        $specs = '';

        $modelPatterns = [
            // Apple
            '/\b(iPhone\s*(?:1[1-6]|X|XR|XS|SE|\d{1,2})(?:\s*(?:Pro\s*Max|Pro|Plus|Mini|e))?)\b/i' => 'Apple',
            '/\b(MacBook\s*(?:Pro|Air)(?:\s*(?:1[3-6](?:\s*(?:inch|"))?))?(?:\s*M[1-4](?:\s*(?:Pro|Max|Ultra))?)?)\b/i' => 'Apple',
            '/\b(iPad\s*(?:Pro|Air|Mini)(?:\s*\d{1,2}(?:\.\d)?)?(?:\s*M[1-4])?)\b/i' => 'Apple',
            '/\b(Apple\s*Watch\s*(?:Series\s*\d+|Ultra\s*\d*|SE))\b/i' => 'Apple',
            '/\b(AirPods\s*(?:Pro(?:\s*\d)?|Max|\d+)?)\b/i' => 'Apple',

            // OnePlus (specific numbered / Nord models before generic brand check)
            '/\b(OnePlus\s*(?:Nord\s*(?:CE\s*\d*(?:\s*Lite)?|N\d+|\d+T?)?|\d{1,2}(?:[RT]|(?:\s+(?:Pro|R|RT|T)))?|Open|Pad))\b/i' => 'OnePlus',

            // Samsung
            '/\b((?:Samsung\s*)?Galaxy\s*(?:S2[0-5]|S10|S\d{1,2}|A\d{2}s?|M\d{2}|F\d{2}|Z\s*(?:Fold|Flip)\s*\d*|Note\s*\d{1,2}|Tab\s*[A-Z0-9\s]+|Book\s*[A-Z0-9\s]+)(?:\s*(?:Ultra|Plus|\+|FE|5G))?)\b/i' => 'Samsung',
            '/\b(Galaxy\s*Watch\s*\d+\w*|Galaxy\s*Buds\s*\w+)\b/i' => 'Samsung',

            // Xiaomi / Redmi / Poco
            '/\b(Redmi\s*(?:Note\s*)?\d{1,2}[A-Z]*(?:\s*(?:Pro\+?|Pro\s*Max|Plus|5G|4G|S|C|T))?)\b/i' => 'Xiaomi',
            '/\b(Poco\s*[FXMC]\d+\s*(?:Pro|GT|Neo|5G)?)\b/i' => 'Xiaomi',
            '/\b(Xiaomi\s*\d{1,2}[T]?(?:\s*(?:Pro|Ultra|Lite))?)\b/i' => 'Xiaomi',

            // Google Pixel
            '/\b((?:Google\s*)?Pixel\s*(?:\d{1,2}a?|\d{1,2}\s*Pro(?:\s*XL|\s*Fold)?|Fold))\b/i' => 'Google',

            // Oppo / Vivo / Realme / Motorola / Nothing / Infinix / Tecno / Nokia / Huawei / Honor
            '/\b(Oppo\s*(?:Reno\s*\d+\w*|Find\s*[XN]\d*\w*|[AFK]\d+\w*))\b/i' => 'Oppo',
            '/\b(Vivo\s*[VYXTS]\d+\w*|iQOO\s*(?:Neo\s*)?\d+\w*)\b/i' => 'Vivo',
            '/\b(Realme\s*(?:GT\s*[A-Z0-9\s]*|Narzo\s*\d+\w*|C\d+\w*|\d{1,2}(?:\s*(?:Pro\+?|5G|i))?))\b/i' => 'Realme',
            '/\b(Moto(?:rola)?\s*(?:Edge\s*\d+\w*|G\d+\w*|Razr\s*\d*\w*))\b/i' => 'Motorola',
            '/\b(Nothing\s*Phone\s*\(?\d[a-z]?\)?)\b/i' => 'Nothing',
            '/\b(Infinix\s*(?:Hot|Note|Zero|Smart|GT)\s*\d+\w*)\b/i' => 'Infinix',
            '/\b(Tecno\s*(?:Spark|Camon|Pova|Phantom)\s*\d+\w*)\b/i' => 'Tecno',
            '/\b(Huawei\s*(?:P\d+|Mate\s*\d+|Nova\s*\d+)\w*)\b/i' => 'Huawei',
            '/\b(Honor\s*(?:\d+\w*|Magic\s*\d+\w*|X\d+\w*))\b/i' => 'Honor',
            '/\b(Nokia\s*[A-Z0-9\.]+)\b/i' => 'Nokia',

            // Laptops
            '/\b(ThinkPad\s*[A-Z]\d+[a-z0-9\-]*(?:\s*Gen\s*\d+)?|IdeaPad\s*(?:Slim|Gaming|Flex)?\s*[A-Z0-9\-]+|Legion\s*(?:5|7|Slim|Pro)?\s*[A-Z0-9\-]*|Yoga\s*[A-Z0-9\-]+|LOQ\s*[A-Z0-9\-]*)\b/i' => 'Lenovo',
            '/\b(XPS\s*\d{2}(?:\s*\d{4})?|Inspiron\s*\d{2,4}[a-z0-9\-]*|Latitude\s*\d{4}|Vostro\s*\d{4}|Alienware\s*[A-Z0-9\-]+|Dell\s*G1[56])\b/i' => 'Dell',
            '/\b(Pavilion\s*(?:x360\s*|Gaming\s*)?\d{2}[a-z0-9\-]*|EliteBook\s*(?:Folio\s*)?\d{3,4}(?:\s*G\d+)?|ProBook\s*\d{3,4}(?:\s*G\d+)?|Envy\s*(?:x360\s*)?\d{2}[a-z0-9\-]*|Victus\s*\d{2}|Omen\s*\d{2}|Spectre\s*x360|HP\s*(?:14s|15s|240\s*G\d+|250\s*G\d+))\b/i' => 'HP',
            '/\b(Zenbook\s*[A-Z0-9\-]+|Vivobook\s*(?:Pro|S|Go)?\s*\d{2}[A-Z0-9\-]*|ROG\s*(?:Zephyrus|Strix|Flow)?\s*[A-Z0-9\-]+|TUF\s*(?:Gaming|Dash)?\s*[AF]\d{2})\b/i' => 'Asus',
            '/\b(Aspire\s*[A-Z0-9\-]+|Nitro\s*(?:5|V|\d+)[A-Z0-9\-]*|Predator\s*Helios\s*[A-Z0-9\-]*|Swift\s*[A-Z0-9\-]+)\b/i' => 'Acer',
            '/\b(MSI\s*(?:Modern|Katana|Cyborg|GF63|Stealth|Prestige|Raider)\s*[A-Z0-9\-]*)\b/i' => 'MSI',
            '/\b(Surface\s*(?:Pro|Laptop|Go|Book)\s*\d*)\b/i' => 'Microsoft',

            // Consoles & Audio
            '/\b(PS5(?:\s*(?:Slim|Pro|Digital))?|PS4(?:\s*(?:Slim|Pro))?|PlayStation\s*[45])\b/i' => 'Sony',
            '/\b(Xbox\s*(?:Series\s*[XS]|One\s*[XS]?))\b/i' => 'Microsoft',
            '/\b(Nintendo\s*Switch(?:\s*(?:OLED|Lite))?|Switch\s*OLED)\b/i' => 'Nintendo',
            '/\b(Steam\s*Deck(?:\s*OLED)?)\b/i' => 'Valve',
            '/\b(WH-1000XM[345]|WF-1000XM[345])\b/i' => 'Sony',
            '/\b(JBL\s*(?:Flip|Charge|Pulse|Xtreme|Tune|Live)\s*\d*)\b/i' => 'JBL',
        ];

        foreach ($modelPatterns as $regex => $detectedBrand) {
            if (preg_match($regex, $scanText, $match)) {
                $brand = $detectedBrand;
                $candidateModel = trim((string) preg_replace('/\s+/', ' ', $match[1]));
                $candidateModel = trim((string) preg_replace('/^Samsung\s+/i', '', $candidateModel));
                $candidateModel = trim((string) preg_replace('/^Google\s+/i', '', $candidateModel));
                $modelName = $candidateModel;
                break;
            }
        }

        if ($brand === '') {
            foreach (['Apple', 'Samsung', 'OnePlus', 'Xiaomi', 'Lenovo', 'Dell', 'HP', 'Asus', 'Acer', 'Oppo', 'Vivo', 'Realme', 'Google', 'Motorola', 'Nothing', 'Infinix', 'Tecno', 'Sony', 'Microsoft', 'Nintendo', 'MSI', 'Gigabyte', 'Huawei', 'Honor', 'Nokia'] as $candidateBrand) {
                if (preg_match('/\b' . preg_quote($candidateBrand, '/') . '\b/i', $scanText)) {
                    $brand = $candidateBrand;
                    break;
                }
            }
        }

        if (preg_match('/\b(201[6-9]|202[0-6])\b/', $scanText, $ym)) {
            $year = $ym[1];
        }

        // Merge with AI-extracted draft fields (supports Vision identification from images)
        if (is_array($aiDraft)) {
            $aiBrand = trim((string) ($aiDraft['brand'] ?? ''));
            $aiModel = trim((string) ($aiDraft['model_name'] ?? ''));
            $aiYear = preg_replace('/\D/', '', (string) ($aiDraft['year'] ?? '')) ?? '';
            $aiSpecs = trim((string) ($aiDraft['specs'] ?? ''));

            if ($brand === '' && $aiBrand !== '' && strcasecmp($aiBrand, 'Generic') !== 0 && strcasecmp($aiBrand, 'Unknown') !== 0) {
                $brand = $aiBrand;
            }
            if ($aiModel !== '' && $this->isSpecificModelName($aiModel)) {
                if ($modelName === '' || mb_strlen($aiModel) >= mb_strlen($modelName)) {
                    $modelName = $aiModel;
                }
            }
            if ($year === '' && strlen($aiYear) === 4) {
                $year = $aiYear;
            }
            if ($specs === '' && $aiSpecs !== '') {
                $specs = $aiSpecs;
            }
        }

        $gemini = app(GeminiHydrogenService::class);
        $resolvedCategory = (trim($deviceCategory) === '' || strcasecmp(trim($deviceCategory), 'Auto') === 0)
            ? ($gemini->inferDeviceCategoryFromText($scanText . ' ' . $brand . ' ' . $modelName) ?? 'Other')
            : $deviceCategory;
        $aiDeviceType = is_array($aiDraft) ? trim((string) ($aiDraft['device_type'] ?? '')) : '';
        $normalizedType = $this->normalizeStandardDeviceType($aiDeviceType !== '' ? $aiDeviceType : $resolvedCategory);

        // If normalizedType ended up Other/Laptop inaccurately when brand/model strongly identifies Phone/Tablet/Console
        if ($normalizedType === 'Other' || ($resolvedCategory === 'Other' && $brand !== '')) {
            if (in_array(strtolower($brand), ['oneplus', 'oppo', 'vivo', 'realme', 'infinix', 'tecno', 'nokia', 'motorola', 'nothing', 'xiaomi'], true) || preg_match('/\b(iphone|galaxy\s*[samz]|pixel)\b/i', $modelName)) {
                $normalizedType = 'Mobile Phone';
            } elseif (preg_match('/\b(macbook|thinkpad|ideapad|vivobook|zenbook|pavilion|elitebook|inspiron|latitude|xps)\b/i', $modelName)) {
                $normalizedType = 'Laptop';
            }
        }

        if ($year === '' && preg_match('/\((201[6-9]|202[0-6])\)/', $modelName, $ym2)) {
            $year = $ym2[1];
        }

        if ($specs === '' && $modelName !== '' && $this->isSpecificModelName($modelName)) {
            $specs = $this->lookupSpecsHintFromDatabase($brand, $modelName);
        }

        $hasSpecificModel = $modelName !== '' && $this->isSpecificModelName($modelName);

        return [
            'device_type' => $normalizedType,
            'brand' => $brand,
            'model_name' => $hasSpecificModel ? $modelName : '',
            'year' => $year,
            'specs' => $specs,
            'has_specific_model' => $hasSpecificModel,
            'cleaned_conversation' => $cleanedText,
        ];
    }

    public function isSpecificModelName(string $modelName): bool
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', $modelName));
        if ($clean === '' || mb_strlen($clean) < 2) {
            return false;
        }
        $lower = strtolower($clean);
        if (in_array($lower, self::GENERIC_MODELS, true)) {
            return false;
        }
        // Single generic brand name with no series/number isn't a specific model
        if (in_array($lower, ['apple', 'samsung', 'oneplus', 'xiaomi', 'lenovo', 'dell', 'hp', 'asus', 'acer', 'google', 'sony', 'oppo', 'vivo', 'realme'], true)) {
            return false;
        }
        if (str_contains($lower, 'sibling') || str_contains($lower, 'unconfirmed') || str_contains($lower, 'unknown model')) {
            return false;
        }

        return true;
    }

    /**
     * Evaluate the 3-step Model-Number Gate:
     *   1. Specific model present -> 'ready'
     *   2. Model missing & user hasn't declared unknown -> 'ask_model'
     *   3. User declared unknown model & no photo uploaded/cannot upload -> 'ask_photo_for_model'
     *   4. Photo uploaded (or user declined photo) & still unidentified -> 'sibling_fallback'
     *
     * @param array<string, mixed> $identity
     * @param array<int, array<string, mixed>> $history
     * @return array{
     *   status: string,
     *   model_uncertain: bool,
     *   brand: string,
     *   model_name: string,
     *   specs: string
     * }
     */
    public function evaluateModelGate(
        array $identity,
        string $latestMessage,
        string $conversationText,
        bool $conversationHasImages,
        array $history = []
    ): array {
        if (!empty($identity['has_specific_model'])) {
            return [
                'status' => 'ready',
                'model_uncertain' => false,
                'brand' => (string) ($identity['brand'] ?? ''),
                'model_name' => (string) ($identity['model_name'] ?? ''),
                'specs' => (string) ($identity['specs'] ?? ''),
            ];
        }

        $allTextParts = [trim($conversationText . "\n" . $latestMessage)];
        foreach ($history as $turn) {
            if (is_array($turn) && !empty($turn['text']) && strtolower((string) ($turn['role'] ?? '')) === 'user') {
                $allTextParts[] = trim((string) $turn['text']);
            }
        }
        $allText = implode("\n", array_filter($allTextParts));

        $cannotUploadPhoto = $this->userCannotUploadPhoto($allText);
        $requestedSiblingFallback = preg_match('/\b(sibling\s*(?:device|model)|without\s*photo)\b|(ছবি\s*ছাড়া|নিকটবর্তী\s*মডেল\s*ম্যাচ)/iu', $allText) === 1;
        $userDeclaredUnknown = $this->userDeclaredModelUnknown($allText) || $cannotUploadPhoto || $requestedSiblingFallback;
        $previouslyAskedForPhoto = $this->assistantPreviouslyAskedForPhoto($history);

        if ($userDeclaredUnknown || ($previouslyAskedForPhoto && $conversationHasImages)) {
            if (!$conversationHasImages && !$cannotUploadPhoto && !$requestedSiblingFallback && !$previouslyAskedForPhoto) {
                return [
                    'status' => 'ask_photo_for_model',
                    'model_uncertain' => true,
                    'brand' => (string) ($identity['brand'] ?? ''),
                    'model_name' => '',
                    'specs' => '',
                ];
            }

            $sibling = $this->resolveClosestSiblingDevice(
                (string) ($identity['device_type'] ?? 'Mobile Phone'),
                (string) ($identity['brand'] ?? ''),
                $allText
            );

            return [
                'status' => 'sibling_fallback',
                'model_uncertain' => true,
                'brand' => $sibling['brand'],
                'model_name' => $sibling['model_name'],
                'specs' => (string) (($identity['specs'] ?? '') !== '' ? $identity['specs'] : $sibling['specs']),
            ];
        }

        return [
            'status' => 'ask_model',
            'model_uncertain' => false,
            'brand' => (string) ($identity['brand'] ?? ''),
            'model_name' => '',
            'specs' => '',
        ];
    }

    public function userDeclaredModelUnknown(string $text): bool
    {
        return preg_match(
            '/\b(don\'t\s*know\s*(?:the\s*)?(?:exact\s*)?model|do\s*not\s*know\s*(?:the\s*)?(?:exact\s*)?model|not\s*sure\s*(?:about|of|which)\s*(?:the\s*)?model|forgot\s*(?:the\s*)?model|unknown\s*model|no\s*idea\s*(?:what|which)\s*model|can\'t\s*(?:find|check|tell)\s*(?:the\s*)?model|model\s*(?:number\s*)?(?:jani\s*na|janina|mone\s*nai|mone\s*nei|bolte\s*parchi\s*na|kothay\s*dekhte\s*hoy)|kon\s*model\s*(?:jani\s*na|janina))\b|(মডেল\s*(?:নম্বর\s*)?(?:জানি\s*না|মনে\s*নেই|বলতে\s*পারছি\s*না)|কোন\s*মডেল\s*জানি\s*না)/iu',
            $text
        ) === 1;
    }

    public function userCannotUploadPhoto(string $text): bool
    {
        return preg_match(
            '/\b(cannot\s*upload|can\'t\s*(?:upload|take|attach|send)\s*(?:a\s*)?photo|no\s*photo|don\'t\s*have\s*(?:a\s*)?photo|without\s*photo|skip\s*photo|sibling\s*(?:device|model)|chobi\s*(?:nai|nei|dite\s*parchi\s*na|chara))\b|(ছবি\s*(?:নেই|দিতে\s*পারছি\s*না|ছাড়া)|নিকটবর্তী\s*মডেল)/iu',
            $text
        ) === 1;
    }

    /**
     * @param array<int, array<string, mixed>> $history
     */
    private function assistantPreviouslyAskedForPhoto(array $history): bool
    {
        foreach ($history as $turn) {
            if (!is_array($turn) || strtolower((string) ($turn['role'] ?? '')) !== 'assistant') {
                continue;
            }
            if (($turn['model_gate'] ?? '') === 'ask_photo_for_model') {
                return true;
            }
            $txt = mb_strtolower((string) ($turn['text'] ?? ''));
            if (
                str_contains($txt, 'please upload 1–2 clear photos')
                || str_contains($txt, 'please upload 1-2 clear photos')
                || str_contains($txt, 'upload 1–2 clear photos')
                || str_contains($txt, 'upload 1-2 clear photos')
                || str_contains($txt, 'sibling device')
                || str_contains($txt, 'ডিভাইসের পেছনের অংশ')
                || str_contains($txt, '১–২টি পরিষ্কার ছবি আপলোড করুন')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve closest matching sibling model family when exact model cannot be verified.
     *
     * @return array{brand: string, model_name: string, specs: string}
     */
    public function resolveClosestSiblingDevice(string $deviceType, string $brand, string $symptomsText): array
    {
        $cleanBrand = trim($brand);
        $lowerBrand = strtolower($cleanBrand);
        $lowerText = mb_strtolower($symptomsText);
        $isAmoledSymptom = preg_match('/\b(amoled|oled|green\s*line|pink\s*line|curved)\b|(সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu', $lowerText) === 1;
        $isGaming = preg_match('/\b(gaming|rtx|gtx|144hz|165hz|fan\s*loud|thermal)\b/i', $lowerText) === 1;

        if ($deviceType === 'Mobile Phone') {
            return match ($lowerBrand) {
                'samsung' => [
                    'brand' => 'Samsung',
                    'model_name' => $isAmoledSymptom
                        ? 'Galaxy S / Note AMOLED Series (Sibling Match)'
                        : 'Galaxy A / S Series (Sibling Match)',
                    'specs' => '6.4–6.7" AMOLED Smartphone Architecture',
                ],
                'oneplus' => [
                    'brand' => 'OnePlus',
                    'model_name' => $isAmoledSymptom
                        ? 'OnePlus 8 / 9 AMOLED Series (Sibling Match)'
                        : 'OnePlus Nord / 8 Series (Sibling Match)',
                    'specs' => 'Fluid AMOLED Smartphone Architecture',
                ],
                'apple' => [
                    'brand' => 'Apple',
                    'model_name' => 'iPhone 13 / 14 Series (Sibling Match)',
                    'specs' => 'Super Retina XDR OLED / Lightning-USB-C',
                ],
                'xiaomi' => [
                    'brand' => 'Xiaomi',
                    'model_name' => 'Redmi Note 11 / 12 Series (Sibling Match)',
                    'specs' => 'Xiaomi / Redmi Mid-Range Smartphone Architecture',
                ],
                'google' => [
                    'brand' => 'Google',
                    'model_name' => 'Pixel 6a / 7 Series (Sibling Match)',
                    'specs' => 'Google Tensor OLED Smartphone Architecture',
                ],
                'oppo', 'vivo', 'realme', 'infinix', 'tecno', 'motorola', 'nothing', 'nokia', 'huawei', 'honor' => [
                    'brand' => $cleanBrand,
                    'model_name' => "{$cleanBrand} Smartphone Series (Sibling Match)",
                    'specs' => "{$cleanBrand} Android Smartphone Architecture",
                ],
                default => [
                    'brand' => $cleanBrand !== '' ? $cleanBrand : 'Android / Smartphone',
                    'model_name' => 'Smartphone Series (Closest Sibling Match)',
                    'specs' => 'Display / Battery / USB-C Assembly Unconfirmed',
                ],
            };
        }

        if ($deviceType === 'Laptop') {
            return match ($lowerBrand) {
                'apple' => [
                    'brand' => 'Apple',
                    'model_name' => 'MacBook Air / Pro Series (Sibling Match)',
                    'specs' => '13–14" Retina Laptop Architecture',
                ],
                'hp' => [
                    'brand' => 'HP',
                    'model_name' => $isGaming ? 'HP Victus / Pavilion Gaming Series (Sibling Match)' : 'HP Pavilion 15 / EliteBook Series (Sibling Match)',
                    'specs' => '14–15.6" x86 Laptop Architecture',
                ],
                'dell' => [
                    'brand' => 'Dell',
                    'model_name' => 'Dell Inspiron / Latitude Series (Sibling Match)',
                    'specs' => '14–15.6" x86 Laptop Architecture',
                ],
                'lenovo' => [
                    'brand' => 'Lenovo',
                    'model_name' => $isGaming ? 'Lenovo IdeaPad Gaming / Legion Series (Sibling Match)' : 'Lenovo IdeaPad / ThinkPad Series (Sibling Match)',
                    'specs' => '14–15.6" x86 Laptop Architecture',
                ],
                'asus' => [
                    'brand' => 'Asus',
                    'model_name' => $isGaming ? 'Asus TUF / ROG Series (Sibling Match)' : 'Asus Vivobook / Zenbook Series (Sibling Match)',
                    'specs' => '14–15.6" Asus Laptop Architecture',
                ],
                'acer' => [
                    'brand' => 'Acer',
                    'model_name' => $isGaming ? 'Acer Nitro 5 Series (Sibling Match)' : 'Acer Aspire 5 Series (Sibling Match)',
                    'specs' => '15.6" Acer Laptop Architecture',
                ],
                default => [
                    'brand' => $cleanBrand !== '' ? $cleanBrand : 'Standard Notebook',
                    'model_name' => '14–15.6" Laptop Series (Sibling Match)',
                    'specs' => 'Generic x86 Notebook Chassis',
                ],
            };
        }

        return [
            'brand' => $cleanBrand !== '' ? $cleanBrand : $deviceType,
            'model_name' => "{$deviceType} Series (Closest Sibling Match)",
            'specs' => 'Exact Variant Pending Physical Inspection',
        ];
    }

    /**
     * Estimate realistic BDT workshop repair cost using DB spare parts inventory,
     * active workshop service prices, fixed service packages, and silent community patterns.
     *
     * Never exposes the word "Reddit" in customer-visible output.
     *
     * @param array<string, mixed>|null $redditInsights
     * @return array{
     *   min: int,
     *   max: int,
     *   currency: string,
     *   formatted: string,
     *   breakdown_note: string,
     *   matched_parts_count: int,
     *   matched_services_count: int,
     *   prompt_context: string
     * }|null
     */
    public function estimateRepairCost(
        string $deviceType,
        string $brand,
        string $modelName,
        string $issueCategory,
        string $symptomsText,
        ?array $redditInsights = null,
        bool $replyInBengali = false
    ): ?array {
        $cleaned = $this->stripMetaPrompts($symptomsText);
        if ($cleaned === '') {
            $cleaned = trim($symptomsText);
        }

        // Skip cost estimation on greetings / zero-symptom messages
        if ($cleaned === '' || (!$this->hasCostableSymptom($cleaned, $issueCategory))) {
            return null;
        }

        $isPhoneLike = in_array($deviceType, ['Mobile Phone', 'Tablet', 'Smartwatch', 'Headphones/Earbuds'], true);
        $defaultBenchLabor = $isPhoneLike ? 600 : 900;

        // 1. Database Spare Parts Costing (bounded targeted SQL queries)
        $partCosts = [];
        if (Schema::hasTable('spare_part_listings')) {
            $partCosts = $this->queryMatchingPartCosts($deviceType, $brand, $modelName, $issueCategory, $cleaned, $defaultBenchLabor);
        }

        // 2. Database Workshop Services & Fixed Packages Costing
        $serviceCosts = ['min' => [], 'max' => []];
        if (Schema::hasTable('shop_services')) {
            $svcRows = $this->queryMatchingServiceCosts($deviceType, $issueCategory, $cleaned);
            $serviceCosts['min'] = array_merge($serviceCosts['min'], $svcRows['min'] ?? []);
            $serviceCosts['max'] = array_merge($serviceCosts['max'], $svcRows['max'] ?? []);
        }
        if (Schema::hasTable('service_packages')) {
            $pkgRows = $this->queryMatchingPackageCosts($deviceType, $issueCategory, $cleaned);
            $serviceCosts['min'] = array_merge($serviceCosts['min'], $pkgRows['min'] ?? []);
            $serviceCosts['max'] = array_merge($serviceCosts['max'], $pkgRows['max'] ?? []);
        }

        // 3. Silent Community Cost / Repair-Path Intelligence
        $communityBounds = $this->deriveCommunityCostSignals($deviceType, $brand, $modelName, $issueCategory, $cleaned, $redditInsights);

        // 4. Synthesize Conservative, Realistic BDT Range
        $allLowCandidates = [];
        $allHighCandidates = [];

        if (!empty($partCosts)) {
            sort($partCosts, SORT_NUMERIC);
            $pLow = $this->percentileValue($partCosts, 0.30);
            $pHigh = $this->percentileValue($partCosts, 0.85);
            $allLowCandidates[] = $pLow;
            $allHighCandidates[] = max($pLow, $pHigh);
        }

        if (!empty($serviceCosts['min'])) {
            $sMins = $serviceCosts['min'];
            $sMaxs = $serviceCosts['max'];
            sort($sMins, SORT_NUMERIC);
            sort($sMaxs, SORT_NUMERIC);
            $allLowCandidates[] = $this->percentileValue($sMins, 0.25);
            $allHighCandidates[] = $this->percentileValue($sMaxs, 0.80);
        }

        if ($communityBounds !== null) {
            if (!empty($communityBounds['min'])) {
                $allLowCandidates[] = (float) $communityBounds['min'];
            }
            if (!empty($communityBounds['max'])) {
                $allHighCandidates[] = (float) $communityBounds['max'];
            }
        }

        if (empty($allLowCandidates) || empty($allHighCandidates)) {
            $baseline = $this->baselineMarketRange($deviceType, $brand, $issueCategory, $cleaned);
            $minBdt = $baseline['min'];
            $maxBdt = $baseline['max'];
        } else {
            // If DB gave prices, keep community adjustment from inflating outrageously or dropping below realistic floor
            $minBdt = $this->roundToHundred((int) round(min($allLowCandidates)));
            $maxBdt = $this->roundToHundred((int) round(max($allHighCandidates)));

            if ($communityBounds !== null && !empty($communityBounds['prefer_bounds'])) {
                $minBdt = $this->roundToHundred((int) $communityBounds['min']);
                $maxBdt = $this->roundToHundred((int) max($minBdt + 1500, $communityBounds['max']));
            } elseif ($communityBounds !== null && !empty($communityBounds['min'])) {
                $minBdt = max($minBdt, $this->roundToHundred((int) $communityBounds['min']));
            }
        }

        // Prevent sub-assembly accessories (tape/bezels) from pulling display replacement quotes unrealistically low
        if ($issueCategory === 'Screen or display') {
            $screenFloor = in_array($deviceType, ['Mobile Phone', 'Tablet'], true) ? 1800 : 3500;
            $minBdt = max($screenFloor, $minBdt);
        }

        // Keep realistic floor & spread
        $minBdt = max(700, $minBdt);
        if ($maxBdt <= $minBdt) {
            $maxBdt = $this->roundToHundred((int) round($minBdt * 1.45));
        }
        // Cap absurd outliers (>8x spread when DB mixes cheap flexes & full logic boards)
        if ($maxBdt > ($minBdt * 5) && $minBdt >= 2500) {
            $maxBdt = $this->roundToHundred($minBdt * 3);
        }

        $formatted = '৳' . number_format($minBdt) . ' – ৳' . number_format($maxBdt);
        $partsCount = count($partCosts);
        $servicesCount = count($serviceCosts['min'] ?? []);

        $breakdownNote = $this->buildCostBreakdownNote(
            $deviceType,
            $issueCategory,
            $cleaned,
            $partsCount,
            $servicesCount,
            $communityBounds['note_en'] ?? '',
            $communityBounds['note_bn'] ?? '',
            $replyInBengali
        );

        // Guaranteed never to contain the word "reddit"
        $breakdownNote = str_ireplace('reddit', 'community', $breakdownNote);

        $promptContext = "Estimated local repair range for {$brand} {$modelName} ({$issueCategory}): {$formatted} "
            . "(derived from {$partsCount} active Meramot spare-part listings with installation labor and {$servicesCount} matching workshop services). "
            . "Note: " . ($communityBounds['note_en'] ?? 'Standard parts + technician bench labor estimate; final quote depends on inspection and part grade (OEM vs. compatible).')
            . " Share this realistic BDT cost range concisely so the user knows what to expect before booking.";

        return [
            'min' => $minBdt,
            'max' => $maxBdt,
            'currency' => 'BDT',
            'formatted' => $formatted,
            'breakdown_note' => $breakdownNote,
            'matched_parts_count' => $partsCount,
            'matched_services_count' => $servicesCount,
            'prompt_context' => $promptContext,
        ];
    }

    /**
     * Finalize a completely populated, form-ready repair_draft payload.
     *
     * @param array<string, mixed> $identity
     * @param array<string, mixed> $gate
     * @param array<string, mixed>|null $aiDraft
     * @param array<string, mixed>|null $costEstimate
     * @param array<string, mixed>|null $repairability
     * @return array<string, mixed>
     */
    public function finalizeDraft(
        array $identity,
        array $gate,
        string $conversationText,
        string $issueCategory,
        ?array $aiDraft = null,
        ?array $costEstimate = null,
        ?array $repairability = null
    ): array {
        $gemini = app(GeminiHydrogenService::class);
        $cleaned = $this->stripMetaPrompts($conversationText);
        if ($cleaned === '') {
            $cleaned = trim($conversationText);
        }

        $deviceType = $this->normalizeStandardDeviceType((string) ($identity['device_type'] ?? ($aiDraft['device_type'] ?? 'Mobile Phone')));
        $modelUncertain = ($gate['status'] ?? '') === 'sibling_fallback'
            || !empty($gate['model_uncertain'])
            || !empty($aiDraft['model_uncertain']);

        $brand = trim((string) (($gate['brand'] ?? '') !== '' ? $gate['brand'] : (($identity['brand'] ?? '') !== '' ? $identity['brand'] : ($aiDraft['brand'] ?? ''))));
        $modelName = trim((string) (($gate['model_name'] ?? '') !== '' ? $gate['model_name'] : (($identity['model_name'] ?? '') !== '' ? $identity['model_name'] : ($aiDraft['model_name'] ?? ''))));

        if ($brand === '' || $modelName === '' || !$this->isSpecificModelName($modelName)) {
            if ($modelUncertain || !$this->isSpecificModelName($modelName)) {
                $sibling = $this->resolveClosestSiblingDevice($deviceType, $brand, $cleaned);
                if ($brand === '') {
                    $brand = $sibling['brand'];
                }
                if ($modelName === '' || !$this->isSpecificModelName($modelName)) {
                    $modelName = $sibling['model_name'];
                }
                if (($identity['specs'] ?? '') === '') {
                    $identity['specs'] = $sibling['specs'];
                }
                $modelUncertain = true;
            }
        }

        $year = trim((string) (($identity['year'] ?? '') !== '' ? $identity['year'] : ($aiDraft['year'] ?? '')));
        $year = preg_replace('/\D/', '', $year) ?? '';
        if (strlen($year) !== 4) {
            $year = '';
        }

        $specs = trim((string) (($identity['specs'] ?? '') !== '' ? $identity['specs'] : ($aiDraft['specs'] ?? '')));

        $resolvedIssueCat = trim((string) ($aiDraft['issue_category'] ?? ''));
        if ($resolvedIssueCat === '' || strcasecmp($resolvedIssueCat, 'Other') === 0) {
            $resolvedIssueCat = $issueCategory !== '' && strcasecmp($issueCategory, 'Other') !== 0
                ? $issueCategory
                : ($gemini->inferIssueCategoryQuick($cleaned) ?: 'Other');
        }

        $aiTitle = trim((string) ($aiDraft['issue_title'] ?? ''));
        if ($aiTitle === '' || $this->isMetaControlMessage($aiTitle)) {
            $aiTitle = $this->buildConciseIssueTitle($brand, $modelName, $deviceType, $resolvedIssueCat, $cleaned, $modelUncertain);
        }

        $aiDesc = trim((string) ($aiDraft['issue_description'] ?? ''));
        if ($aiDesc === '' || $this->isMetaControlMessage($aiDesc)) {
            $aiDesc = $this->buildDetailedDescription($cleaned, $resolvedIssueCat, $costEstimate, $repairability);
        } else {
            // Ensure user symptoms aren't lost if AI summary was too short
            $strippedDesc = $this->stripMetaPrompts($aiDesc);
            $aiDesc = $strippedDesc !== '' ? $strippedDesc : $this->buildDetailedDescription($cleaned, $resolvedIssueCat, $costEstimate, $repairability);
        }

        if ($modelUncertain && !str_contains(strtolower($aiDesc), 'exact model number is unknown')) {
            $aiDesc = rtrim($aiDesc) . "\n\nNote: Exact model number is unknown (closely matched with sibling device: {$brand} {$modelName}); physical technician inspection is needed for further clarity and exact part compatibility.";
        }

        $draft = [
            'ready' => true,
            'device_type' => $deviceType,
            'brand' => $brand,
            'model_name' => $modelName,
            'year' => $year,
            'specs' => mb_substr($specs, 0, 145),
            'issue_category' => $resolvedIssueCat,
            'issue_title' => mb_substr($aiTitle, 0, 180),
            'issue_description' => mb_substr($aiDesc, 0, 1800),
            'model_uncertain' => $modelUncertain,
        ];

        if ($costEstimate !== null) {
            $draft['estimated_cost_min'] = $costEstimate['min'];
            $draft['estimated_cost_max'] = $costEstimate['max'];
            $draft['estimated_cost_formatted'] = $costEstimate['formatted'];
        }

        if ($repairability !== null) {
            $draft['repairability'] = $repairability;
        }

        return $draft;
    }

    /**
     * Build a resilient, fluent reply when upstream AI cannot respond or when enforcing model/photo gating.
     *
     * @param array<string, mixed> $identity
     * @param array<string, mixed> $gate
     * @param array<string, mixed>|null $costEstimate
     * @param array<string, mixed>|null $redditInsights
     * @param array<int, array<string, mixed>> $recommendedShops
     * @param array<string, mixed>|null $repairability
     */
    public function buildSmartBackendReply(
        array $identity,
        array $gate,
        string $conversationText,
        string $issueCategory,
        ?array $costEstimate,
        ?array $redditInsights,
        array $recommendedShops,
        ?array $repairability,
        bool $hasImages,
        bool $replyInBengali
    ): string {
        $gateStatus = (string) ($gate['status'] ?? 'ready');
        $deviceType = (string) ($identity['device_type'] ?? 'device');
        $brand = (string) (($gate['brand'] ?? '') ?: ($identity['brand'] ?? ''));
        $modelName = (string) (($gate['model_name'] ?? '') ?: ($identity['model_name'] ?? ''));
        $deviceLabel = trim($brand . ' ' . $modelName) ?: ($brand !== '' ? "{$brand} {$deviceType}" : $deviceType);
        $costStr = $costEstimate['formatted'] ?? null;

        if ($gateStatus === 'ask_model') {
            $costLineEn = $costStr ? " Based on similar issues, typical workshop quotes range around **{$costStr}** pending exact model verification." : '';
            $costLineBn = $costStr ? " সাধারণত এই ধরনের সমস্যায় ওয়ার্কশপ খরচ প্রায় **{$costStr}**-এর মধ্যে হতে পারে (সঠিক মডেল অনুযায়ী চূড়ান্ত হবে)।" : '';

            return $replyInBengali
                ? "আপনার {$deviceLabel}-এর রিপেয়ার রিকোয়েস্ট ড্রাফট তৈরি করার আগে অনুগ্রহ করে **সঠিক মডেল নম্বরটি** (যেমন: Galaxy S23, OnePlus 8, iPhone 13 বা ThinkPad T14) লিখুন — এতে সঠিক যন্ত্রাংশ ও আনুমানিক খরচ নির্ধারণ করা সহজ হবে।{$costLineBn}\n\nযদি আপনার সঠিক মডেল নম্বরটি জানা না থাকে, তাহলে নিচে **\"মডেল নম্বর জানি না\"** বলুন অথবা ডিভাইসের একটি পরিষ্কার ছবি আপলোড করুন।"
                : "Before I prepare and fill out your Repair Request draft for your {$deviceLabel}, could you share the **exact model number** (for example, Galaxy S23, OnePlus 8, iPhone 13, or ThinkPad T14)? That helps match exact parts and pricing.{$costLineEn}\n\nIf you don't know the exact model number, just tell me **\"I don't know the model number\"** or attach a clear photo of the device.";
        }

        if ($gateStatus === 'ask_photo_for_model') {
            $costLineEn = $costStr ? " Preliminary repair estimate: **{$costStr}**." : '';
            $costLineBn = $costStr ? " প্রাথমিক আনুমানিক খরচ: **{$costStr}**।" : '';

            return $replyInBengali
                ? "কোনো সমস্যা নেই! সম্ভব হলে অনুগ্রহ করে আপনার ডিভাইসের পেছনের অংশ, সামনের স্ক্রিন বা নিচের স্টিকার/মডেল লেবেলের **১–২টি পরিষ্কার ছবি আপলোড করুন** যাতে আমি মডেলটি শনাক্ত করার চেষ্টা করতে পারি।{$costLineBn}\n\nআর ছবি তোলা সম্ভব না হলে আমাকে জানালে আমি নিকটবর্তী একটি **সিবলিং (সমতুল্য) মডেলের** সাথে ম্যাচ করে ড্রাফটে টেকনিশিয়ান পরিদর্শনের নোট যুক্ত করে দেব।"
                : "No problem at all — please **upload 1–2 clear photos** of the device (back panel, camera island, or bottom model sticker) so I can try to identify the exact model for your draft.{$costLineEn}\n\nIf you can't upload a photo right now, let me know and I'll match it with the closest **sibling device** and note that in-person technician inspection is needed.";
        }

        $knownSummary = (is_array($redditInsights) && !empty($redditInsights['summary']))
            ? str_ireplace('reddit', 'reported repair history', (string) $redditInsights['summary'])
            : '';

        if ($repairability !== null && ($repairability['status'] ?? '') === 'beyond_repair') {
            $note = (string) ($repairability['note'] ?? '');
            return $replyInBengali
                ? "১. **সম্ভাব্য সমস্যা:** বর্ণনা অনুযায়ী {$deviceLabel}-এ গুরুতর হার্ডওয়্যার/বোর্ড বা গঠনগত ক্ষতি হয়েছে। {$note}\n২. **এখন করণীয়:**\n- ব্যাটারি বা শর্ট-সার্কিটের ঝুঁকি এড়াতে চার্জ দেবেন না বা চালু করার চেষ্টা করবেন না।\n- সম্পূর্ণ মেরামতের আগে বেঞ্চ পরীক্ষায় ডেটা রিকভারি সম্ভব কি না যাচাই করুন।\n৩. **পরবর্তী ধাপ:** নিচের ড্রাফট ও নিকটবর্তী ওয়ার্কশপ তালিকা থেকে বেঞ্চ পরিদর্শনের জন্য রিপেয়ার রিকোয়েস্ট পোস্ট করুন।"
                : "1. **Likely issue:** Severe structural or board-level damage on your {$deviceLabel}. {$note}\n2. **What you can try now:**\n- Do not power on or plug into a charger due to short-circuit or lithium battery risk.\n- Request a bench inspection first to confirm repair feasibility or storage/data recovery.\n3. **Recommended next step:** Use the pre-filled Repair Request draft below to contact a verified workshop.";
        }

        $likelyIssueEn = $knownSummary !== ''
            ? $knownSummary
            : "Symptoms on your **{$deviceLabel}** point toward a **{$issueCategory}** hardware fault" . ($hasImages ? ' based on your description and attached photo(s).' : '.');
        $likelyIssueBn = $knownSummary !== ''
            ? $knownSummary
            : "আপনার **{$deviceLabel}**-এর লক্ষণ অনুযায়ী এটি **{$issueCategory}** সংক্রান্ত হার্ডওয়্যার সমস্যা হতে পারে" . ($hasImages ? ' (আপনার বিবরণ ও ছবি অনুযায়ী)।' : '।');

        $costLineEn = $costStr
            ? "\n- **Estimated workshop quote:** **{$costStr}** — " . (string) ($costEstimate['breakdown_note'] ?? 'Includes parts + standard bench labor.')
            : '';
        $costLineBn = $costStr
            ? "\n- **আনুমানিক ওয়ার্কশপ খরচ:** **{$costStr}** — " . (string) ($costEstimate['breakdown_note'] ?? 'যন্ত্রাংশ ও সাধারণ সার্ভিস চার্জসহ।')
            : '';

        $siblingNoteEn = ($gateStatus === 'sibling_fallback')
            ? "\n- Since the exact model number could not be confirmed" . ($hasImages ? ' from the photo' : '') . ", the draft uses closest sibling **{$deviceLabel}** and flags that **physical technician inspection is required for exact compatibility**."
            : '';
        $siblingNoteBn = ($gateStatus === 'sibling_fallback')
            ? "\n- সঠিক মডেল নম্বর নিশ্চিত করা না যাওয়ায় ড্রাফটে নিকটবর্তী **{$deviceLabel}** নির্বাচন করা হয়েছে এবং টেকনিশিয়ানের সরাসরি পরিদর্শনের নোট যোগ করা হয়েছে।"
            : '';

        $shopAdviceEn = !empty($recommendedShops)
            ? "Top match nearby: **{$recommendedShops[0]['name']}**" . (!empty($recommendedShops[0]['area']) ? " ({$recommendedShops[0]['area']})" : '') . '. Review the prepared Repair Request draft below or post to Open Market Bid to compare quotes.'
            : 'Review the pre-filled Repair Request draft below and post it to compare verified workshop quotes.';
        $shopAdviceBn = !empty($recommendedShops)
            ? "নিকটবর্তী সেরা ওয়ার্কশপ: **{$recommendedShops[0]['name']}**" . (!empty($recommendedShops[0]['area']) ? " ({$recommendedShops[0]['area']})" : '') . '। নিচের তৈরি করা রিপেয়ার রিকোয়েস্ট ড্রাফটটি দেখে সাবমিট করুন।'
            : 'নিচের প্রি-ফিল্ড রিপেয়ার রিকোয়েস্ট ড্রাফটটি যাচাই করে Meramot-এ পোস্ট করুন এবং ওয়ার্কশপগুলোর কোটেশন তুলনা করুন।';

        return $replyInBengali
            ? "১. **সম্ভাব্য সমস্যা:** {$likelyIssueBn}\n২. **এখন করণীয় ও খরচ:**\n- ক্ষতিগ্রস্ত অংশে অতিরিক্ত চাপ দেবেন না এবং ডিভাইস চালু থাকলে জরুরি ডেটা ব্যাকআপ রাখুন।{$costLineBn}{$siblingNoteBn}\n৩. **পরবর্তী ধাপ:** {$shopAdviceBn}"
            : "1. **Likely issue:** {$likelyIssueEn}\n2. **What to expect & repair estimate:**\n- Avoid forcing damaged components and back up important data while the unit still powers on.{$costLineEn}{$siblingNoteEn}\n3. **Recommended next step:** {$shopAdviceEn}";
    }

    private function hasCostableSymptom(string $text, string $issueCategory): bool
    {
        if (strcasecmp(trim($issueCategory), 'Other') !== 0 && trim($issueCategory) !== '') {
            return true;
        }

        return preg_match(
            '/\b(screen|display|oled|lcd|glass|touch|flicker|green\s*line|pink\s*line|vertical\s*line|battery|drain|charg|port|usb|hdmi|hinge|keyboard|trackpad|speaker|mic|camera|overheat|fan|thermal|water|liquid|spill|broken|crack|shatter|split|dead|not\s*turning\s*on|boot|ssd|data|drift)\b|(ভেঙে|ফাটা|পানি|গরম|চার্জ|ব্যাটারি|ডিসপ্লে|সবুজ\s*দাগ|গ্রিন\s*লাইন|চালু\s*হচ্ছে\s*না)/iu',
            $text
        ) === 1;
    }

    /**
     * @return int[]
     */
    private function queryMatchingPartCosts(
        string $deviceType,
        string $brand,
        string $modelName,
        string $issueCategory,
        string $symptomsText,
        int $defaultBenchLabor
    ): array {
        $partKeywords = $this->partKeywordsForIssue($issueCategory, $symptomsText);
        if (empty($partKeywords)) {
            return [];
        }

        $query = SparePartListing::query()
            ->select(['id', 'title', 'part_category', 'brand', 'compatible_model', 'base_price', 'offer_enabled', 'offer_price', 'assembly_fee'])
            ->where('is_active', true)
            ->where('part_category', '!=', 'Tools, Consumables & Soldering');

        // Narrow SQL query via keyword LIKE so we never pull the whole 39k catalog
        $query->where(function ($q) use ($partKeywords) {
            foreach ($partKeywords as $kw) {
                $like = '%' . strtolower($kw) . '%';
                $q->orWhereRaw('LOWER(part_category) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(title) LIKE ?', [$like]);
            }
        });

        if ($brand !== '' && !str_contains(strtolower($brand), 'generic') && !str_contains(strtolower($brand), 'android')) {
            $brandLike = '%' . strtolower($brand) . '%';
            $brandClone = (clone $query)->where(function ($q) use ($brandLike) {
                $q->whereRaw('LOWER(brand) LIKE ?', [$brandLike])
                    ->orWhereRaw('LOWER(compatible_model) LIKE ?', [$brandLike])
                    ->orWhereRaw('LOWER(title) LIKE ?', [$brandLike]);
            })->limit(50)->get();

            $candidates = $brandClone->isNotEmpty() ? $brandClone : $query->limit(50)->get();
        } else {
            $candidates = $query->limit(50)->get();
        }

        $isPhoneOrTablet = in_array($deviceType, ['Mobile Phone', 'Tablet', 'Smartwatch', 'Headphones/Earbuds'], true);
        $isLaptop = in_array($deviceType, ['Laptop', 'Desktop'], true);
        $modelTokens = $this->extractSignificantModelTokens($modelName);
        $modelMatches = [];
        $categoryMatches = [];

        foreach ($candidates as $part) {
            $blob = strtolower(implode(' ', [
                (string) $part->title,
                (string) $part->part_category,
                (string) $part->brand,
                (string) $part->compatible_model,
            ]));

            // Enforce device family barrier (never mix laptop screens into phone quotes)
            if ($isPhoneOrTablet && preg_match('/\b(macbook|thinkpad|ideapad|inspiron|latitude|elitebook|probook|pavilion|vivobook|laptop|notebook|sodimm)\b/i', $blob)) {
                continue;
            }
            if ($isLaptop && preg_match('/\b(iphone|galaxy\s*[samz]|oneplus|redmi|poco|pixel\s*\d|mobile\s*phone|backshell)\b/i', $blob)) {
                continue;
            }

            $base = ($part->offer_enabled && $part->offer_price !== null && (float) $part->offer_price > 0)
                ? (float) $part->offer_price
                : (float) ($part->base_price ?? 0);
            if ($base <= 0) {
                continue;
            }
            $labor = ($part->assembly_fee !== null && (float) $part->assembly_fee > 0)
                ? (float) $part->assembly_fee
                : (float) $defaultBenchLabor;
            $total = (int) round($base + $labor);

            $hitsModel = false;
            foreach ($modelTokens as $tok) {
                if (str_contains($blob, $tok)) {
                    $hitsModel = true;
                    break;
                }
            }

            if ($hitsModel) {
                $modelMatches[] = $total;
            } else {
                $categoryMatches[] = $total;
            }
        }

        return !empty($modelMatches) ? $modelMatches : $categoryMatches;
    }

    /**
     * @return array{min: int[], max: int[]}
     */
    private function queryMatchingServiceCosts(string $deviceType, string $issueCategory, string $symptomsText): array
    {
        $issueRoot = strtolower(explode(' ', trim($issueCategory))[0] ?: '');
        $symptomKws = $this->partKeywordsForIssue($issueCategory, $symptomsText);

        $rows = ShopService::query()
            ->select(['id', 'name', 'device_type', 'issue_category', 'base_price', 'regular_price', 'deal_enabled', 'deal_price', 'deal_discount_pct', 'deal_starts_at', 'deal_ends_at', 'price_max'])
            ->where('is_active', true)
            ->where(function ($q) use ($deviceType, $issueRoot, $symptomKws) {
                $q->whereRaw('LOWER(device_type) LIKE ?', ['%' . strtolower(explode(' ', $deviceType)[0]) . '%']);
                if ($issueRoot !== '' && $issueRoot !== 'other') {
                    $q->orWhereRaw('LOWER(issue_category) LIKE ?', ['%' . $issueRoot . '%']);
                }
                foreach (array_slice($symptomKws, 0, 3) as $kw) {
                    $q->orWhereRaw('LOWER(name) LIKE ?', ['%' . strtolower($kw) . '%']);
                }
            })
            ->limit(40)
            ->get();

        $mins = [];
        $maxs = [];
        $deviceNeedle = strtolower(explode(' ', $deviceType)[0]);

        foreach ($rows as $svc) {
            $svcText = strtolower((string) $svc->name . ' ' . (string) $svc->issue_category . ' ' . (string) $svc->device_type);
            $matchesIssue = ($issueRoot !== '' && $issueRoot !== 'other' && str_contains(strtolower((string) $svc->issue_category), $issueRoot));
            if (!$matchesIssue) {
                foreach ($symptomKws as $kw) {
                    if (str_contains($svcText, strtolower($kw))) {
                        $matchesIssue = true;
                        break;
                    }
                }
            }
            if (!$matchesIssue) {
                continue;
            }

            if ($deviceNeedle !== '' && $deviceNeedle !== 'other' && $svc->device_type && !str_contains(strtolower((string) $svc->device_type), $deviceNeedle) && str_contains(strtolower((string) $svc->device_type), $deviceNeedle === 'mobile' ? 'laptop' : 'phone')) {
                continue;
            }

            $eff = (int) round($svc->effectivePrice());
            if ($eff <= 0) {
                continue;
            }
            $hi = ($svc->price_max !== null && (float) $svc->price_max > $eff)
                ? (int) round((float) $svc->price_max)
                : (int) round($eff * 1.25);

            $mins[] = $eff;
            $maxs[] = $hi;
        }

        return ['min' => $mins, 'max' => $maxs];
    }

    /**
     * @return array{min: int[], max: int[]}
     */
    private function queryMatchingPackageCosts(string $deviceType, string $issueCategory, string $symptomsText): array
    {
        $rows = ServicePackage::query()
            ->select(['id', 'title', 'description', 'device_category', 'fixed_price'])
            ->where('is_active', true)
            ->limit(25)
            ->get();

        $kws = $this->partKeywordsForIssue($issueCategory, $symptomsText);
        $mins = [];
        $maxs = [];

        foreach ($rows as $pkg) {
            $blob = strtolower((string) $pkg->title . ' ' . (string) $pkg->description);
            $matched = false;
            foreach ($kws as $kw) {
                if (str_contains($blob, strtolower($kw))) {
                    $matched = true;
                    break;
                }
            }
            if (!$matched || (float) $pkg->fixed_price <= 0) {
                continue;
            }
            $price = (int) round((float) $pkg->fixed_price);
            $mins[] = $price;
            $maxs[] = $price;
        }

        return ['min' => $mins, 'max' => $maxs];
    }

    /**
     * Silently analyze community reports & live threads (never exposing source names)
     * to distinguish economical micro-repairs from full assembly swaps and extract cost benchmarks.
     *
     * @param array<string, mixed>|null $redditInsights
     * @return array{min?: int, max?: int, prefer_bounds?: bool, note_en: string, note_bn: string}|null
     */
    private function deriveCommunityCostSignals(
        string $deviceType,
        string $brand,
        string $modelName,
        string $issueCategory,
        string $symptomsText,
        ?array $redditInsights
    ): ?array {
        $lower = mb_strtolower($symptomsText . ' ' . $modelName . ' ' . $brand);

        // Parse any real monetary values from silent community posts (converted conservatively to BDT bench parity)
        $extractedBdt = [];
        if (is_array($redditInsights) && !empty($redditInsights['posts']) && is_array($redditInsights['posts'])) {
            foreach ($redditInsights['posts'] as $post) {
                $blob = (string) ($post['title'] ?? '') . ' ' . (string) ($post['snippet'] ?? '');
                if (preg_match_all('/\$\s*(\d{2,4})\b/', $blob, $usdMatches)) {
                    foreach ($usdMatches[1] as $amt) {
                        $val = (int) $amt;
                        if ($val >= 15 && $val <= 900) {
                            $extractedBdt[] = (int) round($val * 65); // Bangladesh local bench labor + parts parity
                        }
                    }
                }
                if (preg_match_all('/(?:₹|rs\.?|inr)\s*([\d,]{3,6})\b/i', $blob, $inrMatches)) {
                    foreach ($inrMatches[1] as $amt) {
                        $val = (int) str_replace(',', '', $amt);
                        if ($val >= 500 && $val <= 60000) {
                            $extractedBdt[] = (int) round($val * 1.45);
                        }
                    }
                }
                if (preg_match_all('/(?:৳|bdt|tk)\s*([\d,]{3,6})\b/iu', $blob, $bdtMatches)) {
                    foreach ($bdtMatches[1] as $amt) {
                        $val = (int) str_replace(',', '', $amt);
                        if ($val >= 300 && $val <= 80000) {
                            $extractedBdt[] = $val;
                        }
                    }
                }
            }
        }

        // Known common hardware repair paths verified from community diagnostics
        if (preg_match('/\b(green\s*line|pink\s*line|purple\s*line|vertical\s*line)\b|(সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu', $lower) === 1) {
            return [
                'min' => 2800,
                'max' => 14500,
                'prefer_bounds' => false,
                'note_en' => 'Laser flex-bonding repair usually runs toward the lower end (~৳2,800–৳4,800), while full OEM AMOLED panel replacement sits near the upper end (also check free official screen replacement eligibility if undamaged).',
                'note_bn' => 'লেজার ফ্লেক্স-বন্ডিং রিপেয়ারে খরচ তুলনামূলক কম (~৳২,৮০০–৳৪,৮০০) হতে পারে, আর পুরো OEM AMOLED ডিসপ্লে পাল্টাতে হলে খরচ ওপরের সীমায় যাবে (বডি অক্ষত থাকলে অফিসিয়াল ফ্রি সার্ভিস আগে যাচাই করুন)।',
            ];
        }

        if (preg_match('/\bmacbook\b/i', $lower) === 1 && preg_match('/\b(flicker|stage\s*light|tilt|backlight|flex)\b/i', $lower) === 1) {
            return [
                'min' => 4500,
                'max' => 28000,
                'prefer_bounds' => false,
                'note_en' => 'Display flex-cable micro-soldering typically costs far less than swapping the complete Retina lid assembly.',
                'note_bn' => 'সম্পূর্ণ ডিসপ্লে অ্যাসেম্বলি পাল্টানোর চেয়ে ফ্লেক্স কেবল মাইক্রো-সোল্ডারিং রিপেয়ারে খরচ অনেক কম হয়।',
            ];
        }

        if (preg_match('/\biphone\s*1[34]\s*pro(?:\s*max)?\b/i', $lower) === 1 && preg_match('/\b(white\s*screen|green\s*screen|blank)\b/i', $lower) === 1) {
            return [
                'min' => 3500,
                'max' => 24000,
                'note_en' => 'If eligible for OLED power-rail jumper micro-soldering, cost stays on the lower end; otherwise full OLED assembly replacement applies.',
                'note_bn' => 'মাইক্রো-জাম্পার ওয়্যার ফিক্সে কম খরচে ঠিক হতে পারে, না হলে পুরো OLED ডিসপ্লে পরিবর্তনের প্রয়োজন হবে।',
            ];
        }

        if (!empty($extractedBdt)) {
            sort($extractedBdt, SORT_NUMERIC);
            return [
                'min' => $this->percentileValue($extractedBdt, 0.25),
                'max' => $this->percentileValue($extractedBdt, 0.85),
                'note_en' => 'Estimated from typical spare-part pricing, bench labor, and documented repair cases for similar faults.',
                'note_bn' => 'সমজাতীয় সমস্যার যন্ত্রাংশের দাম, টেকনিশিয়ান চার্জ ও প্রচলিত মেরামত খরচের ওপর ভিত্তি করে নির্ধারিত।',
            ];
        }

        return null;
    }

    /**
     * @return array{min: int, max: int}
     */
    private function baselineMarketRange(string $deviceType, string $brand, string $issueCategory, string $symptoms): array
    {
        $isApple = strcasecmp(trim($brand), 'Apple') === 0 || preg_match('/\b(iphone|macbook|ipad)\b/i', $symptoms) === 1;
        $isPhone = in_array($deviceType, ['Mobile Phone', 'Tablet', 'Smartwatch'], true);

        if ($issueCategory === 'Screen or display') {
            if ($isApple) {
                return $isPhone ? ['min' => 4500, 'max' => 18500] : ['min' => 12000, 'max' => 42000];
            }
            return $isPhone ? ['min' => 2200, 'max' => 9500] : ['min' => 5500, 'max' => 16500];
        }
        if ($issueCategory === 'Battery or charging') {
            return $isPhone ? ['min' => 1200, 'max' => 4200] : ['min' => 2500, 'max' => 7500];
        }
        if ($issueCategory === 'Water damage') {
            return $isPhone ? ['min' => 1200, 'max' => 4500] : ['min' => 2000, 'max' => 7000];
        }
        if ($issueCategory === 'Performance or overheating') {
            return ['min' => 900, 'max' => 3200];
        }
        if ($issueCategory === 'Keyboard or touchpad') {
            return ['min' => 1500, 'max' => 5500];
        }
        if ($issueCategory === 'Data recovery') {
            return ['min' => 1800, 'max' => 6500];
        }

        return $isPhone ? ['min' => 1200, 'max' => 4500] : ['min' => 1800, 'max' => 6500];
    }

    private function buildCostBreakdownNote(
        string $deviceType,
        string $issueCategory,
        string $symptoms,
        int $partsCount,
        int $servicesCount,
        string $communityNoteEn,
        string $communityNoteBn,
        bool $replyInBengali
    ): string {
        if ($replyInBengali) {
            if ($communityNoteBn !== '') {
                return $communityNoteBn;
            }
            if ($partsCount > 0 || $servicesCount > 0) {
                return "প্ল্যাটফর্মের {$partsCount}টি সক্রিয় স্পেয়ার পার্টস ও {$servicesCount}টি ওয়ার্কশপ সার্ভিস রেট অনুযায়ী (যন্ত্রাংশ + সাধারণ বেঞ্চ চার্জসহ)। অরিজিনাল বা গ্রেড-A পার্টস ভেদে চূড়ান্ত কোটেশন ভিন্ন হতে পারে।";
            }
            return "সাধারণত এই ধরনের {$issueCategory} সমস্যার পার্টস ও টেকনিশিয়ান সার্ভিস চার্জসহ আনুমানিক বাজেট — বেঞ্চ পরীক্ষার পর চূড়ান্ত দর নির্ধারিত হবে।";
        }

        if ($communityNoteEn !== '') {
            return $communityNoteEn;
        }
        if ($partsCount > 0 || $servicesCount > 0) {
            return "Based on {$partsCount} active Meramot part listing(s) + bench installation and {$servicesCount} workshop service rate(s). Final quotes vary by OEM vs. compatible part grade and inspection findings.";
        }

        return "Typical workshop expectation for {$deviceType} ({$issueCategory}) covering parts and bench labor; exact quote depends on physical inspection.";
    }

    /**
     * @return string[]
     */
    private function partKeywordsForIssue(string $issueCategory, string $symptomsText): array
    {
        $cat = strtolower($issueCategory);
        $txt = mb_strtolower($symptomsText);

        if (str_contains($cat, 'screen') || preg_match('/\b(screen|display|oled|lcd|glass|touch|flicker|green\s*line|pink\s*line|backlight)\b|(ডিসপ্লে|সবুজ\s*দাগ)/iu', $txt)) {
            return ['display', 'screen', 'lcd', 'oled', 'touch', 'lvds'];
        }
        if (str_contains($cat, 'battery') || preg_match('/\b(battery|drain|charg|port|dc\s*jack|adapter|chalu)\b|(ব্যাটারি|চার্জ)/iu', $txt)) {
            return ['battery', 'charging', 'dc jack', 'charger', 'adapter'];
        }
        if (str_contains($cat, 'overheat') || str_contains($cat, 'performance') || preg_match('/\b(fan|heat|overheat|thermal|gorom|slow|ssd|ram)\b/iu', $txt)) {
            return ['fan', 'cooling', 'ssd', 'ram'];
        }
        if (str_contains($cat, 'keyboard') || preg_match('/\b(keyboard|trackpad|touchpad|hinge|bezel|casing|backshell)\b/iu', $txt)) {
            return ['keyboard', 'trackpad', 'casing', 'backshell', 'hinge'];
        }
        if (str_contains($cat, 'camera') || str_contains($txt, 'camera')) {
            return ['camera'];
        }
        if (str_contains($cat, 'speaker') || preg_match('/\b(speaker|audio|mic|sound)\b/iu', $txt)) {
            return ['speaker'];
        }
        if (str_contains($cat, 'water') || preg_match('/\b(water|liquid|spill|pani)\b/iu', $txt)) {
            return ['motherboard', 'ultrasonic', 'cleaning', 'board', 'battery'];
        }
        if (str_contains($cat, 'data') || preg_match('/\b(data|ssd|hdd|drive)\b/iu', $txt)) {
            return ['ssd', 'hdd', 'data'];
        }
        if (preg_match('/\b(split|motherboard|pcb|snapped|crushed|broken|venge|bhenge)\b/iu', $txt)) {
            return ['motherboard', 'display', 'screen', 'battery', 'casing'];
        }

        return ['motherboard', 'display', 'battery'];
    }

    /**
     * @return string[]
     */
    private function extractSignificantModelTokens(string $modelName): array
    {
        $clean = strtolower(trim($modelName));
        if ($clean === '' || !$this->isSpecificModelName($clean)) {
            return [];
        }

        $stop = ['pro', 'max', 'plus', 'ultra', 'mini', 'lite', '5g', '4g', 'series', 'gen', 'sibling', 'match', 'inch', 'oled', 'amoled'];
        $rawTokens = preg_split('/[\s\-\/]+/', $clean) ?: [];
        $tokens = [];

        foreach ($rawTokens as $tok) {
            $tok = trim($tok, '().,');
            if ($tok === '' || in_array($tok, $stop, true)) {
                continue;
            }
            if (mb_strlen($tok) >= 3 || preg_match('/^\d{1,2}[a-z]?$/', $tok)) {
                $tokens[] = $tok;
            }
        }

        // For numeric-only tokens like "8" in "OnePlus 8", prefer paired token like "oneplus 8" or combine with 2-word phrase
        if (preg_match('/^(oneplus|iphone|pixel|redmi|galaxy|ps|xbox)\s+([a-z0-9]+)/i', $clean, $pm)) {
            array_unshift($tokens, trim($pm[0]));
        }

        return array_values(array_unique(array_filter($tokens, fn ($t) => mb_strlen($t) >= 3)));
    }

    private function lookupSpecsHintFromDatabase(string $brand, string $modelName): string
    {
        if (!Schema::hasTable('spare_part_listings')) {
            return '';
        }

        $tokens = $this->extractSignificantModelTokens($modelName);
        if (empty($tokens)) {
            return '';
        }

        $needle = '%' . strtolower($tokens[0]) . '%';
        $part = SparePartListing::query()
            ->select(['part_category', 'title', 'compatible_model'])
            ->where('is_active', true)
            ->where(function ($q) use ($needle) {
                $q->whereRaw('LOWER(compatible_model) LIKE ?', [$needle])
                    ->orWhereRaw('LOWER(title) LIKE ?', [$needle]);
            })
            ->when($brand !== '', fn ($q) => $q->whereRaw('LOWER(brand) LIKE ?', ['%' . strtolower($brand) . '%']))
            ->first();

        if (!$part) {
            return '';
        }

        $title = strtolower((string) $part->title);
        if (str_contains($title, 'amoled')) {
            return 'AMOLED Display Architecture';
        }
        if (str_contains($title, 'oled')) {
            return 'OLED Display Architecture';
        }
        if (preg_match('/(1[3-7](?:\.\d)?\s*(?:inch|"))/i', (string) $part->title, $sz)) {
            return trim($sz[1]) . ' Panel Architecture';
        }

        return '';
    }

    private function buildConciseIssueTitle(
        string $brand,
        string $modelName,
        string $deviceType,
        string $issueCategory,
        string $symptomsText,
        bool $modelUncertain
    ): string {
        if ($modelUncertain) {
            $label = trim(($brand !== '' ? $brand . ' ' : '') . $deviceType);
        } elseif ($modelName !== '' && $brand !== '' && str_starts_with(strtolower($modelName), strtolower($brand))) {
            $label = $modelName;
        } else {
            $label = trim(($brand !== '' ? $brand . ' ' : '') . ($modelName !== '' ? $modelName : $deviceType));
        }

        $lower = mb_strtolower($symptomsText);
        if (preg_match('/\b(green\s*line|pink\s*line|vertical\s*line)\b|(সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu', $lower)) {
            return "{$label} OLED vertical green or pink display line";
        }
        if (preg_match('/\b(split\s*(?:in|into)\s*half|dui\s*vag|du\s*tukra|majhkhan\s*theke)\b|(দুই\s*ভাগ)/iu', $lower)) {
            return "{$label} snapped chassis & hardware damage assessment";
        }
        if (preg_match('/\b(flicker|black\s*screen|no\s*display)\b/i', $lower)) {
            return "{$label} screen flicker or no display fault";
        }
        if (preg_match('/\b(crack|shatter|broken|venge|bhenge|bhanga|vanga|fete)\b|(ভেঙে|ফাটা)/iu', $lower)) {
            return "{$label} physical glass or display damage";
        }
        if (preg_match('/\b(water|liquid|spill|pani|wet)\b|(পানি)/iu', $lower)) {
            return "{$label} liquid exposure & board check";
        }
        if (preg_match('/\b(chalu\s*hocche\s*na|won\'t\s*turn\s*on|not\s*turning\s*on|dead)\b|(চালু\s*হচ্ছে\s*না)/iu', $lower)) {
            return "{$label} no-power diagnostic request";
        }
        if (preg_match('/\b(battery|drain|charg)\b/i', $lower)) {
            return "{$label} battery or charging system fault";
        }
        if (preg_match('/\b(overheat|heat|fan|shutting\s*down|gorom)\b/i', $lower)) {
            return "{$label} overheating & thermal servicing";
        }

        return "{$label} {$issueCategory} repair";
    }

    /**
     * @param array<string, mixed>|null $costEstimate
     * @param array<string, mixed>|null $repairability
     */
    private function buildDetailedDescription(
        string $cleanedSymptoms,
        string $issueCategory,
        ?array $costEstimate,
        ?array $repairability
    ): string {
        $lines = [
            "Reported Issue ({$issueCategory}):",
            mb_substr(trim($cleanedSymptoms), 0, 900),
        ];

        if ($costEstimate !== null && !empty($costEstimate['formatted'])) {
            $lines[] = 'AI Estimated Benchmark Range: ' . $costEstimate['formatted'] . '.';
        }
        if ($repairability !== null && !empty($repairability['note'])) {
            $lines[] = 'Repairability Assessment (' . ($repairability['label'] ?? 'Advisory') . '): ' . trim((string) $repairability['note']);
        }

        return implode("\n\n", array_filter($lines));
    }

    private function normalizeStandardDeviceType(string $raw): string
    {
        $val = strtolower(trim($raw));
        return match (true) {
            str_contains($val, 'phone'), str_contains($val, 'iphone'), str_contains($val, 'mobile') => 'Mobile Phone',
            str_contains($val, 'tablet'), str_contains($val, 'ipad') => 'Tablet',
            str_contains($val, 'console'), str_contains($val, 'playstation'), str_contains($val, 'xbox'), str_contains($val, 'switch') => 'Game Console',
            str_contains($val, 'watch'), str_contains($val, 'smartwatch') => 'Smartwatch',
            str_contains($val, 'headphone'), str_contains($val, 'earbud'), str_contains($val, 'airpod'), str_contains($val, 'audio') => 'Headphones/Earbuds',
            str_contains($val, 'speaker') => 'Speaker',
            str_contains($val, 'desktop') => 'Desktop',
            str_contains($val, 'monitor') => 'Monitor',
            str_contains($val, 'tv') => 'Smart TV',
            in_array(trim($raw), GeminiHydrogenService::STANDARD_DEVICE_TYPES, true) => trim($raw),
            str_contains($val, 'laptop'), str_contains($val, 'macbook') => 'Laptop',
            default => 'Other',
        };
    }

    /**
     * @param int[] $sortedValues
     */
    private function percentileValue(array $sortedValues, float $p): int
    {
        $count = count($sortedValues);
        if ($count === 0) {
            return 0;
        }
        if ($count === 1) {
            return $sortedValues[0];
        }
        $idx = min($count - 1, max(0, (int) floor(($count - 1) * $p)));
        return (int) $sortedValues[$idx];
    }

    private function roundToHundred(int $amount): int
    {
        return max(100, (int) (round($amount / 100) * 100));
    }
}
