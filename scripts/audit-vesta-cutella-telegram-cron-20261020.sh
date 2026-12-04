#!/usr/bin/env bash
set -euo pipefail
echo "AUDIT_UTC=$(date -u +%FT%TZ)"
echo "CRON_STATE=$(systemctl is-active cron || true)"
echo "TUNNEL_BEFORE=$(systemctl is-active vesta-telegram-strato-tunnel || true)"
probe() {
 docker exec -i -u www-data vc-vesta php -d display_errors=0 -- "$1" <<'PHP'
<?php
require '/var/www/html/wp-load.php';
$token=trim((string)get_option('onftb_setting_token',''));
$chats=array_unique(array_filter(array_map('trim',explode(',',(string)get_option('onftb_setting_chatid','')))));
echo 'CONFIG recipients='.count($chats)."\n";
if(!preg_match('/^[0-9]{6,}:[a-zA-Z0-9_-]{25,}$/D',$token)||!$chats)exit(21);
$base='https://api.telegram.org/bot'.$token.'/';
$r=wp_remote_get($base.'getMe',['timeout'=>15,'redirection'=>0]);
if(is_wp_error($r)){echo "GETME transport_failed\n";exit(22);}
$code=wp_remote_retrieve_response_code($r);
$data=json_decode(wp_remote_retrieve_body($r),true);
echo 'GETME http='.$code.' username_matches='.(strtolower($data['result']['username']??'')==='vestaordersbot'?'yes':'no')."\n";
if($code!==200||empty($data['ok'])||strtolower($data['result']['username']??'')!=='vestaordersbot')exit(23);
if(($argv[1]??'')==='send'){
 $ok=0;$fail=0;
 foreach($chats as $chat){
  if(!preg_match('/^-?[0-9]{3,20}$/D',$chat)){++$fail;continue;}
  $r=wp_remote_post($base.'sendMessage',['timeout'=>15,'redirection'=>0,'body'=>['chat_id'=>$chat,'text'=>'تست اتصال اعلان سفارش وستا — این پیام آزمایشی است و سفارش واقعی نیست.','disable_notification'=>'true']]);
  if(!is_wp_error($r)&&wp_remote_retrieve_response_code($r)===200&&!empty(json_decode(wp_remote_retrieve_body($r),true)['ok']))++$ok;else ++$fail;
 }
 echo "TEST_DELIVERY accepted=$ok failed=$fail\n";
 if($fail)exit(24);
}
PHP
}
rc=0
probe check || rc=$?
if [[ "$rc" == 22 ]];then
 echo "RECOVERY restarting only Telegram egress tunnel after transport failure"
 systemctl restart vesta-telegram-strato-tunnel
 sleep 3
 probe check
elif [[ "$rc" != 0 ]];then
 exit "$rc"
fi
echo "TUNNEL_AFTER=$(systemctl is-active vesta-telegram-strato-tunnel || true)"
echo "=== RECENT ORDER COUNTS, NO CUSTOMER DATA ==="
docker exec -i -u www-data vc-vesta php -d display_errors=0 <<'PHP'
<?php
require '/var/www/html/wp-load.php';
require_once ABSPATH.'wp-admin/includes/plugin.php';
echo 'ORDER_PLUGIN_ACTIVE='.(is_plugin_active('order-notification-for-telegram-bot/order-notification-for-telegram-bot.php')?'yes':'no')."\n";
foreach(['processing','completed','on-hold','pending','failed','cancelled'] as $s){
 $r=wc_get_orders(['status'=>$s,'date_created'=>'>='.(time()-43200),'limit'=>1,'paginate'=>true,'return'=>'ids']);
 echo 'ORDERS_LAST_12H '.$s.'='.(int)$r->total."\n";
}
PHP
probe send
test -s /etc/cron.d/vesta-cutella-telegram-orders
echo "ORDER_BOT_CRON_PRESENT=yes"
if [[ -f /var/log/vesta-cutella-telegram-orders.log ]];then
 echo "=== RECENT_WORKER_CYCLES ==="
 tail -45 /var/log/vesta-cutella-telegram-orders.log |grep -E 'CUTELLA_TG_(SCAN|SEND|RESULT|WORKER)' || true
fi
echo "=== CURRENT_PENDING_IMPORTED_ORDERS ==="
docker exec -u www-data -i vc-vesta php -d display_errors=0 -- --dry-run < /srv/vestacutella/repo/scripts/vesta-cutella-telegram-order-worker-20261020.php
echo "CUTELLA_TELEGRAM_CRON_VERIFIED"
