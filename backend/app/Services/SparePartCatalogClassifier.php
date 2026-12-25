<?php

namespace App\Services;

use App\Http\Controllers\SparePartController;
use App\Models\SparePartListing;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * CSE470 Week 4 (Layered SoC) & Week 8 (Extract Class):
 * Owns spare-part catalog classification, title cleaning, seed validation,
 * category/sub-category normalization, brand inference, fallback image
 * resolution, and directory tree construction extracted from SparePartListing
 * and SparePartController.
 */
class SparePartCatalogClassifier
{
    public static function canonicalizeGroupKey(string $rawTitle): string
    {
        $clean = trim($rawTitle);
        $clean = preg_replace('/^(Original|Genuine|Brand\s+New|OEM|100%\s+Original|Replacement)\s+/i', '', (string) $clean);
        $clean = preg_replace('/\s+(Price\s+in\s+Bangladesh|In\s+Bangladesh|In\s+BD).*$/i', '', (string) $clean);

        return Str::slug((string) $clean);
    }

    public static function cleanTitle(string $rawTitle, string $partCategory = ''): string
    {
        $title = trim(preg_replace('/\s+/u', ' ', $rawTitle) ?? '');
        if ($title === '') {
            return '';
        }

        $title = preg_replace('/^buy\s+/i', '', $title) ?? $title;
        $title = preg_replace(
            '/(\.?\s*semsotai\s+ssd\s+price\s+in\s+bd|\s+laptopbd\.net\s+laptopbd|\s+at\s+laptop\s*bd|\s+price\s+in\s+bangladesh|\s+in\s+bangladesh|\s+in\s+bd)\.?\s*$/iu',
            '',
            $title
        ) ?? $title;

        $replacements = [
            '/\bmohterboard\b/i' => 'Motherboard',
            '/\bspekaer\b/i' => 'Speaker',
            '/\bspeakr\b/i' => 'Speaker',
            '/\bspeker\b/i' => 'Speaker',
            '/\bkeybaord\b/i' => 'Keyboard',
            '/\bkeybord\b/i' => 'Keyboard',
            '/\bbatter\b/i' => 'Battery',
            '/\bscrow\s+driver\b/i' => 'Screwdriver',
            '/\bduble\s+fan\b/i' => 'Dual Fan',
            '/\bnew\s+coolin\b/i' => 'Cooling Fan',
            '/\bfron\s+part\b/i' => 'FRONT PART',
            '/\bhings\s+cover\b/i' => 'Hinge Cover',
            '/\bverticle\b/i' => 'Vertical',
            '/^00hw(\d+)/i' => '00HW$1',
        ];

        $title = preg_replace(array_keys($replacements), array_values($replacements), $title) ?? $title;
        $title = trim(preg_replace('/\s+/u', ' ', $title) ?? $title);

        if ($partCategory === 'Laptop Battery' && preg_match('/\b(battery|cell)\b/i', $title) !== 1) {
            $title = trim(preg_replace('/\s+laptops$/i', '', $title) ?? $title) . ' Laptop Battery';
        } elseif ($partCategory === 'Camera & Lens' && preg_match('/\b(camera|lens|glass)\b/i', $title) !== 1) {
            $title .= ' Camera Glass Lens';
        } elseif ($partCategory === 'Laptop Speaker' && preg_match('/\bspeaker\b/i', $title) !== 1) {
            $title .= ' Laptop Speaker';
        } elseif ($partCategory === 'Laptop Cooling Fan' && preg_match('/\b(fan|cooler|heatsink)\b/i', $title) !== 1) {
            $title .= ' Laptop Cooling Fan';
        }

        return trim($title);
    }

    public static function isWholeDeviceOrInvalidSeedItem(
        string $rawTitle,
        string $rawCategory = '',
        float $basePrice = 0.0
    ): bool {
        $title = self::cleanTitle($rawTitle);
        if ($title === '' || $basePrice <= 10.0) {
            return true;
        }

        if (self::matchesPlaceholderOrAccessory($title, $rawCategory)) {
            return true;
        }

        $isBoardOrCaddy = preg_match('/\b(motherboard|mainboard|logic\s+board|sub\s+board|caddy|enclosure|hdd\s+connector|display\s+part|casing|bottom\s+case)\b/i', $title) === 1;
        if (!$isBoardOrCaddy && self::matchesFullComputerListing($title, $rawCategory)) {
            return true;
        }

        $partOrToolPattern = '/\b(display|lcd|oled|amoled|screen|touch|digitizer|glass|battery|cell|charging|charger|adapter|power\s+cord|power\s+cable|dc\s+port|dc\s+jack|power\s+jack|power\s+socket|usb\s*port|connector|flex|ribbon|cable|lvds|logic|board|pcb|motherboard|mainboard|ic|chip|camera|webcam|lens|backshell|back\s+cover|housing|frame|bezel|palmrest|hinge|hinges|casing|case\s+cover|touchpad|trackpad|sim|tray|holder|slot|speaker|loudspeaker|ringer|earpiece|buzzer|mic|microphone|vibrator|motor|sensor|fingerprint|button|key|keypad|keyboard|fan|cooler|heatsink|ssd|nvme|hdd|hard\s+disk|hard\s+drive|caddy|enclosure|ram|ddr[2345]|so-?dimm|screwdriver|solder|flux|paste|tweezer|tape|glue|adhesive|multimeter|tool|spudger|b-?7000|separator|rework)\b/i';
        $oemPartCodePattern = '/\b(b21n\d+|b31n\d+|c21n\d+|c31n\d+|a32n\d+|pa50\d+|00hw\d+|01av\d+|g3hta\d+|0chnhw|chnhw|pk230\d+|mm02xl|pl02xl|sd03xl|ss03xl|tf03xl|tt03xl|vr03xl|sp04xl|cm03xl|bt04xl|sn03xl|st03xl|33ydh|wdxor|f3ygt|4gvmp|3hwpp|3dddg|trhff|5sb0\w+|01yn\d+|al14a\d+)\b/i';

        if (
            in_array($rawCategory, ['Mobile Spare Parts', 'Accessories & Chargers', 'PC & Laptop Parts', ''], true)
            && preg_match($partOrToolPattern, $title) !== 1
            && preg_match($oemPartCodePattern, $title) !== 1
        ) {
            return true;
        }

        if (strcasecmp($rawCategory, 'Mobile Spare Parts') === 0) {
            return preg_match($partOrToolPattern, $title) !== 1;
        }

        return false;
    }

