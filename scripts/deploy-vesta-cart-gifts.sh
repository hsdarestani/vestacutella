#!/usr/bin/env bash
# Safe installation or presentation update; preserve campaign settings and catalog/orders.
set -Eeuo pipefail
SRC="${1:?candidate plugin required}"
BASE=/srv/vestacutella/runtime/vesta
TARGET="$BASE/wp-content/mu-plugins/vc-vesta-cart-gifts.php"
test -s "$SRC"
test -f "$BASE/wp-config.php"
test -d "$BASE/wp-content/mu-plugins"
docker ps --filter name=vc-vesta --format '{{.Names}}' | grep -Fxq vc-vesta
exec 9>/tmp/vc-vesta-cart-gifts-deploy.lock
flock -n 9
TEMP="/tmp/vc-vesta-cart-gifts-candidate-$$.php"
CHANGED=no
BACKUP=""
HAD_PLUGIN=no
cleanup() {
  local rc=$?
  trap - EXIT
  if [[ "$rc" != 0 && "$CHANGED" == yes ]]; then
    if [[ "$HAD_PLUGIN" == yes ]]; then cp -p "$BACKUP/previous.php" "$TARGET"; else rm -f "$TARGET"; fi
    docker exec vc-vesta apache2ctl graceful || true
    echo "VESTA_GIFT_ROLLBACK_OK"
  fi
  rm -f "$TARGET.tmp.$$"
  docker exec vc-vesta rm -f "$TEMP" || true
  exit "$rc"
}
trap cleanup EXIT
if [[ -f "$TARGET" ]]; then
  if cmp -s "$SRC" "$TARGET"; then echo "Already installed; no changes."; exit 0; fi
  grep -Fq "Plugin Name: Vesta Cart Gift Campaign" "$TARGET" || exit 41
  HAD_PLUGIN=yes
fi
docker cp "$SRC" "vc-vesta:$TEMP"
docker exec vc-vesta php -l "$TEMP"
# Real catalog and currency audit. No option updates, order creation, or stock writes.
docker exec vc-vesta php -d display_errors=0 -r '
$_SERVER["HTTP_HOST"]="vesta-cosmetics.ir"; $_SERVER["SERVER_NAME"]="vesta-cosmetics.ir";
$_SERVER["HTTPS"]="on"; $_SERVER["SERVER_PORT"]="443"; $_SERVER["REQUEST_URI"]="/";
require "/var/www/html/wp-load.php";
if (!class_exists("WooCommerce") || !in_array(get_woocommerce_currency(),array("IRT","IRR","TMN","TOMAN"),true)) exit(45);
if (!in_array(wp_parse_url(home_url(),PHP_URL_HOST),array("vesta-cosmetics.ir","www.vesta-cosmetics.ir"),true)) exit(46);
if (!class_exists("VC_Vesta_Cart_Gifts")) require $argv[1];
if (!class_exists("VC_Vesta_Cart_Gifts")) exit(47);
$cfg=get_option(VC_Vesta_Cart_Gifts::OPTION,array());

echo "WC_VERSION=".WC_VERSION." CURRENCY=".get_woocommerce_currency().PHP_EOL;
foreach (array("cart","checkout") as $key) {
    $id=wc_get_page_id($key); $post=get_post($id);
    if (!$post || has_block("woocommerce/".$key,$post)) { echo "Unsupported missing or block-based ".$key.PHP_EOL; exit(49); }
}
$r=new ReflectionMethod("VC_Vesta_Cart_Gifts","catalog");$r->setAccessible(true);
$a=new ReflectionMethod("VC_Vesta_Cart_Gifts","available");$a->setAccessible(true);
$rows=$r->invoke(null); $available=0;$missing=0;
foreach($rows as $row){
    $p=$row["parent"]; $items=$row["items"];
    if(!$p||!$items){echo "UNRESOLVED ".$row["slug"]." rule=".$row["rule"].PHP_EOL;$missing++;continue;}
    echo "PRODUCT ".$p->get_id()." rule=".$row["rule"]." name=".$p->get_name().PHP_EOL;
    foreach($items as $id=>$item){
      $ok=$a->invoke(null,$item);$available+=(int)$ok;
      $mapping=(bool)get_post_meta($id,"mahak_id",true)&&(bool)get_post_meta($id,"mahak_product_detail_id",true);
      echo "  VARIANT ".$id." attrs=".wp_json_encode($item->get_attributes(),JSON_UNESCAPED_UNICODE)." available=".($ok?"yes":"no")." mahak_mapping=".($mapping?"present":"missing").PHP_EOL;
    }
}
if(count($rows)!==7||$missing||!$available)exit(50);
echo "VESTA_GIFT_CATALOG_PREFLIGHT_OK available=".$available.PHP_EOL;
' "$TEMP"
probe() {
  for path in / /shop/ /cart/ /checkout/ /my-account/; do
    local status
    status=$(curl --noproxy '*' -ksSL --max-time 40 --resolve vesta-cosmetics.ir:443:127.0.0.1 --resolve www.vesta-cosmetics.ir:443:127.0.0.1 -o /dev/null -w '%{http_code}' "https://vesta-cosmetics.ir$path")
    echo "$1 $path $status"
    [[ "$status" == 200 ]]
  done
}
probe BEFORE
BACKUP="/srv/backups/vesta-cart-gifts-$(date -u +%Y%m%dT%H%M%SZ)-$$"
mkdir -m 0700 -p "$BACKUP"
if [[ "$HAD_PLUGIN" == yes ]]; then cp -p "$TARGET" "$BACKUP/previous.php"; fi
printf '%s\n' "Rollback restores previous plugin if present. No options modified." > "$BACKUP/rollback.txt"
sha256sum "$SRC" > "$BACKUP/candidate.sha256"
install -m 0644 "$SRC" "$TARGET.tmp.$$"
chown 33:33 "$TARGET.tmp.$$"
CHANGED=yes
mv "$TARGET.tmp.$$" "$TARGET"
docker exec vc-vesta apache2ctl configtest
docker exec vc-vesta apache2ctl graceful
docker exec vc-vesta php -r '
$_SERVER["HTTP_HOST"]="vesta-cosmetics.ir"; $_SERVER["SERVER_NAME"]="vesta-cosmetics.ir";
$_SERVER["HTTPS"]="on"; $_SERVER["SERVER_PORT"]="443"; $_SERVER["REQUEST_URI"]="/";
require "/var/www/html/wp-load.php";
if(!class_exists("VC_Vesta_Cart_Gifts")||!has_action("woocommerce_before_calculate_totals",array("VC_Vesta_Cart_Gifts","zero"))||!has_action("admin_menu",array("VC_Vesta_Cart_Gifts","admin_menu")))exit(60);
echo "VESTA_GIFT_HOOKS_OK_CONFIG_PRESERVED\n";
'
probe AFTER
echo "VESTA_GIFT_UPDATE_OK"
