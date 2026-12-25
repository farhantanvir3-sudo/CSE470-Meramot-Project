<?php

namespace Tests\Unit;

use App\Models\SparePartListing;
use App\Services\SparePartCatalogClassifier;
use Tests\TestCase;

class SparePartCatalogClassifierTest extends TestCase
{
    public function test_canonicalize_group_key_strips_marketing_prefixes_and_bd_suffixes_and_matches_model_delegator(): void
    {
        $cases = [
            ['Original iPhone 13 OLED Display Price in Bangladesh', 'iphone-13-oled-display'],
            ['Genuine Samsung A52 Battery In BD', 'samsung-a52-battery'],
            ['100% Original Lenovo 00HW022 Battery In Bangladesh', 'lenovo-00hw022-battery'],
            ['Replacement HP Pavilion Keyboard', 'hp-pavilion-keyboard'],
        ];

        foreach ($cases as [$raw, $expected]) {
            $actual = SparePartCatalogClassifier::canonicalizeGroupKey($raw);
            $this->assertSame($expected, $actual);
            $this->assertSame($actual, SparePartListing::canonicalizeGroupKey($raw));
        }
    }

    public function test_clean_title_fixes_typos_strips_noise_and_appends_missing_category_nouns(): void
    {
        $this->assertSame(
            'Dell Inspiron Motherboard',
            SparePartCatalogClassifier::cleanTitle('Buy Dell Inspiron mohterboard Price in Bangladesh')
        );
        $this->assertSame(
            '00HW022 Lenovo ThinkPad Battery',
            SparePartCatalogClassifier::cleanTitle('00hw022 Lenovo ThinkPad batter laptopbd.net laptopbd')
        );
        $this->assertSame(
            'HP ProBook 450 G5 Laptop Battery',
            SparePartCatalogClassifier::cleanTitle('HP ProBook 450 G5 laptops', 'Laptop Battery')
        );
        $this->assertSame(
            'iPhone 14 Pro Camera Glass Lens',
            SparePartCatalogClassifier::cleanTitle('iPhone 14 Pro', 'Camera & Lens')
        );
        $this->assertSame(
            'Asus VivoBook X515 Laptop Speaker',
            SparePartCatalogClassifier::cleanTitle('Asus VivoBook X515', 'Laptop Speaker')
        );
        $this->assertSame(
            'Acer Nitro 5 Laptop Cooling Fan',
            SparePartCatalogClassifier::cleanTitle('Acer Nitro 5', 'Laptop Cooling Fan')
        );

        $sample = 'Buy HP keybaord duble fan in bd';
        $this->assertSame(
            SparePartCatalogClassifier::cleanTitle($sample),
            SparePartListing::cleanCatalogTitle($sample)
        );
    }

    public function test_whole_device_and_invalid_seed_item_detection_matches_model_delegator(): void
    {
        $rejected = [
            ['', 'Display & Touch', 1500.0],
            ['iPhone 13 OLED Display', 'Display & Touch', 5.0],
            ['QA Test Product Display', 'Display & Touch', 1500.0],
            ['Folding Laptop Table Stand', 'PC & Laptop Parts', 1200.0],
            ['HP EliteBook 840 G6 Core i5 8GB RAM 256GB SSD', 'SSD, RAM & Storage', 42000.0],
            ['MacBook Pro 16/512 Full Box', 'PC & Laptop Parts', 95000.0],
            ['Havit RGB Laptop Cooling Pad', 'Laptop Cooling Fan', 1800.0],
        ];

        foreach ($rejected as [$title, $cat, $price]) {
            $this->assertTrue(
                SparePartCatalogClassifier::isWholeDeviceOrInvalidSeedItem($title, $cat, $price),
                "Expected rejected seed item: {$title}"
            );
            $this->assertTrue(
                SparePartListing::isWholeDeviceOrInvalidSeedItem($title, $cat, $price)
            );
        }

        $accepted = [
            ['iPhone 13 OLED Display Assembly', 'Mobile Spare Parts', 6500.0],
            ['Lenovo ThinkPad 00HW022 Battery', 'PC & Laptop Parts', 3200.0],
            ['HP ProBook 450 G6 Motherboard', 'PC & Laptop Parts', 14500.0],
            ['B-7000 Adhesive Glue 110ml', 'Accessories & Chargers', 350.0],
        ];

        foreach ($accepted as [$title, $cat, $price]) {
            $this->assertFalse(
                SparePartCatalogClassifier::isWholeDeviceOrInvalidSeedItem($title, $cat, $price),
                "Expected accepted spare part: {$title}"
            );
            $this->assertFalse(
                SparePartListing::isWholeDeviceOrInvalidSeedItem($title, $cat, $price)
            );
        }
    }