    public static function normalizeCategory(string $rawCategory, string $title = ''): string
    {
        $cleanTitle = self::cleanTitle($title);
        $cat = trim($rawCategory);

        if (preg_match('/\b(screwdriver|solder|soldering|flux|tweezer|tweezers|multimeter|spudger|pry|b-?7000|separator|rework|repair\s+mat|mounting\s+tape|repair\s+kit)\b/i', $cleanTitle) === 1) {
            return 'Tools, Consumables & Soldering';
        }

        if ($cat === 'SSD, RAM & Storage' && preg_match('/\b(motherboard|mainboard|hdd\s+connector)\b/i', $cleanTitle) === 1) {
            return 'PC Display, Cable & Board';
        }
        if ($cat === 'Display & Touch' && preg_match('/\bloudspeaker\b/i', $cleanTitle) === 1) {
            return 'SIM Tray & Small Parts';
        }
        if (
            $cat === 'Display & Touch'
            && preg_match('/\bbattery\b/i', $cleanTitle) === 1
            && preg_match('/\b(display|touch|lcd|oled|amoled|digitizer|screen)\b/i', $cleanTitle) !== 1
        ) {
            return 'Battery';
        }

        if ($mobileReclass = self::reclassifyMobileCategory($cat, $cleanTitle)) {
            return $mobileReclass;
        }

        if (in_array($cat, ['', 'Accessories & Chargers', 'PC & Laptop Parts', 'Mobile Spare Parts', 'Spare Part'], true)) {
            return self::reclassifyLegacyCatchAll($cleanTitle);
        }

        return $cat;
    }

    public static function fallbackImage(string $category, string $title = '', string $brand = ''): string
    {
        $normCat = self::normalizeCategory($category, $title);
        $cleanTitle = self::cleanTitle($title);

        if ($normCat === 'Tools, Consumables & Soldering') {
            return self::resolveToolFallbackImage($cleanTitle);
        }
        if ($normCat === 'Adapter & Charger') {
            if (stripos($cleanTitle, 'surface') !== false) {
                return '/images/spare-parts/clean/charger-surface-magnetic.webp';
            }
            return preg_match('/\b(type-c|usb-c|pd|magsafe)\b/i', $cleanTitle) === 1
                ? '/images/spare-parts/clean/charger-usbc-adapter.webp'
                : '/images/spare-parts/clean/charger-barrel-adapter.webp';
        }
        if ($normCat === 'SSD, RAM & Storage') {
            if (preg_match('/\b(ram|ddr\d|ddr3l|so-?dimm|memory)\b/i', $cleanTitle) === 1) {
                return '/images/spare-parts/clean/ram-sodimm-module.webp';
            }
            return preg_match('/\b(hdd|hard\s*disk|hard\s*drive|2\.5\s*sata|sata\s*hdd|caddy|enclosure)\b/i', $cleanTitle) === 1
                ? '/images/spare-parts/clean/hdd-sata-25.webp'
                : '/images/spare-parts/clean/ssd-nvme-m2.webp';
        }
        if ($normCat === 'Laptop Casing & Touchpad') {
            return preg_match('/\b(touchpad|trackpad)\b/i', $cleanTitle) === 1
                ? '/images/spare-parts/clean/laptop-trackpad.webp'
                : '/images/spare-parts/clean/laptop-casing-bezel.webp';
        }
        if ($normCat === 'PC Display, Cable & Board') {
            return self::resolvePcBoardFallbackImage($cleanTitle);
        }

        $simpleMap = [
            'Laptop Battery' => '/images/spare-parts/clean/laptop-battery-internal.webp',
            'Laptop Keyboard' => '/images/spare-parts/clean/laptop-keyboard-us.webp',
            'Laptop Cooling Fan' => '/images/spare-parts/clean/laptop-cooling-fan.webp',
            'Laptop Speaker' => '/images/spare-parts/clean/laptop-speaker-set.webp',
            'Battery' => '/images/spare-parts/clean/mobile-battery-cell.webp',
            'Camera & Lens' => '/images/spare-parts/clean/mobile-camera-module.webp',
            'Backshell & Housing' => '/images/spare-parts/clean/mobile-backshell-housing.webp',
            'Charging Port & Flex' => '/images/spare-parts/clean/mobile-charging-flex.webp',
            'SIM Tray & Small Parts' => '/images/spare-parts/clean/mobile-sim-tray.webp',
        ];

        return $simpleMap[$normCat] ?? '/images/spare-parts/clean/mobile-display-assembly.webp';
    }

    public static function isMismatchedOrInvalidImageUrl(
        string $imageUrl,
        string $category,
        string $title,
        string $brand = ''
    ): bool {
        $url = trim($imageUrl);
        if ($url === '' || (!str_starts_with($url, 'http') && !str_starts_with($url, '/images/'))) {
            return true;
        }
        if (preg_match('/^https?:\/\/(?:www\.)?laptopbd\.net\b/i', $url) === 1) {
            return true;
        }
        if (str_starts_with($url, '/images/')) {
            $localFile = public_path(ltrim(explode('?', $url, 2)[0], '/'));
            if (!is_file($localFile) || filesize($localFile) < 300) {
                return true;
            }
        }

        $cleanTitle = self::cleanTitle($title);
        $path = (string) (parse_url($url, PHP_URL_PATH) ?: $url);
        $base = strtolower(basename($path));

        if (self::isGenericPlaceholderFilename($base, $cleanTitle)) {
            return true;
        }
        if (self::hasConflictingBrandFilename($base, $cleanTitle, $brand)) {
            return true;
        }

        return self::hasConflictingComponentFilename($base, $cleanTitle);
    }

    public static function resolveListingImageUrl(
        string $rawImageUrl,
        string $category,
        string $title,
        string $brand = '',
        string $src = '',
        string $extId = ''
    ): string {
        $normCat = self::normalizeCategory($category, $title);
        $trimmed = trim($rawImageUrl);

        if ($src === 'meramot_tools' || $normCat === 'Tools, Consumables & Soldering') {
            if ($trimmed === '' || self::isMismatchedOrInvalidImageUrl($trimmed, $normCat, $title, $brand)) {
                return self::fallbackImage($normCat, $title, $brand);
            }
        }

        if ($trimmed !== '' && !str_starts_with($trimmed, 'http') && !str_starts_with($trimmed, '/images/') && $extId !== '') {
            $recoveredRel = '/images/spare-parts/dearit/dearit-' . preg_replace('/[^A-Za-z0-9_-]/', '', $extId) . '.webp';
            $recoveredDisk = public_path(ltrim($recoveredRel, '/'));
            if (is_file($recoveredDisk) && filesize($recoveredDisk) > 300) {
                return $recoveredRel;
            }
        }

        if (self::isMismatchedOrInvalidImageUrl($trimmed, $normCat, $title, $brand)) {
            return self::fallbackImage($normCat, $title, $brand);
        }

        return $trimmed;
    }

