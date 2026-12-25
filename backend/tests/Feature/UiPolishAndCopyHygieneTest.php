<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UiPolishAndCopyHygieneTest extends TestCase
{
    use RefreshDatabase;

    private const BKASH_GATEWAY_SHA256 = '4da52b4c4dadb75f9c063f54f06ec6ee387903da925734f93a5cfab0f8a54888';

    private const FORBIDDEN_META_COPY = [
        'Live Estimates',
        'Live Listings',
        'Gemini Hydrogen',
        'Match with AI',
        'Direct real-time coordination',
    ];

    private function stripInlineScripts(string $html): string
    {
        $stripped = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html) ?? $html;
        $stripped = preg_replace('/\sx-(?:data|init)="[^"]*"/is', '', $stripped) ?? $stripped;
        return preg_replace("/\\sx-(?:data|init)='[^']*'/is", '', $stripped) ?? $stripped;
    }

    private function assertNoForbiddenCopy(string $html, string $context): void
    {
        $visible = $this->stripInlineScripts($html);
        foreach (self::FORBIDDEN_META_COPY as $phrase) {
            $this->assertStringNotContainsString(
                $phrase,
                $visible,
                "Forbidden meta/copy phrase '{$phrase}' found in {$context}."
            );
        }
    }

    /** @test */
    public function bkash_gateway_replica_remains_locked_and_untouched(): void
    {
        $path = base_path('../frontend/views/checkout/bkash-gateway.blade.php');
        $this->assertFileExists($path);

        $this->assertSame(
            self::BKASH_GATEWAY_SHA256,
            strtolower((string) hash_file('sha256', $path)),
            'bkash-gateway.blade.php must remain untouched (1:1 bKash gateway replica).'
        );

        $contents = (string) file_get_contents($path);
        $this->assertStringContainsString('--bkash-pink: #E2136E', $contents);
        $this->assertStringContainsString('bk-shell', $contents);
        $this->assertStringContainsString('bk-merchant', $contents);
        $this->assertStringContainsString('bk-body', $contents);
    }

    /** @test */
    public function app_layout_does_not_contain_broken_dark_input_contrast_rule(): void
    {
        $layoutPath = base_path('../frontend/views/layouts/app.blade.php');
        $shellCssPath = base_path('../frontend/src/styles/app-shell.css');
        $this->assertFileExists($layoutPath);
        $this->assertFileExists($shellCssPath);

        $contents = (string) file_get_contents($layoutPath);
        $shellCss = (string) file_get_contents($shellCssPath);

        foreach (['layouts/app.blade.php' => $contents, 'styles/app-shell.css' => $shellCss] as $label => $source) {
            $this->assertDoesNotMatchRegularExpression(
                '/\.dark\s+input\[class\*="bg-\[#f"[\s\S]{0,200}color:\s*#163625/i',
                $source,
                "{$label} must not apply #163625 text color to dark-surfaced bg-[#f*] inputs."
            );
        }

        // Preserved palette foundations (externalized into app-shell.css + frame-0 theme init in app.blade.php)
        $this->assertStringContainsString('#E4FCD5', $shellCss);
        $this->assertStringContainsString('#0f1512', $shellCss);
        $this->assertStringContainsString('#0f1512', $contents);
        $this->assertStringContainsString('/styles/app-shell.css', $contents);
    }

    /** @test */
    public function compiled_css_and_dist_css_have_identical_sha256_hashes(): void
    {
        $compiledPath = base_path('../frontend/src/styles/compiled.css');
        $distPath = base_path('../frontend/public/dist/styles.css');

        $this->assertFileExists($compiledPath);
        $compiledCss = (string) file_get_contents($compiledPath);
        $this->assertStringContainsString('.meramot-panel', $compiledCss);
        $this->assertStringContainsString('--accent-foreground', $compiledCss);

        // frontend/public/dist/ is gitignored in clean CI checkouts unless build:css ran;
        // enforce SHA-256 parity whenever dist/styles.css exists locally or in Docker builds.
        if (file_exists($distPath)) {
            $this->assertSame(
                strtolower((string) hash_file('sha256', $compiledPath)),
                strtolower((string) hash_file('sha256', $distPath)),
                'frontend/src/styles/compiled.css and frontend/public/dist/styles.css must have identical SHA-256 hashes.'
            );
        }
    }

    /** @test */
    public function main_css_includes_pastel_opacity_dark_mode_safeguards(): void
    {
        $mainCssPath = base_path('../frontend/src/styles/main.css');
        $this->assertFileExists($mainCssPath);

        $contents = (string) file_get_contents($mainCssPath);
        foreach ([
            '.dark .text-red-950',
            '.dark .bg-red-50\/90',
            '.dark .bg-amber-50\/75',
            '.dark .bg-emerald-50\/60',
        ] as $selector) {
            $this->assertStringContainsString(
                $selector,
                $contents,
                "main.css must define {$selector} dark-mode safeguard."
            );
        }
    }

    /** @test */
    public function core_public_routes_render_cleanly_with_compiled_css_preserved_tokens_and_clean_copy(): void
    {
        $routesWithBottomNav = [
            '/',
            '/shops',
            '/spare-parts',
            '/packages/catalog',
            '/about',
            '/delivery/login',
            '/support',
        ];

        $routesWithoutBottomNav = [
            '/login',
            '/register',
            '/ai-consultant/chat',
        ];

        $shellCss = (string) file_get_contents(base_path('../frontend/src/styles/app-shell.css'));
        $this->assertStringContainsString('#E4FCD5', $shellCss, 'Externalized app-shell.css must preserve light canvas token #E4FCD5');
        $this->assertStringContainsString('#0f1512', $shellCss, 'Externalized app-shell.css must preserve dark foundation token #0f1512');

        foreach ($routesWithBottomNav as $uri) {
            $html = $this->get($uri)->assertStatus(200)->getContent();

            $this->assertStringContainsString('compiled.css', $html, "Missing compiled.css on {$uri}");
            $this->assertStringContainsString('app-shell.css', $html, "Missing app-shell.css on {$uri}");
            $this->assertStringContainsString('#0f1512', $html, "Missing dark foundation token #0f1512 on {$uri}");
            $this->assertStringContainsString('id="meramot-theme-color"', $html, "Missing meramot-theme-color on {$uri}");
            $this->assertStringContainsString('id="meramot-mobile-bottom-nav"', $html, "Missing meramot-mobile-bottom-nav on {$uri}");
            $this->assertNoForbiddenCopy($html, $uri);
        }

        foreach ($routesWithoutBottomNav as $uri) {
            $html = $this->get($uri)->assertStatus(200)->getContent();

            $this->assertStringContainsString('compiled.css', $html, "Missing compiled.css on {$uri}");
            $this->assertStringContainsString('app-shell.css', $html, "Missing app-shell.css on {$uri}");
            $this->assertStringContainsString('#0f1512', $html, "Missing dark foundation token #0f1512 on {$uri}");
            $this->assertStringContainsString('id="meramot-theme-color"', $html, "Missing meramot-theme-color on {$uri}");
            $this->assertStringNotContainsString('id="meramot-mobile-bottom-nav"', $html, "Unexpected meramot-mobile-bottom-nav on {$uri}");
            $this->assertNoForbiddenCopy($html, $uri);
        }
    }

    /** @test */
    public function authenticated_customer_pages_preserve_copy_hygiene_and_layout_tokens(): void
    {
        $customer = tap(new User(), fn (User $u) => $u->forceFill([
            'name' => 'UI Hygiene Customer',
            'email' => 'ui.hygiene.customer@example.org',
            'password' => Hash::make('Password123!'),
            'role' => 'customer',
            'is_email_verified' => true,
            'is_active' => true,
            'status' => 'active',
        ])->save());

        foreach (['/support', '/requests', '/profile', '/notifications'] as $uri) {
            $html = $this->actingAs($customer)
                ->get($uri)
                ->assertStatus(200)
                ->getContent();

            $this->assertStringContainsString('compiled.css', $html, "Missing compiled.css on {$uri}");
            $this->assertStringContainsString('id="meramot-theme-color"', $html, "Missing meramot-theme-color on {$uri}");
            $this->assertNoForbiddenCopy($html, "auth:{$uri}");
        }
    }

    /** @test */
    public function console_design_system_shop_tiles_neon_dark_mode_and_motion_script_are_wired(): void
    {
        $compiledCss = (string) file_get_contents(base_path('../frontend/src/styles/compiled.css'));
        $this->assertStringContainsString('.meramot-shop-tile', $compiledCss);
        $this->assertStringContainsString('.meramot-console-tile', $compiledCss);
        $this->assertStringContainsString('.meramot-panel:focus-within', $compiledCss);
        $this->assertStringContainsString('#39ff7a', strtolower($compiledCss));

        $jsResp = $this->get('/js/console-motion.js')->assertStatus(200);
        $this->assertStringContainsString('MeramotConsoleMotion', $jsResp->getContent());

        foreach (['/', '/shops'] as $uri) {
            $html = $this->get($uri)->assertStatus(200)->getContent();
            $this->assertStringContainsString('/js/console-motion.js', $html, "Missing console-motion.js on {$uri}");
            $this->assertStringContainsString('--tile-border-idle', $html, "Missing console tile tokens on {$uri}");
            $this->assertStringContainsString('relative z-[80]', $html, "Header must elevate above main stacking contexts on {$uri}");
        }

        // Home and Explore render PS5-style .meramot-shop-tile cards when shops exist or layout CSS is present
        $this->assertStringContainsString('meramot-shop-tile', (string) file_get_contents(base_path('../frontend/views/home.blade.php')));
        $this->assertStringContainsString('meramot-shop-tile', (string) file_get_contents(base_path('../frontend/views/shops/explore.blade.php')));
    }
}
