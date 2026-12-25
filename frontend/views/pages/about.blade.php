@extends('layouts.app')

@section('title', 'About Meramot | Electronics Repair & Genuine Spare Parts Architecture')

@section('content')
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Instrument+Serif:ital@0;1&display=swap">

<style>
    .about-serif {
        font-family: 'Instrument Serif', Georgia, serif;
        letter-spacing: -0.015em;
    }
    .about-mono {
        font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace;
        letter-spacing: 0.06em;
    }
    .about-plate {
        position: relative;
        background-color: var(--mint-100);
        border: 1px solid var(--border);
    }
    .about-plate-img {
        transition: transform 0.7s cubic-bezier(0.22, 1, 0.36, 1);
    }
    .about-plate:hover .about-plate-img {
        transform: scale(1.02);
    }
    .about-colophon-grid {
        background-image:
            linear-gradient(to right, rgba(181, 228, 168, 0.08) 1px, transparent 1px),
            linear-gradient(to bottom, rgba(181, 228, 168, 0.08) 1px, transparent 1px);
        background-size: 32px 32px;
    }
</style>

<div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8 py-8 md:py-12 space-y-16 md:space-y-24">

    {{-- ===================================================================== --}}
    {{-- CHAPTER 01 · EDITORIAL MASTHEAD & ASYMMETRIC HERO SPREAD              --}}
    {{-- ===================================================================== --}}
    <section aria-labelledby="about-hero-heading" class="space-y-8">
        <!-- Print-style Issue Masthead Rule -->
        <div class="flex flex-wrap items-center justify-between gap-2 pb-3 border-b border-[var(--border)] text-[10px] sm:text-[11px] uppercase text-[var(--muted-foreground)] about-mono">
            <span>MERAMOT / মেরামত — PLATFORM ARCHITECTURE DOSSIER</span>
            <span>23.7806° N, 90.4070° E · BANGLADESH</span>
        </div>

        <!-- Asymmetric 7 / 5 Hero Grid -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-end">
            <div class="lg:col-span-7 space-y-6">
                <p class="about-mono text-[11px] uppercase text-[var(--accent-dark)] font-semibold">
                    01 / ACCOUNTABLE INTERMEDIATION
                </p>
                <h1 id="about-hero-heading" class="text-4xl sm:text-5xl lg:text-[3.6rem] font-bold text-[var(--foreground)] leading-[1.03]">
                    A Trusted Intermediary
                    <span class="block about-serif italic font-normal text-[var(--accent-dark)] mt-1 text-[2.6rem] sm:text-[3.4rem] lg:text-[4.15rem] leading-[0.98]">
                        between broken hardware &amp; honest craft.
                    </span>
                </h1>
                <p class="text-sm sm:text-base text-[var(--muted-foreground)] leading-relaxed max-w-2xl">
                    Electronics repair has long suffered from an asymmetry of trust: device owners rarely know whether a counter estimate reflects a failing flex cable or an unnecessary board swap, while skilled independent workshops struggle to prove genuine parts and meticulous bench standards online. Meramot structures every repair and spare-part order around upfront itemized quotes, OTP-verified courier custody, milestone escrow, and written post-completion recourse.
                </p>

                <div class="flex flex-wrap items-center gap-3 pt-2">
                    <a
                        href="/shops"
                        class="meramot-btn-primary min-h-[42px] px-5 py-2.5 text-xs font-bold"
                    >
                        <span>Explore Workshops</span>
                        <span aria-hidden="true">&rarr;</span>
                    </a>
                    <a
                        href="#buyer-protection"
                        class="meramot-btn-secondary min-h-[42px] bg-[var(--card)] px-5 py-2.5 text-xs font-bold"
                    >
                        <span>Protection Architecture</span>
                        <span aria-hidden="true">&darr;</span>
                    </a>
                </div>
            </div>

            <!-- Interactive Editorial Plate 01: Bench CAD Blueprint + Hardware Specimen Switcher -->
            <div class="lg:col-span-5">
                <figure x-data="{ activeSpec: 'logic' }" class="about-plate rounded-lg overflow-hidden shadow-sm">
                    <div class="bg-[#101f15] overflow-hidden">
                        <img
                            src="/images/about/workbench-blueprint.svg"
                            alt="Exploded PCB logic rail and stereo-microscope bench calibration schematic"
                            class="w-full h-auto block select-none"
                            loading="eager"
                        >
                    </div>

                    <!-- Interactive Calibration Channel Selector -->
                    <div class="grid grid-cols-3 border-y border-[var(--border)] bg-[var(--mint-100)] divide-x divide-[var(--border)] text-[10px] about-mono">
                        <button
                            type="button"
                            data-console-plain
                            @click="activeSpec = 'logic'"
                            :class="activeSpec === 'logic' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                            class="px-2.5 py-2 text-center transition focus:outline-none"
                        >
                            A1 &middot; LOGIC
                        </button>
                        <button
                            type="button"
                            data-console-plain
                            @click="activeSpec = 'display'"
                            :class="activeSpec === 'display' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                            class="px-2.5 py-2 text-center transition focus:outline-none"
                        >
                            B2 &middot; DISPLAY
                        </button>
                        <button
                            type="button"
                            data-console-plain
                            @click="activeSpec = 'probe'"
                            :class="activeSpec === 'probe' ? 'bg-[var(--accent-dark)] text-[var(--accent-foreground)] font-bold' : 'text-[var(--muted-foreground)] hover:text-[var(--foreground)]'"
                            class="px-2.5 py-2 text-center transition focus:outline-none"
                        >
                            C3 &middot; METER
                        </button>
                    </div>

                    <!-- Real Hardware Specimen Readout Bar -->
                    <div class="p-3.5 bg-[var(--card)]">
                        <template x-if="activeSpec === 'logic'">
                            <div class="flex items-center gap-3.5">
                                <div data-keep-light class="h-16 w-16 shrink-0 rounded-md bg-[#f6f8f5] border border-black/10 p-1.5 flex items-center justify-center overflow-hidden">
                                    <img src="/images/spare-parts/clean/laptop-motherboard.webp" alt="Laptop logic board specimen" loading="lazy" decoding="async" class="h-full w-full object-contain mix-blend-multiply scale-110">
                                </div>
                                <div class="min-w-0 space-y-0.5">
                                    <div class="text-xs font-bold text-[var(--foreground)]">Board-Level Fault Isolation</div>
                                    <p class="text-[11px] text-[var(--muted-foreground)] leading-snug">Quote #1 vs. bench Quote #2 component delta documented before soldering.</p>
                                </div>
                            </div>
                        </template>

                        <template x-if="activeSpec === 'display'">
                            <div class="flex items-center gap-3.5">
                                <div data-keep-light class="h-16 w-16 shrink-0 rounded-md bg-[#f6f8f5] border border-black/10 p-1.5 flex items-center justify-center overflow-hidden">
                                    <img src="/images/spare-parts/clean/mobile-display-assembly.webp" alt="OLED smartphone display assembly specimen" loading="lazy" decoding="async" class="h-full w-full object-contain mix-blend-multiply scale-110">
                                </div>
                                <div class="min-w-0 space-y-0.5">
                                    <div class="text-xs font-bold text-[var(--foreground)]">Graded Assembly Disclosure</div>
                                    <p class="text-[11px] text-[var(--muted-foreground)] leading-snug">OEM pull vs. compatible Grade-A digitizer declared upfront on every quote.</p>
                                </div>
                            </div>
                        </template>

                        <template x-if="activeSpec === 'probe'">
                            <div class="flex items-center gap-3.5">
                                <div data-keep-light class="h-16 w-16 shrink-0 rounded-md bg-[#f6f8f5] border border-black/10 p-1.5 flex items-center justify-center overflow-hidden">
                                    <img src="/images/spare-parts/clean/tool-multimeter.webp" alt="Digital bench multimeter probe specimen" loading="lazy" decoding="async" class="h-full w-full object-contain mix-blend-multiply scale-110">
                                </div>
                                <div class="min-w-0 space-y-0.5">
                                    <div class="text-xs font-bold text-[var(--foreground)]">Pre- &amp; Post-Bench Rail Audit</div>
                                    <p class="text-[11px] text-[var(--muted-foreground)] leading-snug">Current draw, continuity, and physical intake condition logged against order ID.</p>
                                </div>
                            </div>
                        </template>
                    </div>

                    <figcaption class="px-4 py-2.5 border-t border-[var(--border)] bg-[var(--card)] flex items-center justify-between gap-2 text-[10px] text-[var(--muted-foreground)] about-mono">
                        <span>FIG. 01 — COMPONENT BENCH STANDARD</span>
                        <span class="text-[var(--accent-dark)] font-semibold">ESD &middot; CAD + SPECIMEN</span>
                    </figcaption>
                </figure>
            </div>
        </div>

        <!-- Architectural 4-Column Hairline Specification Strip -->
        <div class="grid grid-cols-2 lg:grid-cols-4 border-y border-[var(--border)] divide-y lg:divide-y-0 lg:divide-x divide-[var(--border)]">
            <div class="py-5 pr-4 lg:px-6 lg:first:pl-0">
                <div class="about-mono text-[10px] text-[var(--muted-foreground)] uppercase">01 / PARTNER NETWORK</div>
                <div class="mt-2 flex items-baseline gap-2">
                    <span class="text-3xl sm:text-4xl font-bold text-[var(--foreground)] tabular-nums">{{ number_format((int) ($verifiedShopsCount ?? 0)) }}+</span>
                    <span class="text-xs font-medium text-[var(--accent-dark)]">across {{ number_format((int) ($citiesCount ?? 1)) }} {{ (int) ($citiesCount ?? 1) === 1 ? 'city' : 'cities' }}</span>
                </div>
                <p class="mt-1 text-xs text-[var(--muted-foreground)]">Verified repair workshops</p>
            </div>

            <div class="py-5 pl-4 lg:px-6">
                <div class="about-mono text-[10px] text-[var(--muted-foreground)] uppercase">02 / COMPONENT INDEX</div>
                <div class="mt-2 text-3xl sm:text-4xl font-bold text-[var(--foreground)] tabular-nums">{{ number_format((int) ($sparePartsCount ?? 0)) }}+</div>
                <p class="mt-1 text-xs text-[var(--muted-foreground)]">Cataloged spare parts &amp; assemblies</p>
            </div>

            <div class="py-5 pr-4 lg:px-6">
                <div class="about-mono text-[10px] text-[var(--muted-foreground)] uppercase">03 / STANDARDIZED SCOPES</div>
                <div class="mt-2 text-3xl sm:text-4xl font-bold text-[var(--foreground)] tabular-nums">{{ number_format((int) ($fixedPackagesCount ?? 0)) }}+</div>
                <p class="mt-1 text-xs text-[var(--muted-foreground)]">Fixed-price repair packages</p>
            </div>

            <div class="py-5 pl-4 lg:px-6 lg:last:pr-0">
                <div class="about-mono text-[10px] text-[var(--muted-foreground)] uppercase">04 / BASELINE GUARANTEE</div>
                <div class="mt-2 about-serif italic text-3xl sm:text-4xl text-[var(--accent-dark)]">7-Day</div>
                <p class="mt-1 text-xs text-[var(--muted-foreground)]">Platform buyer protection floor</p>
            </div>
        </div>
    </section>

    {{-- ===================================================================== --}}
    {{-- CHAPTER 02 · ASYMMETRIC SPREAD: MUTUAL ACCOUNTABILITY                 --}}
    {{-- ===================================================================== --}}
    <section class="grid grid-cols-1 lg:grid-cols-12 gap-10 lg:gap-14 items-start">
        <!-- Left Sticky Thesis + Archival 2x3 Hardware Knolling Specimen Matrix -->
        <div class="lg:col-span-5 lg:sticky lg:top-24 space-y-6">
            <div class="space-y-3">
                <span class="about-mono text-[11px] uppercase text-[var(--accent-dark)] font-semibold">
                    02 / SYMMETRIC PROTECTION
                </span>
                <h2 class="text-2xl sm:text-3xl font-bold text-[var(--foreground)] leading-snug">
                    Built so neither side is asked to
                    <span class="about-serif italic font-normal text-[var(--accent-dark)] text-3xl sm:text-4xl">trust blindly.</span>
                </h2>
                <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed">
                    Fair marketplaces protect customers from hidden bench surprises while defending honest technicians from arbitrary chargebacks or misattributed handling damage.
                </p>
            </div>

            <figure class="about-plate rounded-lg overflow-hidden shadow-sm">
                <img
                    src="/images/about/knolling-calibration.svg"
                    alt=""
                    aria-hidden="true"
                    loading="lazy"
                    decoding="async"
                    class="w-full h-auto block bg-[#e9f0e6] text-[#1c3022] border-b border-[#c9d7c4]"
                >

                <!-- 2x3 Orthogonal Studio Knolling Specimen Grid -->
                <div data-keep-light class="grid grid-cols-3 gap-px bg-[#cdd9c8]">
                    <div class="bg-[#f5f8f3] p-2.5 sm:p-3 flex flex-col justify-between min-h-[126px] sm:aspect-square group overflow-hidden">
                        <div class="text-[9px] about-mono text-[#48604e] flex justify-between items-center">
                            <span>A1</span>
                            <span>+</span>
                        </div>
                        <div class="flex items-center justify-center py-1">
                            <img src="/images/spare-parts/clean/mobile-display-assembly.webp" alt="OLED flex assembly specimen" class="h-14 sm:h-20 w-full object-contain mix-blend-multiply scale-105 group-hover:scale-110 transition-transform duration-500" loading="lazy">
                        </div>
                        <div class="text-[9px] about-mono font-bold text-[#1b2e20] tracking-wider leading-tight truncate">OLED FLEX</div>
                    </div>

                    <div class="bg-[#f5f8f3] p-2.5 sm:p-3 flex flex-col justify-between min-h-[126px] sm:aspect-square group overflow-hidden">
                        <div class="text-[9px] about-mono text-[#48604e] flex justify-between items-center">
                            <span>A2</span>
                            <span>+</span>
                        </div>
                        <div class="flex items-center justify-center py-1">
                            <img src="/images/spare-parts/clean/laptop-motherboard.webp" alt="Laptop mainboard specimen" class="h-14 sm:h-20 w-full object-contain mix-blend-multiply scale-105 group-hover:scale-110 transition-transform duration-500" loading="lazy">
                        </div>
                        <div class="text-[9px] about-mono font-bold text-[#1b2e20] tracking-wider leading-tight truncate">MAINBOARD</div>
                    </div>

                    <div class="bg-[#f5f8f3] p-2.5 sm:p-3 flex flex-col justify-between min-h-[126px] sm:aspect-square group overflow-hidden">
                        <div class="text-[9px] about-mono text-[#48604e] flex justify-between items-center">
                            <span>A3</span>
                            <span>+</span>
                        </div>
                        <div class="flex items-center justify-center py-1">
                            <img src="/images/spare-parts/clean/ssd-nvme-m2.webp" alt="NVMe M.2 solid state module specimen" class="h-14 sm:h-20 w-full object-contain mix-blend-multiply scale-105 group-hover:scale-110 transition-transform duration-500" loading="lazy">
                        </div>
                        <div class="text-[9px] about-mono font-bold text-[#1b2e20] tracking-wider leading-tight truncate">NVME M.2</div>
                    </div>

                    <div class="bg-[#f5f8f3] p-2.5 sm:p-3 flex flex-col justify-between min-h-[126px] sm:aspect-square group overflow-hidden">
                        <div class="text-[9px] about-mono text-[#48604e] flex justify-between items-center">
                            <span>B1</span>
                            <span>+</span>
                        </div>
                        <div class="flex items-center justify-center py-1">
                            <img src="/images/spare-parts/clean/laptop-cooling-fan.webp" alt="Laptop thermal cooling blower specimen" class="h-14 sm:h-20 w-full object-contain mix-blend-multiply scale-105 group-hover:scale-110 transition-transform duration-500" loading="lazy">
                        </div>
                        <div class="text-[9px] about-mono font-bold text-[#1b2e20] tracking-wider leading-tight truncate">THERMAL FAN</div>
                    </div>

                    <div class="bg-[#f5f8f3] p-2.5 sm:p-3 flex flex-col justify-between min-h-[126px] sm:aspect-square group overflow-hidden">
                        <div class="text-[9px] about-mono text-[#48604e] flex justify-between items-center">
                            <span>B2</span>
                            <span>+</span>
                        </div>
                        <div class="flex items-center justify-center py-1">
                            <img src="/images/spare-parts/clean/tool-precision-tweezers.webp" alt="Precision ESD tweezers specimen" class="h-14 sm:h-20 w-full object-contain mix-blend-multiply scale-105 group-hover:scale-110 transition-transform duration-500" loading="lazy">
                        </div>
                        <div class="text-[9px] about-mono font-bold text-[#1b2e20] tracking-wider leading-tight truncate">ESD PROBE</div>
                    </div>

                    <div class="bg-[#f5f8f3] p-2.5 sm:p-3 flex flex-col justify-between min-h-[126px] sm:aspect-square group overflow-hidden">
                        <div class="text-[9px] about-mono text-[#48604e] flex justify-between items-center">
                            <span>B3</span>
                            <span>+</span>
                        </div>
                        <div class="flex items-center justify-center py-1">
                            <img src="/images/spare-parts/clean/tool-multimeter.webp" alt="Bench digital multimeter specimen" class="h-14 sm:h-20 w-full object-contain mix-blend-multiply scale-105 group-hover:scale-110 transition-transform duration-500" loading="lazy">
                        </div>
                        <div class="text-[9px] about-mono font-bold text-[#1b2e20] tracking-wider leading-tight truncate">RAIL METER</div>
                    </div>
                </div>

                <figcaption class="px-4 py-2.5 border-t border-[var(--border)] bg-[var(--card)] flex items-center justify-between gap-2 text-[10px] text-[var(--muted-foreground)] about-mono">
                    <span>FIG. 02 — GRADED HARDWARE LINEAGE</span>
                    <span>OEM &amp; COMPATIBLE</span>
                </figcaption>
            </figure>
        </div>

        <!-- Right Open Print-Magazine Ruled Chapters (Unboxed Editorial Columns) -->
        <div class="lg:col-span-7 space-y-14">
            <!-- Pillar I: Device Owners -->
            <div class="border-t-2 border-[var(--foreground)]/80 pt-7 space-y-6">
                <div class="flex flex-wrap items-baseline justify-between gap-4 pb-4 border-b border-[var(--border)]">
                    <div class="flex items-baseline gap-4">
                        <span class="about-serif italic text-4xl sm:text-5xl text-[var(--accent-dark)] leading-none">I.</span>
                        <div>
                            <span class="about-mono text-[10px] uppercase text-[var(--accent-dark)] font-semibold">I / DEVICE OWNERS</span>
                            <h3 class="text-xl sm:text-2xl font-bold text-[var(--foreground)] mt-0.5">Protection for Device Owners</h3>
                        </div>
                    </div>
                    <span class="about-serif italic text-lg text-[var(--muted-foreground)]">Clarity before authorization</span>
                </div>

                <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed max-w-2xl">
                    Every repair starts with verifiable numbers rather than verbal guesswork — separating bench labor, graded components, courier logistics, and platform protection before you approve a taka.
                </p>

                <ol class="divide-y divide-[var(--border)]/80 border-b border-[var(--border)]/80">
                    <li class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">01</span>
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-[var(--foreground)]">Itemized Dual-Quote Accountability</div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">Inspect initial workshop estimates and bench-reassessed Quote #2 breakdowns side by side before authorizing work.</p>
                        </div>
                    </li>
                    <li class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">02</span>
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-[var(--foreground)]">Milestone-Gated Escrow Custody</div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">Online checkout funds remain held by Meramot and settle to the workshop only after tracked repair completion and delivery.</p>
                        </div>
                    </li>
                    <li class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">03</span>
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-[var(--foreground)]">Evidence-Backed Recourse from Past Orders</div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">Open formal warranty claims or complaints directly inside Past Orders with photo proof reviewed by Meramot Admin.</p>
                        </div>
                    </li>
                </ol>
            </div>

            <!-- Pillar II: Partner Workshops & Parts Sellers -->
            <div class="border-t-2 border-[var(--foreground)]/80 pt-7 space-y-6">
                <div class="flex flex-wrap items-baseline justify-between gap-4 pb-4 border-b border-[var(--border)]">
                    <div class="flex items-baseline gap-4">
                        <span class="about-serif italic text-4xl sm:text-5xl text-[var(--accent-dark)] leading-none">II.</span>
                        <div>
                            <span class="about-mono text-[10px] uppercase text-[var(--accent-dark)] font-semibold">II / TECHNICAL PARTNERS</span>
                            <h3 class="text-xl sm:text-2xl font-bold text-[var(--foreground)] mt-0.5">Fair Growth for Tech Vendors</h3>
                        </div>
                    </div>
                    <span class="about-serif italic text-lg text-[var(--muted-foreground)]">Meritocratic workshop scale</span>
                </div>

                <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed max-w-2xl">
                    Independent repair labs and spare parts wholesalers set their own pricing, wholesale tiers, and warranty covenants while competing transparently on rating, turnaround, and proximity.
                </p>

                <ol class="divide-y divide-[var(--border)]/80 border-b border-[var(--border)]/80">
                    <li class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">01</span>
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-[var(--foreground)]">Exact Vendor-Defined Warranty Windows</div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">Configure custom coverage lengths and choose exclusively which remedies apply per SKU or repair bid.</p>
                        </div>
                    </li>
                    <li class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">02</span>
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-[var(--foreground)]">Anti-Misuse Evidence Verification</div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">Mandatory photo evidence and serial/tamper inspection records defend diligent workshops against fraudulent or physical-abuse claims.</p>
                        </div>
                    </li>
                    <li class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">03</span>
                        <div>
                            <div class="text-xs sm:text-sm font-bold text-[var(--foreground)]">Multi-Branch Operations &amp; Ledger Settlements</div>
                            <p class="text-xs text-[var(--muted-foreground)] mt-1 leading-relaxed">Operate storefront branches across Dhaka and nationwide hubs with automated commission splits, deal campaigns, and payout logs.</p>
                        </div>
                    </li>
                </ol>
            </div>
        </div>
    </section>

    {{-- ===================================================================== --}}
    {{-- CHAPTER 03 · CUSTODY SCHEMATIC & PLATFORM SERVICE FEE                 --}}
    {{-- ===================================================================== --}}
    <section id="buyer-protection" class="space-y-12">
        <!-- Custom Architectural Inline SVG: End-to-End Custody & Escrow Chain -->
        <div class="rounded-lg border border-[var(--border)] bg-[var(--card)] p-5 sm:p-7 space-y-4">
            <div class="flex flex-wrap items-center justify-between gap-2 text-[10px] uppercase text-[var(--muted-foreground)] about-mono">
                <span>SCHEMATIC 01 — END-TO-END CUSTODY &amp; ESCROW RELEASE FLOW</span>
                <span>DOUBLE-ENTRY AUDIT TRAIL</span>
            </div>

            <div class="overflow-x-auto max-w-full pb-1">
                <svg viewBox="0 0 960 156" class="w-full min-w-[680px] h-auto text-[var(--foreground)]" role="img" aria-label="Meramot four-stage custody and escrow architecture: Itemized Quote, OTP Sealed Transit, Escrow Bench Hold, and Verified Release">
                    <defs>
                        <marker id="meramot-arrow" viewBox="0 0 10 10" refX="8" refY="5" markerWidth="6" markerHeight="6" orient="auto-start-reverse">
                            <path d="M 0 1.5 L 9 5 L 0 8.5 z" fill="currentColor" opacity="0.45" />
                        </marker>
                    </defs>

                    <!-- Baseline Connector Spine -->
                    <line x1="185" y1="74" x2="250" y2="74" stroke="currentColor" stroke-opacity="0.35" stroke-width="1.25" stroke-dasharray="4 4" marker-end="url(#meramot-arrow)" />
                    <line x1="435" y1="74" x2="500" y2="74" stroke="currentColor" stroke-opacity="0.35" stroke-width="1.25" stroke-dasharray="4 4" marker-end="url(#meramot-arrow)" />
                    <line x1="685" y1="74" x2="750" y2="74" stroke="currentColor" stroke-opacity="0.35" stroke-width="1.25" stroke-dasharray="4 4" marker-end="url(#meramot-arrow)" />

                    <!-- Stage 01 -->
                    <g transform="translate(15, 22)">
                        <rect width="170" height="104" rx="8" fill="var(--mint-100)" stroke="var(--border)" stroke-width="1.2" />
                        <circle cx="24" cy="24" r="9" fill="none" stroke="var(--accent-dark)" stroke-width="1.4" />
                        <text x="24" y="27.5" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="8.5" font-weight="700" fill="var(--accent-dark)">01</text>
                        <text x="42" y="27" font-family="JetBrains Mono, monospace" font-size="9.5" font-weight="700" fill="var(--accent-dark)">ITEMIZED QUOTE</text>
                        <text x="16" y="54" font-family="Inter, sans-serif" font-size="11.5" font-weight="700" fill="currentColor">Transparent Scope</text>
                        <text x="16" y="72" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">Labor, part grade &amp; fees</text>
                        <text x="16" y="87" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">locked prior to handoff.</text>
                    </g>

                    <!-- Stage 02 -->
                    <g transform="translate(265, 22)">
                        <rect width="170" height="104" rx="8" fill="var(--mint-100)" stroke="var(--border)" stroke-width="1.2" />
                        <circle cx="24" cy="24" r="9" fill="none" stroke="var(--accent-dark)" stroke-width="1.4" />
                        <text x="24" y="27.5" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="8.5" font-weight="700" fill="var(--accent-dark)">02</text>
                        <text x="42" y="27" font-family="JetBrains Mono, monospace" font-size="9.5" font-weight="700" fill="var(--accent-dark)">OTP CUSTODY</text>
                        <text x="16" y="54" font-family="Inter, sans-serif" font-size="11.5" font-weight="700" fill="currentColor">Sealed Handover</text>
                        <text x="16" y="72" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">Courier pickup &amp; shop</text>
                        <text x="16" y="87" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">intake signed via OTP.</text>
                    </g>

                    <!-- Stage 03 -->
                    <g transform="translate(515, 22)">
                        <rect width="170" height="104" rx="8" fill="var(--mint-100)" stroke="var(--border)" stroke-width="1.2" />
                        <circle cx="24" cy="24" r="9" fill="none" stroke="var(--accent-dark)" stroke-width="1.4" />
                        <text x="24" y="27.5" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="8.5" font-weight="700" fill="var(--accent-dark)">03</text>
                        <text x="42" y="27" font-family="JetBrains Mono, monospace" font-size="9.5" font-weight="700" fill="var(--accent-dark)">ESCROW HOLD</text>
                        <text x="16" y="54" font-family="Inter, sans-serif" font-size="11.5" font-weight="700" fill="currentColor">Protected Settlement</text>
                        <text x="16" y="72" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">Funds safeguarded until</text>
                        <text x="16" y="87" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">completion is verified.</text>
                    </g>

                    <!-- Stage 04 -->
                    <g transform="translate(765, 22)">
                        <rect width="180" height="104" rx="8" fill="var(--mint-100)" stroke="var(--accent-dark)" stroke-opacity="0.55" stroke-width="1.4" />
                        <circle cx="24" cy="24" r="9" fill="var(--accent-dark)" />
                        <text x="24" y="27.5" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="8.5" font-weight="700" fill="var(--accent-foreground)">04</text>
                        <text x="42" y="27" font-family="JetBrains Mono, monospace" font-size="9.5" font-weight="700" fill="var(--accent-dark)">ACTIVE COVERAGE</text>
                        <text x="16" y="54" font-family="Inter, sans-serif" font-size="11.5" font-weight="700" fill="currentColor">Warranty Registry</text>
                        <text x="16" y="72" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">Green vendor covenant or</text>
                        <text x="16" y="87" font-family="Inter, sans-serif" font-size="10" fill="var(--muted-foreground)">7-day platform safety net.</text>
                    </g>
                </svg>
            </div>
        </div>

        <!-- Staggered Editorial Spread: Service Fee Justification + Bespoke Custody Plate 03 -->
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 lg:gap-12 items-start">
            <div class="lg:col-span-6 space-y-6">
                <div class="space-y-3">
                    <span class="about-mono text-[11px] uppercase text-[var(--accent-dark)] font-semibold">
                        03 / FEE TRANSPARENCY
                    </span>
                    <h2 class="text-2xl sm:text-3xl font-bold text-[var(--foreground)] leading-tight">
                        Why Meramot Charges a Service Fee
                    </h2>
                    <p class="text-xs sm:text-sm text-[var(--muted-foreground)] leading-relaxed">
                        Every checkout displays a distinct <strong class="text-[var(--foreground)]">Service &amp; Buyer Protection Fee</strong> rather than burying margin inside inflated shop or spare-part quotes. Unlike a passive classifieds listing board that steps away the moment cash changes hands, Meramot acts as an accountable intermediary — underwriting workshop vetting, escrow custody, baseline 7-day protection, and formal Admin dispute arbitration whenever hardware fails after handover.
                    </p>
                </div>

                <figure class="about-plate rounded-lg overflow-hidden shadow-sm">
                    <div class="bg-[#132419] overflow-hidden">
                        <img
                            src="/images/about/custody-seal-dossier.svg"
                            alt="Tamper-evident anti-static transit sleeve and dual-OTP custody manifest card"
                            class="about-plate-img w-full h-auto block"
                            loading="lazy"
                            decoding="async"
                        >
                    </div>
                    <figcaption class="px-4 py-2.5 border-t border-[var(--border)] bg-[var(--card)] flex items-center justify-between gap-2 text-[10px] text-[var(--muted-foreground)] about-mono">
                        <span>FIG. 03 — TAMPER-EVIDENT SLEEVE &amp; HANDOVER</span>
                        <span>OTP SIGNED</span>
                    </figcaption>
                </figure>
            </div>

            <!-- Open Double-Ruled Fee Allocation Ledger (Unboxed Editorial Contrasting Column) -->
            <div class="lg:col-span-6 border-t-2 border-b border-[var(--foreground)]/80 py-6 space-y-5">
                <div class="pb-3 border-b border-[var(--border)] flex items-center justify-between gap-2">
                    <span class="about-mono text-[10px] uppercase font-bold text-[var(--accent-dark)]">WHAT THAT FEE UNDERWRITES</span>
                    <span class="about-mono text-[10px] text-[var(--muted-foreground)]">4 PILLARS</span>
                </div>

                <div class="divide-y divide-[var(--border)]/80">
                    <div class="py-4 first:pt-0 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">01</span>
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[var(--foreground)]">Workshop KYC &amp; Bench Vetting</span>
                                <span class="about-mono text-[10px] text-[var(--accent-dark)]">IDENTITY</span>
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] leading-relaxed">
                                Verification of business trade licenses, owner NIDs, physical shopfront GPS coordinates, and capability audits prior to public listing.
                            </p>
                        </div>
                    </div>

                    <div class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">02</span>
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[var(--foreground)]">Escrow Settlement &amp; Double-Entry Ledger</span>
                                <span class="about-mono text-[10px] text-[var(--accent-dark)]">CUSTODY</span>
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] leading-relaxed">
                                Safekeeping customer funds through repair inspection, quote confirmation, and return delivery before automated vendor payout.
                            </p>
                        </div>
                    </div>

                    <div class="py-4 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">03</span>
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[var(--foreground)]">Baseline 7-Day Platform Buyer Protection</span>
                                <span class="about-mono text-[10px] text-[var(--accent-dark)]">GUARANTEE</span>
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] leading-relaxed">
                                Funding an automatic 7-day protection window on every order or repair carrying zero extended vendor warranty.
                            </p>
                        </div>
                    </div>

                    <div class="py-4 last:pb-0 grid grid-cols-[2.75rem_1fr] gap-4 items-start">
                        <span class="about-serif italic text-2xl text-[var(--accent-dark)] leading-none pt-0.5">04</span>
                        <div class="space-y-1">
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <span class="text-sm font-bold text-[var(--foreground)]">Admin Evidence Review &amp; Refund Clawbacks</span>
                                <span class="about-mono text-[10px] text-[var(--accent-dark)]">ARBITRATION</span>
                            </div>
                            <p class="text-xs text-[var(--muted-foreground)] leading-relaxed">
                                Structured inspection of customer photo evidence against workshop records with binding refund, replacement, or free re-service rulings.
                            </p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    {{-- ===================================================================== --}}
    {{-- CHAPTER 04 · TWO-TIER WARRANTY SPECIFICATION SHEET                    --}}
    {{-- ===================================================================== --}}
    <section class="space-y-8">
        <div class="flex flex-col md:flex-row md:items-end justify-between gap-4 pb-4 border-b border-[var(--border)]">
            <div>
                <span class="about-mono text-[11px] uppercase text-[var(--accent-dark)] font-semibold">
                    04 / TWO-TIER PROTECTION SPEC
                </span>
                <h2 class="text-2xl sm:text-3xl font-bold text-[var(--foreground)] mt-1">
                    Every order leaves with a written
                    <span class="about-serif italic font-normal text-[var(--accent-dark)] text-3xl sm:text-4xl">safety net.</span>
                </h2>
            </div>
            <p class="text-xs text-[var(--muted-foreground)] max-w-md leading-relaxed">
                Depending on whether a workshop or parts supplier attaches an explicit covenant, every completed order is governed by one of two clearly badged tiers.
            </p>
        </div>

        <!-- Two Serialized Certificate Tier Panels -->
        <div class="grid grid-cols-1 lg:grid-cols-2 gap-6">
            <!-- Green Vendor-Verified Extended Warranty -->
            <article class="meramot-console-tile border-t-4 border-t-emerald-600 bg-emerald-50/75 dark:bg-emerald-950/30 p-6 sm:p-7 space-y-5">
                <div class="flex items-start justify-between gap-4">
                    <div class="flex items-center gap-3.5">
                        <!-- Custom Vector Emblem: Precision Calibrated Shield -->
                        <svg viewBox="0 0 44 44" class="h-11 w-11 shrink-0 text-emerald-700 dark:text-emerald-300" aria-hidden="true">
                            <rect x="2" y="2" width="40" height="40" rx="8" fill="currentColor" fill-opacity="0.1" stroke="currentColor" stroke-opacity="0.35" stroke-width="1.2" />
                            <path d="M22 10 L32 14.2 V22 C32 28.4 27.6 33.4 22 35 C16.4 33.4 12 28.4 12 22 V14.2 L22 10 Z" fill="none" stroke="currentColor" stroke-width="1.7" />
                            <path d="M17.5 22.3 L20.7 25.4 L26.8 19.2" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" stroke-linejoin="round" />
                        </svg>
                        <div>
                            <span class="about-mono text-[10px] uppercase font-bold text-emerald-800 dark:text-emerald-300">TIER 01 &middot; GREEN BADGE</span>
                            <h3 class="text-lg font-bold text-emerald-950 dark:text-emerald-100 leading-snug">Vendor-Verified Extended Warranty</h3>
                        </div>
                    </div>
                </div>

                <p class="text-xs sm:text-sm text-emerald-950/85 dark:text-emerald-100/85 leading-relaxed">
                    Set directly by the workshop or spare parts supplier on eligible listings and approved repair bids. Each listing prints the exact duration (for example, 30, 90, or 180 days) and only the remedies selected by that vendor.
                </p>

                <div class="flex flex-wrap items-center gap-2 pt-1 text-[11px]">
                    <span class="rounded-md bg-[var(--card)] border border-emerald-700/25 dark:border-emerald-500/35 px-2.5 py-1 font-bold text-emerald-900 dark:text-emerald-200">&#10003; Replacement</span>
                    <span class="rounded-md bg-[var(--card)] border border-emerald-700/25 dark:border-emerald-500/35 px-2.5 py-1 font-bold text-emerald-900 dark:text-emerald-200">&#10003; Free Repair</span>
                    <span class="rounded-md bg-[var(--card)] border border-emerald-700/25 dark:border-emerald-500/35 px-2.5 py-1 font-bold text-emerald-900 dark:text-emerald-200">&#10003; Refund</span>
                    <span class="text-emerald-900/75 dark:text-emerald-300/80 font-medium text-[11px]">as configured by vendor</span>
                </div>
            </article>

            <!-- Yellow 7-Day Platform Buyer Protection -->
            <article class="meramot-console-tile border-t-4 border-t-amber-500 bg-amber-50/85 dark:bg-amber-950/25 p-6 sm:p-7 space-y-5">
                <div class="flex items-start justify-between gap-4">
                    <div class="flex items-center gap-3.5">
                        <!-- Custom Vector Emblem: 7-Day Cycle Seal -->
                        <svg viewBox="0 0 44 44" class="h-11 w-11 shrink-0 text-amber-700 dark:text-amber-300" aria-hidden="true">
                            <rect x="2" y="2" width="40" height="40" rx="8" fill="currentColor" fill-opacity="0.12" stroke="currentColor" stroke-opacity="0.4" stroke-width="1.2" />
                            <circle cx="22" cy="22" r="11" fill="none" stroke="currentColor" stroke-width="1.6" stroke-dasharray="52 12" />
                            <text x="22" y="26" text-anchor="middle" font-family="JetBrains Mono, monospace" font-size="11" font-weight="700" fill="currentColor">7D</text>
                        </svg>
                        <div>
                            <span class="about-mono text-[10px] uppercase font-bold text-amber-800 dark:text-amber-300">TIER 02 &middot; YELLOW BADGE</span>
                            <h3 class="text-lg font-bold text-amber-950 dark:text-amber-100 leading-snug">7-Day Platform Buyer Protection</h3>
                        </div>
                    </div>
                </div>

                <p class="text-xs sm:text-sm text-amber-950/90 dark:text-amber-100/85 leading-relaxed">
                    Automatically active for 7 days after delivery or handover whenever a component or repair carries no extended vendor warranty. Submit photo proof inside Past Orders if defects emerge — Meramot Admin arbitrates and settles via Refund, Replacement, or Free Repair.
                </p>

                <div class="flex flex-wrap items-center gap-2 pt-1 text-[11px]">
                    <span class="rounded-md bg-[var(--card)] border border-amber-500/40 px-2.5 py-1 font-bold text-amber-900 dark:text-amber-200">&#10003; 7-Day Safety Net</span>
                    <span class="rounded-md bg-[var(--card)] border border-amber-500/40 px-2.5 py-1 font-bold text-amber-900 dark:text-amber-200">&#10003; Photo Proof Review</span>
                    <span class="rounded-md bg-[var(--card)] border border-amber-500/40 px-2.5 py-1 font-bold text-amber-900 dark:text-amber-200">&#10003; Admin Ruling</span>
                </div>
            </article>
        </div>

        <!-- Crisp Editorial Contractual Matrix -->
        <div class="meramot-table-wrap">
            <table class="meramot-table">
                <thead>
                    <tr class="border-b border-[var(--border)] bg-[var(--mint-100)]/70">
                        <th class="px-5 py-3.5 about-mono text-[10px] uppercase font-bold text-[var(--muted-foreground)]">Attribute</th>
                        <th class="px-5 py-3.5 font-bold text-emerald-900 dark:text-emerald-200">Vendor-Verified Warranty (Green)</th>
                        <th class="px-5 py-3.5 font-bold text-amber-900 dark:text-amber-200">Platform Buyer Protection (Yellow)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-[var(--border)]/75">
                    <tr>
                        <td class="px-5 py-3.5 font-semibold text-[var(--foreground)]">Activation</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">Explicitly published on eligible listings &amp; repair quotes</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">Automatic fallback on any non-warrantied order or service</td>
                    </tr>
                    <tr>
                        <td class="px-5 py-3.5 font-semibold text-[var(--foreground)]">Coverage Window</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">Custom window defined by vendor (typically 30 – 365 days)</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">7 calendar days starting on verified handover or delivery</td>
                    </tr>
                    <tr>
                        <td class="px-5 py-3.5 font-semibold text-[var(--foreground)]">Covered Remedies</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">Exact subset configured by seller (Replacement, Repair, Refund)</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">Proof-backed Refund, Replacement, or Free Re-Service</td>
                    </tr>
                    <tr>
                        <td class="px-5 py-3.5 font-semibold text-[var(--foreground)]">Arbitration</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">Direct Past Orders claim workflow with Admin escalation</td>
                        <td class="px-5 py-3.5 text-[var(--muted-foreground)]">Direct Meramot Admin audit of evidence photos &amp; payout hold</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    {{-- ===================================================================== --}}
    {{-- CHAPTER 05 · DARK BOTANICAL COLOPHON CTA                              --}}
    {{-- ===================================================================== --}}
    <section class="about-colophon-grid rounded-lg border border-[#2b4c33] bg-[#16291b] dark:bg-[#132017] text-[#f0fde8] p-7 sm:p-10 md:p-12 shadow-sm">
        <div class="grid grid-cols-1 lg:grid-cols-12 gap-8 items-center">
            <div class="lg:col-span-7 space-y-3">
                <span class="about-mono text-[10px] uppercase text-[#b5e4a8] font-semibold">
                    05 / ENTER THE MARKETPLACE
                </span>
                <h2 class="text-3xl sm:text-4xl font-bold leading-tight text-[#f0fde8]">
                    Repair with documented accountability —
                    <span class="about-serif italic font-normal text-[#b5e4a8]">or bring your workshop aboard.</span>
                </h2>
                <p class="text-xs sm:text-sm text-[#c8e0c2] leading-relaxed max-w-xl">
                    Compare nearby verified workshops, source graded spare parts, diagnose symptoms with Mistri AI, or apply to publish your shop across Meramot.
                </p>
            </div>

            <div class="lg:col-span-5 flex flex-wrap lg:justify-end gap-2.5 text-xs font-bold">
                <a href="/shops" class="inline-flex items-center justify-center rounded-full bg-[#b5e4a8] text-[#0f1c12] hover:opacity-90 px-5 py-2.5 transition">
                    Explore Workshops
                </a>
                <a href="/spare-parts" class="inline-flex items-center justify-center rounded-full border border-[#b5e4a8]/35 bg-[#1e3524] hover:bg-[#274630] text-[#f0fde8] px-4 py-2.5 transition">
                    Spare Parts
                </a>
                <a href="/ai-consultant/chat" class="inline-flex items-center justify-center rounded-full border border-[#b5e4a8]/35 bg-[#1e3524] hover:bg-[#274630] text-[#f0fde8] px-4 py-2.5 transition">
                    Mistri AI
                </a>
                <a href="/vendor/apply" class="inline-flex items-center justify-center rounded-full border border-[#b5e4a8]/35 bg-transparent hover:bg-[#1e3524] text-[#b5e4a8] px-4 py-2.5 transition">
                    Partner With Us
                </a>
            </div>
        </div>
    </section>

</div>
@endsection
