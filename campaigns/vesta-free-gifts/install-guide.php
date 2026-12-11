<?php
// Scoped Vesta campaign page deployment. Does not change the homepage or gift settings.
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(10);
require '/var/www/html/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== 'vesta-cosmetics.ir') exit(11);
$content = file_get_contents($argv[1]);
if (!$content || strpos($content, 'vesta-free-gifts-guide') === false) exit(12);
$slug = 'free-gifts';
$existing = get_page_by_path($slug, OBJECT, 'page');
if ($existing && get_post_meta($existing->ID, '_vc_free_gifts_guide_managed', true) !== '1') {
    fwrite(STDERR, "Unmanaged page at requested slug; refusing overwrite.\n");
    exit(13);
}
$cfg = get_option('vc_vesta_cart_gifts_v1', array());
$active = is_array($cfg) && !empty($cfg['enabled']) && !empty($cfg['ids']) && class_exists('VC_Vesta_Cart_Gifts');
$status = $active ? 'publish' : 'draft';
$data = array(
    'post_title' => 'جشنواره محصولات رایگان وستا',
    'post_name' => $slug,
    'post_type' => 'page',
    'post_status' => $status,
    'post_content' => $content,
    'comment_status' => 'closed',
    'ping_status' => 'closed',
);
if ($existing) $data['ID'] = $existing->ID;
$id = wp_insert_post(wp_slash($data), true);
if (is_wp_error($id) || !$id) exit(14);
update_post_meta($id, '_vc_free_gifts_guide_managed', '1');
$p = get_post($id);
if (!$p || $p->post_name !== $slug || $p->post_status !== $status ||
    strpos($p->post_content, 'vesta-free-gifts-guide') === false) exit(15);
if (function_exists('rocket_clean_post')) rocket_clean_post($id);
echo 'GUIDE_PAGE_STATUS=' . $status . ' ID=' . $id . "\n";
echo "HOMEPAGE_UNCHANGED=yes\n";