    public static function inferBrand(string $title, string $currentBrand = ''): string
    {
        $trimmedCurrent = trim($currentBrand);
        $genericBrands = ['', 'PC / Laptop', 'PC Component', 'Universal', 'Generic', 'Other', 'Unknown'];
        if (!in_array($trimmedCurrent, $genericBrands, true)) {
            return $trimmedCurrent;
        }

        foreach (self::brandRegexPatterns() as $canonicalBrand => $regex) {
            if (preg_match($regex, $title)) {
                return $canonicalBrand;
            }
        }

        if (in_array($trimmedCurrent, ['', 'PC / Laptop', 'PC Component', 'Other', 'Unknown'], true)) {
            return 'Universal';
        }

        return $trimmedCurrent;
    }

    public static function normalizeGenericBrandsInDatabase(): int
    {
        $updated = 0;
        SparePartListing::query()
            ->whereIn('brand', ['', 'PC / Laptop', 'PC Component', 'Universal', 'Generic', 'Other', 'Unknown'])
            ->select(['id', 'title', 'brand'])
            ->chunkById(500, function ($rows) use (&$updated) {
                $byNewBrand = [];
                foreach ($rows as $row) {
                    $inferred = self::inferBrand((string) $row->title, (string) $row->brand);
                    if ($inferred !== (string) $row->brand) {
                        $byNewBrand[$inferred][] = $row->id;
                    }
                }
                foreach ($byNewBrand as $brandName => $ids) {
                    $updated += SparePartListing::whereIn('id', $ids)->update(['brand' => substr($brandName, 0, 80)]);
                }
            });

        return $updated;
    }

    public static function directorySchema(): array
    {
        return [
            [
                'key' => 'mobile',
                'label' => 'Mobile Replacement Parts',
                'categories' => [
                    'Display & Touch' => [
                        'label' => 'Display & Touch',
                        'sub_categories' => [
                            'amoled_oled' => 'AMOLED & OLED Screens',
                            'fold_tablet_display' => 'Foldable & Tablet Screens',
                            'ips_lcd' => 'IPS & LCD Screens',
                        ],
                    ],
                    'Battery' => [
                        'label' => 'Phone & Tablet Battery',
                        'sub_categories' => [
                            'tablet_pad_battery' => 'Tablet & Watch Batteries',
                            'oem_original_cell' => 'OEM & Original Cells',
                            'high_cap_cell' => 'High-Cap (4500mAh+)',
                            'standard_phone_cell' => 'Li-Ion Phone Batteries',
                        ],
                    ],
                    'Charging Port & Flex' => [
                        'label' => 'Charging Port & Flex',
                        'sub_categories' => [
                            'charging_pcb' => 'Charging Boards & Ports',
                            'flex_ribbon' => 'Power, Volume & Main Flex',
                        ],
                    ],
                    'Camera & Lens' => [
                        'label' => 'Camera & Lens',
                        'sub_categories' => [
                            'camera_module' => 'Front & Rear Cameras',
                            'camera_glass' => 'Camera Lens Glass & Rings',
                        ],
                    ],
                    'Backshell & Housing' => [
                        'label' => 'Backshell & Housing',
                        'sub_categories' => [
                            'back_glass' => 'Back Glass & Covers',
                            'housing_frame' => 'Mid Frames & Full Chassis',
                        ],
                    ],
                    'SIM Tray & Small Parts' => [
                        'label' => 'SIM Tray & Small Parts',
                        'sub_categories' => [
                            'sim_holder' => 'SIM & SD Card Trays',
                            'audio_speaker' => 'Earpiece & Loudspeaker',
                            'small_parts' => 'Side Keys & Small Parts',
                        ],
                    ],
                ],
            ],
            [
                'key' => 'pc',
                'label' => 'Laptop & PC Replacement Parts',
                'categories' => [
                    'Laptop Battery' => [
                        'label' => 'Laptop Battery',
                        'sub_categories' => [
                            'high_cap_laptop_pack' => '6-Cell & High-Cap Packs',
                            'internal_lipo_pack' => 'Internal Li-Poly Packs',
                            'standard_li_ion_pack' => 'Standard Li-Ion Packs',
                        ],
                    ],
                    'Laptop Keyboard' => [
                        'label' => 'Laptop Keyboard',
                        'sub_categories' => [
                            'backlit_keyboard' => 'Backlit & RGB Keyboards',
                            'numeric_frame_kbd' => 'Full-Size w/ Numpad',
                            'standard_keyboard' => 'Compact & Standard Layout',
                        ],
                    ],
                    'Laptop Cooling Fan' => [
                        'label' => 'Laptop Cooling Fan',
                        'sub_categories' => [
                            'dual_heatsink_fan' => 'Dual-Fan & Heatsinks',
                            'internal_cpu_gpu' => 'Internal CPU Cooler Fans',
                        ],
                    ],
                    'PC Display, Cable & Board' => [
                        'label' => 'Display, Cable & Board',
                        'sub_categories' => [
                            'laptop_panel' => 'FHD & HD LED Panels',
                            'dc_power_jack' => 'DC Power Jacks & Sockets',
                            'cable_board_cam' => 'LVDS, Boards & Webcams',
                        ],
                    ],
                    'SSD, RAM & Storage' => [
                        'label' => 'SSD, RAM & Storage',
                        'sub_categories' => [
                            'nvme_ssd' => 'M.2 NVMe & PCIe SSDs',
                            'so_dimm_ram' => 'DDR3 / DDR4 / DDR5 RAM',
                            'sata_hdd_caddy' => '2.5" SATA & HDD Caddies',
                        ],
                    ],
                    'Laptop Speaker' => [
                        'label' => 'Laptop Speaker',
                        'sub_categories' => [
                            'left_right_pair' => 'Left + Right Sets',
                            'internal_speaker' => 'Internal Speaker Modules',
                        ],
                    ],
                    'Laptop Casing & Touchpad' => [
                        'label' => 'Laptop Casing & Touchpad',
                        'sub_categories' => [
                            'touchpad_trackpad' => 'Trackpads & Touchpads',
                            'shell_hinge_bezel' => 'Bezels, Bases & Hinges',
                        ],
                    ],
                    'Adapter & Charger' => [
                        'label' => 'Adapter & Charger',
                        'sub_categories' => [
                            'usb_c_pd_adapter' => 'USB-C & PD Chargers',
                            'magnetic_slim_adapter' => 'Magnetic & Slim-Tip PSU',
                            'oem_barrel_adapter' => 'Round Barrel-Pin Adapters',
                        ],
                    ],
                ],
            ],
            [
                'key' => 'others',
                'label' => 'Repair Tools & Soldering',
                'categories' => [
                    'Tools, Consumables & Soldering' => [
                        'label' => 'Tools, Soldering & Glue',
                        'sub_categories' => [
                            'screwdrivers_pry' => 'Screwdrivers & Pry Kits',
                            'soldering_bga' => 'Soldering Irons & Flux',
                            'diagnostics_adhesives' => 'Meters, Tape & Adhesives',
                        ],
                    ],
                ],
            ],
        ];
    }

