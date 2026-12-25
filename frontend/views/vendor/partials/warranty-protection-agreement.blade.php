@php
    $agreementChecked = (bool) old('accept_warranty_agreement', ($isChecked ?? false) ? '1' : '');
    $alpineModel = $xModel ?? null;
@endphp

<div class="rounded-lg border border-amber-300 dark:border-amber-700/60 bg-amber-50/75 dark:bg-amber-950/30 p-4 sm:p-5 space-y-3">
    <div class="flex flex-wrap items-center justify-between gap-2">
        <h3 class="text-xs sm:text-sm font-bold text-amber-950 dark:text-amber-200 flex items-center gap-2">
            <i class="fa-solid fa-shield-halved text-amber-600 dark:text-amber-400"></i>
            <span>Partner Customer Protection &amp; 7-Day Warranty Agreement</span>
        </h3>
        <a href="{{ route('about') }}#buyer-protection"
           target="_blank"
           rel="noopener"
           class="text-[11px] font-bold text-amber-900 dark:text-amber-200 underline hover:text-amber-700 dark:hover:text-amber-100">
            Read Buyer Protection Policy &rarr;
        </a>
    </div>

    <ul class="space-y-1.5 text-xs text-amber-950/90 dark:text-amber-100/90 leading-relaxed">
        <li class="flex items-start gap-2">
            <i class="fa-solid fa-circle-check text-amber-600 dark:text-amber-400 mt-0.5 text-[11px] shrink-0"></i>
            <span><strong>Mandatory 7-Day Platform Buyer Protection:</strong> Any completed repair service or spare part order without an extended vendor warranty is automatically covered for 7 days from completion or delivery against defective parts, misrepresented goods, or substandard workmanship.</span>
        </li>
        <li class="flex items-start gap-2">
            <i class="fa-solid fa-circle-check text-amber-600 dark:text-amber-400 mt-0.5 text-[11px] shrink-0"></i>
            <span><strong>Binding Vendor Warranty Terms:</strong> When you offer an extended vendor warranty window on any spare part or repair quote, the selected duration and remedies (Replacement, Free Repair, and/or Refund) are binding.</span>
        </li>
        <li class="flex items-start gap-2">
            <i class="fa-solid fa-circle-check text-amber-600 dark:text-amber-400 mt-0.5 text-[11px] shrink-0"></i>
            <span><strong>Impartial Proof-Based Admin Settlement:</strong> Customer claims submitted with supporting photo evidence are reviewed and ruled on by Meramot Admin, with anti-misuse checks protecting verified partner workshops from unfounded claims.</span>
        </li>
    </ul>

    <label class="flex items-start gap-2.5 rounded-md border border-amber-300 bg-white dark:bg-[var(--card)] p-3 text-xs font-semibold text-[var(--foreground)] cursor-pointer">
        <input
            type="checkbox"
            name="accept_warranty_agreement"
            value="1"
            required
            @if($alpineModel) x-model="{{ $alpineModel }}" @endif
            {{ $agreementChecked ? 'checked' : '' }}
            class="mt-0.5 h-4 w-4 rounded accent-[var(--accent-dark)] shrink-0"
        >
        <span>
            I accept the Meramot Partner Customer Protection &amp; 7-Day Warranty Agreement and agree to honor covered vendor warranties and Admin-settled 7-day protection rulings.
            <span class="text-rose-600">*</span>
        </span>
    </label>

    @error('accept_warranty_agreement')
        <p class="text-xs font-bold text-rose-700">{{ $message }}</p>
    @enderror
</div>
