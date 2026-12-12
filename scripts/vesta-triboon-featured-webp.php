<?php
if (PHP_SAPI !== 'cli' || $argc !== 2) exit(10);
$stage = 'bootstrap';
register_shutdown_function(static function () use (&$stage) {
    $error = error_get_last();
    if ($error && in_array($error['type'], array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) {
        $summary = strtok($error['message'], "\n");
        fwrite(STDERR, sprintf("Fatal during %s in %s:%d: %s\n",
            $stage, basename($error['file']), $error['line'], $summary));
    }
});
$_SERVER['HTTP_HOST'] = 'vesta-cosmetics.ir';
$_SERVER['SERVER_NAME'] = 'vesta-cosmetics.ir';
$_SERVER['HTTPS'] = 'on';
$_SERVER['REQUEST_URI'] = '/';
require '/var/www/html/wp-load.php';
$stage = 'post lookup';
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

$stage = 'image validation';
if (wp_get_image_mime($argv[1]) !== 'image/webp') exit(14);
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/media.php';
require_once ABSPATH . 'wp-admin/includes/image.php';

$stage = 'media sideload';
$attachment = media_handle_sideload(
    array('name' => 'vesta-face-pores.webp', 'tmp_name' => $argv[1], 'error' => UPLOAD_ERR_OK, 'size' => filesize($argv[1])),
    $post->ID,
    null,
    array('post_title' => 'منافذ پوست صورت')
);
if (is_wp_error($attachment)) {
    fwrite(STDERR, $attachment->get_error_code() . "\n");
    exit(15);
}
$stage = 'assignment';
update_post_meta($attachment, '_wp_attachment_image_alt', $alt);
if (get_post_meta($attachment, '_wp_attachment_image_alt', true) !== $alt ||
    !wp_get_attachment_image($attachment, 'thumbnail') ||
    get_post_thumbnail_id($post) !== $previous ||
    !set_post_thumbnail($post, $attachment) ||
    get_post_thumbnail_id($post) !== $attachment) exit(16);

$stage = 'page cache purge';
if (function_exists('rocket_clean_files')) {
    rocket_clean_files(array(get_permalink($post), home_url('/')));
}
if ((array) get_post($post->ID) !== (array) $post) exit(17);
echo "Featured WebP attachment $attachment assigned. Article record verified.\n";