    public static function subCategoryMatchRules(): array
    {
        return [
            'Display & Touch' => [
                ['key' => 'amoled_oled', 'terms' => ['AMOLED', 'OLED'], 'include_specs' => true],
                ['key' => 'fold_tablet_display', 'terms' => ['Fold', 'Flip', 'iPad', 'Galaxy Tab', 'MatePad', 'Tablet', ' Tab ', ' Pad ']],
                ['key' => 'ips_lcd', 'terms' => []],
            ],
            'Battery' => [
                ['key' => 'tablet_pad_battery', 'terms' => ['Tablet', 'iPad', 'Galaxy Tab', 'MatePad', 'Xiaomi Pad', 'Redmi Pad', 'OnePlus Pad', 'Watch', ' Tab ', ' Pad ']],
                ['key' => 'oem_original_cell', 'terms' => ['Original', 'OEM', 'Service Pack', 'Zero Cycle', 'Genuine']],
                ['key' => 'high_cap_cell', 'terms' => ['4500', '4600', '4700', '4800', '5000', '5100', '5200', '5500', '6000', '7000', '8000', '4500mAh', '5000mAh', '6000mAh']],
                ['key' => 'standard_phone_cell', 'terms' => []],
            ],
            'Charging Port & Flex' => [
                ['key' => 'charging_pcb', 'terms' => ['Logic', 'Board', 'Sub', 'PCB', 'Connector', 'Port', 'Dock', 'Type-C', 'Micro']],
                ['key' => 'flex_ribbon', 'terms' => []],
            ],
            'Camera & Lens' => [
                ['key' => 'camera_glass', 'terms' => ['Glass', 'Lens', 'Ring', 'Bezel']],
                ['key' => 'camera_module', 'terms' => []],
            ],
            'Backshell & Housing' => [
                ['key' => 'housing_frame', 'terms' => ['Housing', 'Frame', 'Chassis', 'Body']],
                ['key' => 'back_glass', 'terms' => []],
            ],
            'SIM Tray & Small Parts' => [
                ['key' => 'sim_holder', 'terms' => ['SIM', 'Tray', 'Holder', 'Slot']],
                ['key' => 'audio_speaker', 'terms' => ['Loudspeaker', 'Speaker', 'Ringer', 'Earpiece', 'Buzzer']],
                ['key' => 'small_parts', 'terms' => []],
            ],
            'Laptop Battery' => [
                ['key' => 'high_cap_laptop_pack', 'terms' => ['6-Cell', '6 Cell', '8-Cell', '9-Cell', 'Extended', '5200mAh', '6600mAh', '7800mAh', '60Wh', '70Wh', '80Wh', '90Wh', '99Wh']],
                ['key' => 'internal_lipo_pack', 'terms' => ['Li-Po', 'Polymer', '3-Cell', '3 Cell', '4-Cell', '4 Cell', '2-Cell', 'Internal', 'Built-in', 'Slim', 'Ultrabook', 'MacBook', 'Surface', 'ZenBook', 'XPS']],
                ['key' => 'standard_li_ion_pack', 'terms' => []],
            ],
            'Laptop Keyboard' => [
                ['key' => 'backlit_keyboard', 'terms' => ['Backlit', 'Backlight', 'RGB', 'Illuminated']],
                ['key' => 'numeric_frame_kbd', 'terms' => ['Numpad', 'Numeric', 'Number Pad', 'With Frame', '15.6']],
                ['key' => 'standard_keyboard', 'terms' => []],
            ],
            'Laptop Cooling Fan' => [
                ['key' => 'dual_heatsink_fan', 'terms' => ['Dual', 'Heatsink', 'Heat Sink', 'GPU', 'Gaming', 'Twin', '2-Fan', '4-Pin']],
                ['key' => 'internal_cpu_gpu', 'terms' => []],
            ],
            'PC Display, Cable & Board' => [
                ['key' => 'laptop_panel', 'terms' => ['Display', 'Screen', 'LED', 'LCD', 'FHD', 'UHD', 'IPS', 'Inch'], 'exclude_terms' => ['Cable', 'LVDS', 'Webcam']],
                ['key' => 'dc_power_jack', 'terms' => ['DC ', 'Jack', 'Charging Port', 'Power Socket', 'Power Cable', 'Power Cord', 'Female Connector', 'HDD Connector']],
                ['key' => 'cable_board_cam', 'terms' => []],
            ],
            'SSD, RAM & Storage' => [
                ['key' => 'nvme_ssd', 'terms' => ['NVMe', 'M.2', 'PCIe']],
                ['key' => 'so_dimm_ram', 'terms' => ['RAM', 'DDR', 'SO-DIMM', 'SODIMM', 'MHz', 'PC3', 'PC4']],
                ['key' => 'sata_hdd_caddy', 'terms' => []],
            ],
            'Laptop Speaker' => [
                ['key' => 'left_right_pair', 'terms' => ['Left', 'Right', 'Pair', 'Set', 'L&R', 'L+R']],
                ['key' => 'internal_speaker', 'terms' => []],
            ],
            'Laptop Casing & Touchpad' => [
                ['key' => 'touchpad_trackpad', 'terms' => ['Touchpad', 'Trackpad']],
                ['key' => 'shell_hinge_bezel', 'terms' => []],
            ],
            'Adapter & Charger' => [
                ['key' => 'usb_c_pd_adapter', 'terms' => ['USB-C', 'Type-C', ' PD']],
                ['key' => 'magnetic_slim_adapter', 'terms' => ['MagSafe', 'Magnetic', 'Surface', '15V', 'Slim', 'Square', 'Yellow']],
                ['key' => 'oem_barrel_adapter', 'terms' => []],
            ],
            'Tools, Consumables & Soldering' => [
                ['key' => 'screwdrivers_pry', 'terms' => ['Screwdriver', 'Pry', 'Spudger', 'Tweezer', 'Separator']],
                ['key' => 'soldering_bga', 'terms' => ['Solder', 'Flux', 'Hot Air', 'Rework', 'Mat']],
                ['key' => 'diagnostics_adhesives', 'terms' => []],
            ],
        ];
    }

