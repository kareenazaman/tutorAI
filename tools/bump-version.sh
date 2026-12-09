#!/bin/sh
# Bump the cache-busting version everywhere it lives, so browsers never keep old CSS/JS:
#   config.js (version), every HTML ?v=…, and the @import lines in assets/css/main.css
# Usage (from the project folder):  sh tools/bump-version.sh 1.6.6
set -e
NEW="$1"
[ -n "$NEW" ] || { echo "usage: sh tools/bump-version.sh <new version, e.g. 1.6.6>"; exit 1; }
cd "$(dirname "$0")/.."
OLD=$(sed -n "s/^  version: '\([0-9.]*\)',/\1/p" assets/js/core/config.js)
sed -i.bak "s/^  version: '$OLD',/  version: '$NEW',/" assets/js/core/config.js
find . -name '*.html' -not -path './.git/*' -exec sed -i.bak -E "s/\?v=[0-9]+\.[0-9]+\.[0-9]+/?v=$NEW/g" {} +
sed -i.bak -E "s/(\.css)\?v=[0-9]+\.[0-9]+\.[0-9]+/\1?v=$NEW/g" assets/css/main.css
find . -name '*.bak' -not -path './.git/*' -delete
echo "version $OLD -> $NEW"
