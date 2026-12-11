<?php
/**
 * Plugin Name: Vesta Cart Gift Campaign
 * Description: Opt-in, stock-aware cart gifts with a WooCommerce admin switch.
 * Version: 0.2.1
 * Requires PHP: 7.4
 */
defined('ABSPATH') || exit;

final class VC_Vesta_Cart_Gifts {
    const OPTION = 'vc_vesta_cart_gifts_v1';
    const MARK = '_vc_vesta_campaign_gift';

    public static function boot() {
        add_action('admin_menu', array(__CLASS__, 'admin_menu'));
        add_action('admin_post_vc_vesta_save_gifts', array(__CLASS__, 'save'));
        add_action('woocommerce_before_calculate_totals', array(__CLASS__, 'zero'), 10000);
        add_action('woocommerce_after_calculate_totals', array(__CLASS__, 'reconcile'), 30);
        add_action('woocommerce_cart_loaded_from_session', array(__CLASS__, 'load'), 30);
        add_action('woocommerce_before_cart', array(__CLASS__, 'render'));
        add_action('template_redirect', array(__CLASS__, 'submit'), 9);
        add_action('woocommerce_check_cart_items', array(__CLASS__, 'check'));
        add_action('woocommerce_checkout_create_order_line_item', array(__CLASS__, 'order_line'), 10, 4);
        add_filter('woocommerce_get_item_data', array(__CLASS__, 'item_data'), 10, 2);
        add_filter('woocommerce_coupon_is_valid_for_product', array(__CLASS__, 'coupon'), 10, 4);
    }

    private static function config() {
        $raw = get_option(self::OPTION, array());
        return wp_parse_args(is_array($raw) ? $raw : array(), array('enabled' => false, 'ids' => array()));
    }

    public static function tiers() {
        return array(400000 => 1, 1000000 => 2, 2000000 => 3, 3000000 => 4, 4000000 => 5);
    }

    public static function cap($toman) {
        $cap = 0;
        foreach (self::tiers() as $minimum => $number) {
            if ($toman >= $minimum) $cap = $number;
        }
        return $cap;
    }

    private static function factor() {
        // Fail closed on unknown currencies. No global currency/price changes.
        $currency = get_woocommerce_currency();
        if ($currency === 'IRR') return 10;
        if (in_array($currency, array('IRT', 'TMN', 'TOMAN'), true)) return 1;
        return 0;
    }

    public static function amount($cart) {
        $factor = self::factor();
        if (!$factor) return 0;
        $amount = 0.0;
        foreach ($cart->get_cart() as $item) {
            if (empty($item[self::MARK])) {
                $amount += (float) ($item['line_total'] ?? 0) + (float) ($item['line_tax'] ?? 0);
            }
        }
        return round($amount / $factor, 4);
    }

    private static function normalize($text) {
        $text = rawurldecode((string) $text);
        return trim(strtr($text, array('۰'=>'0','۱'=>'1','۲'=>'2','۳'=>'3','۴'=>'4','۵'=>'5','۶'=>'6','۷'=>'7','۸'=>'8','۹'=>'9','٠'=>'0','١'=>'1','٢'=>'2','٣'=>'3','٤'=>'4','٥'=>'5','٦'=>'6','٧'=>'7','٨'=>'8','٩'=>'9')));
    }

    private static function matches_code($variation, $code) {
        foreach ($variation->get_attributes() as $attribute => $value) {
            $labels = array($value);
            if (taxonomy_exists($attribute)) {
                $term = get_term_by('slug', $value, $attribute);
                if ($term && !is_wp_error($term)) $labels[] = $term->name;
            }
            foreach ($labels as $label) {
                if (preg_match('/^(?:(?:کد|code|رنگ|shade|color)[\s_\-:#]*|#)?' . ($code === '4' ? '0?4' : preg_quote((string) $code, '/')) . '$/iu', self::normalize($label))) return true;
            }
        }
        return false;
    }