    public static function subCategorySqlCase(bool $isPg): string
    {
        $op = $isPg ? 'ILIKE' : 'LIKE';
        $specsCast = $isPg ? "COALESCE(spare_part_listings.spec_options::text, '')" : "COALESCE(spare_part_listings.spec_options, '')";
        $t = 'spare_part_listings.title';
        $c = 'spare_part_listings.part_category';

        $likeAny = function (array $terms, bool $includeSpecs = false) use ($op, $t, $specsCast): string {
            $parts = [];
            foreach ($terms as $term) {
                $safe = str_replace("'", "''", $term);
                $parts[] = "{$t} {$op} '%{$safe}%'";
                if ($includeSpecs) {
                    $parts[] = "{$specsCast} {$op} '%{$safe}%'";
                }
            }
            return '(' . implode(' OR ', $parts) . ')';
        };

        $whenClauses = [];
        foreach (self::subCategoryMatchRules() as $catName => $rules) {
            $safeCat = str_replace("'", "''", $catName);
            foreach ($rules as $rule) {
                $conds = ["{$c} = '{$safeCat}'"];
                if (!empty($rule['terms'])) {
                    $conds[] = $likeAny($rule['terms'], !empty($rule['include_specs']));
                }
                if (!empty($rule['exclude_terms'])) {
                    $conds[] = 'NOT ' . $likeAny($rule['exclude_terms']);
                }
                $key = str_replace("'", "''", $rule['key']);
                $whenClauses[] = 'WHEN ' . implode(' AND ', $conds) . " THEN '{$key}'";
            }
        }

        return "(CASE\n            " . implode("\n            ", $whenClauses) . "\n            ELSE 'general'\n        END)";
    }

    public static function inferSubCategoryForListing(SparePartListing $listing): ?array
    {
        $rules = self::subCategoryMatchRules()[$listing->part_category] ?? null;
        if (!$rules) {
            return null;
        }

        $labelMap = [];
        foreach (self::directorySchema() as $rootDef) {
            if (isset($rootDef['categories'][$listing->part_category]['sub_categories'])) {
                $labelMap = $rootDef['categories'][$listing->part_category]['sub_categories'];
                break;
            }
        }

        $title = (string) ($listing->title ?? '');
        $specsText = is_string($listing->spec_options)
            ? $listing->spec_options
            : (json_encode($listing->spec_options ?? []) ?: '');

        $containsAny = static function (string $haystack, array $terms): bool {
            foreach ($terms as $term) {
                if ($term !== '' && stripos($haystack, $term) !== false) {
                    return true;
                }
            }
            return false;
        };

        foreach ($rules as $rule) {
            $haystack = !empty($rule['include_specs']) ? ($title . ' ' . $specsText) : $title;
            $matchesTerms = empty($rule['terms']) || $containsAny($haystack, $rule['terms']);
            $matchesExclude = !empty($rule['exclude_terms']) && $containsAny($title, $rule['exclude_terms']);
            if ($matchesTerms && !$matchesExclude) {
                $key = $rule['key'];
                return ['key' => $key, 'label' => $labelMap[$key] ?? $key];
            }
        }

        return null;
    }

    public static function buildDirectoryTree(string $deviceType, string $subCategoryCaseSql): array
    {
        $loadRawSubBrandRows = function () use ($deviceType, $subCategoryCaseSql) {
            $treeBase = SparePartListing::query()
                ->join('repair_shops', 'repair_shops.id', '=', 'spare_part_listings.shop_id')
                ->where('spare_part_listings.is_active', true)
                ->where('repair_shops.is_active', true);

            if ($deviceType === 'pc') {
                $treeBase->whereIn('spare_part_listings.part_category', SparePartController::PC_CATEGORIES);
            } elseif ($deviceType === 'mobile') {
                $treeBase->whereIn('spare_part_listings.part_category', SparePartController::MOBILE_CATEGORIES);
            } elseif ($deviceType === 'others') {
                $treeBase->whereIn('spare_part_listings.part_category', SparePartController::OTHER_CATEGORIES);
            }

            return $treeBase
                ->select(
                    'spare_part_listings.part_category',
                    DB::raw("{$subCategoryCaseSql} as sub_key"),
                    'spare_part_listings.brand',
                    DB::raw('COUNT(*) as total')
                )
                ->groupBy('spare_part_listings.part_category', DB::raw($subCategoryCaseSql), 'spare_part_listings.brand')
                ->orderBy('spare_part_listings.part_category')
                ->orderBy('spare_part_listings.brand')
                ->get();
        };

        $rawSubBrandRows = !app()->environment('testing')
            ? Cache::remember("meramot.sp_dir_tree.{$deviceType}", 300, $loadRawSubBrandRows)
            : $loadRawSubBrandRows();

        $categoryNodesByKey = self::groupDirectoryNodes($rawSubBrandRows);
        return self::assembleDirectoryTrees($categoryNodesByKey);
    }

    private static function groupDirectoryNodes($rawSubBrandRows): array
    {
        $genericBrands = ['PC / Laptop', 'PC Component', 'Universal', 'Generic', 'Other', 'Unknown'];
        $formatBrandsList = static function ($rows) use ($genericBrands): array {
            return collect($rows)->map(fn ($r) => [
                'name' => in_array((string) $r->brand, ['PC / Laptop', 'PC Component'], true) ? 'Universal' : (string) $r->brand,
                'count' => (int) $r->total,
                'is_generic' => in_array((string) $r->brand, $genericBrands, true),
            ])
                ->groupBy('name')
                ->map(fn ($grp, $bName) => [
                    'name' => $bName,
                    'count' => (int) $grp->sum('count'),
                    'is_generic' => in_array($bName, $genericBrands, true),
                ])
                ->sort(fn ($a, $b) => ($a['is_generic'] !== $b['is_generic'])
                    ? ($a['is_generic'] <=> $b['is_generic'])
                    : strcasecmp($a['name'], $b['name']))
                ->values()
                ->all();
        };

        $categoryNodesByKey = [];
        foreach ($rawSubBrandRows->groupBy('part_category') as $catName => $rows) {
            $subCounts = [];
            $subBrands = [];
            foreach ($rows->groupBy('sub_key') as $subKey => $subRows) {
                $sKey = (string) $subKey;
                $subCounts[$sKey] = (int) $subRows->sum('total');
                $subBrands[$sKey] = $formatBrandsList($subRows);
            }

            $categoryNodesByKey[(string) $catName] = [
                'name' => (string) $catName,
                'total' => (int) $rows->sum('total'),
                'brands' => $formatBrandsList($rows),
                'sub_counts' => $subCounts,
                'sub_brands' => $subBrands,
            ];
        }

        return $categoryNodesByKey;
    }

