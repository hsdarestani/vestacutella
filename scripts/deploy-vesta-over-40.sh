#!/usr/bin/env bash
# Vesta-only daily deals landing; restore native product badges; preserve off-40 URL.
set -euo pipefail
BASE=/srv/vestacutella/runtime/vesta
SRC=/tmp/vc-vesta-over-40.php
TARGET="$BASE/wp-content/mu-plugins/vc-vesta-over-40.php"
BACKUP="/srv/backups/vesta-over40-$(date -u +%Y%m%dT%H%M%SZ)"
test -s "$SRC"
test -f "$BASE/wp-config.php"
test -d "$BASE/wp-content/mu-plugins"
docker ps --filter name=vc-vesta --format '{{.Names}} {{.Status}}' | grep -q '^vc-vesta '
for path in / /shop/ /my-account/; do
  status=$(curl --noproxy '*' -ksS --max-time 40 --resolve vesta-cosmetics.ir:443:127.0.0.1 -o /dev/null -w '%{http_code}' "https://vesta-cosmetics.ir$path")
  echo "BEFORE $path $status"
  [[ "$status" == 200 ]] || exit 31
done
docker exec vc-vesta php -r 'require "/var/www/html/wp-load.php"; if (!function_exists("wc_get_product_ids_on_sale")) exit(31); echo "WOOCOMMERCE_OK\n";'
mkdir -m 0700 -p "$BACKUP"
had_plugin=no
if [[ -e "$TARGET" ]]; then
  cp -p "$TARGET" "$BACKUP/previous.php"
  had_plugin=yes
fi
changed=no
page_created=no
page_title_changed=no
reload_web_php() {
  docker exec vc-vesta apache2ctl configtest
  docker exec vc-vesta apache2ctl graceful
}
rollback() {
  code=${1:-$?}
  trap - EXIT
  if [[ "$changed" == yes ]]; then
    echo "ROLLBACK over40 rc=$code"
    if [[ "$had_plugin" == yes ]]; then cp -p "$BACKUP/previous.php" "$TARGET"; else rm -f "$TARGET"; fi
    if [[ "$page_title_changed" == yes && -f "$BACKUP/previous-page-title.txt" ]]; then
      docker exec -i vc-vesta php -r '
        require "/var/www/html/wp-load.php";
        $p=get_page_by_path("off-40",OBJECT,"page");
        $old=stream_get_contents(STDIN);
        if ($p && $p->post_title==="تخفیفات روزانه" && $old!=="") wp_update_post(array("ID"=>$p->ID,"post_title"=>$old));
        if ($p && function_exists("rocket_clean_post")) rocket_clean_post($p->ID);
      ' < "$BACKUP/previous-page-title.txt" || true
    fi
    reload_web_php || true
    if [[ "$page_created" == yes ]]; then
      docker exec vc-vesta php -r '
        require "/var/www/html/wp-load.php";
        $p = get_page_by_path("off-40", OBJECT, "page");
        if ($p && trim($p->post_content) === "[vc_vesta_over_40]") wp_delete_post($p->ID, true);
      ' || true
    fi
    docker exec vc-vesta php -r '
      require "/var/www/html/wp-load.php";
      if (function_exists("rocket_clean_domain")) rocket_clean_domain();
    ' || true
  fi
  exit "$code"
}
trap rollback EXIT

install -m 0644 "$SRC" "$TARGET"
chown 33:33 "$TARGET"
changed=yes
docker exec vc-vesta php -l /var/www/html/wp-content/mu-plugins/vc-vesta-over-40.php
docker exec vc-vesta php -r '
  require "/var/www/html/wp-load.php";
  if (!shortcode_exists("vc_vesta_over_40")) exit(42);
  if (vc_vesta_offers_discount_pct(100, 99) <= 0) exit(43);
  if (vc_vesta_offers_discount_pct(100, 100) != 0) exit(44);
  if (vc_vesta_offers_discount_pct(0, 0) != 0) exit(45);
  $source=(new ReflectionFunction("vc_vesta_offers_shortcode"))->getFileName();
  $code=file_get_contents($source);
  if (strpos($code,"VESTA DAILY DEALS")===false || strpos($code,"vesta-bf-badge-css")!==false) exit(46);
  echo "SHORTCODE_AND_ANY_ACTIVE_SALE_OK\n";
