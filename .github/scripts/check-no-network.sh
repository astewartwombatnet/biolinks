#!/usr/bin/env bash
# BioLinks upstream ships zero external HTTP calls. The WombatNET fork allows
# exactly two server-side exceptions, both for the Instagram sync:
#   1. the Graph API client, includes/class-biolinks-instagram.php, which may
#      name no host but https://graph.instagram.com and https://graph.facebook.com;
#   2. the image download, a single download_url() in BioLinks_Sync::import_image().
# The public page and the admin assets still make no third-party request.
set -uo pipefail

paths=(biolinks.php uninstall.php includes templates assets)
client='^includes/class-biolinks-instagram\.php:'
sync='^includes/class-biolinks-sync\.php:'

http="wp_(safe_)?remote_(get|post|head|request)[[:space:]]*\(|download_url[[:space:]]*\(|WP_Http|WpOrg\\\\Requests|Requests::|curl_init|curl_exec|curl_multi_exec|fsockopen|pfsockopen|stream_socket_client|(file_get_contents|fopen|readfile|copy)\([[:space:]]*['\"]https?://"

php_hits=$(grep -rnE "$http" --include='*.php' "${paths[@]}" 2>/dev/null | grep -v 'assets/vendor' \
  | grep -vE "$client" || true)

downloads=$(printf '%s\n' "$php_hits" | grep -E "$sync" | grep -cE 'download_url[[:space:]]*\(' || true)
php_hits=$(printf '%s\n' "$php_hits" | grep -vE "${sync}[0-9]+:[[:space:]]*\\\$tmp = download_url\(" | grep -v '^$' || true)
if [ "$downloads" -gt 1 ]; then
  php_hits="$php_hits
includes/class-biolinks-sync.php calls download_url() $downloads times, only import_image() may"
fi

import_body=$(awk '/function import_image\(/,/^    }$/' includes/class-biolinks-sync.php)
if [ "$downloads" -eq 1 ] && ! printf '%s\n' "$import_body" | grep -qE 'download_url[[:space:]]*\('; then
  php_hits="$php_hits
includes/class-biolinks-sync.php calls download_url() outside import_image()"
fi

client_hosts=$(grep -noE "[a-zA-Z][a-zA-Z0-9+.-]*://[^/'\"[:space:]]*" includes/class-biolinks-instagram.php 2>/dev/null \
  | grep -vE '^[0-9]+:https://graph\.(instagram|facebook)\.com$' || true)
if [ -n "$client_hosts" ]; then
  php_hits="$php_hits
includes/class-biolinks-instagram.php names a host other than https://graph.instagram.com or https://graph.facebook.com:
$client_hosts"
fi

# A URL split across literals ('https:' . '//host') would slip past the host check above.
split_hosts=$(grep -nE "['\"]//" includes/class-biolinks-instagram.php 2>/dev/null || true)
if [ -n "$split_hosts" ]; then
  php_hits="$php_hits
includes/class-biolinks-instagram.php has a string starting with //, which may build a URL to another host:
$split_hosts"
fi

asset_hits=$(grep -rnE "src=['\"]https?://|@import[[:space:]]+url\(['\"]?https?://|(^|[^_[:alnum:]])url\(['\"]?https?://|fetch\(['\"]https?://|XMLHttpRequest|navigator\.sendBeacon\(['\"]https?://" \
  --include='*.php' --include='*.js' --include='*.css' "${paths[@]}" 2>/dev/null | grep -v 'assets/vendor' || true)

if [ -n "$php_hits$asset_hits" ]; then
  printf 'FAIL  external network access outside the Instagram sync:\n%s\n%s\n' "$php_hits" "$asset_hits" >&2
  exit 1
fi

printf 'ok    no external HTTP call outside assets/vendor, the Instagram client (graph.instagram.com, graph.facebook.com) and import_image()\n'