    private static function catalog() {
        $rules = array(
            'کرم-لب-رنگی-xixi' => 'all',
            'رژ-لب-کاسه-ای-novo' => '58',
            'لیپ-گلاس-سر-قلبی-شفاف-gege-bear-کد-1128' => 'all',
            'خط-چشم-ماژیکی-beauty-city-مدل-پر' => 'all',
            'رژ-لب-ژله-ای-gege-bear' => '2',
            'لیپ-ماد-قلبی-gege-bear' => 'all',
            'رژگونه-شاین-دار-پینک-کوکو-pink-coco' => '4',
        );
        static $rows = null;
        if ($rows !== null) return $rows;
        $rows = array();
        foreach ($rules as $slug => $rule) {
            $post = get_page_by_path($slug, OBJECT, 'product');
            $parent = $post ? wc_get_product($post->ID) : false;
            $items = array();
            if ($parent && $parent->get_status() === 'publish') {
                if ($parent->is_type('variable')) {
                    foreach ($parent->get_children() as $id) {
                        $item = wc_get_product($id);
                        if (!$item || !$item->is_type('variation') || $item->get_status() !== 'publish') continue;
                        if ($rule === 'all' || self::matches_code($item, $rule)) $items[$id] = $item;
                    }
                    // Restricted code must map unambiguously to one actual variation.
                    if ($rule !== 'all' && count($items) !== 1) $items = array();
                } elseif ($parent->is_type('simple') && $rule === 'all') {
                    $items[$parent->get_id()] = $parent;
                }
            }
            $rows[] = array('slug'=>$slug, 'rule'=>$rule, 'parent'=>$parent, 'items'=>$items);
        }
        return $rows;
    }

    private static function physical_stock($item, $qty) {
        if (!$item->managing_stock()) return $item->is_in_stock() && !$item->is_on_backorder($qty);
        $stock = $item->get_stock_quantity();
        if ($stock === null && $item->is_type('variation')) {
            $parent = wc_get_product($item->get_stock_managed_by_id());
            $stock = $parent ? $parent->get_stock_quantity() : null;
        }
        return $stock !== null && (float) $stock >= $qty;
    }

    private static function available($item) {
        if (!$item || $item->get_status() !== 'publish' || !$item->is_purchasable() ||
            !$item->is_in_stock() || !self::physical_stock($item, 1)) return false;
        if ($item->is_type('variation')) {
            if (in_array('', $item->get_variation_attributes(), true)) return false;
            $parent = wc_get_product($item->get_parent_id());
            if (!$parent || $parent->get_status() !== 'publish') return false;
        }
        return $item->is_type('simple') || $item->is_type('variation');
    }

    private static function allowed() {
        $cfg = self::config();
        if (empty($cfg['enabled']) || !self::factor()) return array();
        $selected = array_map('absint', (array) $cfg['ids']);
        $allowed = array();
        foreach (self::catalog() as $row) {
            foreach ($row['items'] as $id => $item) {
                if (in_array((int) $id, $selected, true) && self::available($item)) $allowed[(int) $id] = $item;
            }
        }
        return $allowed;
    }

    private static function item_id($item) {
        return (int) (!empty($item['variation_id']) ? $item['variation_id'] : $item['product_id']);
    }

    private static function count_gifts($cart) {
        $count = 0;
        foreach ($cart->get_cart() as $item) {
            if (!empty($item[self::MARK])) $count += (int) $item['quantity'];
        }
        return $count;
    }

    public static function load($cart) {
        // WooCommerce recalculates on session changes; enforce even if old totals were cached.
        foreach ($cart->get_cart() as $item) {
            if (!empty($item[self::MARK])) {
                $cart->calculate_totals();
                break;
            }
        }
    }

    public static function zero($cart) {
        foreach ($cart->get_cart() as $key => $item) {
            if (!empty($item[self::MARK]) && isset($item['data'])) {
                // Do not mutate a product instance potentially shared by paid cart lines.
                $cart->cart_contents[$key]['data'] = clone $item['data'];
                $cart->cart_contents[$key]['data']->set_price(0);
            }
        }
    }

    public static function reconcile($cart) {
        static $busy = false;
        if ($busy || !self::count_gifts($cart)) return;
        $busy = true;
        try {
            $allowed = self::allowed();
            $remaining = $allowed ? self::cap(self::amount($cart)) : 0;
            $changed = false;
            $paid_stock = array();
            foreach ($cart->get_cart() as $item) {
                if (empty($item[self::MARK]) && !empty($item['data'])) {
                    $id = $item['data']->get_stock_managed_by_id();
                    $paid_stock[$id] = ($paid_stock[$id] ?? 0) + (int) $item['quantity'];
                }
            }
            foreach ($cart->get_cart() as $key => $item) {
                if (empty($item[self::MARK])) continue;
                $id = self::item_id($item);
                $qty = (int) $item['quantity'];
                $keep = isset($allowed[$id]) ? min($qty, $remaining) : 0;
                if ($keep) {
                    $p = $allowed[$id];
                    $stock_id = $p->get_stock_managed_by_id();
                    $already = $paid_stock[$stock_id] ?? 0;
                    while ($keep > 0 && !self::physical_stock($p, $already + $keep)) --$keep;
                    $paid_stock[$stock_id] = $already + $keep;
                }
                $remaining -= $keep;
                if ($keep !== $qty) {
                    $changed = true;
                    if ($keep) $cart->set_quantity($key, $keep, false);
                    else $cart->remove_cart_item($key);
                }
            }
            if ($changed) {
                $cart->calculate_totals();
                if (function_exists('wc_add_notice')) wc_add_notice('تعداد هدیه‌ها با مبلغ خرید و موجودی به‌روزرسانی شد.', 'notice');
            }
        } finally {
            $busy = false;
        }
    }

