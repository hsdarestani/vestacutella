#!/usr/bin/env bash
set -euo pipefail
MU=/srv/vestacutella/runtime/vesta/wp-content/mu-plugins/31-vesta-order-telegram-https.php
TMP=$(mktemp)
trap 'rm -f "$TMP"' EXIT
echo "AUDIT_UTC=$(date -u +%FT%TZ)"
echo '=== Verify authenticated HTTPS relay before installing ==='
docker exec -i -u www-data vc-vesta php -d display_errors=0 <<'PHP'
<?php
require '/var/www/html/wp-load.php';
$t=trim((string)get_option('onftb_setting_token',''));
if(!preg_match('/^[0-9]{6,}:[a-zA-Z0-9_-]{25,}$/D',$t))exit(21);
$r=wp_remote_post('https://vesta-order-telegram-egress.hsdf7rb.workers.dev/getMe',['timeout'=>20,'redirection'=>0,'headers'=>['X-Vesta-Bot-Token'=>$t,'Content-Type'=>'application/x-www-form-urlencoded'],'body'=>'']);
if(is_wp_error($r)){echo "RELAY_TRANSPORT_FAILED\n";exit(22);}
$d=json_decode(wp_remote_retrieve_body($r),true);
echo 'RELAY_HTTP='.wp_remote_retrieve_response_code($r).' bot_matches='.(strtolower($d['result']['username']??'')==='vestaordersbot'?'yes':'no')."\n";
if(wp_remote_retrieve_response_code($r)!==200||empty($d['ok'])||strtolower($d['result']['username']??'')!=='vestaordersbot')exit(23);
PHP
cat >"$TMP" <<'PHP'
<?php
/**
 * Plugin Name: Vesta order Telegram HTTPS egress
 * Description: Route only the configured order bot's getMe and sendMessage via the owned authenticated HTTPS relay.
 */
if (!defined('ABSPATH')) exit;
add_filter('pre_http_request', function($pre,$args,$url){
    if ($pre !== false) return $pre;
    $parts=wp_parse_url($url);
    if (!is_array($parts)||strtolower($parts['host']??'')!=='api.telegram.org'||($parts['scheme']??'')!=='https') return $pre;
    if (!preg_match('~^/bot([^/]+)/(getMe|sendMessage)$~D',$parts['path']??'',$m)) return $pre;
    $token=trim((string)get_option('onftb_setting_token',''));
    if ($token===''||!hash_equals($token,$m[1])) return $pre;
    $payload=$args['body']??'';
    $headers=$args['headers']??[];
    $ct='application/x-www-form-urlencoded';
    foreach ($headers as $k=>$v) if (strtolower((string)$k)==='content-type'&&is_string($v)) $ct=$v;
    $query=[];
    if (!empty($parts['query'])) parse_str($parts['query'],$query);
    if (is_array($payload)){
        $payload=http_build_query(array_merge($query,$payload),'','&',PHP_QUERY_RFC3986);
        $ct='application/x-www-form-urlencoded';
    } elseif ($query) {
        if (stripos($ct,'application/json')===0) return new WP_Error('vesta_relay_invalid_payload','Unsupported mixed request.');
        $form=[];parse_str((string)$payload,$form);
        $payload=http_build_query(array_merge($query,$form),'','&',PHP_QUERY_RFC3986);
    }
    return wp_remote_post('https://vesta-order-telegram-egress.hsdf7rb.workers.dev/'.$m[2],[
        'timeout'=>max(15,min(25,(int)($args['timeout']??15))),
        'redirection'=>0,
        'sslverify'=>true,
        'headers'=>['X-Vesta-Bot-Token'=>$token,'Content-Type'=>$ct],
        'body'=>(string)$payload,
    ]);
}, 5, 3);
PHP
if [[ -f "$MU" ]];then
 if ! cmp -s "$TMP" "$MU";then echo 'Existing HTTPS egress plugin differs; refusing overwrite';exit 31;fi
 existing=1
else
 existing=0
fi
if [[ "$existing" == 0 ]];then
 install -m 0644 "$TMP" "$MU"
fi
rollback() {
 rc=$?
 if [[ "$rc" != 0 && "$existing" == 0 ]];then rm -f "$MU";echo 'ROLLBACK_HTTPS_PLUGIN';fi
 rm -f "$TMP"
 exit "$rc"
}
trap rollback EXIT
docker exec vc-vesta php -l /var/www/html/wp-content/mu-plugins/31-vesta-order-telegram-https.php
echo '=== Verify WordPress original Telegram URL through new route ==='
docker exec -i -u www-data vc-vesta php -d display_errors=0 <<'PHP'
<?php
require '/var/www/html/wp-load.php';
$t=trim((string)get_option('onftb_setting_token',''));
$r=wp_remote_get('https://api.telegram.org/bot'.$t.'/getMe',['timeout'=>20,'redirection'=>0]);
$d=is_wp_error($r)?[]:json_decode(wp_remote_retrieve_body($r),true);
$ok=!is_wp_error($r)&&wp_remote_retrieve_response_code($r)===200&&!empty($d['ok'])&&strtolower($d['result']['username']??'')==='vestaordersbot';
echo 'WP_GETME_OK='.($ok?'yes':'no')."\n";
if(!$ok)exit(24);
PHP
trap 'rm -f "$TMP"' EXIT
echo 'HTTPS_EGRESS_INSTALLED=yes'
echo '=== Send labeled test to configured recipients ==='
docker exec -i -u www-data vc-vesta php -d display_errors=0 <<'PHP'
<?php
require '/var/www/html/wp-load.php';
$t=trim((string)get_option('onftb_setting_token',''));
$chats=array_unique(array_filter(array_map('trim',explode(',',(string)get_option('onftb_setting_chatid','')))));
$ok=0;$fail=0;
foreach($chats as $c){
 if(!preg_match('/^-?[0-9]{3,20}$/D',$c)){++$fail;continue;}
 $r=wp_remote_post('https://api.telegram.org/bot'.$t.'/sendMessage',['timeout'=>20,'redirection'=>0,'body'=>['chat_id'=>$c,'text'=>'✅ تست بازیابی اعلان سفارش وستا — این پیام آزمایشی است و سفارش واقعی نیست.','disable_notification'=>'true']]);
 if(!is_wp_error($r)&&wp_remote_retrieve_response_code($r)===200&&!empty(json_decode(wp_remote_retrieve_body($r),true)['ok']))++$ok;else ++$fail;
}
echo "TEST_DELIVERY accepted=$ok failed=$fail\n";
if($fail||!$ok)exit(25);
PHP
echo '=== Imported order queue dry-run ==='
if [[ -f /srv/vestacutella/repo/scripts/vesta-cutella-telegram-order-worker-20261020.php ]];then
 docker exec -u www-data -i vc-vesta php -d display_errors=0 -- --dry-run < /srv/vestacutella/repo/scripts/vesta-cutella-telegram-order-worker-20261020.php
fi
echo '=== Store front check ==='
curl -ksS --max-time 25 --resolve vesta-cosmetics.ir:443:127.0.0.1 -o /dev/null -w 'STORE_HTTP=%{http_code}\n' https://vesta-cosmetics.ir/
echo 'ORDER_BOT_HTTPS_VERIFIED'
