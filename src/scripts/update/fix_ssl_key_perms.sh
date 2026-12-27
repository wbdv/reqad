#!/bin/bash
# Private keys of certificates installed by hand: not readable by everyone.
#
# 2087's SSL page (Add or replace > Use your own) wrote the site's key to
# /etc/ssl/certs/<domain>_privkey.pem with the mode a new file gets, 0644, in a
# folder everyone may enter. ssl_custom_install() now writes keys 0600 (a file
# already there keeps its group); this fixes the ones made before.
#
# Only regular files named <domain>_privkey.pem right in that folder that
# others have any right on: those rights are taken away, owner and group stay.
# The web servers and Dovecot read keys as root. Exim reads them as exim, so a
# key its configuration names (sni_keys.db, exim.conf) gets root:exim 0640, as
# scripts/update_email_sni does. Nothing is reloaded. Symlinks are left alone.
# Safe to call from post_reqad_install.sh and safe to re-run.
#
#   --dry-run   only list what would change

DRY=no
[ "$1" = "--dry-run" ] && DRY=yes

DIR=$(readlink -f /etc/ssl/certs) && [ -d "$DIR" ] || exit 0

changed=0
while IFS= read -r -d '' f; do
    name=${f##*/}
    # domain names only
    [[ "$name" =~ ^[A-Za-z0-9]([A-Za-z0-9.-]*[A-Za-z0-9])?_privkey\.pem$ ]] || continue
    exim=no
    if getent group exim >/dev/null && grep -rqsF -- "/$name" /etc/exim; then
        exim=yes
    fi
    was=$(stat -c '%U:%G %a' "$f")
    if [ "$DRY" = yes ]; then
        echo "fix_ssl_key_perms: would close $f to other users ($was)"
    elif [ "$exim" = yes ]; then
        chmod o= "$f" && chown root:exim "$f" && chmod 0640 "$f" || continue
    else
        chmod o= "$f" || continue
    fi
    [ "$DRY" = yes ] || echo "fix_ssl_key_perms: $f closed to other users (was $was)"
    changed=$((changed + 1))
done < <(find "$DIR" -maxdepth 1 -type f -name '*_privkey.pem' -perm /007 -print0 2>/dev/null)

if [ "$DRY" = yes ]; then
    echo "fix_ssl_key_perms: $changed file(s) would change"
elif [ "$changed" -gt 0 ]; then
    echo "fix_ssl_key_perms: $changed private key file(s) fixed"
fi
exit 0