    public static function coupon($valid, $product, $coupon, $values) {
        return !empty($values[self::MARK]) ? false : $valid;
    }

    public static function check() {
        $cart = WC()->cart;
        if (!$cart || !self::count_gifts($cart)) return;
        $cart->calculate_totals();
        $allowed = self::allowed();
        $count = self::count_gifts($cart);
        if ($count > self::cap(self::amount($cart)) || ($count && !$allowed)) {
            wc_add_notice('لطفاً هدیه‌های سبد خرید را دوباره بررسی کنید.', 'error');
            return;
        }
        foreach ($cart->get_cart() as $item) {
            if (!empty($item[self::MARK]) && (!isset($allowed[self::item_id($item)]) || (float) $item['line_total'] !== 0.0 || (float) $item['line_tax'] !== 0.0)) {
                wc_add_notice('یکی از هدیه‌های سبد خرید معتبر نیست.', 'error');
                break;
            }
        }
    }

    public static function submit() {
        if (!is_cart() || empty($_POST['vc_vesta_add_gift']) || !WC()->cart) return;
        $nonce = isset($_POST['vc_vesta_gift_nonce']) ? sanitize_text_field(wp_unslash($_POST['vc_vesta_gift_nonce'])) : '';
        if (!wp_verify_nonce($nonce, 'vc_vesta_add_gift')) {
            wc_add_notice('لطفاً صفحه را تازه‌سازی کنید و دوباره تلاش کنید.', 'error');
        } else {
            $cart = WC()->cart;
            $cart->calculate_totals();
            $allowed = self::allowed();
            $id = isset($_POST['vc_vesta_gift_id']) ? absint($_POST['vc_vesta_gift_id']) : 0;
            if (!isset($allowed[$id]) || self::count_gifts($cart) >= self::cap(self::amount($cart))) {
                wc_add_notice('این هدیه در حال حاضر قابل انتخاب نیست.', 'error');
            } else {
                $p = $allowed[$id];
                try {
                    $is_variation = $p->is_type('variation');
                    $parent = $is_variation ? $p->get_parent_id() : $id;
                    $variation = $is_variation ? $id : 0;
                    $attributes = $is_variation ? $p->get_variation_attributes() : array();
                    if (apply_filters('woocommerce_add_to_cart_validation', true, $parent, 1, $variation, $attributes, array(self::MARK => 1))) {
                        $before = self::count_gifts($cart);
                        $key = $cart->add_to_cart($parent, 1, $variation, $attributes, array(self::MARK => 1));
                        $cart->calculate_totals();
                        if ($key && self::count_gifts($cart) > $before) wc_add_notice('هدیه به سبد خرید اضافه شد.', 'success');
                    }
                } catch (Exception $e) {
                    wc_add_notice('هدیه قابل افزودن نیست. لطفاً موجودی و سبد خرید را بررسی کنید.', 'error');
                }
            }
        }
        wp_safe_redirect(wc_get_cart_url());
        exit;
    }

    private static function label($p) {
        if ($p->is_type('variation')) {
            $parent = wc_get_product($p->get_parent_id());
            return ($parent ? $parent->get_name() : $p->get_name()) . ' — ' . wp_strip_all_tags(wc_get_formatted_variation($p, true, true, false));
        }
        return $p->get_name();
    }

    private static function fa($n) {
        return strtr(number_format($n), array('0'=>'۰','1'=>'۱','2'=>'۲','3'=>'۳','4'=>'۴','5'=>'۵','6'=>'۶','7'=>'۷','8'=>'۸','9'=>'۹',','=>'٬'));
    }

