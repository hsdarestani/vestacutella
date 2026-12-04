#!/usr/bin/env bash
set -euo pipefail
echo "AUDIT_UTC=$(date -u +%FT%TZ)"
echo "CRON_STATE=$(systemctl is-active cron || true)"
echo "TUNNEL_BEFORE=$(systemctl is-active vesta-telegram-strato-tunnel || true)"
GW="$(docker inspect vc-vesta -f '{{range .NetworkSettings.Networks}}{{.Gateway}}{{end}}')"
CIP="$(docker inspect vc-vesta -f '{{range .NetworkSettings.Networks}}{{.IPAddress}}{{end}}')"
echo "DOCKER gateway=$GW ip=$CIP"
ss -ltn '( sport = :11443 )' | head -3
echo "=== Tunnel service log (transport errors only) ==="
journalctl -u vesta-telegram-strato-tunnel --since '30 minutes ago' --no-pager | grep -Ei 'connection refused|timed out|connect failed|permission denied|could not resolve|address already in use|network is unreachable|host key|broken pipe' | tail -12 || true
MU=/srv/vestacutella/runtime/vesta/wp-content/mu-plugins/30-vesta-telegram-strato-egress.php
if [[ -f "$MU" ]];then
 echo "EGRESS_MU_PRESENT=yes"
 grep -oE 'api\.telegram\.org:443:[0-9.]+:11443' "$MU" | sort -u || true
else echo "EGRESS_MU_PRESENT=no";fi
docker exec -e TUNNEL_GATEWAY="$GW" -i vc-vesta php -d display_errors=0 <<'PHP'
<?php
$h=curl_init('https://api.telegram.org/');
curl_setopt_array($h,[CURLOPT_CONNECT_TO=>['api.telegram.org:443:'.getenv('TUNNEL_GATEWAY').':11443'],CURLOPT_RETURNTRANSFER=>true,CURLOPT_FOLLOWLOCATION=>false,CURLOPT_CONNECTTIMEOUT=>5,CURLOPT_TIMEOUT=>10]);
curl_exec($h);
echo 'RAW_TUNNEL_HTTP='.curl_getinfo($h,CURLINFO_RESPONSE_CODE).' errno='.curl_errno($h)."\n";
curl_close($h);
PHP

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
if(is_wp_error($r)){$err=$r->get_error_message();
$err=preg_replace('~https?://[^\s]+~','[url]',$err);
$err=preg_replace('/[0-9]{6,}:[a-zA-Z0-9_-]{20,}/','[redacted]',$err);
echo 'GETME transport_failed code='.preg_replace('/[^a-zA-Z0-9_-]/','',$r->get_error_code()).' detail='.substr($err,0,180)."\n";exit(22);}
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
echo "=== Relay preflight (no secret output) ==="
docker exec -i -u www-data vc-vesta php -d display_errors=0 <<'PHP'
<?php
require '/var/www/html/wp-load.php';
$t=trim((string)get_option('onftb_setting_token',''));
if(preg_match('/^[0-9]{6,}:[a-zA-Z0-9_-]{25,}$/D',$t))echo 'BOT_SHA256='.hash('sha256',$t)."\n";
$r=wp_remote_get('https://vesta-bridge-relay.hsdf7rb.workers.dev/',['timeout'=>12,'redirection'=>0]);
echo 'CLOUDFLARE_HTTPS='.(is_wp_error($r)?$r->get_error_code():wp_remote_retrieve_response_code($r))."\n";
foreach(['processing','completed','on-hold','pending','failed','cancelled'] as $s){
 $r=wc_get_orders(['status'=>$s,'date_created'=>'>='.(time()-43200),'limit'=>1,'paginate'=>true,'return'=>'ids']);
 echo 'ORDERS_LAST_12H '.$s.'='.(int)$r->total."\n";
}
PHP
rc=0
probe check || rc=$?
if [[ "$rc" == 22 ]];then
 echo "Transport remains unavailable; no repeated blind restart"
 exit 22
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
