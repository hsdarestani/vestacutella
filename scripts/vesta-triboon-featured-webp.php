<?php
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(10);
require '/var/www/html/wp-load.php';
if (wp_parse_url(home_url(), PHP_URL_HOST) !== 'vesta-cosmetics.ir') exit(11);

$post = get_post(90266);
if (!$post || $post->post_type !== 'post' || $post->post_status !== 'publish' ||
    $post->post_name !== 'what-is-good-for-closing-pores') exit(12);

$previous = get_post_thumbnail_id($post);
$alt = 'نمای نزدیک گونه با منافذ قابل مشاهده و انگشتان روی پوست';
if ($previous !== 90265) {
    $file = get_attached_file($previous);
    if (!$file || !is_readable($file) || get_post_mime_type($previous) !== 'image/webp' ||
        hash_file('sha256', $file) !== hash_file('sha256', $argv[1]) ||
        get_post_meta($previous, '_wp_attachment_image_alt', true) !== $alt) exit(13);
    echo "Already assigned WebP attachment $previous\n";
    exit(0);
}

if (wp_get_image_mime($argv[1]) !== 'image/webp') exit(14);
require ABSPATH . 'wp-admin/includes/file.php';
require ABSPATH . 'wp-admin/includes/media.php';
require ABSPATH . 'wp-admin/includes/image.php';

$attachment = media_handle_sideload(
    array('name' => 'vesta-face-pores.webp', 'tmp_name' => $argv[1]),
    $post->ID,
    null,
    array('post_title' => 'منافذ پوست صورت')
);
if (is_wp_error($attachment)) {
    fwrite(STDERR, $attachment->get_error_code() . "\n");
    exit(15);
}
update_post_meta($attachment, '_wp_attachment_image_alt', $alt);
if (get_post_meta($attachment, '_wp_attachment_image_alt', true) !== $alt ||
    !wp_get_attachment_image($attachment, 'thumbnail') ||
    get_post_thumbnail_id($post) !== $previous ||
    !set_post_thumbnail($post, $attachment) ||
    get_post_thumbnail_id($post) !== $attachment) exit(16);

if (function_exists('rocket_clean_files')) {
    rocket_clean_files(array(get_permalink($post), home_url('/')));
}
if ((array) get_post($post->ID) !== (array) $post) exit(17);
echo "Featured WebP attachment $attachment assigned. Article record verified.\n";