    public static function render() {
        $allowed = self::allowed();
        $cart = WC()->cart;
        if (!$allowed || !$cart || $cart->is_empty()) return;
        $amount = self::amount($cart);
        $cap = self::cap($amount);
        $remaining = max(0, $cap - self::count_gifts($cart));
        echo '<section dir="rtl" class="vc-vesta-cart-gift" style="border:1px solid #e8c7d4;background:#fff7fa;border-radius:16px;padding:10px;margin:0 0 12px;max-width:100%;min-width:0;box-sizing:border-box;overflow:hidden">';
        echo '<h3 style="margin:0 0 4px;font-size:16px">هدیه ویژه خرید از وستا 🎁</h3>';
        if ($cap) {
            echo '<p style="margin:3px 0;font-size:12px;line-height:1.6">سهم شما: ' . esc_html(self::fa($cap)) . ' هدیه رایگان | قابل انتخاب: ' . esc_html(self::fa($remaining)) . '</p>';
        } else {
            echo '<p style="margin:3px 0;font-size:12px;line-height:1.6">با خرید از ۴۰۰ هزار تومان، هدیه رایگان انتخاب کن.</p>';
        }
        foreach (self::tiers() as $minimum => $number) {
            if ($minimum > $amount) {
                echo '<p style="margin:3px 0;font-size:12px;line-height:1.6">فقط ' . esc_html(self::fa(ceil($minimum - $amount))) . ' تومان تا دریافت ' . esc_html(self::fa($number)) . ' هدیه!</p>';
                break;
            }
        }
        echo '<div aria-label="مراحل دریافت هدیه" style="display:flex;gap:6px;margin:6px 0">';
        foreach (self::tiers() as $minimum => $number) {
            echo '<div style="flex:1;text-align:center;min-width:0;font-size:12px"><div style="height:5px;border-radius:5px;background:' . ($cap >= $number ? '#b84d77' : '#eadde2') . '"></div>' . esc_html(self::fa($number)) . ' هدیه</div>';
        }
        echo '</div>';
        if ($remaining) {
            echo '<p style="margin:3px 0;font-size:12px;line-height:1.6">برای دیدن همه هدیه‌ها به طرفین بکش. تاریخ انقضا در صفحه محصول.</p>';
            $groups = array();
            foreach ($allowed as $id => $p) {
                $parent = $p->is_type('variation') ? wc_get_product($p->get_parent_id()) : $p;
                if (!$parent) continue;
                $groups[$parent->get_id()]['parent'] = $parent;
                $groups[$parent->get_id()]['items'][$id] = $p;
            }
            echo '<div style="display:flex;flex-wrap:nowrap;overflow-x:auto;overflow-y:hidden;scroll-snap-type:x proximity;gap:8px;padding:2px 0 7px;max-width:100%;min-width:0;-webkit-overflow-scrolling:touch">';
            foreach ($groups as $parent_id => $group) {
                $parent = $group['parent'];
                $field = 'vc-vesta-gift-id-' . $parent_id;
                echo '<form method="post" action="' . esc_url(wc_get_cart_url()) . '" style="flex:0 0 132px;width:132px;min-width:132px;max-width:132px;box-sizing:border-box;scroll-snap-align:start;background:#fff;border:1px solid #eadde2;border-radius:9px;padding:7px;display:flex;flex-direction:column;gap:4px;margin:0">';
                echo '<a href="' . esc_url($parent->get_permalink()) . '" target="_blank" rel="noopener" style="color:inherit;text-decoration:none">';
                echo wp_kses_post($parent->get_image('woocommerce_thumbnail', array('style'=>'width:100%;height:auto;max-height:62px;height:62px;object-fit:contain;display:block;margin-bottom:3px')));
                echo '<strong style="font-size:11px;line-height:1.5;min-height:33px;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden">' . esc_html($parent->get_name()) . '</strong></a>';
                echo '<small style="color:#873957;font-weight:600;font-size:11px">رایگان</small>';
                echo '<input type="hidden" name="vc_vesta_gift_nonce" value="' . esc_attr(wp_create_nonce('vc_vesta_add_gift')) . '">';
                if ($parent->is_type('variable')) {
                    echo '<label for="' . esc_attr($field) . '" style="font-size:11px;margin:0">انتخاب رنگ</label><select required name="vc_vesta_gift_id" id="' . esc_attr($field) . '" style="width:100%;min-height:30px;height:30px;font-size:11px;padding:2px 5px;margin:0">';
                    echo '<option value="">انتخاب رنگ</option>';
                    foreach ($group['items'] as $id => $p) {
                        $label = wp_strip_all_tags(wc_get_formatted_variation($p, true, true, false));
                        echo '<option value="' . esc_attr($id) . '">' . esc_html($label) . '</option>';
                    }
                    echo '</select>';
                } else {
                    echo '<input type="hidden" name="vc_vesta_gift_id" value="' . esc_attr($parent_id) . '">';
                }
                echo '<button class="button" type="submit" name="vc_vesta_add_gift" value="1" style="margin-top:auto;background:#b84d77;color:#fff;border-radius:6px;min-height:32px;padding:5px 3px;font-size:11px;line-height:1.4;white-space:normal;width:100%">انتخاب هدیه</button></form>';
            }
            echo '</div>';
        } else if ($cap) {
            echo '<p style="margin:3px 0;font-size:12px;line-height:1.6">همه هدیه‌های قابل انتخابت رو به سبد اضافه کردی.</p>';
        }
        echo '</section>';
    }