    private static function assembleDirectoryTrees(array $categoryNodesByKey): array
    {
        $directoryTree = [];
        $categoryBrandTree = [];
        $placedCategories = [];

        foreach (self::directorySchema() as $rootDef) {
            $rootCatNodes = [];
            $rootTotal = 0;
            foreach ($rootDef['categories'] as $catKey => $catMeta) {
                if (!isset($categoryNodesByKey[$catKey])) {
                    continue;
                }
                $placedCategories[$catKey] = true;
                $node = $categoryNodesByKey[$catKey];
                $rootTotal += $node['total'];

                $subNodes = [];
                foreach ($catMeta['sub_categories'] as $subKey => $subLabel) {
                    $subCount = (int) ($node['sub_counts'][$subKey] ?? 0);
                    if ($subCount > 0) {
                        $subNodes[] = [
                            'key' => $subKey,
                            'label' => $subLabel,
                            'count' => $subCount,
                            'brands' => $node['sub_brands'][$subKey] ?? [],
                        ];
                    }
                }

                $builtCat = [
                    'name' => $catKey,
                    'label' => $catMeta['label'],
                    'total' => $node['total'],
                    'sub_categories' => $subNodes,
                    'brands' => empty($subNodes) ? $node['brands'] : [],
                ];
                $rootCatNodes[] = $builtCat;
                $categoryBrandTree[] = $builtCat;
            }

            if (!empty($rootCatNodes)) {
                $directoryTree[] = [
                    'key' => $rootDef['key'],
                    'label' => $rootDef['label'],
                    'total' => $rootTotal,
                    'categories' => $rootCatNodes,
                ];
            }
        }

        $extraCatNodes = [];
        $extraTotal = 0;
        foreach ($categoryNodesByKey as $catKey => $node) {
            if (!isset($placedCategories[$catKey])) {
                $extraTotal += $node['total'];
                $builtExtra = ['name' => $catKey, 'label' => $catKey, 'total' => $node['total'], 'sub_categories' => [], 'brands' => $node['brands']];
                $extraCatNodes[] = $builtExtra;
                $categoryBrandTree[] = $builtExtra;
            }
        }
        if (!empty($extraCatNodes)) {
            $directoryTree[] = ['key' => 'custom', 'label' => 'Workshop Custom Parts', 'total' => $extraTotal, 'categories' => $extraCatNodes];
        }

        return [$directoryTree, $categoryBrandTree];
    }

    private static function matchesPlaceholderOrAccessory(string $title, string $rawCategory): bool
    {
        if (
            preg_match('/^QA\s/i', $title) === 1
            || preg_match('/\b(mobile_pos|mobile_erp|tablet_pos|tablet_erp|desktop_pos|desktop_erp|test\s+product|service\s+in\s+bd|repair\s+service)\b/i', $title) === 1
        ) {
            return true;
        }

        if (preg_match('/\b(laptop\s+stand|notebook\s+stand|desk\s+stand|tray\s+stand|folding\s+laptop\s+table|laptop\s+table|cooling\s+pad|cooler\s+pad|notepal|wind\s+pal|multi\s+core\s+x6|u\s+pal|rechargeable\s+fan|mini\s+fan|table\s+fan|desk\s+fan|stand\s+fan|usb\s+hub|docking\s+station|bose\s+mini|bose\s+soundlink|laptop\s+bag|backpack|sleeve|earbuds|neckband|smart\s*watch|power\s+bank|mouse|headphone|router)\b/i', $title) === 1) {
            return true;
        }

        return strcasecmp($rawCategory, 'Laptop Cooling Fan') === 0
            && preg_match('/\b(havit|fantech|redragon|gamdias|rapoo|cooler\s+master|deepcool|xtrike|aptech|blackcat|suntech|xtreme|logic\s+x1|a\.?tech|orico\s+nb15|wiwu\s+s400|nb339|n-191|phone\s+stand|fan\s+for\s+laptop\s+cooler)\b/i', $title) === 1;
    }

    private static function matchesFullComputerListing(string $title, string $rawCategory): bool
    {
        if (preg_match('/\b(core[\s-]*i[3579]|core\s+[357]\b|dual\s+core|core\s*2\s*duo|quad\s+core|ryzen\s*[3579]?|celeron|pentium|ultra\s+[579]\b|rtx\s*\d+|gtx\s*\d+|radeon|grafix|dedicated\s+gpu|mac\s*mini|macmini|mini\s+pc|compaq\s+cq|touch\s+screen|full\s+box|battery\s+\d+%|8\/256|16\/512|16\/256|512\/16|256\/16)\b/i', $title) === 1) {
            return true;
        }

        if (
            preg_match('/\b(\d+\s*gb\s+(?:ddr\d\w*\s+)?ram|ram\s+\d+\s*gb)\b/i', $title) === 1
            && preg_match('/\b(\d+\s*(gb|tb)\s*(ssd|hdd|nvme|storage)|(ssd|hdd|nvme|storage)\s+\d+\s*(gb|tb))\b/i', $title) === 1
        ) {
            return true;
        }

        return strcasecmp($rawCategory, 'SSD, RAM & Storage') === 0
            && preg_match('/\b(macbook|thinkpad|elitebook|probook|zbook|latitude|inspiron|vostro|xps|pavilion|spectre|envy|vivobook|zenbook|expertbook|legion|ideapad|yoga|surface\s+laptop|surface\s+pro)\b/i', $title) === 1;
    }

