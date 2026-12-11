<?php
// Isolated policy/regression tests. No WordPress database or customer data.
define('ABSPATH', __DIR__);
function add_action(...$args) {}
function add_filter(...$args) {}
function get_woocommerce_currency() { return $GLOBALS['currency']; }
function get_option($key, $default = false) { return $GLOBALS['config'] ?? $default; }
function wp_parse_args($a, $b) { return array_merge($b, $a); }
function absint($value) { return abs((int)$value); }
function taxonomy_exists($a) { return false; }
function wc_get_product($id) { return $GLOBALS['products'][$id] ?? false; }
define('OBJECT', 'OBJECT');
function get_page_by_path($slug, $type, $post_type) { return isset($GLOBALS['slugs'][$slug]) ? (object)array('ID'=>$GLOBALS['slugs'][$slug]) : null; }
function wc_add_notice($text, $kind) {}
require __DIR__.'/../infra/plugins/vesta-cart-gifts/vesta-cart-gifts.php';

function eq($actual, $expected, $message) {
    if ($actual !== $expected) throw new RuntimeException($message . ': '.var_export($actual, true).' != '.var_export($expected, true));
    echo "PASS $message\n";
}
function call_private($name, ...$args) {
    $method = new ReflectionMethod(VC_Vesta_Cart_Gifts::class, $name);
    $method->setAccessible(true);
    return $method->invoke(null, ...$args);
}
class GiftProduct {
    public $id, $type, $parent, $attrs, $children, $stock, $price = 100000;
    function __construct($id, $type='simple', $parent=0, $attrs=array(), $children=array(), $stock=10) {
        $this->id=$id;$this->type=$type;$this->parent=$parent;$this->attrs=$attrs;$this->children=$children;$this->stock=$stock;
    }
    function get_id(){return $this->id;}
    function get_status(){return 'publish';}
    function is_type($t){return $this->type===$t;}
    function get_parent_id(){return $this->parent;}
    function get_children(){return $this->children;}
    function get_attributes(){return $this->attrs;}
    function get_variation_attributes(){return $this->attrs;}
    function get_stock_managed_by_id(){return $this->id;}
    function get_stock_quantity(){return $this->stock;}
    function managing_stock(){return true;}
    function is_in_stock(){return $this->stock>0;}
    function is_purchasable(){return true;}
    function set_price($price){$this->price=$price;}
}
class GiftCart {
    public $cart_contents, $calculations = 0;
    function __construct($items){$this->cart_contents=$items;}
    function get_cart(){return $this->cart_contents;}
    function set_quantity($key,$qty,$recalc){$this->cart_contents[$key]['quantity']=$qty;}
    function remove_cart_item($key){unset($this->cart_contents[$key]);}
    function calculate_totals(){++$this->calculations;VC_Vesta_Cart_Gifts::zero($this);VC_Vesta_Cart_Gifts::reconcile($this);}
}
$cases=array(0=>0,399999=>0,400000=>1,999999=>1,1000000=>2,1999999=>2,2000000=>3,2999999=>3,3000000=>4,3999999=>4,4000000=>5,10000000=>5);
foreach($cases as $amount=>$cap) eq(VC_Vesta_Cart_Gifts::cap($amount),$cap,"cap $amount");
foreach(array('کد#58','کد ۵۸','۵۸','58','code-58','کد#٥٨','#58') as $label) {
    eq(call_private('matches_code',new GiftProduct(1,'variation',2,array('pa_color'=>$label)),'58'),true,"exact shade $label");
}
foreach(array('کد#580','کد#158','58-2','کد#۵۹','') as $label) {
    eq(call_private('matches_code',new GiftProduct(1,'variation',2,array('pa_color'=>$label)),'58'),false,"reject shade $label");
}
foreach(array('4','04','کد۰۴','کد#04') as $label) {
    eq(call_private('matches_code',new GiftProduct(1,'variation',2,array('pa_color'=>$label)),'4'),true,"Pink Coco exact shade $label");
}
foreach(array('40','040','14','004','کد05') as $label) {
    eq(call_private('matches_code',new GiftProduct(1,'variation',2,array('pa_color'=>$label)),'4'),false,"Pink Coco reject shade $label");
}
$mark=VC_Vesta_Cart_Gifts::MARK;
$paid=new GiftProduct(101,'variation',100,array('pa_color'=>'کد#58'),array(),3);
$other=new GiftProduct(102,'variation',100,array('pa_color'=>'کد#930'));
$GLOBALS['products']=array(100=>new GiftProduct(100,'variable',0,array(),array(101,102)),101=>$paid,102=>$other);
$GLOBALS['slugs']=array('رژ-لب-کاسه-ای-novo'=>100);
$GLOBALS['config']=array('enabled'=>true,'ids'=>array(101,102));
$GLOBALS['currency']='IRT';
$line=array('product_id'=>100,'variation_id'=>101,'data'=>$paid,'quantity'=>2,'line_total'=>2500000,'line_tax'=>0);
$gift=$line;$gift[$mark]=1;$gift['quantity']=3;$gift['line_total']=0;
$bad=$gift;$bad['variation_id']=102;$bad['data']=$other;
$cart=new GiftCart(array('paid'=>$line,'gift'=>$gift,'wrong'=>$bad));
eq(VC_Vesta_Cart_Gifts::amount($cart),2500000.0,'discounted merchandise only');
$GLOBALS['currency']='IRR';
eq(VC_Vesta_Cart_Gifts::amount($cart),250000.0,'rial conversion');
$GLOBALS['currency']='EUR';
eq(VC_Vesta_Cart_Gifts::amount($cart),0,'unsupported currency fails closed');
$GLOBALS['currency']='IRT';
eq(array_keys(call_private('allowed')),array(101),'restrict to exact approved shade');
VC_Vesta_Cart_Gifts::zero($cart);
eq($cart->cart_contents['gift']['data']->price,0,'gift price zero');
eq($cart->cart_contents['paid']['data']->price,100000,'paid price unchanged');
VC_Vesta_Cart_Gifts::reconcile($cart);
eq($cart->cart_contents['gift']['quantity'],1,'paid and gift share physical inventory');
eq(isset($cart->cart_contents['wrong']),false,'unauthorized shade removed');
eq(VC_Vesta_Cart_Gifts::coupon(true,$paid,null,$gift),false,'coupons exclude gifts');
eq(VC_Vesta_Cart_Gifts::coupon(true,$paid,null,$line),true,'paid coupon not changed');
$cart->cart_contents['paid']['line_total']=399999;
VC_Vesta_Cart_Gifts::reconcile($cart);
eq(isset($cart->cart_contents['gift']),false,'below threshold removes gifts');
$cart->cart_contents['paid']['line_total']=4000000;
$cart->cart_contents['gift']=$gift;
$GLOBALS['config']['enabled']=false;
VC_Vesta_Cart_Gifts::reconcile($cart);
eq(isset($cart->cart_contents['gift']),false,'disabled removes old session gifts');
echo "GIFT_POLICY_TESTS_OK\n";
