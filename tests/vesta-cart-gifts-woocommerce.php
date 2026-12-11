<?php
// Only run inside a disposable, synthetic WooCommerce installation.
if (!defined('ABSPATH') || getenv('VC_GIFT_DISPOSABLE') !== '1' || get_option('blogname') !== 'Vesta Gift CI') {
    throw new RuntimeException('Disposable test environment required');
}
function gift_assert($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS WC $message\n";
}
update_option('woocommerce_currency', 'IRT');
update_option('woocommerce_calc_taxes', 'no');
update_option('woocommerce_enable_coupons', 'yes');

$paid = new WC_Product_Simple();
$paid->set_name('Synthetic paid product');
$paid->set_regular_price('1000000');
$paid->set_status('publish');
$paid->set_manage_stock(true);
$paid->set_stock_quantity(50);
$paid->save();

$parent = new WC_Product_Variable();
$parent->set_name('Synthetic NOVO');
$parent->set_slug('رژ-لب-کاسه-ای-novo');
$parent->set_status('publish');
$attribute = new WC_Product_Attribute();
$attribute->set_name('color');
$attribute->set_options(array('کد#58','کد#930'));
$attribute->set_visible(true);
$attribute->set_variation(true);
$parent->set_attributes(array($attribute));
$parent->save();
$make_variation = function($color) use ($parent) {
    $v = new WC_Product_Variation();
    $v->set_parent_id($parent->get_id());
    $v->set_attributes(array('color'=>$color));
    $v->set_status('publish');
    $v->set_regular_price('100000');
    $v->set_manage_stock(true);
    $v->set_stock_quantity(10);
    $v->save();
    return $v;
};
$good = $make_variation('کد#58');
$bad = $make_variation('کد#930');
WC_Product_Variable::sync($parent->get_id());
wc_delete_product_transients($parent->get_id());

gift_assert(class_exists('VC_Vesta_Cart_Gifts'), 'plugin loaded');
gift_assert(has_action('woocommerce_before_calculate_totals',array('VC_Vesta_Cart_Gifts','zero')) !== false, 'native totals hook');
update_option(VC_Vesta_Cart_Gifts::OPTION, array('enabled'=>true,'ids'=>array($good->get_id(),$bad->get_id())), false);
$method = new ReflectionMethod(VC_Vesta_Cart_Gifts::class,'allowed');
$method->setAccessible(true);
$allowed = $method->invoke(null);
gift_assert(isset($allowed[$good->get_id()]) && !isset($allowed[$bad->get_id()]),'native catalog exact variation');
wc_load_cart();
$cart = WC()->cart;
$cart->empty_cart();
$paid_key = $cart->add_to_cart($paid->get_id(),1);
$mark = VC_Vesta_Cart_Gifts::MARK;
$normal_key = $cart->add_to_cart($parent->get_id(),1,$good->get_id(),$good->get_variation_attributes());
$gift_key = $cart->add_to_cart($parent->get_id(),1,$good->get_id(),$good->get_variation_attributes(),array($mark=>1));
$cart->calculate_totals();
gift_assert($paid_key && $normal_key && $gift_key && $normal_key !== $gift_key,'separate paid and gift cart rows');
gift_assert((float)$cart->get_cart_item($normal_key)['line_total'] === 100000.0,'paid variant remains priced');
gift_assert((float)$cart->get_cart_item($gift_key)['line_total'] === 0.0,'native gift line is zero');
gift_assert((float)VC_Vesta_Cart_Gifts::amount($cart) === 1100000.0,'native discounted merchandise total');
$cart->set_quantity($gift_key,5);
gift_assert((int)$cart->get_cart_item($gift_key)['quantity'] === 2,'native quantity cap');
$item = new WC_Order_Item_Product();
$item->set_product($good);
$item->set_quantity(2);
$item->set_subtotal(0);
$item->set_total(0);
do_action('woocommerce_checkout_create_order_line_item',$item,$gift_key,$cart->get_cart_item($gift_key),new WC_Order());
gift_assert((string)$item->get_meta($mark)==='1','native order line metadata');
$order_id = WC()->checkout()->create_order(array(
    'billing_first_name'=>'Synthetic', 'billing_last_name'=>'CI',
    'billing_email'=>'ci@example.invalid', 'billing_country'=>'IR',
    'billing_address_1'=>'Disposable test address', 'billing_city'=>'Test',
    'payment_method'=>'', 'shipping_method'=>array(),
));
gift_assert(!is_wp_error($order_id) && $order_id > 0,'synthetic native order created');
$order = wc_get_order($order_id);
$gift_qty = 0;
foreach ($order->get_items() as $line) {
    if ($line->get_meta($mark)) {
        gift_assert((float)$line->get_total() === 0.0 && (int)$line->get_variation_id() === $good->get_id(), 'persisted exact zero-price gift variation');
        $gift_qty += (int)$line->get_quantity();
    }
}
gift_assert($gift_qty === 2,'persisted gift quantity');
gift_assert((float)$order->get_total() === (float)$cart->get_total('edit'),'native order totals match cart');
wc_maybe_reduce_stock_levels($order_id);
gift_assert((int)wc_get_product($good->get_id())->get_stock_quantity() === 7,'native stock reduction includes paid and gift units');
wc_maybe_increase_stock_levels($order_id);
gift_assert((int)wc_get_product($good->get_id())->get_stock_quantity() === 10,'native stock restoration includes gifts');
$order->delete(true);

$coupon = new WC_Coupon();
$coupon->set_code('synthetic-gift-ci');
$coupon->set_discount_type('fixed_cart');
$coupon->set_amount(800000);
$coupon->save();
gift_assert($cart->apply_coupon('synthetic-gift-ci'),'native coupon accepted');
$cart->calculate_totals();
gift_assert(!$cart->get_cart_item($gift_key),'gift removed when coupon reduces total below threshold');
$cart->remove_coupon('synthetic-gift-ci');
$gift_key = $cart->add_to_cart($parent->get_id(),1,$good->get_id(),$good->get_variation_attributes(),array($mark=>1));
$cart->calculate_totals();
gift_assert((bool)$cart->get_cart_item($gift_key),'gift restored via explicit selection');
update_option(VC_Vesta_Cart_Gifts::OPTION,array('enabled'=>false,'ids'=>array($good->get_id())),false);
$cart->calculate_totals();
gift_assert(!$cart->get_cart_item($gift_key),'disable removes gift from native cart');
$cart->empty_cart();
echo "NATIVE_WOOCOMMERCE_GIFT_TESTS_OK\n";