    private static function reclassifyMobileCategory(string $cat, string $cleanTitle): ?string
    {
        $mobileCats = ['Battery', 'Display & Touch', 'Charging Port & Flex', 'Backshell & Housing', 'Mobile Spare Parts'];
        if (!in_array($cat, $mobileCats, true)) {
            return null;
        }
        if (preg_match('/\b(backshell|back\s*shell|middle\s*frame|back\s*cover)\b/i', $cleanTitle) === 1
            && preg_match('/\b(display|lcd|oled|amoled|screen|touch|digitizer)\b/i', $cleanTitle) !== 1) {
            return 'Backshell & Housing';
        }
        if (preg_match('/\b(sim\s*tray|sim\s*card\s*tray|sim\s*holder)\b/i', $cleanTitle) === 1
            && preg_match('/\b(display|lcd|screen|backshell|housing|flex)\b/i', $cleanTitle) !== 1) {
            return 'SIM Tray & Small Parts';
        }
        if (preg_match('/\bcharging\s*(?:logic|port\s*flex|flex|sub\s*board)\b/i', $cleanTitle) === 1
            && preg_match('/\bbattery\b/i', $cleanTitle) !== 1) {
            return 'Charging Port & Flex';
        }
        return null;
    }

    private static function reclassifyLegacyCatchAll(string $cleanTitle): string
    {
        $patterns = [
            '/\b(dc\s+port|dc\s+power\s+jack|charging\s+port\s+dc|power\s+jack|lvds|display\s+cable|motherboard|mainboard|camera|webcam|hdd\s+connector|power\s+cable|power\s+cord)\b/i' => 'PC Display, Cable & Board',
            '/\b(ssd|nvme|m\.2|hdd|hard\s+disk|hard\s+drive|sata|ddr[2345]|so-?dimm|ram|caddy|enclosure)\b/i' => 'SSD, RAM & Storage',
            '/\b(battery|cell|b21n\d+|b31n\d+|c31n\d+|pa50\d+|00hw\d+|01av\d+|g3hta\d+|satellite\s+a200)\b/i' => 'Laptop Battery',
            '/\b(keyboard|backlight)\b/i' => 'Laptop Keyboard',
            '/\b(fan|cooler|heatsink)\b/i' => 'Laptop Cooling Fan',
            '/\b(speaker)\b/i' => 'Laptop Speaker',
            '/\b(casing|hinge|touchpad|trackpad|palmrest|bezel|bottom\s+case)\b/i' => 'Laptop Casing & Touchpad',
            '/\b(display|lcd|oled|amoled|digitizer)\b/i' => 'Display & Touch',
            '/\b(adapter|charger|magsafe)\b/i' => 'Adapter & Charger',
        ];
        foreach ($patterns as $regex => $catName) {
            if (preg_match($regex, $cleanTitle) === 1) {
                return $catName;
            }
        }
        return 'PC Display, Cable & Board';
    }

    private static function resolveToolFallbackImage(string $cleanTitle): string
    {
        $map = [
            '/\b(hot\s*air|rework|861dw)\b/i' => '/images/spare-parts/clean/tool-hot-air-station.webp',
            '/\bflux\b/i' => '/images/spare-parts/clean/tool-solder-flux.webp',
            '/\b(solder\s*wire|rosin\s*core)\b/i' => '/images/spare-parts/clean/tool-solder-wire.webp',
            '/\bmultimeter\b/i' => '/images/spare-parts/clean/tool-multimeter.webp',
            '/\b(b-?7000|adhesive|glue)\b/i' => '/images/spare-parts/clean/tool-b7000-adhesive.webp',
            '/\b(spudger|pry|opening)\b/i' => '/images/spare-parts/clean/tool-pry-spudger-set.webp',
            '/\b(separator|heating|s-918e)\b/i' => '/images/spare-parts/clean/tool-screen-separator.webp',
            '/\b(tweezer|tweezers)\b/i' => '/images/spare-parts/clean/tool-precision-tweezers.webp',
            '/\b(silicone|repair\s*mat|s-160)\b/i' => '/images/spare-parts/clean/tool-silicone-repair-mat.webp',
            '/\b(tape|300lse)\b/i' => '/images/spare-parts/clean/tool-mounting-tape.webp',
        ];
        foreach ($map as $regex => $img) {
            if (preg_match($regex, $cleanTitle) === 1) {
                return $img;
            }
        }
        return '/images/spare-parts/clean/tool-screwdriver-kit.webp';
    }

    private static function resolvePcBoardFallbackImage(string $cleanTitle): string
    {
        if (preg_match('/\b(dc|jack|charging\s+port|power\s+port|power\s+socket)\b/i', $cleanTitle) === 1) {
            return '/images/spare-parts/clean/laptop-dc-jack-cable.webp';
        }
        if (preg_match('/\b(cable|lvds|edp|ribbon|flex|connector)\b/i', $cleanTitle) === 1) {
            return '/images/spare-parts/clean/laptop-lvds-cable.webp';
        }
        if (preg_match('/\b(motherboard|mainboard|logic\s+board)\b/i', $cleanTitle) === 1) {
            return '/images/spare-parts/clean/laptop-motherboard.webp';
        }
        return '/images/spare-parts/clean/laptop-lcd-panel.webp';
    }

    private static function isGenericPlaceholderFilename(string $base, string $cleanTitle): bool
    {
        return str_contains($base, 'brandlogo')
            || str_contains($base, 'placeholder')
            || str_contains($base, 'products-frame')
            || preg_match('/^untitled-design/i', $base) === 1
            || preg_match('/^download\./i', $base) === 1
            || str_contains($base, 'no-image')
            || (str_contains($base, 's21-fe-5g-display') && stripos($cleanTitle, 'S21 FE') === false);
    }

    private static function hasConflictingBrandFilename(string $base, string $cleanTitle, string $brand): bool
    {
        $inferredBrand = strtolower(trim(self::inferBrand($cleanTitle, $brand)));
        $exclusiveBrands = [
            'apple', 'samsung', 'xiaomi', 'oppo', 'vivo', 'realme', 'oneplus',
            'huawei', 'google', 'motorola', 'nothing', 'sony',
            'hp', 'dell', 'lenovo', 'asus', 'acer', 'msi', 'microsoft', 'toshiba', 'fujitsu',
        ];
        foreach ($exclusiveBrands as $otherBrand) {
            if ($otherBrand === $inferredBrand) {
                continue;
            }
            if (preg_match('/(?:^|[-_])' . preg_quote($otherBrand, '/') . '(?:[-_.]|$)/i', $base) === 1) {
                $brandMentionsTitle = stripos($cleanTitle, $otherBrand) !== false
                    || ($otherBrand === 'apple' && (stripos($cleanTitle, 'iphone') !== false || stripos($cleanTitle, 'macbook') !== false || stripos($cleanTitle, 'ipad') !== false))
                    || ($otherBrand === 'xiaomi' && (stripos($cleanTitle, 'redmi') !== false || stripos($cleanTitle, 'poco') !== false))
                    || ($otherBrand === 'google' && stripos($cleanTitle, 'pixel') !== false)
                    || ($otherBrand === 'hp' && (stripos($cleanTitle, 'compaq') !== false || stripos($cleanTitle, 'elitebook') !== false || stripos($cleanTitle, 'probook') !== false || stripos($cleanTitle, 'pavilion') !== false));
                if (!$brandMentionsTitle) {
                    return true;
                }
            }
        }
        return false;
    }

