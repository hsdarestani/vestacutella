<?php
// Scoped replacement of the first existing homepage promo banner.
if (PHP_SAPI !== 'cli' || $argc !== 4) exit(10);
require '/var/www/html/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== 'vesta-cosmetics.ir' || (int)get_option('page_on_front') !== 59383) exit(11);
$mode=$argv[1]; $asset=$argv[2]; $backup=$argv[3];
$id=59383;
function vc_festival_set_content($id,$content) {
    // Preserve trusted existing WPBakery markup byte-for-byte, changing one tag only.
    remove_filter('content_save_pre','wp_filter_post_kses');
    $r=wp_update_post(wp_slash(array('ID'=>$id,'post_content'=>$content)),true);
    if(is_wp_error($r)||!$r||get_post($id)->post_content!==$content) throw new RuntimeException('Homepage content readback mismatch');
    if(function_exists('rocket_clean_post')) rocket_clean_post($id);
    if(function_exists('rocket_clean_home')) rocket_clean_home();
}
if($mode==='rollback') {
    $b=json_decode(file_get_contents($backup),true);
    if(!is_array($b)||empty($b['original'])||empty($b['replacement'])) exit(12);
    $current=get_post($id)->post_content;
    if($current===$b['replacement']) vc_festival_set_content($id,$b['original']);
    elseif($current!==$b['original']) {fwrite(STDERR,"Concurrent edit detected: manual recovery required\n");exit(13);}
    echo "HOME_ROLLBACK_OK\n";exit;
}
if($mode!=='publish'||hash_file('sha256',$asset)!=='d5153550b915ba720ea1bf58243feb738b89eb48ccb3ba310ce4dcce1734927e') exit(14);
$guide=get_page_by_path('free-gifts',OBJECT,'page');
$cfg=get_option('vc_vesta_cart_gifts_v1',array());
if(!$guide||$guide->post_status!=='publish'||empty($cfg['enabled'])||empty($cfg['ids'])) exit(15);
$original=get_post($id)->post_content;
if(!preg_match('~\[banners_carousel\b[^\]]*\]\s*(\[promo_banner\b[^\]]*\])~',$original,$m,PREG_OFFSET_CAPTURE)) exit(16);
$tag=$m[1][0];$offset=$m[1][1];
if(strpos($tag,'woodmart_css_id="6b12aa8fafa4b"')===false||strpos($tag,'image="107517"')===false||strpos($tag,'link="url:https%3A%2F%2Fvesta-cosmetics.ir%2Foff-40"')===false) exit(17);
require_once ABSPATH.'wp-admin/includes/file.php';
require_once ABSPATH.'wp-admin/includes/media.php';
require_once ABSPATH.'wp-admin/includes/image.php';
$tmp=wp_tempnam('vesta-free-gifts-festival.webp');
if(!$tmp||!copy($asset,$tmp)) exit(18);
$attachment=media_handle_sideload(array('name'=>'vesta-free-gifts-festival.webp','tmp_name'=>$tmp),0,'جشنواره محصولات رایگان وستا');
if(is_wp_error($attachment)||!$attachment) {@unlink($tmp);exit(19);}
update_post_meta($attachment,'_wp_attachment_image_alt','جشنواره محصولات رایگان وستا؛ تا ۵ محصول رایگان، آموزش دریافت');
$path=get_attached_file($attachment);
if(!is_file($path)||hash_file('sha256',$path)!=='d5153550b915ba720ea1bf58243feb738b89eb48ccb3ba310ce4dcce1734927e') exit(20);
$url=wp_get_attachment_url($attachment);
if(wp_parse_url($url,PHP_URL_HOST)!=='vesta-cosmetics.ir') exit(21);
$newtag=str_replace(array('image="107517"','link="url:https%3A%2F%2Fvesta-cosmetics.ir%2Foff-40"'),array('image="'.$attachment.'"','link="url:https%3A%2F%2Fvesta-cosmetics.ir%2Ffree-gifts%2F"'),$tag);
$replacement=substr_replace($original,$newtag,$offset,strlen($tag));
if(file_put_contents($backup,wp_json_encode(array('original'=>$original,'replacement'=>$replacement,'attachment'=>$attachment,'url'=>$url)),LOCK_EX)===false) exit(22);
chmod($backup,0600);
vc_festival_set_content($id,$replacement);
echo 'BANNER_ATTACHMENT='.$attachment."\n".'BANNER_URL='.$url."\n".'HOME_UPDATE_VERIFIED=yes'."\n";
