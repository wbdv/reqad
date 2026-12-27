#!/bin/bash
# Browser caching for the newer static file types on existing nginx vhosts.
#
# The site vhosts where nginx runs PHP itself (templates nginx_php-fpm,
# adddomain, convert_apache_to_nginx.sh, an app taken off a site) had
#     location ~* \.(js|css|png|jpg|jpeg|gif|ico|woff2)$ { expires max; ... }
# so WebP / AVIF images, SVG and WOFF fonts got no Expires / Cache-Control and
# browsers asked for them again on every page. New vhosts list
#     js|css|png|jpg|jpeg|gif|ico|woff2|woff|webp|avif|svg
# (the list the nginx-in-front-of-Apache vhosts already had); this widens the
# old line in the vhosts already on disk. Only that exact line changes, so the
# block's own lines (try_files, log_not_found) stay as they are.
#
# A vhost with a location of its own for one of the new types (an admin's
# rule for svg or webp, say) is left alone and reported: regex locations
# match in file order, so the wider line could take those files from it.
#
# Changed files are backed up first; when nginx -t fails, all are put back.
# Runs on every update; idempotent.
# Usage: setup_static_cache.sh [--dry-run]

if [ "$(id -u)" -ne 0 ]; then
    echo "This script must be run as root"
    exit 1
fi

DRY=0
for a in "$@"; do
    case "$a" in
        --dry-run) DRY=1 ;;
        *) echo "Usage: $0 [--dry-run]"; exit 1 ;;
    esac
done

say() { echo "  static file caching: $*"; }

CONF_DIR=/etc/nginx/conf.d
BACKUP_DIR=/var/lib/reqad/vhost-backups/static-cache-$(date +%Y%m%d%H%M%S)

if [ ! -d "$CONF_DIR" ] || ! command -v nginx >/dev/null 2>&1; then
    say "no nginx, nothing to do"
    exit 0
fi
if ! nginx -t >/dev/null 2>&1; then
    say "nginx -t already fails, vhosts left alone"
    exit 1
fi

OUT=$(python3 - "$CONF_DIR" "$BACKUP_DIR" "$DRY" <<'PY'
import os, re, sys, shutil

conf_dir, backup_dir, dry = sys.argv[1], sys.argv[2], sys.argv[3] == '1'

OLD = re.compile(
    r'^([ \t]*location[ \t]+~\*[ \t]+\\\.\(js\|css\|png\|jpg\|jpeg\|gif\|ico\|woff2)\)\$([ \t]*\{)',
    re.M)
NEW = r'\1|woff|webp|avif|svg)$\2'
# any other location naming one of the new types
OWN = re.compile(r'^[ \t]*location\b[^{\n]*\b(webp|avif|svgz?|woff)\b', re.M | re.I)

for name in sorted(os.listdir(conf_dir)):
    path = os.path.join(conf_dir, name)
    if not name.endswith('.conf') or not os.path.isfile(path) or os.path.islink(path):
        continue
    with open(path) as f:
        orig = f.read()
    if not OLD.search(orig):
        continue
    if OWN.search(orig):
        print('skip', path)
        continue
    new = OLD.sub(NEW, orig)
    if new == orig:
        continue
    print('change', path)
    if dry:
        continue
    os.makedirs(backup_dir, mode=0o700, exist_ok=True)
    shutil.copy2(path, os.path.join(backup_dir, name))
    st = os.stat(path)
    with open(path, 'w') as f:
        f.write(new)
    os.chown(path, st.st_uid, st.st_gid)
    os.chmod(path, st.st_mode & 0o7777)
PY
)
RC=$?
if [ $RC -ne 0 ]; then
    say "could not read the vhosts (python3 exit $RC)"
    exit 1
fi

CHANGED=$(printf '%s\n' "$OUT" | awk '$1 == "change" {print $2}')
SKIPPED=$(printf '%s\n' "$OUT" | awk '$1 == "skip" {print $2}')
N=$(printf '%s' "$CHANGED" | grep -c .)

for f in $SKIPPED; do
    say "left $f alone: it has its own location for webp/avif/svg/woff"
done

if [ "$N" = 0 ]; then
    say "nginx vhosts already up to date"
    exit 0
fi

if [ "$DRY" = 1 ]; then
    say "would add webp/avif/svg/woff to the cached types in $N nginx vhost(s):"
    printf '    %s\n' $CHANGED
    exit 0
fi

if nginx -t >/dev/null 2>&1; then
    systemctl is-active --quiet nginx && systemctl reload nginx
    say "added webp/avif/svg/woff to the cached types in $N nginx vhost(s), backups in $BACKUP_DIR"
else
    say "nginx -t failed, putting the vhosts back from $BACKUP_DIR"
    for f in $CHANGED; do
        cp -a "$BACKUP_DIR/$(basename "$f")" "$f"
    done
    nginx -t
    exit 1
fi