    private static function hasConflictingComponentFilename(string $base, string $cleanTitle): bool
    {
        if (str_contains($base, 'backshell')
            && preg_match('/\b(backshell|back\s*shell|back\s*glass|housing|middle\s*frame|back\s*cover|frame)\b/i', $cleanTitle) !== 1) {
            return true;
        }
        if (preg_match('/(?:^|[-_])display(?:[-_.]|$)/i', $base) === 1
            && preg_match('/\bbattery\b/i', $cleanTitle) === 1
            && preg_match('/\b(display|lcd|oled|amoled|screen|touch|digitizer)\b/i', $cleanTitle) !== 1) {
            return true;
        }
        return str_contains($base, 'sim-tray') && stripos($cleanTitle, 'sim') === false;
    }

    private static function brandRegexPatterns(): array
    {
        return [
            'Sunon' => '/\bsunon\b/i',
            'Delta' => '/\bdelta\b/i',
            'Forcecon' => '/\bforcecon\b/i',
            'ADDA' => '/\badda\b/i',
            'Toshiba' => '/\b(toshiba|dynabook|pa50\d+)\b/i',
            'Sony' => '/\bsony\b/i',
            'Fujitsu' => '/\b(fujitsu|ah544|fpcbp\d+)\b/i',
            'Gigabyte' => '/\bgigabyte\b/i',
            'Samsung' => '/\bsamsung\b/i',
            'Apple' => '/\b(apple|macbook|magsafe|iphone|ipad|a1[23479]\d{2})\b/i',
            'Asus' => '/\b(asus|rog|zenbook|vivobook|expertbook|b21n\d+|b31n\d+|c21n\d+|c31n\d+|a32n\d+)\b/i',
            'Dell' => '/\b(dell|inspiron|latitude|vostro|xps|alienware|33ydh|wdxor|f3ygt|4gvmp|3hwpp|3dddg|trhff|m5y0x|t54fj|0chnhw)\b/i',
            'HP' => '/\b(hp|pavilion|elitebook|probook|envy|spectre|compaq|hstnn-|tpn-|mm02xl|pl02xl|sd03xl|ss03xl|tf03xl|tt03xl|vr03xl|sp04xl|cm03xl|bt04xl|sn03xl|st03xl|jc04|oa04|ri04|vi04)\b/i',
            'Lenovo' => '/\b(lenovo|thinkpad|ideapad|legion|yoga|00hw\d+|01av\d+|45n\d+|l20[a-z]\d+)\b/i',
            'Acer' => '/\b(acer|aspire|nitro|predator|swift|al14a\d+|ac14b\w+|ap18e\w+)\b/i',
            'MSI' => '/\bmsi\b/i',
            'Microsoft' => '/\b(microsoft|surface|g3hta\d+)\b/i',
            'Clevo' => '/\b(clevo|hasee)\b/i',
            'Avita' => '/\bavita\b/i',
            'Maibenben' => '/\bmaibenben\b/i',
            'Thunderobot' => '/\bthunderobot\b/i',
            'NEC' => '/\bnec\b/i',
            'Getac' => '/\b(getac|mitac)\b/i',
            'Razer' => '/\brazer\b/i',
            'Logitech' => '/\blogitech\b/i',
            'Corsair' => '/\bcorsair\b/i',
            'Kingston' => '/\bkingston\b/i',
            'Crucial' => '/\bcrucial\b/i',
            'WD' => '/\b(wd|western\s+digital)\b/i',
            'Seagate' => '/\bseagate\b/i',
            'Transcend' => '/\btranscend\b/i',
            'Adata' => '/\badata\b/i',
            'Orico' => '/\borico\b/i',
            'SK Hynix' => '/\b(sk\s*hynix|skhynix)\b/i',
            'Netac' => '/\bnetac\b/i',
            'SemsoTai' => '/\bsems?o?tai\b/i',
            'OCPC' => '/\bocpc\b/i',
            'KingSpec' => '/\bkingspec\b/i',
            'G.Skill' => '/\bg\.?\s*skill\b/i',
            'Patriot' => '/\bpatriot\b/i',
            'TeamGroup' => '/\b(team\s*elite|teamgroup|team\s+group)\b/i',
            'Apacer' => '/\bapacer\b/i',
            'PNY' => '/\bpny\b/i',
            'Warrior' => '/\bwarrior\b/i',
            'SanDisk' => '/\bsandisk\b/i',
            'Lexar' => '/\blexar\b/i',
            'Hikvision' => '/\bhikvision\b/i',
            'Baseus' => '/\bbaseus\b/i',
            'Ugreen' => '/\bugreen\b/i',
            'Anker' => '/\banker\b/i',
            'HTC' => '/\bhtc\b/i',
            'BlackBerry' => '/\bblackberry\b/i',
            'Xiaomi' => '/\b(xiaomi|redmi|poco|mi\s+|mijia)\b/i',
            'Oppo' => '/\boppo\b/i',
            'Vivo' => '/\bvivo\b/i',
            'Realme' => '/\brealme\b/i',
            'OnePlus' => '/\b(oneplus|one\s+plus)\b/i',
            'Google' => '/\b(google|pixel)\b/i',
            'Motorola' => '/\b(motorola|moto\s+)\b/i',
            'Huawei' => '/\bhuawei\b/i',
            'Nokia' => '/\bnokia\b/i',
            'Infinix' => '/\binfinix\b/i',
            'Tecno' => '/\btecno\b/i',
            'Itel' => '/\bitel\b/i',
            'Nothing' => '/\bnothing\b/i',
            'Walton' => '/\bwalton\b/i',
            'Symphony' => '/\bsymphony\b/i',
            'ZTE' => '/\bzte\b/i',
            'Meizu' => '/\bmeizu\b/i',
            'LG' => '/\blg\b/i',
            'Honor' => '/\bhonor\b/i',
            'Kaisi' => '/\bkaisi\b/i',
            'Mechanic' => '/\bmechanic\b/i',
            'Quick' => '/\bquick\b/i',
            'UNI-T' => '/\buni-?t\b/i',
            'Relife' => '/\brelife\b/i',
            'Sunshine' => '/\bsunshine\b/i',
            'Zhanlida' => '/\bzhanlida\b/i',
        ];
    }
}