    public function test_normalize_category_routes_tools_misfiled_items_and_legacy_categories(): void
    {
        $cases = [
            ['Accessories & Chargers', 'Mechanic Precision Screwdriver Kit', 'Tools, Consumables & Soldering'],
            ['SSD, RAM & Storage', 'Dell Latitude 5490 Motherboard', 'PC Display, Cable & Board'],
            ['Display & Touch', 'Samsung A52 Loudspeaker Module', 'SIM Tray & Small Parts'],
            ['Display & Touch', 'Xiaomi Redmi Note 11 Battery 5000mAh', 'Battery'],
            ['Mobile Spare Parts', 'Samsung S22 Backshell Back Cover', 'Backshell & Housing'],
            ['Mobile Spare Parts', 'iPhone 12 SIM Card Tray Holder', 'SIM Tray & Small Parts'],
            ['Mobile Spare Parts', 'Redmi Note 10 Charging Port Flex Board', 'Charging Port & Flex'],
            ['PC & Laptop Parts', 'Samsung 980 NVMe M.2 SSD 500GB', 'SSD, RAM & Storage'],
            ['PC & Laptop Parts', 'HP 65W USB-C Type-C Adapter Charger', 'Adapter & Charger'],
        ];

        foreach ($cases as [$rawCat, $title, $expected]) {
            $actual = SparePartCatalogClassifier::normalizeCategory($rawCat, $title);
            $this->assertSame($expected, $actual);
            $this->assertSame($actual, SparePartListing::normalizePartCategory($rawCat, $title));
        }
    }

    public function test_infer_brand_extracts_hardware_and_oem_code_brands(): void
    {
        $cases = [
            ['Galaxy S23 Display', 'Samsung', 'Samsung'],
            ['00HW022 ThinkPad X1 Carbon Battery', 'PC / Laptop', 'Lenovo'],
            ['33YDH Inspiron 15 Gaming Battery', 'Generic', 'Dell'],
            ['TF03XL Pavilion 15 Battery', '', 'HP'],
            ['Redmi Note 12 Pro AMOLED Screen', 'Unknown', 'Xiaomi'],
            ['Google Pixel 7 OLED Display', 'Other', 'Google'],
            ['iPhone 14 Pro Max Charging Flex', '', 'Apple'],
            ['Universal 20-in-1 Spudger Pry Bar', '', 'Universal'],
        ];

        foreach ($cases as [$title, $current, $expected]) {
            $actual = SparePartCatalogClassifier::inferBrand($title, $current);
            $this->assertSame($expected, $actual);
            $this->assertSame($actual, SparePartListing::inferSpecificBrandFromTitle($title, $current));
        }
    }

