#!/usr/bin/env bash
# WP0: collision scans between kernels that could share one PHP process (decision 39).
# Usage: collision-scans.sh <wp0 dir> <out dir>
#   <wp0 dir>/dxp6            Exponential Platform DXP 6.x install (vendor/ and src/)
#   <wp0 dir>/wp/web/wp       WordPress core
#   <wp0 dir>/trees/exponential   Exponential legacy kernel
#   <wp0 dir>/trees/{laravel,drupal,codeigniter}/vendor   Composer installs of each framework
set -u
W=${1:?wp0 dir}
OUT=${2:?out dir}
PHP=${PHP:-php}
SCAN="$PHP $(dirname "$0")/../../bin/mkb-scan"
mkdir -p "$OUT"

sym() { # label, roots...
  local label=$1; shift
  [ -f "$OUT/$label.json" ] || nice -n 10 $SCAN symbols "$label" "$OUT/$label.json" "$@" | tee -a "$OUT/symbols.txt"
}

sym dxp6 "$W/dxp6/vendor" "$W/dxp6/src"
sym wordpress "$W/wp/web/wp"
sym legacy "$W/trees/exponential"
sym laravel "$W/trees/laravel/vendor"
sym laravel-framework "$W/trees/laravel/vendor/laravel/framework/src"
sym drupal "$W/trees/drupal/vendor"
sym drupal-core "$W/trees/drupal/vendor/drupal/core"
sym codeigniter "$W/trees/codeigniter/vendor/codeigniter4/framework/system"
[ -d "$W/dxp5" ] && sym dxp5 "$W/dxp5/vendor" "$W/dxp5/src"
[ -d "$W/joomla/j6.2.2" ] && sym joomla "$W/joomla/j6.2.2"

pair() { # older newer
  $SCAN compare "$OUT/$1.json" "$OUT/$2.json" > "$OUT/$1--$2.txt"
  local code=$?
  $SCAN compare "$OUT/$1.json" "$OUT/$2.json" --json > "$OUT/$1--$2.json"
  printf '%-34s exit %d  %s\n' "$1 + $2" "$code" "$(head -1 "$OUT/$1--$2.txt")" | tee -a "$OUT/pairs.txt"
}

: > "$OUT/pairs.txt"
pair legacy wordpress
pair legacy laravel-framework
pair legacy drupal-core
pair legacy codeigniter
pair dxp6 wordpress
pair dxp6 legacy
pair wordpress drupal-core
pair wordpress laravel-framework
pair wordpress laravel
pair wordpress codeigniter
pair laravel-framework codeigniter
pair drupal-core laravel-framework
pair dxp6 laravel-framework
pair dxp6 laravel
pair dxp6 drupal-core
pair dxp6 codeigniter
[ -f "$OUT/dxp5.json" ] && [ -f "$OUT/joomla.json" ] && pair dxp5 joomla
[ -f "$OUT/joomla.json" ] && pair legacy joomla
[ -f "$OUT/joomla.json" ] && pair wordpress joomla
