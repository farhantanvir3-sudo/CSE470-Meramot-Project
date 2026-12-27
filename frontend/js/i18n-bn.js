        window.MeramotI18n = (function () {
            var bn = {
                // header
                'nav_courier_pickup': 'কুরিয়ার পিকআপ',
                'nav_inshop_repair': 'শপে মেরামত',
                'nav_spare_parts': 'স্পেয়ার পার্টস',
                'nav_fixed_packages': 'নির্ধারিত প্যাকেজ',
                'sign_in_up': 'সাইন ইন / সাইন আপ',
                'explore_shops_short': 'শপ খুঁজুন',
                'explore_all_shops': 'সব শপ দেখুন',
                'spare_parts_market': 'স্পেয়ার পার্টস মার্কেটপ্লেস',
                'service_packages': 'সার্ভিস প্যাকেজ',
                'post_repair_request': 'মেরামত অর্ডার দিন',
                'request_repair_short': 'মেরামত অর্ডার',
                'view_cart': 'কার্ট দেখুন',
                'service_cart': 'সার্ভিস কার্ট',
                'ai_help_chat': 'এআই সাহায্য চ্যাট',
                'account_profile': 'অ্যাকাউন্ট প্রোফাইল',
                'log_out': 'লগ আউট',
                'home_nav': 'হোম',
                // footer & mini-cart
                'footer_tagline': 'বাংলাদেশের ডিজিটাল ইলেকট্রনিক্স মেরামত মার্কেটপ্লেস—যাচাইকৃত স্থানীয় ওয়ার্কশপ এবং ট্র্যাকযোগ্য ডোরস্টেপ কুরিয়ারের সমন্বয়ে।',
                'popular_services': 'জনপ্রিয় সার্ভিস',
                'srv_screen': 'স্ক্রিন প্রতিস্থাপন',
                'srv_battery': 'ব্যাটারি প্রতিস্থাপন',
                'srv_logic_board': 'লজিক বোর্ড ডায়াগনস্টিকস',
                'srv_keyboard_port': 'কিবোর্ড ও পোর্ট মেরামত',
                'service_hubs': 'সার্ভিস হাব',
                'customer_partner_hub': 'গ্রাহক ও পার্টনার হাব',
                'ai_fault_diagnostics': 'এআই ফল্ট ডায়াগনস্টিকস',
                'fixed_price_packages': 'নির্ধারিত মূল্যের প্যাকেজ',
                'register_partner_shop': 'পার্টনার শপ হিসেবে নিবন্ধন',
                'ai_diagnostics': 'এআই ডায়াগনস্টিকস',
                'support_disputes': 'সাপোর্ট ও অভিযোগ',
                'close_btn': 'বন্ধ করুন',
                'cart_currently_empty': 'আপনার কার্ট এখন খালি।',
                'order_subtotal': 'অর্ডার সাবটোটাল',
                'mini_cart_promo_note': 'প্রোমো কোড এবং ডেলিভারি অপশন কার্ট থেকে প্রয়োগ করা যাবে।',
                'open_cart_checkout': 'কার্ট ও চেকআউটে যান →',
                // home
                'offer_available': 'বিশেষ অফার',
                'featured_voucher_badge': 'বিশেষ ভাউচার',
                'apply_a_voucher': 'ভাউচার যোগ করুন',
                'offer_pickup_title': 'প্রথম মেরামতে ফ্রি কুরিয়ার',
                'offer_pickup_sub': 'প্রথম যোগ্য বুকিংয়ে বিনামূল্যে ডোরস্টেপ কুরিয়ার ও ফিরত সুবিধা।',
                'offer_battery_title': 'ল্যাপটপ ব্যাটারি সপ্তাহ',
                'offer_battery_sub': 'নির্ধারিত শপে ব্যাটারি পরিবর্তনে সর্বোচ্চ ১৫% পর্যন্ত ছাড়।',
                'explore_btn': 'বিস্তারিত',
                'explore_shops_suffix': ' দেখুন',
                'featured_shops': 'সেরা শপসমূহ',
                'view_all_arrow': 'সব দেখুন →',
                'starting_from': 'শুরু',
                'voucher': 'ভাউচার',
                'free_courier_pickup': 'ফ্রি কুরিয়ার পিকআপ',
                'in_shop_walk_in': 'সরাসরি শপে মেরামত',
                'deal': 'ডিল',
                'free_short': 'ফ্রি',
                'explore_more_featured': 'আরও সেরা শপ দেখুন',
                'popular_categories': 'জনপ্রিয় ক্যাটাগরি',
                'recently_viewed': 'সাম্প্রতিক সার্চ',
                'clear_recent_searches': 'সব মুছুন',
                // explore
                'nav_repair_shops': 'মেরামত শপ',
                'explore_verified_shops': 'যাচাইকৃত মেরামত শপ খুঁজুন',
                'sort_shops': 'শপ সাজান',
                'distance_label': 'দূরত্ব',
                'distance_row_label': 'দূরত্ব:',
                'any_distance': 'যেকোনো',
                'offers_savings': 'অফার ও ছাড়',
                'pin_location_map': 'ম্যাপে লোকেশন পিন করুন',
                'sort_label': 'সাজান:',
                'pin_on_map': 'ম্যাপে পিন',
                'near_me': 'কাছাকাছি',
                'multi_branch': 'বহু-শাখা',
                'vouchers': 'ভাউচার',
                'free_delivery_filter': 'ফ্রি ডেলিভারি',
                'deals_filter': 'ডিল',
                'sale_filter': 'সেল অফার',
                'reset_short': 'রিসেট',
                'free_courier': 'ফ্রি কুরিয়ার',
                'new_no_reviews': 'নতুন · কোনো রিভিউ নেই',
                'inspection_label': 'ইনসপেকশন',
                'labor_label': 'সার্ভিস চার্জ',
                'eta_label': 'সম্ভাব্য সময়',
                'no_workshops_found': 'কোনো উপযুক্ত ওয়ার্কশপ পাওয়া যায়নি',
                'clear_all_filters': 'সব ফিল্টার মুছুন',
                'use_current_location': 'বর্তমান লোকেশন ব্যবহার করুন',
                'nearby_active': 'কাছাকাছি চালু',
                'clear_short': 'মুছুন',
                'near_me_sub_idle': 'আপনার অবস্থান থেকে দূরত্ব অনুযায়ী শপ সাজায়।',
                'near_me_sub_active': 'আপনার নিকটবর্তী শপগুলো ক্রমানুসারে দেখানো হচ্ছে।',
                // spare-parts
                'spare_parts_subtitle': 'যাচাইকৃত ওয়ার্কশপ থেকে আসল স্পেয়ার পার্টস ও নির্ভুল মেরামত সরঞ্জাম।',
                'search_parts_btn': 'পার্টস খুঁজুন',
                'deliver_to': 'ডেলিভারি ঠিকানা:',
                'change_dropdown': 'পরিবর্তন ▾',
                'catalog_label': 'ক্যাটালগ:',
                // requests
                'my_repair_requests': 'আমার মেরামত অর্ডার',
                'post_device_request_heading': 'ইলেকট্রনিক ডিভাইস মেরামতের অর্ডার দিন',
                'post_device_request_sub': 'যাচাইকৃত ওয়ার্কশপ থেকে মেরামতের কোটেশন পেতে আপনার ডিভাইসের সমস্যা জমা দিন।',
                'unsure_device': 'আপনার ডিভাইসের সমস্যা সম্পর্কে নিশ্চিত নন?',
                'unsure_device_sub': 'আমাদের এআই অ্যাসিস্ট্যান্ট থেকে দ্রুত সমস্যার আনুমানিক ধারণা নিন।',
                'open_ai_consultant': 'এআই পরামর্শদাতা খুলুন',
                'device_category': 'ডিভাইস ক্যাটাগরি *',
                'brand_name': 'ব্র্যান্ড নাম *',
                'model_name': 'মডেল নাম / নম্বর *',
                'release_year': 'মুক্তির / কেনার বছর',
                'screen_chipset': 'স্ক্রিন সাইজ / চিপসেট',
                'problem_category': 'প্রধান সমস্যা ক্যাটাগরি *',
                'issue_headline': 'সমস্যার শিরোনাম *',
                'detailed_symptoms': 'বিস্তারিত লক্ষণ ও ডিভাইসের ইতিহাস *',
                'upload_device_photos': 'ডিভাইসের ছবি আপলোড করুন (ঐচ্ছিক)',
                'pickup_logistics_kicker': 'পিকআপ লোকেশন ও লজিস্টিক্স',
                'rider_pickup': 'রাইডার কোথা থেকে ডিভাইস নেবে?',
                'pin_interactive_map': 'ইন্টার্যাক্টিভ ম্যাপে পিন',
                'use_map_location': 'ম্যাপ লোকেশন ব্যবহার',
                'manual_entry': 'সরাসরি লিখুন',
                'saved_profile': 'প্রোফাইল ঠিকানা',
                'logistics_mode': 'আপনি কীভাবে ডিভাইস জমা দেবেন? *',
                'opt_pickup_dropoff': 'রাইডার ডোরস্টেপ পিকআপ ও ফিরত (OTP যাচাইকৃত)',
                'opt_walk_in': 'সরাসরি শপে গিয়ে জমা দিন (মেরামত-এ পেমেন্ট, ৳০ ডেলিভারি)',
                'opt_home_visit': 'টেকনিশিয়ান অন-সাইট ডায়াগনস্টিক',
                'area_pickup': 'এলাকা / পাড়া *',
                'contact_phone': 'যোগাযোগ নম্বর *',
                'pickup_address': 'পূর্ণ পিকআপ / ডেলিভারি ঠিকানা',
                'estimated_budget': 'আনুমানিক বাজেট (৳)',
                'cancel_return': 'বাতিল ও ফিরে যান',
                'publish_request_btn': 'বিডিং মার্কেটপ্লেসে অর্ডার প্রকাশ করুন →',
                // catalog
                'fixed_price_packages_heading': 'নির্ধারিত মূল্যের মেরামত প্যাকেজ',
                'warranty_protected': 'ওয়ারেন্টি সুরক্ষিত',
                'all_categories': 'সব ক্যাটাগরি',
                'any_budget': 'যেকোনো বাজেট',
                'most_popular': 'সর্বাধিক জনপ্রিয়',
                'price_low_high': 'দাম: কম থেকে বেশি',
                'price_high_low': 'দাম: বেশি থেকে কম',
                'apply_filters': 'ফিল্টার প্রয়োগ',
                'fixed_price': 'নির্ধারিত দাম',
                'included_in_package': 'প্যাকেজে অন্তর্ভুক্ত:',
                'select_workshop': 'ওয়ার্কশপ নির্বাচন',
                'add_to_cart': 'কার্টে যোগ করুন',
                'no_packages_found': 'আপনার ফিল্টারে কোনো প্যাকেজ পাওয়া যায়নি।',
                'view_all_packages': 'সব প্যাকেজ দেখুন',
                // cart & checkout
                'cart_label': 'কার্ট',
                'your_service_cart': 'আপনার সার্ভিস কার্ট',
                'add_spare_parts_btn': '+ স্পেয়ার পার্টস যোগ',
                'add_packages_btn': '+ প্যাকেজ যোগ',
                'cart_empty': 'আপনার কার্ট খালি',
                'selected_workshop': 'নির্বাচিত ওয়ার্কশপ',
                'nearest_verified_workshop': 'নিকটস্থ যাচাইকৃত ওয়ার্কশপ',
                'verified_partner': 'যাচাইকৃত পার্টনার',
                'featured_badge': 'ফিচার্ড',
                'how_serviced_label': '১. কীভাবে ডিভাইসটি মেরামত করাতে চান? *',
                'courier_pickup_return': 'কুরিয়ার পিকআপ ও ফিরত',
                'inshop_walkin_repair': 'সরাসরি শপে মেরামত (Walk-In)',
                'schedule_later': 'পরে সময় নির্ধারণ করুন',
                'select_datetime': 'পছন্দের তারিখ ও সময় বেছে নিন',
                'regular_courier': 'সাধারণ কুরিয়ার',
                'express_courier': 'এক্সপ্রেস কুরিয়ার',
                'priority_dispatch': 'অগ্রাধিকারভিত্তিক দ্রুত ডিসপ্যাচ',
                'pickup_area': 'পিকআপ এলাকা',
                'pickup_address_req': 'পিকআপ ঠিকানা *',
                'pickup_street_address_req': 'পিকআপ রাস্তার ঠিকানা *',
                'map_pin': 'ম্যাপ পিন',
                'device_notes_optional': 'ডিভাইস মডেল ও নোট (ঐচ্ছিক)',
                'order_summary': 'অর্ডার সারসংক্ষেপ',
                'checkout_payment': 'চেকআউট ও পেমেন্ট',
                'promo_code': 'প্রোমো / ভাউচার কোড',
                'apply_btn': 'প্রয়োগ',
                'buyer_protection_fee': 'সার্ভিস ও ক্রেতা সুরক্ষা ফি',
                'total_payable': 'মোট প্রদেয়',
                'total_label': 'মোট',
                'payment_method': 'পেমেন্ট পদ্ধতি',
                'ssl_online_payment': 'SSLCommerz অনলাইন পেমেন্ট (সব মাধ্যম)',
                'bkash_online_payment': 'বিকাশ অনলাইন পেমেন্ট',
                'nagad_online_payment': 'নগদ অনলাইন পেমেন্ট',
                'confirm_booking': 'নিশ্চিত করুন',
                'back_to_cart': '← কার্টে ফিরে যান',
                'booking_checkout': 'বুকিং চেকআউট',
                'booking_checkout_sub': 'ডেলিভারি ধরন, সময়সূচি ও পেমেন্ট নিশ্চিত করুন।',
                'workshop_pickup_details': 'ওয়ার্কশপ ও পিকআপ বিবরণ',
                'fulfillment_option_req': 'সার্ভিস গ্রহণের ধরন *',
                'courier_tier_label': 'কুরিয়ার ধরন *',
                'preferred_datetime_req': 'পছন্দের তারিখ ও সময় *',
                // ai-consultant
                'ai_consultant': 'মিস্ত্রি এআই',
                'ai_hw_consultant': 'মিস্ত্রি এআই ডায়াগনস্টিক পরামর্শদাতা',
                'ai_consultant_sub': 'ওয়ার্কশপ বুক করার আগেই তাৎক্ষণিক লক্ষণ বিশ্লেষণ, সমস্যা নির্ণয় এবং প্রাথমিক মেরামত নির্দেশনা।',
                'ai_active': 'মিস্ত্রি এআই সক্রিয়',
                'device_category_label': 'ডিভাইস ক্যাটাগরি:',
                'post_repair_request_arrow': 'মেরামত অর্ডার দিন →',
                'analyzing_symptoms': 'ডিভাইসের লক্ষণ বিশ্লেষণ করা হচ্ছে...',
                'quick_prompts': 'দ্রুত সমস্যা প্রম্পট',
                'diagnostic_tips': 'ডায়াগনস্টিক টিপস'
            };
            var ph = {
                'search_header_placeholder': 'স্পেয়ার পার্টস, ওয়ার্কশপ বা নির্ধারিত প্যাকেজ খুঁজুন...',
                'search_parts_placeholder': 'ডিসপ্লে, ব্যাটারি, ল্যাপটপ কিবোর্ড, এসএসডি, মডেল খুঁজুন...',
                'search_packages_placeholder': 'ওএস সেটআপ, ক্লিনিং, টিউন-আপ খুঁজুন...',
                'ai_input_placeholder': 'আপনার ডিভাইসের সমস্যা লিখুন (যেমন: ম্যাকবুক চালু হয় কিন্তু স্ক্রিন কালো)...'
            };

            function apply(lang) {
                try {
                    lang = lang || localStorage.getItem('meramot_lang') || 'en';
                } catch (e) {
                    lang = lang || 'en';
                }
                document.querySelectorAll('[data-i18n]').forEach(function (el) {
                    if (el.dataset.i18nOriginal === undefined) {
                        el.dataset.i18nOriginal = el.textContent;
                    }
                    var key = el.getAttribute('data-i18n');
                    el.textContent = (lang === 'bn' && bn[key]) ? bn[key] : el.dataset.i18nOriginal;
                });
                document.querySelectorAll('[data-i18n-placeholder]').forEach(function (el) {
                    if (el.dataset.i18nPlaceholderOriginal === undefined) {
                        el.dataset.i18nPlaceholderOriginal = el.getAttribute('placeholder') || '';
                    }
                    var pKey = el.getAttribute('data-i18n-placeholder');
                    el.setAttribute('placeholder', (lang === 'bn' && ph[pKey]) ? ph[pKey] : el.dataset.i18nPlaceholderOriginal);
                });
                document.documentElement.lang = (lang === 'bn') ? 'bn' : 'en';
                if (lang === 'bn' && typeof window.meramotEnsureBnFont === 'function') {
                    window.meramotEnsureBnFont();
                }
            }

            function t(key, fallback) {
                var lang = 'en';
                try {
                    lang = localStorage.getItem('meramot_lang') || 'en';
                } catch (e) {}
                return (lang === 'bn' && bn[key]) ? bn[key] : (fallback || key);
            }

            return { apply: apply, t: t };
        })();

        window.MeramotI18n.apply();
        document.addEventListener('DOMContentLoaded', function () { window.MeramotI18n.apply(); });
        window.addEventListener('meramot-softnav-complete', function () { window.MeramotI18n.apply(); });
        window.addEventListener('meramot:region-updated', function () { window.MeramotI18n.apply(); });