'
page_result=$(docker exec vc-vesta php -r '
  require "/var/www/html/wp-load.php";
  $page = get_page_by_path("off-40", OBJECT, "page");
  if ($page) {
    if (trim($page->post_content) !== "[vc_vesta_over_40]" || $page->post_status !== "publish") {
      fwrite(STDERR, "Conflicting existing page; refusing overwrite\n"); exit(53);
    }
    echo "existing:" . $page->ID; exit;
  }
  $id = wp_insert_post(array(
    "post_type" => "page", "post_status" => "publish",
    "post_name" => "off-40", "post_title" => "تخفیفات روزانه",
    "post_content" => "[vc_vesta_over_40]"
  ), true);
  if (is_wp_error($id) || !$id) {
    fwrite(STDERR, "Page creation failed\n"); exit(54);
  }
  echo "created:" . $id;
')
echo "page_result=$page_result"
if [[ "$page_result" == created:* ]]; then page_created=yes; fi
if [[ "$page_result" == existing:* ]]; then
  docker exec vc-vesta php -r '
    require "/var/www/html/wp-load.php";
    $p=get_page_by_path("off-40",OBJECT,"page");
    if (!$p || (int)$p->ID!==101531) exit(55);
    echo $p->post_title;
  ' > "$BACKUP/previous-page-title.txt"
  if [[ "$(cat "$BACKUP/previous-page-title.txt")" != "تخفیفات روزانه" ]]; then
    page_title_changed=yes
    docker exec vc-vesta php -r '
      require "/var/www/html/wp-load.php";
      $p=get_page_by_path("off-40",OBJECT,"page");
      if (!$p || (int)$p->ID!==101531 || trim($p->post_content)!=="[vc_vesta_over_40]") exit(55);
      $r=wp_update_post(array("ID"=>$p->ID,"post_title"=>"تخفیفات روزانه"),true);
      if (is_wp_error($r) || !$r || get_the_title($r)!=="تخفیفات روزانه") exit(56);
      echo "DAILY_PAGE_TITLE_OK\n";
    '
  fi
fi

# Gracefully reload only Vesta's Apache/PHP workers, not its container or database.
# The web SAPI may retain an old OPcache entry even though CLI sees the new file.
reload_web_php
# Clear public page caches so old graphical badges do not persist; no session or object cache flush.
docker exec vc-vesta php -r '
  $_SERVER["HTTP_HOST"]="vesta-cosmetics.ir";
  $_SERVER["SERVER_NAME"]="vesta-cosmetics.ir";
  $_SERVER["HTTPS"]="on";
  $_SERVER["SERVER_PORT"]="443";
  require "/var/www/html/wp-load.php";
  delete_transient("vc_vesta_offers_over40_v1");
  delete_transient("vc_vesta_offers_anysale_v2");
  $p=get_page_by_path("off-40",OBJECT,"page");
  if ($p && function_exists("rocket_clean_post")) rocket_clean_post($p->ID);
  if (function_exists("rocket_clean_url")) {
    rocket_clean_url("https://vesta-cosmetics.ir/off-40/");
    rocket_clean_url("http://vesta-cosmetics.ir/off-40/");
    rocket_clean_url("https://vesta-cosmetics.ir/");
    rocket_clean_url("https://vesta-cosmetics.ir/shop/");
    rocket_clean_url("http://vesta-cosmetics.ir/shop/");
  }
  if (function_exists("rocket_clean_home")) rocket_clean_home();
  if (function_exists("rocket_clean_domain")) rocket_clean_domain();
'
# Clear only this landing's WP Rocket disk cache if PHP CLI purge left stale HTML.
# Keep unrelated pages, images, cart, checkout, sessions and object cache intact.
for domain in vesta-cosmetics.ir www.vesta-cosmetics.ir; do
  for route in off-40 shop; do
    page_cache="$BASE/wp-content/cache/wp-rocket/$domain/$route"
    if [[ -d "$page_cache" ]]; then
      echo "REMOVE_STALE_PAGE_CACHE $page_cache"
      find "$page_cache" -maxdepth 2 -type f -name '*.html*' -delete
    fi
  done
done
tmp=$(mktemp)
trap 'rc=$?; rm -f "$tmp"; rollback "$rc"' EXIT
# Existing page already contains all-sale marker. Wait for this exact version's
# daily title and absence of obsolete badge scripts, rather than accepting stale HTML.
fresh=no
for n in $(seq 1 15); do
  curl --noproxy '*' -kLsS --max-time 60 --resolve vesta-cosmetics.ir:443:127.0.0.1 \
    'https://vesta-cosmetics.ir/off-40/' -o "$tmp"
  if grep -q 'data-vc-offer="all-sale"' "$tmp" && \
     grep -q 'class="vc-offer-hero"' "$tmp" && \
     grep -q 'VESTA DAILY DEALS' "$tmp" && \
     grep -q 'تخفیفات روزانه' "$tmp" && \
     ! grep -Eq 'vesta-bf-badge-(css|js)|vc-vesta-bf-number|جمعه سیاه|VESTA BLACK FRIDAY' "$tmp"; then fresh=yes;break;fi
  echo "STALE_OFFERS_HTML attempt=$n"
  if [[ "$n" == 1 ]]; then
    curl --noproxy '*' -kLsS --max-time 40 --resolve vesta-cosmetics.ir:443:127.0.0.1 "https://vesta-cosmetics.ir/off-40/?vc_deploy_check=$(date +%s)" -o "$tmp.probe"
    echo "UNCACHED_PROBE_MARKERS"
    grep -Eo 'VESTA DAILY DEALS|تخفیفات روزانه|جمعه سیاه|VESTA BLACK FRIDAY|vesta-bf-badge-(css|js)' "$tmp.probe" | sort | uniq -c || true
    rm -f "$tmp.probe"
  fi
  grep -Eo 'VESTA DAILY DEALS|تخفیفات روزانه|جمعه سیاه|VESTA BLACK FRIDAY|vesta-bf-badge-(css|js)|vc-vesta-bf-number' "$tmp" | sort | uniq -c || true
  sleep 3
done
[[ "$fresh" == yes ]] || { echo 'New premium design failed to appear on canonical landing';exit 69; }
grep -q 'data-vc-offer="all-sale"' "$tmp" || { echo 'Landing page missing all-sale shortcode output';exit 61; }
grep -q 'class="vc-offer-hero"' "$tmp" || { echo 'Daily deals hero missing';exit 66; }
grep -q 'VESTA DAILY DEALS' "$tmp" || { echo 'Daily deals title missing';exit 67; }
if grep -Eq 'vesta-bf-badge-(css|js)|vc-vesta-bf-number|جمعه سیاه|VESTA BLACK FRIDAY' "$tmp"; then echo 'Obsolete Black Friday content';exit 64; fi
# Homepage hero is the only autoplay interval being changed; product carousels are unchanged.
home_tmp=$(mktemp)
home_ok=no
for n in 1 2 3 4 5 6; do
  curl --noproxy '*' -kLsS --max-time 60 --resolve vesta-cosmetics.ir:443:127.0.0.1 \
    'https://vesta-cosmetics.ir/' -o "$home_tmp"
  if grep -q 'id="vc-vesta-banner-timing"' "$home_tmp" && \
     grep -q 'banners-carousel-wrapper' "$home_tmp" && \
     ! grep -Eq 'vesta-bf-badge-(css|js)|vc-vesta-bf-number' "$home_tmp"; then home_ok=yes; break; fi
  sleep 3
done
rm -f "$home_tmp"
[[ "$home_ok" == yes ]] || { echo 'Homepage banner timing script missing';exit 68; }
for path in / /shop/ /my-account/; do
  status=$(curl --noproxy '*' -ksS --max-time 40 --resolve vesta-cosmetics.ir:443:127.0.0.1 -o /dev/null -w '%{http_code}' "https://vesta-cosmetics.ir$path")
  echo "AFTER $path $status"
  [[ "$status" == 200 ]] || exit 62
done
# The anonymous shop cache can still serve a stale response while Nginx
# refreshes asynchronously. Verify a fresh query first, then the canonical URL.
curl --noproxy '*' -kLfsS --max-time 60 --resolve vesta-cosmetics.ir:443:127.0.0.1 "https://vesta-cosmetics.ir/shop/?vc_deploy_check=$(date +%s)" -o "$tmp"
if grep -Eq 'vesta-bf-badge-(css|js)|vc-vesta-bf-number' "$tmp"; then
  echo 'Old product badge still on uncached shop'; exit 70
fi
shop_ok=no
for n in $(seq 1 15); do
  curl --noproxy '*' -kLfsS --max-time 60 --resolve vesta-cosmetics.ir:443:127.0.0.1 -D "$tmp.headers" https://vesta-cosmetics.ir/shop/ -o "$tmp"
  if ! grep -Eq 'vesta-bf-badge-(css|js)|vc-vesta-bf-number' "$tmp"; then shop_ok=yes; break; fi
  echo "STALE_SHOP_HTML attempt=$n"
  grep -Ei '^x-vc-guest-cache:|^age:|^x-cache:' "$tmp.headers" || true
  sleep 4
done
rm -f "$tmp.headers"
[[ "$shop_ok" == yes ]] || { echo 'Old product badge still on canonical shop'; exit 70; }
echo "NATIVE_SHOP_BADGE_OK"
if docker logs --since 2m vc-vesta 2>&1 | grep -Eqi 'PHP Fatal error.*vc-vesta-over-40|Uncaught .*vc-vesta-over-40'; then
  echo "New plugin PHP fatal found";exit 63
fi
rm -f "$tmp"
changed=no
trap - EXIT
echo "VESTA_OVER40_LANDING_LIVE_OK https://vesta-cosmetics.ir/off-40/ backup=$BACKUP"
