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
            '/\b(iPhone\s*(?:1\d|2\d|X|XR|XS|SE|\d{1,2})(?:\s*(?:Pro\s*Max|Pro|Plus|Mini|Air|Slim|Ultra|e))?)\b/i' => 'Apple',
            '/\b(MacBook\s*(?:Pro|Air)(?:\s*(?:1[3-6](?:\s*(?:inch|"))?))?(?:\s*M[1-9](?:\s*(?:Pro|Max|Ultra))?)?)\b/i' => 'Apple',
            '/\b(iPad\s*(?:Pro|Air|Mini)(?:\s*\d{1,2}(?:\.\d)?)?(?:\s*M[1-9])?)\b/i' => 'Apple',
            '/\b(Apple\s*Watch\s*(?:Series\s*\d+|Ultra\s*\d*|SE))\b/i' => 'Apple',
            '/\b(AirPods\s*(?:Pro(?:\s*\d)?|Max|\d+)?)\b/i' => 'Apple',

            // OnePlus (specific numbered / Nord models before generic brand check)
            '/\b(OnePlus\s*(?:Nord\s*(?:CE\s*\d*(?:\s*Lite)?|N\d+|\d+T?)?|\d{1,2}(?:[RT]|(?:\s+(?:Pro|R|RT|T)))?|Open|Pad))\b/i' => 'OnePlus',

            // Samsung
            '/\b((?:Samsung\s*)?Galaxy\s*(?:S\d{2}|A\d{2}s?|M\d{2}|F\d{2}|Z\s*(?:Fold|Flip)\s*\d*|Note\s*\d{1,2}|Tab\s*[A-Z0-9\s]+|Book\s*[A-Z0-9\s]+)(?:\s*(?:Ultra|Plus|\+|FE|Edge))?(?:\s*5G)?)\b/i' => 'Samsung',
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
            '/\b(Nintendo\s*Switch(?:\s*(?:2|OLED|Lite))?|Switch\s*(?:2|OLED))\b/i' => 'Nintendo',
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

        $knownBrands = [
            'Apple', 'Samsung', 'OnePlus', 'Xiaomi', 'Redmi', 'Poco', 'Google', 'Oppo', 'Vivo', 'iQOO',
            'Realme', 'Motorola', 'Nothing', 'CMF', 'Infinix', 'Tecno', 'Itel', 'Walton', 'Symphony',
            'Huawei', 'Honor', 'Nokia', 'Sony', 'Asus', 'ROG', 'Lenovo', 'HP', 'Dell', 'Alienware',
            'Acer', 'MSI', 'Gigabyte', 'Razer', 'Microsoft', 'Nintendo', 'Valve', 'Meta', 'DJI',
            'GoPro', 'Insta360', 'Canon', 'Nikon', 'Fujifilm', 'Garmin', 'Fitbit', 'Amazfit',
            'Bose', 'JBL', 'Sennheiser', 'Anker', 'Soundcore', 'Marshall', 'Logitech', 'Corsair',
            'Keychron', 'Kindle', 'Brother', 'Epson', 'Nvidia', 'GeForce', 'AMD',
        ];
        if ($brand === '') {
            foreach ($knownBrands as $candidateBrand) {
                if (preg_match('/\b' . preg_quote($candidateBrand, '/') . '\b/i', $scanText)) {
                    $brand = $candidateBrand;
                    break;
                }
            }
        }

        // General fallback: capture arbitrary "<Brand> <model tokens>" for drones, cameras, GPUs, wearables, etc.
        if ($modelName === '' && $brand !== '') {
            $stopWordsPat = '(?:display|screen|oled|amoled|lcd|touch|glass|camera|lens|battery|cell|charg(?:e|ing)?|port|hdmi|usb|type-c|lightning|gimbal|joy-?con|hinge|speaker|mic(?:rophone)?|keyboard|trackpad|touchpad|fan|thermal|motherboard|logic\s*board|backshell|housing|frame|price|cost|quote|estimate|dam|daam|koto|khoroch|lagbe|porbe|kemon|er|ar|te|ki|broken|crack(?:ed)?|damaged?|issue|problem|fault|repair|replace|replacement|fix|swap|available|stock|in|on|for|with|and|or)';
            if (preg_match('/\b' . preg_quote($brand, '/') . '\s+([a-z0-9][a-z0-9\-\.\+]{0,18}(?:\s+(?!' . $stopWordsPat . '\b)[a-z0-9][a-z0-9\-\.\+]{0,18}){0,3})/iu', $scanText, $gm)) {
                $candidate = trim((string) preg_replace('/\s+/', ' ', $gm[1]));
                if ($candidate !== '' && preg_match('/\d/', $candidate) === 1 && $this->isSpecificModelName($candidate)) {
                    $modelName = $candidate;
                }
            }
        }

        if (preg_match('/\b(20[12]\d)\b/', $scanText, $ym)) {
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

        if ($year === '' && preg_match('/\((20[12]\d)\)/', $modelName, $ym2)) {
            $year = $ym2[1];
        }

        $specLookup = app(GadgetSpecLookupService::class);
        $brand = $specLookup->formatBrandUpper($brand);
        $modelName = $specLookup->formatModelUpper($modelName, $brand);
        $hasSpecificModel = $modelName !== '' && $this->isSpecificModelName($modelName);
        $gadgetContext = '';

        if ($hasSpecificModel) {
            $specData = $specLookup->lookup($brand, $modelName, $normalizedType);
            if (is_array($specData)) {
                if ($brand === '' && !empty($specData['brand'])) {
                    $brand = $specData['brand'];
                }
                if (!empty($specData['model_name'])) {
                    $modelName = $specData['model_name'];
                }
                if ($year === '' && !empty($specData['year'])) {
                    $year = $specData['year'];
                }
                if ($specs === '' && !empty($specData['specs'])) {
                    $specs = $specData['specs'];
                }
                if (($normalizedType === 'Other' || $resolvedCategory === 'Other') && !empty($specData['device_type'])) {
                    $normalizedType = $this->normalizeStandardDeviceType($specData['device_type']);
                }
                $gadgetContext = (string) ($specData['prompt_context'] ?? '');
            }
        }

        return [
            'device_type' => $normalizedType,
            'brand' => $brand,
            'model_name' => $hasSpecificModel ? $modelName : '',
            'year' => $year,
            'specs' => $specs,
            'has_specific_model' => $hasSpecificModel,
            'cleaned_conversation' => $cleanedText,
            'gadget_context' => $gadgetContext,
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
                    'brand' => 'SAMSUNG',
                    'model_name' => $isAmoledSymptom ? 'GALAXY S22' : 'GALAXY A54',
                    'specs' => '',
                ],
                'oneplus' => [
                    'brand' => 'ONEPLUS',
                    'model_name' => $isAmoledSymptom ? 'ONEPLUS 8T' : 'ONEPLUS NORD CE 3',
                    'specs' => '',
                ],
                'apple' => [
                    'brand' => 'APPLE',
                    'model_name' => 'IPHONE 13',
                    'specs' => '',
                ],
                'xiaomi' => [
                    'brand' => 'XIAOMI',
                    'model_name' => 'REDMI NOTE 12',
                    'specs' => '',
                ],
                'google' => [
                    'brand' => 'GOOGLE',
                    'model_name' => 'PIXEL 7',
                    'specs' => '',
                ],
                'oppo' => ['brand' => 'OPPO', 'model_name' => 'OPPO RENO 8', 'specs' => ''],
                'vivo' => ['brand' => 'VIVO', 'model_name' => 'VIVO V27', 'specs' => ''],
                'realme' => ['brand' => 'REALME', 'model_name' => 'REALME 11 PRO', 'specs' => ''],
                'motorola' => ['brand' => 'MOTOROLA', 'model_name' => 'MOTO G84', 'specs' => ''],
                'nothing' => ['brand' => 'NOTHING', 'model_name' => 'NOTHING PHONE (2A)', 'specs' => ''],
                'infinix' => ['brand' => 'INFINIX', 'model_name' => 'INFINIX NOTE 30', 'specs' => ''],
                'tecno' => ['brand' => 'TECNO', 'model_name' => 'TECNO CAMON 20', 'specs' => ''],
                'nokia' => ['brand' => 'NOKIA', 'model_name' => 'NOKIA G42', 'specs' => ''],
                'huawei' => ['brand' => 'HUAWEI', 'model_name' => 'HUAWEI NOVA 11', 'specs' => ''],
                'honor' => ['brand' => 'HONOR', 'model_name' => 'HONOR X9B', 'specs' => ''],
                default => [
                    'brand' => $cleanBrand !== '' ? mb_strtoupper($cleanBrand, 'UTF-8') : 'GENERIC',
                    'model_name' => 'ANDROID SMARTPHONE',
                    'specs' => '',
                ],
            };
        }

        if ($deviceType === 'Laptop') {
            return match ($lowerBrand) {
                'apple' => [
                    'brand' => 'APPLE',
                    'model_name' => 'MACBOOK AIR M1',
                    'specs' => '',
                ],
                'hp' => [
                    'brand' => 'HP',
                    'model_name' => $isGaming ? 'VICTUS 15' : 'PAVILION 15',
                    'specs' => '',
                ],
                'dell' => [
                    'brand' => 'DELL',
                    'model_name' => 'INSPIRON 15',
                    'specs' => '',
                ],
                'lenovo' => [
                    'brand' => 'LENOVO',
                    'model_name' => $isGaming ? 'LOQ 15' : 'IDEAPAD SLIM 3',
                    'specs' => '',
                ],
                'asus' => [
                    'brand' => 'ASUS',
                    'model_name' => $isGaming ? 'TUF GAMING A15' : 'VIVOBOOK 15',
                    'specs' => '',
                ],
                'acer' => [
                    'brand' => 'ACER',
                    'model_name' => $isGaming ? 'NITRO 5' : 'ASPIRE 5',
                    'specs' => '',
                ],
                default => [
                    'brand' => $cleanBrand !== '' ? mb_strtoupper($cleanBrand, 'UTF-8') : 'GENERIC',
                    'model_name' => '15.6-INCH LAPTOP',
                    'specs' => '',
                ],
            };
        }

        return [
            'brand' => $cleanBrand !== '' ? mb_strtoupper($cleanBrand, 'UTF-8') : 'GENERIC',
            'model_name' => mb_strtoupper($deviceType, 'UTF-8'),
            'specs' => '',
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

        $specLookup = app(GadgetSpecLookupService::class);
        $resolvedSpec = $specLookup->lookup($brand, $modelName, $deviceType);
        $tierInfo = $this->estimateComponentReplacementTiers(
            $deviceType,
            $brand,
            $modelName,
            (string) ($resolvedSpec['specs'] ?? ''),
            $issueCategory,
            $cleaned
        );

        if ($partsCount === 0 && $servicesCount === 0) {
            $promptContext = "Meramot Database Parts & Services Match for {$brand} {$modelName}: 0 active Meramot store part listings and 0 workshop services matched specifically. "
                . ($tierInfo['prompt_line'] !== '' ? ($tierInfo['prompt_line'] . ' ') : '')
                . "Estimate realistic current Bangladesh workshop/market BDT (৳) pricing dynamically from the exact device model and requested component (do not invent generic placeholder prices).";
        } else {
            $promptContext = "Estimated local repair range for {$brand} {$modelName} ({$issueCategory}): {$formatted} "
                . "(derived from {$partsCount} active Meramot spare-part listings with installation labor and {$servicesCount} matching workshop services). "
                . ($tierInfo['prompt_line'] !== '' ? ($tierInfo['prompt_line'] . ' ') : '')
                . "Note: " . ($communityBounds['note_en'] ?? 'Standard parts + technician bench labor estimate; final quote depends on inspection and part grade (OEM vs. compatible).')
                . " Share realistic BDT cost tiers concisely when the user asks about replacement vs. repair costs.";
        }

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

        $specLookup = app(GadgetSpecLookupService::class);
        $brand = $specLookup->formatBrandUpper($brand);
        $modelName = $specLookup->formatModelUpper($modelName, $brand);

        $year = trim((string) (($identity['year'] ?? '') !== '' ? $identity['year'] : ($aiDraft['year'] ?? '')));
        $year = preg_replace('/\D/', '', $year) ?? '';
        if (strlen($year) !== 4) {
            $year = '';
        }

        $specs = trim((string) (($identity['specs'] ?? '') !== '' ? $identity['specs'] : ($aiDraft['specs'] ?? '')));

        if (!$modelUncertain && $modelName !== '' && ($year === '' || $specs === '')) {
            $enrichedSpec = $specLookup->lookup($brand, $modelName, $deviceType);
            if (is_array($enrichedSpec)) {
                if ($brand === '' && !empty($enrichedSpec['brand'])) {
                    $brand = $enrichedSpec['brand'];
                }
                if ($year === '' && !empty($enrichedSpec['year'])) {
                    $year = $enrichedSpec['year'];
                }
                if ($specs === '' && !empty($enrichedSpec['specs'])) {
                    $specs = $enrichedSpec['specs'];
                }
            }
        }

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
            $aiDesc = rtrim($aiDesc) . "\n\nExact model number is unknown; physical technician inspection is needed for further clarity.";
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

    public function bengaliIssueCategoryLabel(string $issueCategory): string
    {
        return match (strtolower(trim($issueCategory))) {
            'screen or display' => 'স্ক্রিন বা ডিসপ্লে',
            'battery or power' => 'ব্যাটারি বা পাওয়ার',
            'charging port or cable' => 'চার্জিং পোর্ট বা কেবল',
            'water or liquid damage' => 'পানি বা তরলজনিত ক্ষতি',
            'overheating or fan' => 'অতিরিক্ত গরম বা কুলিং ফ্যান',
            'motherboard or logic board' => 'মাদারবোর্ড বা লজিক বোর্ড',
            'camera or audio' => 'ক্যামেরা বা অডিও',
            'keyboard or trackpad' => 'কিবোর্ড বা ট্র্যাকপ্যাড',
            'software or os' => 'সফটওয়্যার বা ওএস',
            default => 'হার্ডওয়্যার',
        };
    }

    /**
     * Determine whether the conversation actually reports a physical fault, defect,
     * malfunction, or repair need on the user's device — as opposed to a pure
     * informational, pricing, compatibility, or general technical question.
     */
    public function hasReportedPersonalDeviceFault(string $text): bool
    {
        $clean = $this->stripMetaPrompts($text);
        if ($clean === '') {
            return false;
        }

        // General conceptual "why/how/cause" questions without an active incident on user's unit
        $isPureGeneralWhyOrHow = preg_match(
            '/\b(why\s+(?:does|do|is|are)|what\s+causes|how\s+to\s+prevent|how\s+long\s+does|can\s+i\s+upgrade|is\s+it\s+upgradeable|keno\s+hoy|ki\s+karone\s+hoy|upgrade\s+kora\s+jay|kora\s+jay\s+ki)\b|(কেন\s*হয়|কী\s*কারণে\s*হয়|আপগ্রেড\s*করা\s*যায়)/iu',
            $clean
        ) === 1;

        $hasIncidentOwnership = preg_match(
            '/\b(my|amar|amr|hoise|hoisee|hoiche|hoyeche|hoyese|poreche|pore\s*geche|pore\s*gecche|porse|ashche|eseche|er\s+upar|er\s+upore)\b|(আমার|হয়েছে|পড়েছে|এসেছে)/iu',
            $clean
        ) === 1;

        if ($isPureGeneralWhyOrHow && !$hasIncidentOwnership) {
            return false;
        }

        $hasFaultToken = preg_match(
            '/\b(broken|broke|crack(?:ed|s|ing)?|shatter(?:ed|s|ing)?|damaged?|flicker(?:s|ing|ed)?|glitch(?:es|ing|ed)?|freeze(?:s|ing)?|froze|crash(?:es|ing|ed)?|black\s*screen|blank\s*screen|no\s*display|unresponsive|ghost\s*touch|dead|loose\s*port|drains?|draining|drained|dies\s*fast|swollen|bulging|puffed|swell(?:s|ing)?|overheat(?:s|ing|ed)?|shut(?:s|ting)?\s*down|fail(?:s|ed|ing)?|jam(?:s|med)?|peel(?:s|ing)?|scratch(?:es|ed)?|dent(?:s|ed)?|leak(?:s|ing|ed)?|buzz(?:es|ing)?|blink(?:s|ing|ed)?|disconnect(?:s|ing|ed)?|restart(?:s|ing|ed)?|boot\s*loop|stuck\s*on\s*logo|water|liquid|spill(?:ed|s|ing)?|wet|dropped|fell|split\s*(?:in|into)\s*(?:half|two)|snapped|bent|warped|hinge\s*broken|no\s*sound|muffled|stick\s*drift|smoke|burn(?:s|t|ing)?|issue|problem|fault|defective|malfunction|venge|bhenge|bhanga|vanga|fete|fata|fatchhe|noshto|nosto|kharap|somossa|shomossha|kaj\s*kore\s*na|kaj\s*korche\s*na|hocche\s*na|hoche\s*na|hoy\s*na|hoyna|chalu\s*hocche\s*na|chalu\s*hoy\s*na|on\s*hoy\s*na|bondho\s*hoye|off\s*hoye|charge\s*hocche\s*na|charge\s*ney\s*na|charge\s*thake\s*na|gorom\s*hoy|gorom\s*hocche|fule\s*gese|fule\s*geche|pani\s*porse|pani\s*poreche|pani\s*dhukse|vije\s*gese|hat\s*theke\s*pore|pore\s*gese|pore\s*geche|pore\s*gecche|dui\s*vag|dui\s*bhag|du\s*tukra|dag\s*porse|dag\s*poreche|line\s*porse|line\s*poreche|line\s*ashche|line\s*hoise|issue\s*hoise|problem\s*hoise)\b|\b(?:does\s*not|doesn\'t|do\s*not|don\'t|cannot|can\'t|cant|will\s*not|won\'t|wont|is\s*not|isn\'t|not)\s*(?:turn(?:ing)?\s*on|power(?:ing)?\s*on|boot(?:ing)?|start(?:ing)?|charg(?:e|ing)|work(?:ing)?|respond(?:ing)?|detect(?:ing)?|connect(?:ing)?|open(?:ing)?|focus(?:ing)?|hold(?:ing)?\s*charge)\b|(ভেঙে|ভাঙা|ফাটা|ফেটে|নষ্ট|সমস্যা|ত্রুটি|কাজ\s*করছে\s*না|কাজ\s*করে\s*না|হচ্ছে\s*না|হয়\s*না|চালু\s*হচ্ছে\s*না|চালু\s*হয়\s*না|বন্ধ\s*হয়ে|চার্জ\s*হচ্ছে\s*না|চার্জ\s*নেয়\s*না|চার্জ\s*থাকে\s*না|গরম\s*হয়ে|গরম\s*হচ্ছে|ফুলে\s*গেছে|পানি\s*পড়|পানি\s*ঢুক|ভিজে|হাত\s*থেকে\s*পড়|দাগ\s*পড়েছে|লাইন\s*পড়েছে|লাইন\s*এসেছে)/iu',
            $clean
        ) === 1;

        if ($hasFaultToken) {
            return true;
        }

        // Standalone OLED line phrases only count as a reported device fault when not purely a pricing/why inquiry
        $hasLineWord = preg_match('/\b(green\s*line|pink\s*line|purple\s*line|vertical\s*line)\b|(সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu', $clean) === 1;
        $isPureInfoQuery = preg_match('/\b(price|cost|quote|dam|koto|khoroch|keno|why|explain|what\s+is)\b|(দাম|কত|খরচ|কেন)/iu', $clean) === 1;

        return $hasLineWord && (!$isPureInfoQuery || $hasIncidentOwnership);
    }

    /**
     * Resolve the active device identity, active query text (with elliptical topic inheritance),
     * and scoped fault text newest-turn-first across multi-turn conversations.
     *
     * @param string[] $userTurnsText
     * @param array<int, array<string, mixed>> $history
     * @return array{
     *   active_identity: array<string, mixed>,
     *   latest_identity: array<string, mixed>,
     *   device_switched: bool,
     *   active_query: string,
     *   scoped_fault_text: string
     * }
     */
    public function resolveActiveConversationContext(
        array $userTurnsText,
        string $rawUserMessage,
        array $history,
        string $effectiveCategory
    ): array {
        $rawIsMeta = trim($rawUserMessage) === '' || $this->isMetaControlMessage($rawUserMessage);
        $latestText = $rawIsMeta
            ? ''
            : trim($rawUserMessage);
        $latestIdentity = $latestText !== ''
            ? $this->extractDeviceIdentity($latestText, $effectiveCategory)
            : $this->extractDeviceIdentity('', $effectiveCategory);

        // Scan prior user turns newest-to-oldest (not Turn-1 downward) for active context.
        // When the latest turn is a meta command ("Prepare a repair request draft"), all turns in $userTurnsText are prior turns.
        $priorTurns = $rawIsMeta
            ? $userTurnsText
            : (count($userTurnsText) > 1 ? array_slice($userTurnsText, 0, -1) : []);
        $priorIdentity = null;
        $priorSwitchIdx = null;
        for ($i = count($priorTurns) - 1; $i >= 0; $i--) {
            $cand = $this->extractDeviceIdentity($priorTurns[$i], $effectiveCategory);
            if (!empty($cand['has_specific_model']) || $cand['brand'] !== '') {
                $priorIdentity = $cand;
                $priorSwitchIdx = $i;
                break;
            }
        }

        if ($priorIdentity === null || empty($priorIdentity['has_specific_model'])) {
            for ($j = count($history) - 1; $j >= 0; $j--) {
                $hDraft = $history[$j]['repair_draft'] ?? null;
                if (is_array($hDraft) && (!empty($hDraft['model_name']) || !empty($hDraft['brand']))) {
                    $priorIdentity = $this->extractDeviceIdentity('', $effectiveCategory, $hDraft);
                    break;
                }
            }
        }

        if ($priorIdentity === null) {
            $priorIdentity = $this->extractDeviceIdentity('', $effectiveCategory);
        }

        if (!empty($latestIdentity['has_specific_model'])) {
            $activeIdentity = $latestIdentity;
            $deviceSwitched = !empty($priorIdentity['has_specific_model'])
                && ($priorIdentity['model_name'] !== $latestIdentity['model_name'] || $priorIdentity['brand'] !== $latestIdentity['brand']);
        } elseif ($latestIdentity['brand'] !== '') {
            if (!empty($priorIdentity['has_specific_model']) && strcasecmp((string) $priorIdentity['brand'], (string) $latestIdentity['brand']) === 0) {
                $activeIdentity = $priorIdentity;
                $deviceSwitched = false;
            } else {
                $activeIdentity = $latestIdentity;
                $deviceSwitched = $priorIdentity['brand'] !== '' && strcasecmp((string) $priorIdentity['brand'], (string) $latestIdentity['brand']) !== 0;
            }
        } else {
            $activeIdentity = !empty($priorIdentity['has_specific_model']) || $priorIdentity['brand'] !== ''
                ? $priorIdentity
                : $latestIdentity;
            $deviceSwitched = false;
        }

        if ($latestText === '' && !empty($userTurnsText)) {
            $activeQuery = implode("\n", $userTurnsText);
        } else {
            $topicInfoLatest = $this->extractQueryTopicInfo(
                $latestText,
                (string) ($activeIdentity['brand'] ?? ''),
                (string) ($activeIdentity['model_name'] ?? '')
            );
            $activeQuery = $latestText;

            // Inherit previous turn's hardware component/topic when the latest turn has no topic tokens
            // (both cross-device e.g. "what about Galaxy S26 Ultra?" and same-device e.g. "Show the listings", "cheapest one?")
            $inheritedTopic = '';
            if (empty($topicInfoLatest['tokens']) && !$this->hasReportedPersonalDeviceFault($latestText) && !empty($priorTurns)) {
                for ($k = count($priorTurns) - 1; $k >= 0; $k--) {
                    $prevBrand = $priorSwitchIdx !== null && $k === $priorSwitchIdx ? (string) ($priorIdentity['brand'] ?? '') : '';
                    $prevModel = $priorSwitchIdx !== null && $k === $priorSwitchIdx ? (string) ($priorIdentity['model_name'] ?? '') : '';
                    $prevTopic = $this->extractQueryTopicInfo($priorTurns[$k], $prevBrand, $prevModel);
                    if (!empty($prevTopic['tokens']) && $prevTopic['topic_label_en'] !== 'replacement part') {
                        $inheritedTopic = $prevTopic['topic_label_en'];
                        break;
                    }
                }
            }

            if ($deviceSwitched) {
                $activeQuery = $inheritedTopic !== '' ? trim($latestText . ' ' . $inheritedTopic) : $latestText;
            } elseif (!$latestIdentity['has_specific_model'] && $latestIdentity['brand'] === '' && (!empty($activeIdentity['model_name']) || !empty($activeIdentity['brand']))) {
                $devPrefix = trim((string) ($activeIdentity['brand'] ?? '') . ' ' . (string) ($activeIdentity['model_name'] ?? ''));
                if ($inheritedTopic !== '') {
                    $activeQuery = trim($devPrefix . ' ' . $inheritedTopic);
                } elseif ($devPrefix !== '') {
                    $activeQuery = trim($devPrefix . ' ' . $latestText);
                }
            } elseif ($inheritedTopic !== '') {
                $activeQuery = trim($latestText . ' ' . $inheritedTopic);
            }
        }

        if ($deviceSwitched) {
            $scopedFaultText = $latestText;
        } else {
            $activeTurnSlice = $priorSwitchIdx !== null
                ? array_slice($userTurnsText, $priorSwitchIdx)
                : $userTurnsText;
            $scopedFaultText = implode("\n", array_filter(array_unique($activeTurnSlice))) ?: $latestText;
        }

        return [
            'active_identity' => $activeIdentity,
            'latest_identity' => $latestIdentity,
            'device_switched' => $deviceSwitched,
            'active_query' => $activeQuery,
            'scoped_fault_text' => $scopedFaultText,
        ];
    }

    /**
     * Dynamically extract component / hardware topic keywords from any user query
     * (filtering conversational/browse/action words so phrases like "Show the listings"
     * never masquerade as part names).
     *
     * @return array{tokens: string[], search_tokens: string[], topic_label_en: string, topic_label_bn: string}
     */
    public function extractQueryTopicInfo(string $rawQuery, string $brand = '', string $modelName = ''): array
    {
        $stripped = trim($rawQuery);
        if ($modelName !== '') {
            $modelPat = preg_replace('/\s+/', '\s*', preg_quote($modelName, '/'));
            $stripped = (string) preg_replace('/\b' . $modelPat . '\b/iu', ' ', $stripped);
        }
        if ($brand !== '') {
            $stripped = (string) preg_replace('/\b' . preg_quote($brand, '/') . '\b/iu', ' ', $stripped);
        }

        // Normalize common Bengali script & Banglish hardware terms into searchable English part keywords
        $bnToEn = [
            '/ডিসপ্লে|স্ক্রিন/u' => ' display ',
            '/ক্যামেরা/u' => ' camera ',
            '/লেন্স/u' => ' lens ',
            '/ব্যাটারি/u' => ' battery ',
            '/চার্জিং/u' => ' charging ',
            '/পোর্ট/u' => ' port ',
            '/মাদারবোর্ড|লজিক\s*বোর্ড/u' => ' motherboard ',
            '/কিবোর্ড/u' => ' keyboard ',
            '/টাচপ্যাড|ট্র্যাকপ্যাড/u' => ' touchpad ',
            '/স্পিকার/u' => ' speaker ',
            '/মাইক্রোফোন/u' => ' microphone ',
            '/ফ্যান|কুলিং/u' => ' fan ',
            '/ব্যাক\s*গ্লাস|হাউজিং/u' => ' housing ',
            '/হিংজ|হিন্জ/u' => ' hinge ',
            '/র‍্যাম/u' => ' ram ',
            '/এসএসডি/u' => ' ssd ',
        ];
        foreach ($bnToEn as $pat => $enTok) {
            $stripped = (string) preg_replace($pat, $enTok, $stripped);
        }

        $stopWords = [
            // Question / connector / conversational / action words (never hardware part names)
            'then', 'what', 'about', 'how', 'much', 'many', 'does', 'do', 'did', 'will', 'would', 'could', 'should', 'can',
            'cost', 'costs', 'price', 'prices', 'pricing', 'quote', 'quotes', 'estimate', 'estimated', 'worth',
            'for', 'of', 'the', 'a', 'an', 'in', 'on', 'at', 'by', 'to', 'from', 'with', 'without', 'into', 'onto',
            'is', 'are', 'was', 'were', 'be', 'been', 'being', 'has', 'have', 'had', 'am',
            'it', 'its', 'this', 'that', 'these', 'those', 'they', 'them', 'their', 'my', 'your', 'our', 'his', 'her',
            'i', 'we', 'you', 'me', 'us', 'one', 'ones', 'some', 'any', 'all', 'more', 'most', 'other', 'another', 'else',
            'here', 'there', 'where', 'when', 'which', 'who', 'whom', 'whose', 'why', 'also', 'too', 'very', 'really', 'still',
            // Store browse / UI action verbs & nouns
            'show', 'list', 'listing', 'listings', 'link', 'links', 'item', 'items', 'product', 'products',
            'option', 'options', 'detail', 'details', 'info', 'information', 'result', 'results', 'store', 'meramot',
            'buy', 'order', 'purchase', 'browse', 'view', 'see', 'open', 'send', 'take', 'redirect', 'goto',
            'get', 'give', 'find', 'check', 'search', 'want', 'need', 'looking', 'help', 'please', 'plz',
            'available', 'availability', 'stock', 'stocked',
            // Repair/grade/quality modifiers & follow-up adjectives
            'replace', 'replacement', 'repair', 'fix', 'change', 'swap', 'original', 'oem', 'compatible', 'aftermarket',
            'genuine', 'authentic', 'copy', 'duplicate', 'pull', 'pulled', 'best', 'good', 'better', 'cheap', 'cheaper',
            'cheapest', 'budget', 'expensive', 'low', 'lowest', 'high', 'highest', 'top', 'new', 'used', 'same',
            'fitting', 'installation', 'install', 'labor', 'labour', 'service', 'services', 'warranty', 'guarantee',
            'delivery', 'courier', 'shipping', 'time', 'long', 'takes', 'today', 'now', 'actually', 'mean', 'meant',
            'tell', 'say', 'saying',
            // Generic container nouns without a specific component
            'part', 'parts', 'spare', 'spares', 'component', 'components', 'module', 'unit', 'assembly',
            'device', 'devices', 'gadget', 'phone', 'mobile', 'smartphone', 'laptop', 'tablet', 'console',
            // Polite acknowledgements
            'yes', 'yeah', 'yep', 'no', 'nah', 'ok', 'okay', 'sure', 'thanks', 'thank', 'alright', 'cool', 'nice', 'got',
            // Banglish filler words
            'koto', 'taka', 'dam', 'daam', 'khoroch', 'kemon', 'lagbe', 'lagte', 'lagtee', 'porbe', 'er', 'ar', 'ebong',
            'te', 'ta', 'ki', 'jodi', 'tahole', 'taile', 'hoy', 'hobe', 'hote', 'hotee', 'pare', 'jay', 'janao', 'bolo',
            'bolen', 'ekta', 'only', 'just', 'bro', 'bhai', 'vai', 'dekhao', 'dekhaw', 'dekha', 'dao', 'deo', 'din',
            'pathao', 'kinte', 'chai', 'kothay', 'pabo', 'pawa', 'ache', 'ase', 'naki', 'konta', 'kon', 'valo', 'bhalo',
            'kom', 'beshi', 'sosta', 'dami', 'aro', 'bistarito', 'shudhu', 'sudhu', 'amr', 'amar', 'amader',
        ];

        $rawWords = preg_split('/[^a-z0-9\-]+/i', strtolower($stripped)) ?: [];
        $tokens = [];
        foreach ($rawWords as $w) {
            $w = trim($w, '-');
            if ($w === '' || strlen($w) < 2 || in_array($w, $stopWords, true)) {
                continue;
            }
            $tokens[] = $w;
        }
        $tokens = array_values(array_unique($tokens));

        // Preserve clean "camera module" label vs concise DB search tokens (e.g. ["camera"])
        $labelWords = [];
        $rawLower = strtolower($stripped);
        if (str_contains($rawLower, 'camera module') || str_contains($rawLower, 'ক্যামেরা মডিউল')) {
            $labelWords = ['camera module'];
            if (!in_array('camera', $tokens, true)) {
                $tokens[] = 'camera';
            }
        } elseif (!empty($tokens)) {
            $labelWords = array_slice($tokens, 0, 3);
        }

        $topicLabelEn = !empty($labelWords) ? implode(' ', $labelWords) : 'replacement part';
        $bnLabels = [
            'display' => 'ডিসপ্লে',
            'screen' => 'ডিসপ্লে',
            'oled' => 'ডিসপ্লে',
            'amoled' => 'ডিসপ্লে',
            'lcd' => 'ডিসপ্লে',
            'camera' => 'ক্যামেরা মডিউল',
            'camera module' => 'ক্যামেরা মডিউল',
            'lens' => 'ক্যামেরা লেন্স',
            'battery' => 'ব্যাটারি',
            'charging' => 'চার্জিং পোর্ট',
            'port' => 'পোর্ট',
            'hdmi' => 'HDMI পোর্ট',
            'keyboard' => 'কিবোর্ড',
            'touchpad' => 'টাচপ্যাড',
            'speaker' => 'স্পিকার',
            'microphone' => 'মাইক্রোফোন',
            'motherboard' => 'মাদারবোর্ড',
            'housing' => 'হাউজিং / ব্যাক গ্লাস',
        ];
        $topicLabelBn = $bnLabels[$topicLabelEn] ?? ($tokens[0] ?? 'যন্ত্রাংশ');
        if (isset($bnLabels[$tokens[0] ?? '']) && $topicLabelBn === ($tokens[0] ?? '')) {
            $topicLabelBn = $bnLabels[$tokens[0]];
        }

        return [
            'tokens' => $tokens,
            'search_tokens' => array_slice($tokens, 0, 2),
            'topic_label_en' => $topicLabelEn,
            'topic_label_bn' => $topicLabelBn,
        ];
    }

    /**
     * Detect whether the user explicitly asked to view/open spare part listings in the store.
     */
    public function userAskedToShowStoreListings(string $message): bool
    {
        $clean = trim($message);
        if ($clean === '') {
            return false;
        }

        return preg_match(
            '/\b(show\s*(?:me\s*)?(?:all\s*|the\s*)?(?:listings?|parts?|products?|items?|options?|results?)|show\s*(?:them|those|these)|(?:open|view|browse|see|list|give|send)\s*(?:me\s*)?(?:all\s*|the\s*)?(?:listings?|links?|parts?|products?|store|results?)|where\s*(?:can\s*i|to)\s*(?:buy|order|find)\b|take\s*me\s*to\b|dekhao|dekhaw|list\s*(?:dao|deo|dekhao)|link\s*(?:dao|deo|din))\b|(দেখাও|লিস্ট|লিংক\s*দাও|কোথায়\s*কিনব|স্টোরে\s*দেখাও)/iu',
            $clean
        ) === 1;
    }

    /**
     * Detect brief conversational acknowledgements ("ok", "thanks", "got it", etc.).
     */
    public function isPureAcknowledgement(string $message): bool
    {
        $clean = trim(preg_replace('/[.!?\s]+/', ' ', mb_strtolower($message)) ?? '');
        if ($clean === '') {
            return false;
        }

        return preg_match(
            '/^(?:ok|okay|k|thanks|thank you|thx|ty|got it|understood|alright|cool|nice|great|awesome|ধন্যবাদ|ঠিক আছে|আচ্ছা|বুঝেছি)$/iu',
            $clean
        ) === 1;
    }

    /**
     * Format clean spare-parts marketplace search keywords without redundant brand prefixes
     * on standard sub-lines so `/spare-parts?q=...` yields accurate catalog hits.
     */
    private function buildCleanStoreSearchQuery(string $brand, string $modelName, array $searchTokens): string
    {
        $modelClean = trim((string) preg_replace('/\s+/', ' ', $modelName));
        $brandClean = trim((string) preg_replace('/\s+/', ' ', $brand));

        $humanModel = ucwords(strtolower($modelClean));
        $humanModel = str_ireplace(
            ['Iphone', 'Ipad', 'Macbook', 'Oneplus', 'Thinkpad', 'Ideapad', 'Vivobook', 'Zenbook', 'Elitebook', 'Probook', 'Ps5', 'Ps4', 'Hdmi', 'Oled', 'Lcd', 'Fe', 'Se', 'Xr', 'Xs', 'Xl', 'Ultra', 'Pro', 'Max'],
            ['iPhone', 'iPad', 'MacBook', 'OnePlus', 'ThinkPad', 'IdeaPad', 'VivoBook', 'ZenBook', 'EliteBook', 'ProBook', 'PS5', 'PS4', 'HDMI', 'OLED', 'LCD', 'FE', 'SE', 'XR', 'XS', 'XL', 'Ultra', 'Pro', 'Max'],
            $humanModel
        );

        $needsBrandPrefix = $brandClean !== ''
            && !str_starts_with(strtoupper($modelClean), strtoupper($brandClean))
            && preg_match('/^(IPHONE|IPAD|MACBOOK|GALAXY|PIXEL|ONEPLUS|THINKPAD|IDEAPAD|VIVOBOOK|ZENBOOK|ELITEBOOK|PROBOOK|XPS|INSPIRON|LATITUDE|PAVILION|PS[45]|PLAYSTATION|XBOX|NINTENDO|STEAM\s*DECK|REDMI|POCO)/i', $modelClean) !== 1;

        $baseDevice = $needsBrandPrefix
            ? trim(ucwords(strtolower($brandClean)) . ' ' . $humanModel)
            : $humanModel;

        if ($baseDevice === '' && $brandClean !== '') {
            $baseDevice = ucwords(strtolower($brandClean));
        }

        return trim($baseDevice . (!empty($searchTokens) ? (' ' . implode(' ', $searchTokens)) : ''));
    }

    /**
     * Universally check Meramot's active Spare Parts Store DB for any device & component,
     * returning clickable `matched_parts` + pre-filled `/spare-parts?q=...` search metadata
     * without hardcoded component switch-ladders or false "unreleased" claims.
     *
     * @return array{
     *   in_store: bool,
     *   store_count: int,
     *   total_model_listings: int,
     *   min_price: ?int,
     *   max_price: ?int,
     *   sample_titles: string[],
     *   matched_parts: array<int, array<string, mixed>>,
     *   store_search: ?array{query: string, url: string, total_count: int, model_fallback?: bool},
     *   topic_label_en: string,
     *   topic_label_bn: string,
     *   prompt_context: string
     * }
     */
    public function inspectStoreInventory(
        string $deviceType,
        string $brand,
        string $modelName,
        string $issueCategory,
        string $rawQuery,
        string $sortMode = 'relevance'
    ): array {
        $topic = $this->extractQueryTopicInfo($rawQuery, $brand, $modelName);
        $topicTokens = $topic['tokens'];
        $searchTokens = $topic['search_tokens'];
        $labelEn = $topic['topic_label_en'];
        $labelBn = $topic['topic_label_bn'];

        if (empty($topicTokens) && strcasecmp(trim($issueCategory), 'Other') !== 0 && trim($issueCategory) !== '') {
            $issueWords = preg_split('/\s+/', strtolower($issueCategory)) ?: [];
            $topicTokens = array_values(array_filter($issueWords, fn ($w) => strlen($w) >= 4 && !in_array($w, ['issue', 'other', 'damage', 'replacement'], true)));
            $searchTokens = array_slice($topicTokens, 0, 1);
        }

        $matchedItems = [];
        $totalModelListings = 0;
        $specLookup = app(GadgetSpecLookupService::class);
        $cleanModel = trim($modelName);
        $cleanBrand = trim($brand);
        $rawLower = mb_strtolower($rawQuery);
        $wantsCheapest = $sortMode === 'cheapest'
            || preg_match('/\b(cheap|cheapest|lowest|budget|affordable|kom|sosta)\b|(কম\s*দাম|সবচেয়ে\s*কম)/iu', $rawLower) === 1;
        $wantsHighestRated = $sortMode === 'highest_rated'
            || (!$wantsCheapest && preg_match('/\b(highest\s*rated|best\s*rated|top\s*rated|highest\s*rating|best\s*seller)\b/iu', $rawLower) === 1);
        $wantsGlassOnly = preg_match('/\b(glass|lens\s*glass|protector)\b/i', $rawLower) === 1;

        if ($cleanModel !== '' && Schema::hasTable('spare_part_listings')) {
            $query = SparePartListing::query()
                ->with(['shop:id,name,area,city,slug,rating,part_installation_rates,categories,is_active,supports_pickup,supports_onsite_repair'])
                ->select([
                    'id', 'shop_id', 'title', 'slug', 'part_category', 'brand', 'compatible_model',
                    'base_price', 'normal_price', 'regular_price', 'offer_enabled', 'offer_price',
                    'offer_discount_pct', 'offer_starts_at', 'offer_ends_at', 'assembly_fee',
                    'stock_quantity', 'image_url', 'condition_label', 'has_specs', 'spec_options',
                    'warranty_days', 'wholesale_enabled', 'wholesale_min_qty', 'handling_hours',
                ])
                ->where('is_active', true)
                ->where('stock_quantity', '>', 0)
                ->where('part_category', '!=', 'Tools, Consumables & Soldering');

            if ($cleanBrand !== '' && !str_contains(strtolower($cleanBrand), 'generic')) {
                $brandLike = '%' . strtolower($cleanBrand) . '%';
                $query->where(function ($q) use ($brandLike) {
                    $q->whereRaw('LOWER(brand) LIKE ?', [$brandLike])
                        ->orWhereRaw('LOWER(compatible_model) LIKE ?', [$brandLike])
                        ->orWhereRaw('LOWER(title) LIKE ?', [$brandLike]);
                });
            }

            foreach ($query->limit(160)->get() as $part) {
                if (!$part->shop || !$part->shop->is_active) {
                    continue;
                }
                $blob = strtolower(implode(' ', [
                    (string) $part->title,
                    (string) $part->part_category,
                    (string) $part->compatible_model,
                ]));
                if (!$specLookup->listingMatchesExactModel($cleanBrand, $cleanModel, $blob)) {
                    continue;
                }
                $totalModelListings++;

                if (!empty($topicTokens)) {
                    $matchesTopic = false;
                    foreach ($topicTokens as $tok) {
                        if (str_contains($blob, $tok)) {
                            $matchesTopic = true;
                            break;
                        }
                    }
                    if (!$matchesTopic) {
                        continue;
                    }
                }

                $eff = $part->effectiveBasePrice();
                if ($eff <= 0) {
                    continue;
                }

                $rankScore = 100;
                $titleLower = strtolower((string) $part->title);
                if (str_contains($labelEn, 'camera') && !$wantsGlassOnly) {
                    if (str_contains($titleLower, 'back camera') || str_contains($titleLower, 'rear camera') || str_contains($titleLower, 'camera module') || str_contains($titleLower, 'front camera')) {
                        $rankScore += 50;
                    }
                    if (str_contains($titleLower, 'camera glass') || str_contains($titleLower, 'lens glass')) {
                        $rankScore -= 40;
                    }
                }
                if (str_contains($titleLower, 'original') || str_contains($titleLower, 'oem') || str_contains($titleLower, 'service pack')) {
                    $rankScore += 10;
                }

                $installPolicy = $part->resolveInstallationPricing($part->shop);
                $specOptions = $part->has_specs ? $part->normalizedSpecOptions() : [];

                $matchedItems[] = [
                    'rank' => $rankScore,
                    'id' => (int) $part->id,
                    'title' => trim((string) $part->title),
                    'slug' => (string) $part->slug,
                    'url' => '/spare-parts/' . rawurlencode((string) $part->slug),
                    'price' => (int) round($eff),
                    'effective_price' => round($eff, 2),
                    'base_price' => round((float) $part->base_price, 2),
                    'sale_price' => $part->isOfferActive() ? round($eff, 2) : null,
                    'assembly_fee' => $part->assembly_fee !== null ? (int) round((float) $part->assembly_fee) : null,
                    'installation_eligible' => (bool) ($installPolicy['eligible'] ?? false),
                    'installation_mode' => (string) ($installPolicy['mode'] ?? 'NONE'),
                    'installation_fee_per_unit' => isset($installPolicy['fee_per_unit']) ? (float) $installPolicy['fee_per_unit'] : null,
                    'stock_quantity' => (int) $part->stock_quantity,
                    'in_stock' => (int) $part->stock_quantity > 0,
                    'category' => (string) $part->part_category,
                    'part_category' => (string) $part->part_category,
                    'condition_label' => (string) ($part->condition_label ?? 'Brand New'),
                    'warranty_days' => (int) ($part->warranty_days ?? 0),
                    'has_specs' => (bool) $part->has_specs,
                    'spec_options' => $specOptions,
                    'shop_id' => (int) $part->shop->id,
                    'shop_name' => (string) ($part->shop->name ?? 'Verified Meramot Seller'),
                    'shop_rating' => round((float) ($part->shop->rating ?? 0), 2),
                    'shop_area' => (string) ($part->shop->area ?: ($part->shop->city ?? '')),
                    'shop_city' => (string) ($part->shop->city ?? ''),
                    'image_url' => $part->image_url ? (string) $part->image_url : null,
                ];
            }
        }

        if ($wantsCheapest) {
            usort($matchedItems, fn ($a, $b) => ($a['effective_price'] <=> $b['effective_price']) ?: ($b['rank'] <=> $a['rank']));
        } elseif ($wantsHighestRated) {
            usort($matchedItems, fn ($a, $b) => ($b['shop_rating'] <=> $a['shop_rating']) ?: ($b['rank'] <=> $a['rank']) ?: ($a['effective_price'] <=> $b['effective_price']));
        } else {
            usort($matchedItems, fn ($a, $b) => ($b['rank'] <=> $a['rank']) ?: ($b['effective_price'] <=> $a['effective_price']));
        }

        $prices = array_column($matchedItems, 'price');
        $matchedParts = array_map(function ($it) {
            unset($it['rank']);
            return $it;
        }, array_slice($matchedItems, 0, 5));
        $samples = array_map(fn ($it) => $it['title'] . ' (৳' . number_format($it['price']) . ')', array_slice($matchedParts, 0, 3));

        $count = count($prices);
        $inStore = $count > 0;
        $minPrice = $inStore ? min($prices) : null;
        $maxPrice = $inStore ? max($prices) : null;

        $deviceLabel = ($cleanBrand !== '' && !str_starts_with(strtoupper($cleanModel), strtoupper($cleanBrand)))
            ? trim("{$cleanBrand} {$cleanModel}")
            : trim($cleanModel ?: $cleanBrand ?: $deviceType);

        $storeSearch = null;
        if ($inStore) {
            $searchQuery = $this->buildCleanStoreSearchQuery($cleanBrand, $cleanModel, $searchTokens);
            if ($searchQuery !== '') {
                $storeSearch = [
                    'query' => $searchQuery,
                    'url' => '/spare-parts?q=' . rawurlencode($searchQuery),
                    'total_count' => $count,
                ];
            }
        } elseif ($totalModelListings > 0) {
            $modelOnlyQuery = $this->buildCleanStoreSearchQuery($cleanBrand, $cleanModel, []);
            if ($modelOnlyQuery !== '') {
                $storeSearch = [
                    'query' => $modelOnlyQuery,
                    'url' => '/spare-parts?q=' . rawurlencode($modelOnlyQuery),
                    'total_count' => $totalModelListings,
                    'model_fallback' => true,
                ];
            }
        }

        if ($inStore) {
            $priceStr = $minPrice === $maxPrice
                ? '৳' . number_format((int) $minPrice)
                : ('৳' . number_format((int) $minPrice) . '–৳' . number_format((int) $maxPrice));
            $searchUrlText = $storeSearch ? " | Search Page: {$storeSearch['url']} (query: \"{$storeSearch['query']}\")" : '';
            $promptContext = "Meramot Spare Parts Store Stock for {$deviceLabel} ({$labelEn}): IN STOCK ({$count} active listing(s) in Meramot's store, part price {$priceStr}; top matches: " . implode('; ', $samples) . "{$searchUrlText}). Direct clickable product cards and the search results link are attached automatically in the UI below.";
        } elseif ($cleanModel !== '') {
            $promptContext = "Meramot Spare Parts Store Stock for {$deviceLabel} ({$labelEn}): 0 active listings currently in stock in Meramot's store (other store listings for {$deviceLabel}: {$totalModelListings}). Distinguish Meramot store stock from commercial device release: state naturally (when asked about parts/availability/pricing) that Meramot's Spare Parts store does not currently stock this part, NEVER say {$deviceLabel} is unreleased, and provide a realistic Bangladesh market/workshop BDT (৳) estimate for the exact component/service asked.";
        } else {
            $promptContext = '';
        }

        return [
            'in_store' => $inStore,
            'store_count' => $count,
            'total_model_listings' => $totalModelListings,
            'min_price' => $minPrice,
            'max_price' => $maxPrice,
            'sample_titles' => $samples,
            'matched_parts' => $matchedParts,
            'store_search' => $storeSearch,
            'topic_label_en' => $labelEn,
            'topic_label_bn' => $labelBn,
            'prompt_context' => $promptContext,
        ];
    }

    /**
     * Return true when the user is simply asking a straightforward question
     * (price, specs, compatibility, upgradeability, or general info) or an elliptical follow-up
     * without reporting personal damage or requesting a repair draft.
     */
    public function isStraightforwardQuestionOnly(
        string $latestMessage,
        string $scopedFaultText,
        bool $hasImages,
        bool $askedForDraft
    ): bool {
        if ($askedForDraft || $hasImages) {
            return false;
        }

        $trimmed = trim($latestMessage);
        if ($trimmed === '' || $this->isMetaControlMessage($trimmed)) {
            return false;
        }

        if ($this->hasReportedPersonalDeviceFault($scopedFaultText)) {
            return false;
        }

        $subQ = $this->detectUserSubQuestions($trimmed);
        $topicInfo = $this->extractQueryTopicInfo($trimmed);
        $latestId = $this->extractDeviceIdentity($trimmed, 'Auto');

        $isInquiry = str_contains($trimmed, '?')
            || $subQ['has_any_question']
            || !empty($topicInfo['tokens'])
            || !empty($latestId['has_specific_model'])
            || $this->userAskedToShowStoreListings($trimmed)
            || $this->isPureAcknowledgement($trimmed)
            || preg_match(
                '/\b(what|how|why|where|which|when|can|could|is|are|does|do|will|price|cost|quote|estimate|worth|difference|upgrade|upgradeable|compatible|release|available|specs?|koto|dam|daam|khoroch|kemon|keno|kivabe|kibhabe|kon|kothay|jay|lagbe|porbe|somoy|parthokko)\b|(কত|দাম|খরচ|কেমন|কেন|কীভাবে|কোন|কোথায়|যায়|লাগবে|পড়বে|সময়|পার্থক্য|আপগ্রেড)/iu',
                $trimmed
            ) === 1;

        return $isInquiry;
    }

    /**
     * Build a concise, direct fallback answer for straightforward user queries when live LLM is unavailable,
     * transparently distinguishing store stock availability from device release status across all devices & parts.
     *
     * @param array<string, mixed> $identity
     * @param array<string, mixed>|null $costEstimate
     * @param array<string, mixed>|null $unreleasedModel
     * @param array<int, array<string, mixed>> $recommendedShops
     * @param array<string, mixed>|null $storeInventory
     */
    public function buildStraightforwardAnswer(
        array $identity,
        string $rawUserMessage,
        string $issueCategory,
        ?array $costEstimate,
        ?array $unreleasedModel,
        array $recommendedShops,
        bool $hasUserLocation,
        bool $askedForShops,
        bool $replyInBengali,
        ?array $storeInventory = null,
        string $rawOriginalMessage = ''
    ): string {
        if (is_array($unreleasedModel)) {
            return $replyInBengali
                ? (string) ($unreleasedModel['reply_bn'] ?? '')
                : (string) ($unreleasedModel['reply_en'] ?? '');
        }

        $origMsg = trim($rawOriginalMessage) !== '' ? trim($rawOriginalMessage) : trim($rawUserMessage);
        if ($this->isPureAcknowledgement($origMsg)) {
            return $replyInBengali
                ? 'স্বাগতম! আপনার ডিভাইস সংক্রান্ত আর কোনো প্রশ্ন থাকলে বা রিপেয়ার রিকোয়েস্ট তৈরি করতে চাইলে যেকোনো সময় বলুন।'
                : "You're welcome! Let me know anytime if you want to check another part, ask a question, or prepare a repair request.";
        }

        $brand = (string) ($identity['brand'] ?? '');
        $modelName = (string) ($identity['model_name'] ?? '');
        $deviceType = (string) ($identity['device_type'] ?? 'device');
        $releaseYear = (string) ($identity['year'] ?? '');
        if ($modelName !== '' && $brand !== '' && str_starts_with(strtoupper($modelName), strtoupper($brand))) {
            $deviceLabel = $modelName;
        } else {
            $deviceLabel = trim($brand . ' ' . $modelName) ?: ($brand !== '' ? "{$brand} {$deviceType}" : $deviceType);
        }

        $hasSpecificModel = !empty($identity['has_specific_model']) && $modelName !== '';
        $lower = mb_strtolower($rawUserMessage);
        $tiers = $this->estimateComponentReplacementTiers(
            $deviceType,
            $brand,
            $modelName,
            (string) ($identity['specs'] ?? ''),
            $issueCategory,
            $rawUserMessage
        );
        $subQ = $this->detectUserSubQuestions($rawUserMessage);
        $topicInfo = $this->extractQueryTopicInfo($rawUserMessage, $brand, $modelName);
        $storeInStock = is_array($storeInventory) && !empty($storeInventory['in_store']);
        $hasStoreCheck = is_array($storeInventory) && !empty($storeInventory['prompt_context']);
        $storePartEn = (string) ($storeInventory['topic_label_en'] ?? $topicInfo['topic_label_en'] ?? 'replacement part');
        $storePartBn = (string) ($storeInventory['topic_label_bn'] ?? $topicInfo['topic_label_bn'] ?? 'যন্ত্রাংশ');

        // 0. Explicit "Show the listings" / "Browse store parts" follow-up
        if ($this->userAskedToShowStoreListings($origMsg)) {
            if ($storeInStock) {
                $matchedParts = (array) ($storeInventory['matched_parts'] ?? []);
                $bullets = [];
                foreach (array_slice($matchedParts, 0, 5) as $mp) {
                    $pStr = $replyInBengali
                        ? ('৳' . $this->toBengaliDigits(number_format((int) ($mp['price'] ?? 0))))
                        : ('৳' . number_format((int) ($mp['price'] ?? 0)));
                    $shopStr = !empty($mp['shop_name']) ? " ({$mp['shop_name']})" : '';
                    $bullets[] = "- **{$mp['title']}** — **{$pStr}**{$shopStr}";
                }
                $bulletText = !empty($bullets) ? ("\n" . implode("\n", $bullets)) : '';
                $searchKw = (string) ($storeInventory['store_search']['query'] ?? "{$deviceLabel} {$storePartEn}");
                $countTotal = (int) ($storeInventory['store_count'] ?? count($matchedParts));

                return $replyInBengali
                    ? "**{$deviceLabel}** {$storePartBn}-এর জন্য Meramot Spare Parts স্টোরে **{$countTotal}টি স্টককৃত লিস্টিং** পাওয়া গেছে — আপনার জন্য **\"{$searchKw}\"** সার্চ রেজাল্ট খোলা হচ্ছে:{$bulletText}"
                    : "Here are matching **{$deviceLabel}** {$storePartEn} listings in Meramot's Spare Parts store (**{$countTotal}** available) — opening the pre-filled search results for **\"{$searchKw}\"** right now:{$bulletText}";
            }

            if ($hasSpecificModel) {
                $totalModelListings = (int) ($storeInventory['total_model_listings'] ?? 0);
                if ($totalModelListings > 0 && !empty($storeInventory['store_search']['query'])) {
                    $fallbackQ = (string) $storeInventory['store_search']['query'];
                    return $replyInBengali
                        ? "**{$deviceLabel}**-এর নির্দিষ্ট **{$storePartBn}** বর্তমানে Meramot Spare Parts স্টোরে স্টকে নেই। তবে এই মডেলের অন্যান্য **{$totalModelListings}টি যন্ত্রাংশ** স্টোরে রয়েছে (সার্চ: **\"{$fallbackQ}\"**) — নিচের বাটন থেকে দেখতে পারেন বা রিপেয়ার রিকোয়েস্ট পোস্ট করতে পারেন।"
                        : "**{$deviceLabel}** **{$storePartEn}** is not currently stocked in Meramot's Spare Parts store. However, **{$totalModelListings}** other part listing(s) for **{$deviceLabel}** are available in store (\"{$fallbackQ}\") via the button below.";
                }

                return $replyInBengali
                    ? "**{$deviceLabel}**-এর **{$storePartBn}** বর্তমানে Meramot Spare Parts স্টোরে স্টকে নেই (০টি লিস্টিং)। চাইলে আপনি রিপেয়ার রিকোয়েস্ট পোস্ট করে ভেরিফায়েড ওয়ার্কশপগুলোর সোর্সিং কোট নিতে পারেন।"
                    : "**{$deviceLabel}** **{$storePartEn}** has **0 active listings** in Meramot's Spare Parts store right now, so there are no store listings to open. You can post a Repair Request if you'd like verified workshops to source and quote the part.";
            }

            return $replyInBengali
                ? "কোন ডিভাইস ও পার্টের স্টোর লিস্টিং দেখতে চান (যেমন **iPhone 16 Pro camera** বা **Galaxy S21 FE display**)? নাম লিখলে আমি সাথে সাথে স্টোর সার্চ রেজাল্ট ওপেন করে দেব।"
                : "Which device and spare part listings would you like to browse (for example, **iPhone 16 Pro camera** or **Galaxy S21 FE display**)? Tell me the model and part and I'll open the matching store search results.";
        }

        $hasTopicOrPrice = $subQ['asks_any_price'] || !empty($topicInfo['tokens']);

        // 1. Direct workshop / nearby recommendation inquiry
        if ($askedForShops && !$hasTopicOrPrice) {
            if (!$hasUserLocation) {
                return $replyInBengali
                    ? "আপনার কাছাকাছি সঠিক ওয়ার্কশপ সাজেশন দিতে নিচের **লোকেশন অনুমতি দিন (Allow Location)** বাটনে ক্লিক করুন অথবা আপনার এলাকার নাম (যেমন মিরপুর, উত্তরা, ধানমন্ডি বা চট্টগ্রাম) লিখে জানান।"
                    : "To recommend the closest verified workshops accurately, please allow location access using the **Allow Location** button below or tell me your neighborhood/area (for example, Mirpur, Uttara, Dhanmondi, or Chattogram).";
            }

            if (!empty($recommendedShops)) {
                $topNames = [];
                foreach (array_slice($recommendedShops, 0, 2) as $s) {
                    $area = !empty($s['area']) ? " ({$s['area']})" : '';
                    $dist = isset($s['distance_km']) && $s['distance_km'] !== null ? " • {$s['distance_km']} km" : '';
                    $topNames[] = "**{$s['name']}**{$area}{$dist}";
                }
                $listStr = implode(', ', $topNames);
                return $replyInBengali
                    ? "আপনার এলাকার কাছাকাছি উপযুক্ত ভেরিফায়েড ওয়ার্কশপগুলোর মধ্যে রয়েছে: {$listStr}। নিচের কার্ড থেকে সরাসরি কোটেশন বা বিস্তারিত দেখতে পারেন।"
                    : "Verified workshops closest to your location include {$listStr}. You can review their details and request a quote from the list below.";
            }
        }

        // 2. Hardware upgrade / compatibility inquiry
        $asksUpgrade = preg_match('/\b(ram|ssd|nvme|storage|memory|upgrade|upgradeable|slot)\b|(আপগ্রেড|বাড়ানো\s*যায়)/iu', $lower) === 1;
        if ($asksUpgrade) {
            if (preg_match('/\b(macbook|apple\s*m[1-9]|iphone|ipad)\b/i', $deviceLabel . ' ' . $lower) === 1) {
                return $replyInBengali
                    ? "**{$deviceLabel}**-এ RAM এবং SSD সরাসরি লজিক বোর্ডের সাথে সোল্ডার করা (Unified Memory), তাই কেনার পর আলাদাভাবে RAM বা ইন্টারনাল স্টোরেজ আপগ্রেড করা যায় না। প্রয়োজনে অতিরিক্ত স্টোরেজের জন্য ফাস্ট এক্সটারনাল NVMe SSD বা iCloud ব্যবহার করাই বাস্তবসম্মত সমাধান।"
                    : "On **{$deviceLabel}**, both memory and storage are soldered to the logic board, so RAM and internal SSD capacity cannot be upgraded after purchase. An external Thunderbolt/USB-C NVMe SSD is the practical option if you need extra space.";
            }

            $targetLabel = $hasSpecificModel ? "**{$deviceLabel}**" : ($replyInBengali ? 'আপনার ডিভাইসটির' : 'most Windows laptops');
            return $replyInBengali
                ? "{$targetLabel} মাদারবোর্ডে আলাদা SO-DIMM RAM বা M.2 SSD স্লট খোলা থাকলে সহজেই আপগ্রেড করা যায়; তবে আল্ট্রা-স্লিম মডেলে অনেক সময় RAM সোল্ডার্ড থাকে। মডেলভেদে সাধারণ ল্যাপটপ RAM/SSD আপগ্রেডের সার্ভিস চার্জ ও পার্টস খরচ নির্ভর করে (ক্যাপাসিটি জানালে আনুমানিক বাজেট বলতে পারব)।"
                : "On {$targetLabel}, RAM or NVMe SSD can be upgraded whenever free SO-DIMM or M.2 slots are available (some ultra-thin models solder RAM onto the board). Share the exact model and target capacity if you want an approximate parts and installation estimate in BDT.";
        }

        // 3. Universal pricing & spare-part store stock inquiry (any model, any component)
        if ($hasTopicOrPrice) {
            if (!$hasSpecificModel && !$subQ['asks_durability_or_laser_vs_replace']) {
                return $replyInBengali
                    ? "মডেল ও পার্টসের মান অনুযায়ী বাংলাদেশি বাজারে **{$storePartBn}** পরিবর্তনের দাম ভিন্ন হয়। সঠিক আনুমানিক মূল্য ও স্টক তথ্য পেতে অনুগ্রহ করে ব্র্যান্ড ও সঠিক মডেলটি লিখুন।"
                    : "Pricing for **{$storePartEn}** varies significantly by exact model and part grade. Please mention the brand and model name for a specific BDT estimate and store availability check.";
            }

            $yearBadge = ($releaseYear !== '' && (int) $releaseYear >= 2025 && (int) $releaseYear <= (int) now()->year)
                ? " ({$releaseYear} release)"
                : '';

            $storeNoteEn = '';
            $storeNoteBn = '';
            if ($hasStoreCheck) {
                if ($storeInStock) {
                    $sCount = (int) ($storeInventory['store_count'] ?? 1);
                    $sMin = (int) ($storeInventory['min_price'] ?? 0);
                    $sMax = (int) ($storeInventory['max_price'] ?? $sMin);
                    $sRangeEn = $sMin === $sMax ? ('৳' . number_format($sMin)) : ('৳' . number_format($sMin) . '–৳' . number_format($sMax));
                    $sRangeBn = $sMin === $sMax
                        ? ('৳' . $this->toBengaliDigits(number_format($sMin)))
                        : ('৳' . $this->toBengaliDigits(number_format($sMin)) . '–৳' . $this->toBengaliDigits(number_format($sMax)));
                    $storeNoteEn = "**{$deviceLabel}** {$storePartEn} is **currently in stock in Meramot's Spare Parts store** ({$sCount} listing(s) from **{$sRangeEn}** for the part alone). ";
                    $storeNoteBn = "**{$deviceLabel}**-এর {$storePartBn} বর্তমানে **Meramot Spare Parts স্টোরে স্টকে রয়েছে** ({$sCount}টি লিস্টিং, শুধু পার্টের দাম **{$sRangeBn}**)। ";
                } else {
                    $storeNoteEn = "**{$deviceLabel}**{$yearBadge} {$storePartEn} is **not currently in stock in Meramot's Spare Parts store**, so no direct checkout listing is shown right now. ";
                    $storeNoteBn = "**{$deviceLabel}**{$yearBadge}-এর {$storePartBn} বর্তমানে **Meramot Spare Parts স্টোরে স্টকে নেই**, তাই সরাসরি স্টোর লিস্টিং এখনো দেখাচ্ছে না। ";
                }
            }

            if ($tiers['component'] === 'display') {
                return $replyInBengali
                    ? "{$storeNoteBn}বাংলাদেশি বাজারে ওয়ার্কশপ পর্যায়ে **{$deviceLabel}**-এর **অরিজিনাল / সার্ভিস-প্যাক (OEM) ডিসপ্লে** পরিবর্তনে সাধারণত **{$tiers['oem_range_bn']}** এবং ভালো কমপ্যাটিবল/আফটারমার্কেট প্যানেলে **{$tiers['compat_range_bn']}** খরচ হয় (যন্ত্রাংশ ও ফিটিংসহ)। প্রয়োজনে রিপেয়ার রিকোয়েস্ট পোস্ট করে ওয়ার্কশপগুলোর সোর্সিং কোট নিতে পারেন।"
                    : "{$storeNoteEn}In Bangladesh, workshop **Original / Service-Pack OEM display** replacement for **{$deviceLabel}** typically runs **{$tiers['oem_range']}** and Grade-A compatible OLED around **{$tiers['compat_range']}** (including fitting labor). You can also post a Repair Request so verified workshops can quote sourced parts.";
            }

            if ($storeInStock) {
                $sRangeEn = ($storeInventory['min_price'] === $storeInventory['max_price'])
                    ? '৳' . number_format((int) $storeInventory['min_price'])
                    : ('৳' . number_format((int) $storeInventory['min_price']) . ' – ৳' . number_format((int) $storeInventory['max_price']));
                $sRangeBn = ($storeInventory['min_price'] === $storeInventory['max_price'])
                    ? '৳' . $this->toBengaliDigits(number_format((int) $storeInventory['min_price']))
                    : ('৳' . $this->toBengaliDigits(number_format((int) $storeInventory['min_price'])) . ' – ৳' . $this->toBengaliDigits(number_format((int) $storeInventory['max_price'])));
                return $replyInBengali
                    ? "{$storeNoteBn}ফিটিং সার্ভিস চার্জসহ **{$deviceLabel}**-এর {$storePartBn} প্রতিস্থাপনে মোট খরচ সাধারণত **{$sRangeBn}** (+ সাধারণ ফিটিং চার্জ)-এর মধ্যে থাকে। নিচে স্টোরের ম্যাচিং লিস্টিং ও সার্চ লিংক দেওয়া হয়েছে।"
                    : "{$storeNoteEn}Including typical workshop fitting labor, total replacement for **{$deviceLabel}** {$storePartEn} generally starts around **{$sRangeEn}** + fitting — you can view the matching listings or open the full Spare Parts search below.";
            }

            $costStr = !empty($costEstimate['matched_parts_count'])
                ? ($costEstimate['formatted'] ?? null)
                : null;
            if ($costStr) {
                return $replyInBengali
                    ? "{$storeNoteBn}স্থানীয় ওয়ার্কশপ পর্যায়ে **{$deviceLabel}**-এর **{$storePartBn}** পরিবর্তনের আনুমানিক বাজেট সাধারণত **{$costStr}** (অরিজিনাল ও কমপ্যাটিবল পার্টের মানভেদে কম-বেশি হতে পারে)।"
                    : "{$storeNoteEn}Depending on OEM vs. compatible part availability from local suppliers, **{$deviceLabel}** **{$storePartEn}** replacement typically runs around **{$costStr}** in Bangladesh.";
            }

            return $replyInBengali
                ? "{$storeNoteBn}বাংলাদেশি বাজারে **{$deviceLabel}**-এর **{$storePartBn}**-এর মূল্য অরিজিনাল (OEM) নাকি পুল্ড/কমপ্যাটিবল যন্ত্রাংশ সোর্স করা হচ্ছে তার ওপর নির্ভর করে। আপনি রিপেয়ার রিকোয়েস্ট পোস্ট করলে ভেরিফায়েড ওয়ার্কশপগুলো সোর্স করে সঠিক কোটেশন দিতে পারবে।"
                : "{$storeNoteEn}Bangladesh market pricing for **{$deviceLabel}** **{$storePartEn}** depends on whether an Original OEM module or tested pulled/compatible unit is sourced. Posting a Repair Request lets verified workshops quote current supplier pricing for your exact variant.";
        }

        // 4. Turnaround / Warranty / Data / General why-how questions
        if ($subQ['asks_time']) {
            return $replyInBengali
                ? "যন্ত্রাংশ ওয়ার্কশপের স্টকে থাকলে সাধারণ ডিসপ্লে বা ব্যাটারি পরিবর্তন **২ থেকে ৬ ঘণ্টার মধ্যেই** সম্পন্ন হয়; বিশেষ সার্ভিস-প্যাক পার্ট আলাদা আনতে হলে **১–২ দিন** সময় লাগতে পারে।"
                : "Most display or battery replacements take **2 to 6 hours** the same day when the part is in stock, or **1–2 days** if a specific OEM unit needs to be sourced.";
        }

        if ($subQ['asks_data']) {
            return $replyInBengali
                ? "ডিসপ্লে, ব্যাটারি বা চার্জিং পোর্ট পরিবর্তনে সাধারণত ফোনের ইন্টারনাল ডেটা মুছে যায় না — তবে সতর্কতার জন্য আগে গুরুত্বপূর্ণ ডেটা ব্যাকআপ রাখা এবং প্রয়োজনে মেইনটেন্যান্স মোড চালু করা নিরাপদ।"
                : "Display, battery, or charging-port replacements normally do not erase internal storage, though backing up key files or enabling Maintenance Mode beforehand is good practice.";
        }

        if ($subQ['asks_why'] || preg_match('/\b(green\s*line|pink\s*line|oled|flex)\b|(সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu', $lower) === 1) {
            return $replyInBengali
                ? "AMOLED ডিসপ্লেতে কোনো আঘাত ছাড়াই গ্রিন/পিংক লাইন মূলত **তাপমাত্রা বৃদ্ধি (যেমন সফটওয়্যার আপডেট বা ফাস্ট চার্জিংয়ের সময়)** এবং ডিসপ্লে ফ্লেক্স-বন্ডিংয়ের সূক্ষ্ম কন্ডাক্টর দুর্বল হয়ে যাওয়ার কারণে দেখা দেয়। এটি হার্ডওয়্যারজনিত ত্রুটি, তাই সফটওয়্যার রিসেটে ঠিক হয় না এবং সাধারণত লেজার ফ্লেক্স-বন্ডিং বা ডিসপ্লে পরিবর্তনের প্রয়োজন হয়।"
                : "Vertical green or pink lines on AMOLED screens without physical impact are usually caused by **heat stress** (often during OS updates or charging) fatiguing microscopic traces on the display flex-bonding ribbon. Because it is a physical hardware fault, a factory reset will not remove it — laser flex-bonding or a panel swap is required.";
        }

        return $replyInBengali
            ? "আপনার প্রশ্নের উত্তর স্পষ্ট করতে আরেকটু বিস্তারিত জানান — কোন নির্দিষ্ট মডেল, যন্ত্রাংশের দাম, নাকি প্রযুক্তিগত বিষয় সম্পর্কে জানতে চাচ্ছেন? আর কখনো কোনো ডিভাইসে সমস্যা হলে লক্ষণ লিখলে আমি ডায়াগনসিস ও ড্রাফট তৈরি করে দিতে পারব।"
            : "Could you share a bit more detail on what you'd like to know (specific model, part pricing, turnaround time, or compatibility)? Whenever you need a fault diagnosis or repair request draft, just describe the symptoms anytime.";
    }

    /**
     * Build a resilient, multi-turn conversational reply that answers every sub-question
     * and never repeats prior hardcoded blocks verbatim on follow-up turns.
     *
     * @param array<string, mixed> $identity
     * @param array<string, mixed> $gate
     * @param array<string, mixed>|null $costEstimate
     * @param array<string, mixed>|null $redditInsights
     * @param array<int, array<string, mixed>> $recommendedShops
     * @param array<string, mixed>|null $repairability
     * @param array<int, array<string, mixed>> $history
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
        bool $replyInBengali,
        string $latestUserMessage = '',
        array $history = [],
        bool $askedForDraft = false,
        bool $hasUserLocation = false
    ): string {
        $gateStatus = (string) ($gate['status'] ?? 'ready');
        $deviceType = (string) ($identity['device_type'] ?? 'device');
        $brand = (string) (($gate['brand'] ?? '') ?: ($identity['brand'] ?? ''));
        $modelName = (string) (($gate['model_name'] ?? '') ?: ($identity['model_name'] ?? ''));
        if ($modelName !== '' && $brand !== '' && str_starts_with(strtoupper($modelName), strtoupper($brand))) {
            $deviceLabel = $modelName;
        } else {
            $deviceLabel = trim($brand . ' ' . $modelName) ?: ($brand !== '' ? "{$brand} {$deviceType}" : $deviceType);
        }
        $costStr = $costEstimate['formatted'] ?? null;

        if ($gateStatus === 'ask_model') {
            $costLineEn = $costStr ? " Based on similar issues, typical workshop quotes range around **{$costStr}** pending exact model verification." : '';
            $costLineBn = $costStr ? " সাধারণত এই ধরনের সমস্যায় ওয়ার্কশপ খরচ প্রায় **{$costStr}**-এর মধ্যে হতে পারে (সঠিক মডেল অনুযায়ী চূড়ান্ত হবে)।" : '';

            return $replyInBengali
                ? "আপনার {$deviceLabel}-এর রিপেয়ার রিকোয়েস্ট ড্রাফট তৈরি করার আগে অনুগ্রহ করে **সঠিক মডেল নম্বরটি** (যেমন: GALAXY S23, ONEPLUS 8, IPHONE 13 বা THINKPAD T14) লিখুন — এতে সঠিক যন্ত্রাংশ ও আনুমানিক খরচ নির্ধারণ করা সহজ হবে।{$costLineBn}\n\nযদি আপনার সঠিক মডেল নম্বরটি জানা না থাকে, তাহলে নিচে **\"মডেল নম্বর জানি না\"** বলুন অথবা ডিভাইসের একটি পরিষ্কার ছবি আপলোড করুন।"
                : "Before I prepare and fill out your Repair Request draft for your {$deviceLabel}, could you share the **exact model number** (for example, GALAXY S23, ONEPLUS 8, IPHONE 13, or THINKPAD T14)? That helps match exact parts and pricing.{$costLineEn}\n\nIf you don't know the exact model number, just tell me **\"I don't know the model number\"** or attach a clear photo of the device.";
        }

        if ($gateStatus === 'ask_photo_for_model') {
            $costLineEn = $costStr ? " Preliminary repair estimate: **{$costStr}**." : '';
            $costLineBn = $costStr ? " প্রাথমিক আনুমানিক খরচ: **{$costStr}**।" : '';

            return $replyInBengali
                ? "কোনো সমস্যা নেই! সম্ভব হলে অনুগ্রহ করে আপনার ডিভাইসের পেছনের অংশ, সামনের স্ক্রিন বা নিচের স্টিকার/মডেল লেবেলের **১–২টি পরিষ্কার ছবি আপলোড করুন** যাতে আমি মডেলটি শনাক্ত করার চেষ্টা করতে পারি।{$costLineBn}\n\nআর ছবি তোলা সম্ভব না হলে আমাকে জানালে আমি নিকটবর্তী একটি **সিবলিং (সমতুল্য) মডেলের** সাথে ম্যাচ করে ড্রাফটে টেকনিশিয়ান পরিদর্শনের নোট যুক্ত করে দেব।"
                : "No problem at all — please **upload 1–2 clear photos** of the device (back panel, camera island, or bottom model sticker) so I can try to identify the exact model for your draft.{$costLineEn}\n\nIf you can't upload a photo right now, let me know and I'll match it with the closest **sibling device** and note that in-person technician inspection is needed.";
        }

        $tiers = $this->estimateComponentReplacementTiers(
            $deviceType,
            $brand,
            $modelName,
            (string) ($identity['specs'] ?? ''),
            $issueCategory,
            $conversationText . ' ' . $latestUserMessage
        );

        $latest = trim($latestUserMessage) !== '' ? trim($latestUserMessage) : $conversationText;
        $subQ = $this->detectUserSubQuestions($latest);
        $priorReplies = $this->extractPriorDiagnosticAssistantReplies($history);

        // If this is a follow-up question after diagnosis was already provided, answer directly without repeating Turn 1's 3-step template
        if (!empty($priorReplies) && !$askedForDraft && ($this->isPureFollowupQuestion($latest) || $subQ['has_any_question'])) {
            return $this->buildConversationalFollowupReply(
                $deviceLabel,
                (string) ($identity['specs'] ?? ''),
                $issueCategory,
                $tiers,
                $costEstimate,
                $recommendedShops,
                $subQ,
                $priorReplies,
                $replyInBengali,
                $hasUserLocation
            );
        }

        $knownSummary = (is_array($redditInsights) && !empty($redditInsights['summary']))
            ? str_ireplace('reddit', 'reported repair history', (string) $redditInsights['summary'])
            : '';

        if ($repairability !== null && ($repairability['status'] ?? '') === 'beyond_repair') {
            $note = (string) ($repairability['note'] ?? '');
            return $replyInBengali
                ? "১. **সম্ভাব্য সমস্যা:** বর্ণনা অনুযায়ী {$deviceLabel}-এ গুরুতর হার্ডওয়্যার/বোর্ড বা গঠনগত ক্ষতি হয়েছে। {$note}\n২. **এখন করণীয়:**\n- ব্যাটারি বা শর্ট-সার্কিটের ঝুঁকি এড়াতে চার্জ দেবেন না বা চালু করার চেষ্টা করবেন না।\n- সম্পূর্ণ মেরামতের আগে বেঞ্চ পরীক্ষায় ডেটা রিকভারি সম্ভব কি না যাচাই করুন।\n৩. **পরবর্তী ধাপ:** নিচের ড্রাফটটি যাচাই করে বেঞ্চ পরিদর্শনের জন্য রিপেয়ার রিকোয়েস্ট পোস্ট করুন এবং নিকটবর্তী ওয়ার্কশপ দেখতে চাইলে লোকেশন অনুমতি দিন।"
                : "1. **Likely issue:** Severe structural or board-level damage on your {$deviceLabel}. {$note}\n2. **What you can try now:**\n- Do not power on or plug into a charger due to short-circuit or lithium battery risk.\n- Request a bench inspection first to confirm repair feasibility or storage/data recovery.\n3. **Recommended next step:** Use the pre-filled Repair Request draft below to request quotes from verified workshops.";
        }

        $issueCategoryBn = $this->bengaliIssueCategoryLabel($issueCategory);
        $isSpeculative = app(\App\Services\GeminiHydrogenService::class)->hasSpeculativeHedging($latest);
        if ($isSpeculative && $knownSummary === '') {
            $likelyIssueEn = "No need to panic yet — since you aren't completely sure, this could turn out to be something minor (such as a screen protector scratch/crack, loose accessory, dust in the port, or a temporary glitch) rather than a confirmed **{$issueCategory}** hardware failure on your **{$deviceLabel}**.";
            $likelyIssueBn = "আগেই দুশ্চিন্তার কিছু নেই — আপনি যেহেতু নিশ্চিত নন, এটি আপনার **{$deviceLabel}**-এর বড় কোনো **{$issueCategoryBn}** সমস্যা না হয়ে সাধারণ কোনো কারণও (যেমন স্ক্রিন প্রটেক্টরের দাগ/ফাটল, আলগা কেবল, পোর্টে ধুলো বা সাময়িক সফটওয়্যার সমস্যা) হতে পারে।";
        } else {
            $likelyIssueEn = $knownSummary !== ''
                ? $knownSummary
                : "Symptoms on your **{$deviceLabel}** point toward a **{$issueCategory}** hardware fault" . ($hasImages ? ' based on your description and attached photo(s).' : '.');
            $likelyIssueBn = $knownSummary !== ''
                ? $knownSummary
                : "আপনার **{$deviceLabel}**-এর লক্ষণ অনুযায়ী এটি **{$issueCategoryBn}** সংক্রান্ত হার্ডওয়্যার সমস্যা হতে পারে" . ($hasImages ? ' (আপনার বিবরণ ও ছবি অনুযায়ী)।' : '।');
        }

        $costLineEn = $costStr
            ? "\n- **Estimated workshop quote:** **{$costStr}** — " . (string) ($costEstimate['breakdown_note'] ?? 'Includes parts + standard bench labor.')
            : '';
        $costLineBn = $costStr
            ? "\n- **আনুমানিক ওয়ার্কশপ খরচ:** **{$costStr}** — " . (string) ($costEstimate['breakdown_note'] ?? 'যন্ত্রাংশ ও সাধারণ সার্ভিস চার্জসহ।')
            : '';

        // Answer explicit Turn 1 replacement-cost / extra sub-questions directly inside the reply
        $extraLinesEn = [];
        $extraLinesBn = [];

        if ($subQ['asks_full_or_original_cost'] || $subQ['asks_cheaper_or_grade_diff']) {
            if ($tiers['component'] === 'display') {
                $specTag = !empty($tiers['panel_label']) ? " ({$tiers['panel_label']})" : '';
                $extraLinesEn[] = "**Full Display Replacement Cost ({$deviceLabel}{$specTag}):** Original / Service-Pack OEM display typically costs **{$tiers['oem_range']}**, compatible/aftermarket OLED/panel sits around **{$tiers['compat_range']}**"
                    . (!empty($tiers['micro_range']) ? ", whereas laser flex-bonding repair (if glass isn't cracked) runs **{$tiers['micro_range']}**." : '.');
                $extraLinesBn[] = "**ফুল ডিসপ্লে রিপ্লেসমেন্ট খরচ ({$deviceLabel}{$specTag}):** সম্পূর্ণ **অরিজিনাল / সার্ভিস-প্যাক (OEM) ডিসপ্লে** পাল্টাতে সাধারণত **{$tiers['oem_range_bn']}** লাগে, কমপ্যাটিবল/মার্কেট ডিসপ্লে **{$tiers['compat_range_bn']}**"
                    . (!empty($tiers['micro_range_bn']) ? ", আর স্ক্রিন না ভাঙলে লেজার ফ্লেক্স-বন্ডিংয়ে **{$tiers['micro_range_bn']}**-এর মধ্যে সমাধান হতে পারে।" : '।');
            } else {
                $partTitleEn = $tiers['part_title_en'];
                $partTitleBn = $tiers['part_title_bn'];
                $extraLinesEn[] = "**Full {$partTitleEn} Replacement ({$deviceLabel}):** Original/OEM **{$tiers['oem_range']}**; compatible grade **{$tiers['compat_range']}** (parts + fitting).";
                $extraLinesBn[] = "**{$partTitleBn} রিপ্লেসমেন্ট খরচ ({$deviceLabel}):** অরিজিনাল/OEM মানের জন্য আনুমানিক **{$tiers['oem_range_bn']}** এবং ভালো কমপ্যাটিবল যন্ত্রাংশে **{$tiers['compat_range_bn']}** লাগতে পারে।";
            }
        }
        if ($subQ['asks_time']) {
            $extraLinesEn[] = "**Turnaround time:** Typically 2–6 hours same-day if the part is in stock, or 1–2 days for Service-Pack procurement.";
            $extraLinesBn[] = "**সম্ভাব্য সময়:** যন্ত্রাংশ স্টকে থাকলে সাধারণত একই দিনে ২–৬ ঘণ্টার মধ্যে (আর অর্ডার করলে ১–২ দিন) সময় লাগে।";
        }
        if ($subQ['asks_data']) {
            $extraLinesEn[] = "**Data safety:** Display/battery swaps normally preserve your internal storage, though backing up sensitive files first is recommended.";
            $extraLinesBn[] = "**ডেটা নিরাপত্তা:** ডিসপ্লে বা ব্যাটারি পরিবর্তনে সাধারণত ফোনের ডেটা মুছে যায় না, তবে সতর্কতার জন্য ব্যাকআপ রাখা ভালো।";
        }

        $extraEnBlock = !empty($extraLinesEn) ? ("\n- " . implode("\n- ", $extraLinesEn)) : '';
        $extraBnBlock = !empty($extraLinesBn) ? ("\n- " . implode("\n- ", $extraLinesBn)) : '';

        $siblingNoteEn = ($gateStatus === 'sibling_fallback')
            ? "\n- Since the exact model number could not be confirmed" . ($hasImages ? ' from the photo' : '') . ", the draft uses closest sibling **{$deviceLabel}** and flags that **physical technician inspection is required for exact compatibility**."
            : '';
        $siblingNoteBn = ($gateStatus === 'sibling_fallback')
            ? "\n- সঠিক মডেল নম্বর নিশ্চিত করা না যাওয়ায় ড্রাফটে নিকটবর্তী **{$deviceLabel}** নির্বাচন করা হয়েছে এবং টেকনিশিয়ানের সরাসরি পরিদর্শনের নোট যোগ করা হয়েছে।"
            : '';

        if ($askedForDraft) {
            if ($hasUserLocation && !empty($recommendedShops)) {
                $shopAdviceEn = "Your pre-filled Repair Request draft for **{$deviceLabel}** is ready below. Top nearby match: **{$recommendedShops[0]['name']}**" . (!empty($recommendedShops[0]['area']) ? " ({$recommendedShops[0]['area']})" : '') . " — click **Open Pre-Filled Request Form** to post or compare quotes.";
                $shopAdviceBn = "আপনার **{$deviceLabel}**-এর জন্য প্রি-ফিল্ড রিপেয়ার রিকোয়েস্ট ড্রাফট নিচে তৈরি করে দেওয়া হয়েছে। নিকটবর্তী সেরা ওয়ার্কশপ: **{$recommendedShops[0]['name']}**" . (!empty($recommendedShops[0]['area']) ? " ({$recommendedShops[0]['area']})" : '') . " — **Open Pre-Filled Request Form**-এ ক্লিক করে সরাসরি পোস্ট করতে পারেন।";
            } elseif (!$hasUserLocation) {
                $shopAdviceEn = "Your pre-filled Repair Request draft for **{$deviceLabel}** is ready below. To see verified workshops ranked accurately near you, click **Allow Location** below or share your area name.";
                $shopAdviceBn = "আপনার **{$deviceLabel}**-এর জন্য প্রি-ফিল্ড রিপেয়ার রিকোয়েস্ট ড্রাফট নিচে তৈরি করে দেওয়া হয়েছে। আপনার এলাকার কাছাকাছি সঠিক ওয়ার্কশপ দেখতে নিচে **লোকেশন অনুমতি দিন (Allow Location)** অথবা এলাকার নাম জানান।";
            } else {
                $shopAdviceEn = "Your pre-filled Repair Request draft for **{$deviceLabel}** is prepared right below — review and click **Open Pre-Filled Request Form** to submit.";
                $shopAdviceBn = "আপনার **{$deviceLabel}**-এর জন্য প্রি-ফিল্ড রিপেয়ার রিকোয়েস্ট ড্রাফট নিচে তৈরি করা হয়েছে — যাচাই করে **Open Pre-Filled Request Form**-এ ক্লিক করে পোস্ট করুন।";
            }
        } else {
            if ($hasUserLocation && !empty($recommendedShops)) {
                $shopAdviceEn = "Top match nearby: **{$recommendedShops[0]['name']}**" . (!empty($recommendedShops[0]['area']) ? " ({$recommendedShops[0]['area']})" : '') . '. Review the prepared Repair Request draft below or post to Open Market Bid to compare quotes.';
                $shopAdviceBn = "নিকটবর্তী সেরা ওয়ার্কশপ: **{$recommendedShops[0]['name']}**" . (!empty($recommendedShops[0]['area']) ? " ({$recommendedShops[0]['area']})" : '') . '। নিচের তৈরি করা রিপেয়ার রিকোয়েস্ট ড্রাফটটি দেখে সাবমিট করুন।';
            } elseif (!$hasUserLocation) {
                $shopAdviceEn = 'Review the prepared Repair Request draft below, or click **Allow Location** (or share your neighborhood) so I can rank nearby verified workshops accurately.';
                $shopAdviceBn = 'নিচের তৈরি করা রিপেয়ার রিকোয়েস্ট ড্রাফটটি যাচাই করুন, অথবা কাছাকাছি ওয়ার্কশপ দেখতে **লোকেশন অনুমতি দিন (Allow Location)** / আপনার এলাকার নাম জানান।';
            } else {
                $shopAdviceEn = 'Review the pre-filled Repair Request draft below and post it to compare verified workshop quotes.';
                $shopAdviceBn = 'নিচের প্রি-ফিল্ড রিপেয়ার রিকোয়েস্ট ড্রাফটটি যাচাই করে Meramot-এ পোস্ট করুন এবং ওয়ার্কশপগুলোর কোটেশন তুলনা করুন।';
            }
        }

        return $replyInBengali
            ? "১. **সম্ভাব্য সমস্যা:** {$likelyIssueBn}\n২. **এখন করণীয় ও খরচ:**\n- ক্ষতিগ্রস্ত অংশে অতিরিক্ত চাপ দেবেন না এবং ডিভাইস চালু থাকলে জরুরি ডেটা ব্যাকআপ রাখুন।{$costLineBn}{$extraBnBlock}{$siblingNoteBn}\n৩. **পরবর্তী ধাপ:** {$shopAdviceBn}"
            : "1. **Likely issue:** {$likelyIssueEn}\n2. **What to expect & repair estimate:**\n- Avoid forcing damaged components and back up important data while the unit still powers on.{$costLineEn}{$extraEnBlock}{$siblingNoteEn}\n3. **Recommended next step:** {$shopAdviceEn}";
    }

    public function isPureFollowupQuestion(string $message): bool
    {
        $clean = trim($message);
        if ($clean === '') {
            return false;
        }
        $lower = mb_strtolower($clean);

        // If the message describes a fresh acute damage event rather than asking a follow-up question, keep full diagnosis flow
        $hasNewDamageStory = preg_match(
            '/\b(broken|crack(?:ed)?|shatter(?:ed)?|split\s*(?:in|into)\s*half|water\s*spill|spilled|dropped|won\'t\s*turn\s*on|not\s*turning\s*on|overheating|shutting\s*down|swollen\s*battery|bulging|venge|bhenge|bhanga|fete|pani\s*porse|chalu\s*hocche\s*na|dui\s*vag|green\s*line\s*(?:ashche|hoise|pore))\b|(ভেঙে|ফাটা|পানি\s*পড়|চালু\s*হচ্ছে\s*না|সবুজ\s*দাগ\s*(?:পড়েছে|হয়েছে))/iu',
            $clean
        ) === 1;
        if ($hasNewDamageStory) {
            return false;
        }

        $subQ = $this->detectUserSubQuestions($lower);

        return $subQ['has_any_question'] || str_ends_with($clean, '?');
    }

    /**
     * Clean chatbot directives and cost/follow-up questions from user text so drafts contain pure hardware symptoms.
     */
    public function cleanSymptomTextForDraft(string $text): string
    {
        $lines = preg_split('/\r?\n/', trim($text)) ?: [];
        $keptLines = [];

        foreach ($lines as $rawLine) {
            $line = trim($rawLine);
            if ($line === '' || $this->isMetaControlMessage($line) || $this->isPureFollowupQuestion($line)) {
                continue;
            }

            // Remove inline chatbot draft/request commands ("ekta repair request banay deo taratari", "make a draft")
            $line = (string) preg_replace(
                '/(?:,|\b)\s*(?:ekta\s+|akti\s+|please\s+|plz\s+)?(?:repair\s*request|request|draft|form)\s*(?:banay|baniye|bani|banao|toiri|create|make|prepare|fill|puron)\s*(?:deo|dao|den|koro|kore\s*dao|kore\s*deo|now|quickly|taratari|fast)?(?:\s+(?:taratari|quickly|fast|please))?[^,.।\n]*/iu',
                '',
                $line
            );
            $line = (string) preg_replace(
                '/(?:,|\b)\s*(?:রিপেয়ার\s*রিকোয়েস্ট|ড্রাফট|ফর্ম)\s*(?:বানিয়ে|বানাও|তৈরি|করে)\s*(?:দিন|দাও|দেও)?[^,.।\n]*/iu',
                '',
                $line
            );

            // Remove trailing price/cost inquiry clauses
            $line = (string) preg_replace(
                '/(?:,|\b)\s*(?:ar\s+|ebong\s+|and\s+|also\s+)?(?:jodi\s+|if\s+)?[^,.\n]*?(?:full\s*(?:display\s*)?replace|replace\s*kora|palta(?:te|le)|notun\s*lagale|original\s*display)[^.\n]*?(?:koto\s*(?:taka\s*)?(?:lagte+|lagbe|porbe|khoroch|dam)|dam\s*kemon|how\s*much|cost)[^.\n]*/iu',
                '',
                $line
            );
            $line = (string) preg_replace(
                '/(?:,|\b)\s*(?:ar\s+|ebong\s+|and\s+|also\s+)?(?:koto\s*(?:taka\s*)?(?:lagte+|lagbe|porbe|khoroch)|dam\s*kemon\s*(?:hote+\s*pare)?|how\s*much\s*(?:will|might|does)\s*it\s*cost|what\s*(?:is|will\s*be)\s*the\s*cost)[^.\n]*/iu',
                '',
                $line
            );

            // Clean doubled commas and trailing connectors
            $line = (string) preg_replace('/[,;]{2,}/', ',', $line);
            $line = (string) preg_replace('/\s+/', ' ', $line);
            $line = trim($line, " \t\n\r\0\x0B,;:-");
            $line = (string) preg_replace('/\s+(?:ar|ebong|and|also|jodi|tahole)$/iu', '', $line);
            $line = trim($line, " \t\n\r\0\x0B,;:-");

            if ($line !== '') {
                $keptLines[] = $line;
            }
        }

        $result = trim(implode("\n", $keptLines));
        if ($result !== '') {
            return $result;
        }

        $fallbackFirst = trim(explode(',', trim($text))[0] ?? trim($text));
        return $fallbackFirst !== '' ? $fallbackFirst : trim($text);
    }

    /**
     * @return array<string, bool>
     */
    private function detectUserSubQuestions(string $text): array
    {
        $lower = mb_strtolower($text);

        $asksFullOrOriginal = preg_match(
            '/\b(full\s*(?:display|screen|lcd|oled|panel)?\s*(?:replace|replacement|change|palta|lagale|lagan)|original|orginal|origanal|oem|genuine|service\s*pack|ashol|asol)\b.*\b(dam|koto|taka|lagte+|lagbe|porbe|khoroch|cost|price|estimate|rate|kemon)\b|\b(dam|koto|taka|lagte+|lagbe|porbe|khoroch|cost|price|estimate|rate|kemon)\b.*\b(full|display|screen|original|orginal|oem|replace|replacement|palta)\b/iu',
            $lower
        ) === 1;

        $asksAnyPrice = $asksFullOrOriginal || preg_match(
            '/\b(dam|daam|khoroch|price|cost|quote|budget|how\s*much|rate|koto\s*(?:taka|porbe)|koto\s+(?!somoy|shomoy|din|khon|ghonta|time)(?:lagte+|lagbe)|kemon\s*hote\s*pare)\b|(কত\s*টাকা|দাম\s*কেমন|খরচ\s*কত)/iu',
            $lower
        ) === 1;

        $asksGradeDiff = preg_match(
            '/\b(kom\s*(?:e|dam)|sosta|cheaper|copy|duplicate|aftermarket|compatible|market\s*(?:display|part)|difference|parthokko|original\s*vs|grade)\b|(কম\s*দামে|কপি|পার্থক্য)/iu',
            $lower
        ) === 1;

        $asksDurabilityOrLaser = preg_match(
            '/\b(laser|flex\s*bond|tikbe|tickbe|stable|permanent|sthayi|abar\s*(?:ashbe|hoy|hobe)|last\s*long|worth\s*it|kon\s*ta\s*(?:valo|bhalo|better))\b|(টিকবে|আবার\s*আসবে|কোনটা\s*ভালো)/iu',
            $lower
        ) === 1;

        $asksTime = preg_match(
            '/\b(somoy|shomoy|koto\s*(?:din|khon|ghonta|time)|how\s*long|turnaround|same\s*day|wait\s*time)\b|(কত\s*সময়|কতদিন|কতক্ষণ)/iu',
            $lower
        ) === 1;

        $asksData = preg_match(
            '/\b(data|files?|erase|format|reset|muche|harabe|backup|storage|wipe|lose\s*(?:my\s*)?(?:data|files|photos))\b|(ডেটা|ডাটা|মুছে)/iu',
            $lower
        ) === 1;

        $asksWarranty = preg_match(
            '/\b(warranty|warenty|guarantee|coverage|claim)\b|(ওয়ারেন্টি|গ্যারান্টি)/iu',
            $lower
        ) === 1;

        $asksOfficial = preg_match(
            '/\b(official|customer\s*care|service\s*center|authorized|free\s*(?:replace|screen)|voucher)\b|(অফিসিয়াল|সার্ভিস\s*সেন্টার)/iu',
            $lower
        ) === 1;

        $asksShop = preg_match(
            '/\b(kon\s*dokan|which\s*shop|best\s*workshop|kothay\s*(?:jabo|korabo|thik)|near|location|recommend\s*(?:shop|workshop))\b|(কোথায়|কোন\s*দোকান|ওয়ার্কশপ)/iu',
            $lower
        ) === 1;

        $asksWhy = preg_match(
            '/\b(keno\s*(?:holo|hoise|hoye)|why\s*(?:did|does)|ki\s*karone|cause|reason)\b|(কেন\s*হলো|কারণ)/iu',
            $lower
        ) === 1;

        $hasAny = $asksAnyPrice || $asksGradeDiff || $asksDurabilityOrLaser || $asksTime || $asksData || $asksWarranty || $asksOfficial || $asksShop || $asksWhy;

        return [
            'asks_full_or_original_cost' => $asksFullOrOriginal,
            'asks_any_price' => $asksAnyPrice,
            'asks_cheaper_or_grade_diff' => $asksGradeDiff,
            'asks_durability_or_laser_vs_replace' => $asksDurabilityOrLaser,
            'asks_time' => $asksTime,
            'asks_data' => $asksData,
            'asks_warranty' => $asksWarranty,
            'asks_official' => $asksOfficial,
            'asks_shop' => $asksShop,
            'asks_why' => $asksWhy,
            'has_any_question' => $hasAny,
        ];
    }

    /**
     * @param array<int, array<string, mixed>> $history
     * @return string[]
     */
    private function extractPriorDiagnosticAssistantReplies(array $history): array
    {
        $replies = [];
        foreach ($history as $turn) {
            if (!is_array($turn) || strtolower((string) ($turn['role'] ?? '')) !== 'assistant') {
                continue;
            }
            $txt = trim((string) ($turn['text'] ?? ''));
            if ($txt === '') {
                continue;
            }
            $lower = mb_strtolower($txt);
            if (
                str_contains($lower, 'describe your device and issue')
                || str_contains($lower, 'could you share the **exact model number**')
                || str_contains($lower, 'সঠিক মডেল নম্বরটি')
                || str_contains($lower, 'upload 1–2 clear photos')
                || str_contains($lower, 'পরিষ্কার ছবি আপলোড করুন')
            ) {
                continue;
            }
            $replies[] = $txt;
        }

        return $replies;
    }

    /**
     * Build realistic model-specific OEM vs compatible vs micro-repair tiers for display/battery/port,
     * with dynamic topic fallback for all other components (no manual per-part BDT tables).
     *
     * @return array<string, string>
     */
    private function estimateComponentReplacementTiers(
        string $deviceType,
        string $brand,
        string $modelName,
        string $specs,
        string $issueCategory,
        string $symptomsText
    ): array {
        $blob = strtoupper(trim($brand . ' ' . $modelName . ' ' . $specs));
        $lowerSym = mb_strtolower($symptomsText);
        $topic = $this->extractQueryTopicInfo($symptomsText, $brand, $modelName);
        $isExplicitNonDisplayPart = !empty($topic['tokens'])
            && empty(array_intersect($topic['tokens'], ['display', 'screen', 'oled', 'amoled', 'lcd', 'touch', 'panel', 'battery', 'cell']));

        $isDisplay = !$isExplicitNonDisplayPart && (
            str_contains(strtolower($issueCategory), 'screen')
            || preg_match('/\b(display|screen|oled|amoled|lcd|touch|digitizer|green\s*line|pink\s*line|flicker|panel)\b|(ডিসপ্লে|স্ক্রিন|সবুজ\s*দাগ|গ্রিন\s*লাইন)/iu', $lowerSym) === 1
        );
        $isBattery = !$isExplicitNonDisplayPart && !$isDisplay && (str_contains(strtolower($issueCategory), 'battery') || preg_match('/\b(battery|drain|swollen|bulging)\b|(ব্যাটারি)/iu', $lowerSym) === 1);
        $isCharging = !$isDisplay && !$isBattery && preg_match('/\b(charg(?:ing)?\s*port|type-c\s*port|dc\s*jack|charging\s*ic)\b|(চার্জিং\s*পোর্ট)/iu', $lowerSym) === 1;
        $isLaptop = in_array($deviceType, ['Laptop', 'Desktop'], true);

        if ($isDisplay) {
            $panelLabel = $specs !== '' ? trim(explode(',', $specs)[0]) : '';
            if ($isLaptop) {
                if (str_contains($blob, 'MACBOOK')) {
                    return [
                        'component' => 'display',
                        'panel_label' => $panelLabel ?: 'Retina / Liquid Retina XDR',
                        'part_title_en' => 'Full Retina Display Assembly',
                        'part_title_bn' => 'সম্পূর্ণ Retina ডিসপ্লে অ্যাসেম্বলি',
                        'oem_range' => '৳24,000 – ৳52,000',
                        'oem_range_bn' => '৳২৪,০০০ – ৳৫২,০০০',
                        'compat_range' => '৳16,500 – ৳26,000',
                        'compat_range_bn' => '৳১৬,৫০০ – ৳২৬,০০০',
                        'micro_range' => '৳4,500 – ৳9,500',
                        'micro_range_bn' => '৳৪,৫০০ – ৳৯,৫০০',
                        'prompt_line' => "Display replacement tiers for {$brand} {$modelName}: Original OEM lid assembly ৳24,000–৳52,000, compatible LCD assembly ৳16,500–৳26,000, flex micro-soldering ৳4,500–৳9,500.",
                    ];
                }
                $isOledLaptop = str_contains($blob, 'OLED');
                $oemMin = $isOledLaptop ? 14000 : 7500;
                $oemMax = $isOledLaptop ? 24000 : 12500;
                $cmpMin = $isOledLaptop ? 9000 : 5200;
                $cmpMax = $isOledLaptop ? 14500 : 8200;

                return [
                    'component' => 'display',
                    'panel_label' => $panelLabel ?: ($isOledLaptop ? 'OLED Panel' : 'FHD/WUXGA IPS'),
                    'part_title_en' => 'Laptop Display Panel',
                    'part_title_bn' => 'ল্যাপটপ ডিসপ্লে প্যানেল',
                    'oem_range' => '৳' . number_format($oemMin) . ' – ৳' . number_format($oemMax),
                    'oem_range_bn' => '৳' . $this->toBengaliDigits(number_format($oemMin)) . ' – ৳' . $this->toBengaliDigits(number_format($oemMax)),
                    'compat_range' => '৳' . number_format($cmpMin) . ' – ৳' . number_format($cmpMax),
                    'compat_range_bn' => '৳' . $this->toBengaliDigits(number_format($cmpMin)) . ' – ৳' . $this->toBengaliDigits(number_format($cmpMax)),
                    'micro_range' => '',
                    'micro_range_bn' => '',
                    'prompt_line' => "Laptop panel tiers for {$brand} {$modelName}: OEM panel ৳{$oemMin}–৳{$oemMax}, compatible IPS/OLED ৳{$cmpMin}–৳{$cmpMax}.",
                ];
            }

            $isLatestTopFlagship = preg_match('/\b(IPHONE\s*1[78]\s*PRO\s*MAX|GALAXY\s*S2[56]\s*ULTRA|GALAXY\s*Z\s*FOLD\s*[78])\b/', $blob) === 1;
            $isUltraOrFold = preg_match('/\b(ULTRA|FOLD|FLIP|PRO\s*MAX|1[4-9]\s*PRO|2\d\s*PRO|ONEPLUS\s*(?:1[1-9])\b|XIAOMI\s*(?:1[3-9])\s*(?:PRO|ULTRA))\b/', $blob) === 1;
            $isFlagshipOled = preg_match('/\b(GALAXY\s*S\d|S2\d\s*FE|GALAXY\s*NOTE|IPHONE\s*(?:X|1[1-9]|2\d)|ONEPLUS\s*(?:[7-9]|1\d)|PIXEL\s*(?:[6-9]|1\d)|DYNAMIC\s*AMOLED|LTPO|SUPER\s*RETINA|FLUID\s*AMOLED)\b/', $blob) === 1;
            $isLcd = preg_match('/\b(IPS\s*LCD|PLS\s*LCD|RETINA\s*IPS|GALAXY\s*A14|NORD\s*CE\s*3\s*LITE|NOKIA\s*G42|INFINIX\s*NOTE\s*30)\b/', $blob) === 1;

            if ($isLatestTopFlagship) {
                $oem = [28000, 46000];
                $cmp = [12500, 19500];
                $micro = [4500, 7500];
            } elseif ($isUltraOrFold) {
                $oem = [22000, 36000];
                $cmp = [10500, 16500];
                $micro = [3500, 5800];
            } elseif ($isFlagshipOled) {
                $oem = [14500, 26000];
                $cmp = [7500, 12500];
                $micro = [2800, 4800];
            } elseif ($isLcd) {
                $oem = [2800, 5200];
                $cmp = [1800, 3200];
                $micro = [];
            } else {
                $oem = [7500, 12500];
                $cmp = [3800, 6200];
                $micro = [2500, 4000];
            }

            $oemStrEn = '৳' . number_format($oem[0]) . ' – ৳' . number_format($oem[1]);
            $oemStrBn = '৳' . $this->toBengaliDigits(number_format($oem[0])) . ' – ৳' . $this->toBengaliDigits(number_format($oem[1]));
            $cmpStrEn = '৳' . number_format($cmp[0]) . ' – ৳' . number_format($cmp[1]);
            $cmpStrBn = '৳' . $this->toBengaliDigits(number_format($cmp[0])) . ' – ৳' . $this->toBengaliDigits(number_format($cmp[1]));
            $microStrEn = !empty($micro) ? ('৳' . number_format($micro[0]) . ' – ৳' . number_format($micro[1])) : '';
            $microStrBn = !empty($micro) ? ('৳' . $this->toBengaliDigits(number_format($micro[0])) . ' – ৳' . $this->toBengaliDigits(number_format($micro[1]))) : '';

            return [
                'component' => 'display',
                'panel_label' => $panelLabel,
                'part_title_en' => 'Full Display Assembly',
                'part_title_bn' => 'সম্পূর্ণ ডিসপ্লে অ্যাসেম্বলি',
                'oem_range' => $oemStrEn,
                'oem_range_bn' => $oemStrBn,
                'compat_range' => $cmpStrEn,
                'compat_range_bn' => $cmpStrBn,
                'micro_range' => $microStrEn,
                'micro_range_bn' => $microStrBn,
                'prompt_line' => "Component replacement tiers for {$brand} {$modelName}: Original Service-Pack/OEM display {$oemStrEn}, compatible OLED/panel {$cmpStrEn}"
                    . ($microStrEn !== '' ? ", laser flex-bonding micro-repair {$microStrEn}" : '') . '.',
            ];
        }

        if ($isBattery) {
            $oem = $isLaptop ? [4800, 9500] : [2200, 4200];
            $cmp = $isLaptop ? [3200, 5500] : [1200, 2200];
            return [
                'component' => 'battery',
                'panel_label' => '',
                'part_title_en' => 'Original Battery Pack',
                'part_title_bn' => 'অরিজিনাল ব্যাটারি',
                'oem_range' => '৳' . number_format($oem[0]) . ' – ৳' . number_format($oem[1]),
                'oem_range_bn' => '৳' . $this->toBengaliDigits(number_format($oem[0])) . ' – ৳' . $this->toBengaliDigits(number_format($oem[1])),
                'compat_range' => '৳' . number_format($cmp[0]) . ' – ৳' . number_format($cmp[1]),
                'compat_range_bn' => '৳' . $this->toBengaliDigits(number_format($cmp[0])) . ' – ৳' . $this->toBengaliDigits(number_format($cmp[1])),
                'micro_range' => '',
                'micro_range_bn' => '',
                'prompt_line' => "Battery replacement tiers: Original OEM ৳{$oem[0]}–৳{$oem[1]}, Grade-A compatible cell ৳{$cmp[0]}–৳{$cmp[1]}.",
            ];
        }

        if ($isCharging) {
            $oem = $isLaptop ? [2800, 5500] : [1500, 3200];
            $cmp = $isLaptop ? [1500, 3000] : [900, 1800];
            return [
                'component' => 'charging_port',
                'panel_label' => '',
                'part_title_en' => 'Charging Port / Sub-Board',
                'part_title_bn' => 'চার্জিং পোর্ট / সাব-বোর্ড',
                'oem_range' => '৳' . number_format($oem[0]) . ' – ৳' . number_format($oem[1]),
                'oem_range_bn' => '৳' . $this->toBengaliDigits(number_format($oem[0])) . ' – ৳' . $this->toBengaliDigits(number_format($oem[1])),
                'compat_range' => '৳' . number_format($cmp[0]) . ' – ৳' . number_format($cmp[1]),
                'compat_range_bn' => '৳' . $this->toBengaliDigits(number_format($cmp[0])) . ' – ৳' . $this->toBengaliDigits(number_format($cmp[1])),
                'micro_range' => '',
                'micro_range_bn' => '',
                'prompt_line' => '',
            ];
        }

        return [
            'component' => 'general',
            'panel_label' => '',
            'part_title_en' => ucwords($topic['topic_label_en']),
            'part_title_bn' => $topic['topic_label_bn'],
            'oem_range' => $isLaptop ? '৳4,500 – ৳14,000' : '৳2,500 – ৳8,500',
            'oem_range_bn' => $isLaptop ? '৳৪,৫০০ – ৳১৪,০০০' : '৳২,৫০০ – ৳৮,৫০০',
            'compat_range' => $isLaptop ? '৳2,500 – ৳7,500' : '৳1,400 – ৳4,500',
            'compat_range_bn' => $isLaptop ? '৳২,৫০০ – ৳৭,৫০০' : '৳১,৪০০ – ৳৪,৫০০',
            'micro_range' => '',
            'micro_range_bn' => '',
            'prompt_line' => '',
        ];
    }

    /**
     * Build a specific, natural follow-up reply addressing the user's new question without repeating prior text.
     *
     * @param array<string, string> $tiers
     * @param array<string, mixed>|null $costEstimate
     * @param array<int, array<string, mixed>> $recommendedShops
     * @param array<string, bool> $subQ
     * @param string[] $priorReplies
     */
    private function buildConversationalFollowupReply(
        string $deviceLabel,
        string $specs,
        string $issueCategory,
        array $tiers,
        ?array $costEstimate,
        array $recommendedShops,
        array $subQ,
        array $priorReplies,
        bool $replyInBengali,
        bool $hasUserLocation = false
    ): string {
        $paragraphs = [];
        $specDetail = $specs !== '' ? " ({$specs})" : '';

        if ($subQ['asks_full_or_original_cost'] || ($subQ['asks_any_price'] && !$subQ['asks_time'] && !$subQ['asks_data'] && !$subQ['asks_warranty'] && !$subQ['asks_shop'])) {
            if ($tiers['component'] === 'display') {
                $microBitEn = !empty($tiers['micro_range'])
                    ? "- **Laser Flex-Bonding (only if glass & touch are intact):** **{$tiers['micro_range']}** — keeps your original factory display without a full swap."
                    : '';
                $microBitBn = !empty($tiers['micro_range_bn'])
                    ? "- **লেজার ফ্লেক্স-বন্ডিং (যদি কাঁচ না ভেঙে থাকে):** **{$tiers['micro_range_bn']}** — এতে আসল প্যানেল ঠিক রেখেই দাগ দূর করা যায়।"
                    : '';

                $paragraphs[] = $replyInBengali
                    ? "**{$deviceLabel}**{$specDetail}-এর সম্পূর্ণ **অরিজিনাল (Service Pack / OEM) ডিসপ্লে** পরিবর্তনের খরচ বাংলাদেশি বাজারে সাধারণত **{$tiers['oem_range_bn']}**-এর মধ্যে হয় (যন্ত্রাংশ ও ফিটিং চার্জসহ)।"
                    : "For **{$deviceLabel}**{$specDetail}, a complete **Original / Service-Pack OEM display** replacement typically costs **{$tiers['oem_range']}** including parts and workshop fitting.";

                $tierListBn = implode("\n", array_filter([
                    "- **অরিজিনাল / সার্ভিস-প্যাক OEM (ফ্রেমসহ হলে সবচেয়ে টেকসই):** **{$tiers['oem_range_bn']}** — আসল কালার, ব্রাইটনেস, ১২০Hz রিফ্রেশ রেট ও ইন-ডিসপ্লে ফিঙ্গারপ্রিন্ট সম্পূর্ণ ঠিক থাকে।",
                    "- **কমপ্যাটিবল / মার্কেট OLED বা প্যানেল:** **{$tiers['compat_range_bn']}** — তুলনামূলক সাশ্রয়ী, তবে বেজেল কিছুটা মোটা হতে পারে বা রিফ্রেশ রেট/টাচ রেসপন্স সামান্য কম হতে পারে।",
                    $microBitBn,
                ]));
                $tierListEn = implode("\n", array_filter([
                    "- **Original / Service-Pack OEM (Best durability, often with frame):** **{$tiers['oem_range']}** — preserves factory color accuracy, brightness, 120Hz smoothness, and fingerprint sensor reliability.",
                    "- **Compatible / Aftermarket Panel:** **{$tiers['compat_range']}** — budget option, though brightness, bezels, or refresh smoothness can be noticeably lower.",
                    $microBitEn,
                ]));

                $paragraphs[] = $replyInBengali
                    ? "আপনার বাজেট অনুযায়ী প্রধান বিকল্পগুলো হলো:\n{$tierListBn}\n\nটিপস: ওয়ার্কশপে কাজ দেওয়ার আগে ফ্রেমসহ অরিজিনাল সার্ভিস-প্যাক নাকি শুধু প্যানেল, তা নিশ্চিত হয়ে নিন এবং রিকোয়েস্ট পোস্ট করে একাধিক ভেরিফায়েড শপের কোটেশন তুলনা করুন।"
                    : "Here is how the options compare by budget:\n{$tierListEn}\n\nTip: Before approving work, confirm whether the quote is for a Service-Pack assembly with frame and compare itemized bids across verified workshops.";
            } else {
                $paragraphs[] = $replyInBengali
                    ? "**{$deviceLabel}**-এর অরিজিনাল **{$tiers['part_title_bn']}** পরিবর্তনে সাধারণত **{$tiers['oem_range_bn']}** এবং ভালো কমপ্যাটিবল যন্ত্রাংশে **{$tiers['compat_range_bn']}** খরচ হতে পারে।"
                    : "Replacing the original **{$tiers['part_title_en']}** on **{$deviceLabel}** typically costs **{$tiers['oem_range']}** for genuine OEM parts or **{$tiers['compat_range']}** for Grade-A compatible parts.";
            }
        }

        if ($subQ['asks_cheaper_or_grade_diff'] && !$subQ['asks_full_or_original_cost']) {
            $paragraphs[] = $replyInBengali
                ? "**অরিজিনাল বনাম কমপ্যাটিবল পার্থক্য:** **{$deviceLabel}**-এর জন্য অরিজিনাল OEM ডিসপ্লে (**{$tiers['oem_range_bn']}**) নিলে আসল ব্রাইটনেস, ১২০Hz ও ফিঙ্গারপ্রিন্ট ঠিক থাকে। কমপ্যাটিবল ডিসপ্লে (**{$tiers['compat_range_bn']}**) কম খরচে কাজ চালানোর জন্য ভালো, তবে আউটডোর ব্রাইটনেস ও টাচ-স্মুথনেস কিছুটা কম হতে পারে।"
                : "**OEM vs. Compatible Comparison for {$deviceLabel}:** An original OEM assembly (**{$tiers['oem_range']}**) keeps full brightness, 120Hz fluidity, and optical fingerprint speed, whereas a compatible panel (**{$tiers['compat_range']}**) saves money upfront with slightly thicker bezels and lower peak brightness.";
        }

        if ($subQ['asks_durability_or_laser_vs_replace']) {
            $paragraphs[] = $replyInBengali
                ? "**লেজার ফ্লেক্স-বন্ডিং বনাম ফুল ডিসপ্লে:** ডিসপ্লেতে ফাটল না থাকলে লেজার ফ্লেক্স রিপেয়ারে ({$tiers['micro_range_bn']}) মূল প্যানেল বদলাতে হয় না এবং বেশিরভাগ ক্ষেত্রে স্থায়ী সমাধান দেয়। তবে ডিসপ্লেতে একাধিক দাগ, কালো স্পট বা ফাটল থাকলে সম্পূর্ণ অরিজিনাল ডিসপ্লে (**{$tiers['oem_range_bn']}**) পরিবর্তন করাই দীর্ঘস্থায়ী।"
                : "**Laser Flex-Bonding vs. Full Replacement:** When the glass is intact and there is only 1–2 vertical lines, laser flex-bonding ({$tiers['micro_range']}) preserves your original panel and usually holds well. If lines are spreading, glass is cracked, or dead pixels/black spots appear, a full OEM swap (**{$tiers['oem_range']}**) is much more reliable.";
        }

        if ($subQ['asks_time']) {
            $paragraphs[] = $replyInBengali
                ? "**সময় কতটুকু লাগবে:** {$deviceLabel}-এর যন্ত্রাংশ ওয়ার্কশপের স্টকে থাকলে সাধারণত **২ থেকে ৬ ঘণ্টার মধ্যেই** কাজ শেষ হয়; অরিজিনাল সার্ভিস-প্যাক আলাদা অর্ডার করতে হলে **১ থেকে ২ দিন** সময় লাগতে পারে।"
                : "**Estimated Turnaround:** If the part is in stock, repairs for **{$deviceLabel}** usually take **2 to 6 hours** the same day; procuring a factory Service-Pack unit can add **1 to 2 days**.";
        }

        if ($subQ['asks_data']) {
            $paragraphs[] = $replyInBengali
                ? "**আপনার ডেটা নিরাপদ থাকবে কি:** ডিসপ্লে, ব্যাটারি বা চার্জিং পোর্ট পরিবর্তনে সাধারণত ফোনের স্টোরেজ মোছা হয় না। তবে নিরাপত্তার জন্য ওয়ার্কশপে দেওয়ার আগে ব্যাকআপ নিয়ে নেওয়া এবং স্ক্রিন-লক পাসওয়ার্ড শেয়ার না করে মেইনটেন্যান্স মোড ব্যবহার করা ভালো।"
                : "**Data Safety:** Screen, battery, and port repairs normally leave your internal storage untouched, though taking a backup beforehand and using Samsung Maintenance Mode (or locking sensitive apps) is smart.";
        }

        if ($subQ['asks_warranty']) {
            $paragraphs[] = $replyInBengali
                ? "**ওয়ারেন্টি সুবিধা:** Meramot-এ ওয়ার্কশপগুলো কোটেশনেই নির্দিষ্ট দিনের শপ ওয়ারেন্টি উল্লেখ করতে পারে, আর কোনো ডিসপ্লে বা সার্ভিসে আলাদা শপ ওয়ারেন্টি না থাকলে ৭ দিনের **Meramot প্ল্যাটফর্ম সুরক্ষা** কার্যকর থাকে (তবে পুনরায় হাত থেকে পড়ে ফাটলে ওয়ারেন্টি প্রযোজ্য হয় না)।"
                : "**Warranty Coverage:** Workshops specify part warranty terms directly in their Meramot bid, and repairs without explicit vendor warranty include Meramot's **7-day platform protection** (physical drops or liquid impact void coverage).";
        }

        if ($subQ['asks_official']) {
            $paragraphs[] = $replyInBengali
                ? "**অফিসিয়াল সার্ভিস সেন্টার যাচাই:** বডিতে বড় আঘাতের চিহ্ন বা পানি ঢোকার দাগ না থাকলে প্রথম কাজ হলো Samsung অনুমোদিত সার্ভিস সেন্টারে গিয়ে কোনো ফ্রি বা ডিসকাউন্টেড ডিসপ্লে রিপ্লেসমেন্ট ক্যাম্পেইন চালু আছে কি না জেনে নেওয়া। না থাকলে Meramot-এ কোটেশন নিন।"
                : "**Checking Official Support First:** If the frame has no heavy impact dents or water damage, check with an authorized Samsung Service Center first to see if a goodwill or discounted OLED replacement program applies before paying out of pocket.";
        }

        if ($subQ['asks_shop']) {
            if ($hasUserLocation && !empty($recommendedShops)) {
                $shopLines = [];
                foreach (array_slice($recommendedShops, 0, 3) as $idx => $s) {
                    $num = $idx + 1;
                    $area = !empty($s['area']) ? " ({$s['area']})" : '';
                    $distPrefix = !empty($s['distance_estimated']) ? '~' : '';
                    $dist = isset($s['distance_km']) && $s['distance_km'] !== null ? " • {$distPrefix}{$s['distance_km']} km" : '';
                    $shopLines[] = "{$num}. **{$s['name']}**{$area}{$dist}";
                }
                $paragraphs[] = ($replyInBengali ? "**নিকটবর্তী উপযুক্ত ওয়ার্কশপ:**\n" : "**Best Matching Nearby Workshops:**\n") . implode("\n", $shopLines);
            } elseif (!$hasUserLocation) {
                $paragraphs[] = $replyInBengali
                    ? "আপনার এলাকার কাছাকাছি সঠিক ওয়ার্কশপ সাজেস্ট করতে অনুগ্রহ করে নিচে **লোকেশন অনুমতি দিন (Allow Location)** অথবা আপনার এলাকার নাম (যেমন মিরপুর, উত্তরা, ধানমন্ডি বা চট্টগ্রাম) লিখুন।"
                    : "To recommend the closest verified workshops accurately, please allow location access using **Allow Location** or share your neighborhood/area.";
            } else {
                $paragraphs[] = $replyInBengali
                    ? "আপনি ওপেন মার্কেট বিডিংয়ে রিকোয়েস্ট পোস্ট করলে আপনার এলাকার ভেরিফায়েড শপগুলো সরাসরি অরিজিনাল ও কমপ্যাটিবল দাম উল্লেখ করে কোটেশন পাঠাবে।"
                    : "Posting to Open Market Bid lets verified local workshops compete with itemized OEM and compatible quotes.";
            }
        }

        if ($subQ['asks_why'] && empty($paragraphs)) {
            $paragraphs[] = $replyInBengali
                ? "**{$deviceLabel}**-এ এই সমস্যাটি সাধারণত সফটওয়্যার আপডেট বা অতিরিক্ত তাপমাত্রার সময় ডিসপ্লে ফ্লেক্স কেবলের সূক্ষ্ম কন্ডাক্টর ক্ষতিগ্রস্ত হওয়ার কারণে ঘটে — বাইরে থেকে কাঁচ ভাঙা না থাকলেও ভেতরের সংযোগ বিচ্ছিন্ন হওয়ায় দাগ চলে আসে।"
                : "On **{$deviceLabel}**, this fault commonly happens when heat stress (often during OS updates or fast charging) fatigues micro-traces along the display flex bonding — causing visible lines even when the outer glass looks spotless.";
        }

        if (empty($paragraphs)) {
            $paragraphs[] = $replyInBengali
                ? "**{$deviceLabel}**-এর জন্য আপনি চাইলে **{$tiers['oem_range_bn']}** (অরিজিনাল/সার্ভিস-প্যাক) অথবা **{$tiers['compat_range_bn']}** (কমপ্যাটিবল) রেঞ্জের মধ্যে বাজেট ধরে একাধিক ভেরিফায়েড শপ থেকে কোটেশন তুলনা করতে পারেন। সময়, ওয়ারেন্টি বা পার্টসের মান সম্পর্কে আর কিছু জানতে চাইলে বলুন।"
                : "For **{$deviceLabel}**, you can expect quotes around **{$tiers['oem_range']}** for genuine OEM parts or **{$tiers['compat_range']}** for compatible replacements. Let me know if you want details on turnaround time, warranty, or nearby shops.";
        }

        $candidate = implode("\n\n", $paragraphs);

        $normCandidate = mb_strtolower((string) preg_replace('/\s+/', ' ', strip_tags($candidate)));
        $candTokens = array_values(array_unique(array_filter(preg_split('/[\s,.*:—–\-()]+/u', $normCandidate) ?: [])));
        foreach ($priorReplies as $prev) {
            $normPrev = mb_strtolower((string) preg_replace('/\s+/', ' ', strip_tags($prev)));
            $prevTokens = array_values(array_unique(array_filter(preg_split('/[\s,.*:—–\-()]+/u', $normPrev) ?: [])));
            $overlapRatio = !empty($candTokens)
                ? (count(array_intersect($prevTokens, $candTokens)) / count($candTokens))
                : 0.0;
            if ($normPrev === $normCandidate || $overlapRatio >= 0.80) {
                return $replyInBengali
                    ? "দাম ও যন্ত্রাংশের মান সম্পর্কে আরেকটু বিস্তারিত বলি — **{$deviceLabel}**-এর অরিজিনাল ডিসপ্লের ক্ষেত্রে দুটি ধরন বাজারে পাওয়া যায়:\n- **সার্ভিস-প্যাক উইথ-ফ্রেম (With-Frame OEM — {$tiers['oem_range_bn']}):** সাইডের বর্ডার ফ্রেম ও ওয়াটার-রেজিস্ট্যান্ট আঠাসহ কারখানা থেকে আসে, তাই ফিনিশিং ও হিট ডিসিপেশন একদম নতুনের মতো থাকে।\n- **উইদাউট-ফ্রেম অরিজিনাল / রিমুভড প্যানেল:** দাম সাধারণত ২,০০০–৩,৫০০ টাকা কম হয়, তবে টেকনিশিয়ানকে পুরনো ফ্রেমে নতুন আঠা দিয়ে বসাতে হয়।\n\nরিকোয়েস্ট পোস্ট করার সময় আপনার বাজেট ও কোন গ্রেড চাচ্ছেন উল্লেখ করে দিলে শপগুলো আলাদা আলাদা কোটেশন দেবে।"
                    : "To break down the pricing nuance further for **{$deviceLabel}**:\n- **With-Frame OEM Service Pack ({$tiers['oem_range']}):** Arrives pre-mounted in a fresh mid-frame with factory seals and thermal adhesive, preserving structural tightness and 120Hz/fingerprint alignment.\n- **Frameless OEM / Pull Panel (usually ৳2,000–৳3,500 lower):** Uses the genuine display glass transferred onto your existing frame.\n\nIf you mention your preferred grade in the Repair Request draft, local workshops can send side-by-side quotes.";
            }
        }

        return $candidate;
    }

    private function toBengaliDigits(string $text): string
    {
        return strtr($text, [
            '0' => '০', '1' => '১', '2' => '২', '3' => '৩', '4' => '৪',
            '5' => '৫', '6' => '৬', '7' => '৭', '8' => '৮', '9' => '৯',
        ]);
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
        $hasSpecificModel = $this->isSpecificModelName($modelName);
        $specLookup = app(GadgetSpecLookupService::class);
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

            if ($hasSpecificModel && $specLookup->listingMatchesExactModel($brand, $modelName, $blob)) {
                $modelMatches[] = $total;
            } else {
                $categoryMatches[] = $total;
            }
        }

        if ($hasSpecificModel) {
            return $modelMatches;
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
            return "যন্ত্রাংশ ও সাধারণ সার্ভিস চার্জসহ আনুমানিক বাজেট — বেঞ্চ পরীক্ষার পর চূড়ান্ত দর নির্ধারিত হবে।";
        }

        if ($communityNoteEn !== '') {
            return $communityNoteEn;
        }
        return "Estimated parts and bench labor range for {$deviceType} ({$issueCategory}); final quote depends on inspection.";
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
        $pureSymptoms = $this->cleanSymptomTextForDraft($cleanedSymptoms);
        $text = mb_substr(trim($pureSymptoms), 0, 1200);
        if ($repairability !== null && !empty($repairability['note']) && ($repairability['status'] ?? '') !== 'repairable') {
            $text .= "\n\n" . trim((string) $repairability['note']);
        }

        return trim($text);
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