    public function test_is_mismatched_or_invalid_image_url_catches_placeholders_and_brand_or_component_mismatches(): void
    {
        // Invalid paths, missing files, generic placeholders
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl('', 'Battery', 'iPhone 13 Battery', 'Apple'));
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl('javascript:alert(1)', 'Battery', 'iPhone 13 Battery', 'Apple'));
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl('/images/spare-parts/clean/does-not-exist.webp', 'Battery', 'iPhone 13 Battery', 'Apple'));
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl('https://cdn.example.com/brandlogo.png', 'Display & Touch', 'iPhone 13 Display', 'Apple'));
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl('https://cdn.example.com/placeholder-img.jpg', 'Display & Touch', 'iPhone 13 Display', 'Apple'));

        // Cross-brand mismatch
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl(
            'https://cdn.example.com/samsung-battery-cell.jpg',
            'Battery',
            'iPhone 13 Battery',
            'Apple'
        ));

        // Component mismatch
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl(
            'https://cdn.example.com/iphone-13-backshell.jpg',
            'Display & Touch',
            'iPhone 13 OLED Display',
            'Apple'
        ));
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl(
            'https://cdn.example.com/iphone-13-display.jpg',
            'Battery',
            'iPhone 13 Battery',
            'Apple'
        ));
        $this->assertTrue(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl(
            'https://cdn.example.com/iphone-sim-tray.jpg',
            'Charging Port & Flex',
            'iPhone 13 Charging Flex',
            'Apple'
        ));

        // Valid external URL & valid local fallback image
        $validExternal = 'https://cdn.example.com/apple-iphone-13-oled-screen.webp';
        $this->assertFalse(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl($validExternal, 'Display & Touch', 'iPhone 13 OLED Display', 'Apple'));
        $this->assertSame(
            SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl($validExternal, 'Display & Touch', 'iPhone 13 OLED Display', 'Apple'),
            SparePartListing::isMismatchedOrInvalidImageUrl($validExternal, 'Display & Touch', 'iPhone 13 OLED Display', 'Apple')
        );

        $fallback = SparePartCatalogClassifier::fallbackImage('Laptop Battery', 'Lenovo ThinkPad Battery', 'Lenovo');
        $this->assertSame($fallback, SparePartListing::resolveCategoryFallbackImage('Laptop Battery', 'Lenovo ThinkPad Battery', 'Lenovo'));
        $this->assertFalse(SparePartCatalogClassifier::isMismatchedOrInvalidImageUrl($fallback, 'Laptop Battery', 'Lenovo ThinkPad Battery', 'Lenovo'));
    }

    public function test_infer_sub_category_for_listing_classifies_specs_and_part_variants(): void
    {
        $amoledBySpec = new SparePartListing([
            'part_category' => 'Display & Touch',
            'title' => 'Samsung Galaxy A52 Display',
            'spec_options' => [['name' => 'Original Super AMOLED', 'price' => 4500]],
        ]);
        $this->assertSame('amoled_oled', SparePartCatalogClassifier::inferSubCategoryForListing($amoledBySpec)['key'] ?? null);

        $nvme = new SparePartListing([
            'part_category' => 'SSD, RAM & Storage',
            'title' => 'Kingston NV2 500GB M.2 NVMe SSD',
        ]);
        $this->assertSame('nvme_ssd', SparePartCatalogClassifier::inferSubCategoryForListing($nvme)['key'] ?? null);

        $ram = new SparePartListing([
            'part_category' => 'SSD, RAM & Storage',
            'title' => 'Crucial 8GB DDR4 3200MHz SO-DIMM RAM',
        ]);
        $this->assertSame('so_dimm_ram', SparePartCatalogClassifier::inferSubCategoryForListing($ram)['key'] ?? null);

        $usbc = new SparePartListing([
            'part_category' => 'Adapter & Charger',
            'title' => 'Dell 65W USB-C PD Fast Charger',
        ]);
        $this->assertSame('usb_c_pd_adapter', SparePartCatalogClassifier::inferSubCategoryForListing($usbc)['key'] ?? null);

        $unknown = new SparePartListing([
            'part_category' => 'Unlisted Custom Category',
            'title' => 'Custom Bracket',
        ]);
        $this->assertNull(SparePartCatalogClassifier::inferSubCategoryForListing($unknown));
    }
}