    public static function item_data($data, $item) {
        if (!empty($item[self::MARK])) $data[] = array('key'=>'نوع محصول', 'value'=>'هدیه رایگان کمپین وستا');
        return $data;
    }

    public static function order_line($line, $key, $values, $order) {
        if (!empty($values[self::MARK])) {
            $line->add_meta_data(self::MARK, '1', true);
            $line->add_meta_data('نوع محصول', 'هدیه رایگان کمپین وستا', true);
        }
    }

    public static function admin_menu() {
        add_submenu_page('woocommerce', 'کمپین هدیه وستا', 'کمپین هدیه وستا', 'manage_woocommerce', 'vc-vesta-gifts', array(__CLASS__, 'admin'));
    }

    public static function admin() {
        if (!current_user_can('manage_woocommerce')) return;
        $cfg = self::config();
        echo '<div class="wrap" dir="rtl"><h1>کمپین هدیه وستا</h1>';
        echo '<p>مبلغ کالاها پس از تخفیف، همراه مالیات کالا در صورت وجود و بدون ارسال محاسبه می‌شود.</p>';
        echo '<p>۴۰۰ هزار: ۱ | ۱ میلیون: ۲ | ۲ میلیون: ۳ | ۳ میلیون: ۴ | ۴ میلیون و بیشتر: ۵ هدیه</p>';
        if (!self::factor()) echo '<p>واحد پول شناسایی نشده؛ کمپین غیرفعال می‌ماند.</p>';
        else echo '<p>واحد پول ووکامرس: ' . esc_html(get_woocommerce_currency()) . '</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '"><input type="hidden" name="action" value="vc_vesta_save_gifts">';
        wp_nonce_field('vc_vesta_save_gifts');
        echo '<p><label><input type="checkbox" name="enabled" value="1" ' . checked(!empty($cfg['enabled']), true, false) . '> فعال کردن کمپین</label></p>';
        foreach (self::catalog() as $row) {
            echo '<fieldset style="border:1px solid #ddd;padding:12px;margin:12px 0"><legend>' . esc_html($row['parent'] ? $row['parent']->get_name() : $row['slug']) . '</legend>';
            if (!$row['items']) echo '<p>محصول یا کد دقیق پیدا نشد؛ هیچ هدیه‌ای برای این محصول فعال نمی‌شود.</p>';
            foreach ($row['items'] as $id => $p) {
                $selected = in_array((int) $id, array_map('absint', (array) $cfg['ids']), true);
                if (!get_option(self::OPTION, false)) $selected = self::available($p);
                echo '<p><label><input type="checkbox" name="ids[]" value="' . esc_attr($id) . '" ' . checked($selected, true, false) . '> ' . esc_html(self::label($p)) . ' (#' . esc_html($id) . ') — ' . (self::available($p) ? 'موجود و قابل سفارش' : 'در حال حاضر غیرقابل سفارش') . '</label></p>';
            }
            echo '</fieldset>';
        }
        submit_button('ذخیره تنظیمات');
        echo '</form></div>';
    }

    public static function save() {
        if (!current_user_can('manage_woocommerce')) wp_die('Forbidden', '', array('response'=>403));
        check_admin_referer('vc_vesta_save_gifts');
        $ids = isset($_POST['ids']) && is_array($_POST['ids']) ? array_map('absint', wp_unslash($_POST['ids'])) : array();
        $valid = array();
        foreach (self::catalog() as $row) $valid = array_merge($valid, array_keys($row['items']));
        $ids = array_values(array_unique(array_intersect($ids, $valid)));
        update_option(self::OPTION, array('enabled'=>!empty($_POST['enabled']) && !empty($ids) && (bool) self::factor(), 'ids'=>$ids), false);
        wp_safe_redirect(admin_url('admin.php?page=vc-vesta-gifts'));
        exit;
    }
}

add_action('plugins_loaded', function () {
    if (class_exists('WooCommerce') && in_array(strtolower((string) wp_parse_url(home_url(), PHP_URL_HOST)), array('vesta-cosmetics.ir', 'www.vesta-cosmetics.ir'), true)) {
        VC_Vesta_Cart_Gifts::boot();
    }
}, 30);
