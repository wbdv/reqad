#!/bin/bash
# Webmail (Roundcube): "Spam" / "Not spam" buttons and "Unsubscribe".
#
#   * markasjunk (ships with Roundcube): "Spam" moves the selected messages to
#     the spam folder (the one Dovecot flags \Junk, setup_special_use.sh - which
#     Roundcube picks up at each login), "Not spam" moves them back to INBOX.
#     No learning driver: the moves themselves teach SpamAssassin, through
#     Dovecot's IMAPSieve (setup_spam_learning.sh), the same as a mail app's.
#   * reqad_unsubscribe (ours, packaged in scripts/mail/roundcube/reqad_unsubscribe/,
#     since Roundcube is not in the rpm): a message with a List-Unsubscribe
#     header gets an "Unsubscribe" bar - one click (RFC 8058, the server makes
#     the request), an email, or the sender's page in a new tab. See the
#     plugin's own header for the rules.
#
# Both are switched on by a marked block at the end of config.inc.php (a plugin
# already in the plugins list is not added twice; one that is missing from
# Roundcube's plugins folder is left out).
#
# Usage: setup_webmail_mail_tools.sh [--apply|--remove]   (default --apply;
#        post_reqad_install.sh runs it on every update, after update_roundcube.sh)

set -u
export LC_ALL=C

R=/usr/local/reqad
RC=$R/roundcubemail
CONFIG=$RC/config/config.inc.php
SRC=$R/scripts/mail/roundcube/reqad_unsubscribe
DEST=$RC/plugins/reqad_unsubscribe
BEGIN='// --- Reqad: Spam / Not spam buttons and Unsubscribe (scripts/update/setup_webmail_mail_tools.sh) ---'
END='// --- end Reqad Spam / Not spam buttons and Unsubscribe ---'
say() { echo "webmail mail tools: $*"; }

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }

MODE=apply
case "${1:-}" in
    ''|--apply) MODE=apply ;;
    --remove)   MODE=remove ;;
    *) echo "usage: $0 [--apply|--remove]" >&2; exit 2 ;;
esac

if [ ! -f "$CONFIG" ]; then
    say "Roundcube is not installed ($CONFIG missing) - nothing to do"
    exit 0
fi

php_ok() {      # -n: no php.ini (the ionCube loader crashes `php -l` on some versions)
    local php
    for php in /opt/reqad/php-current/usr/bin/php php82 php83 php81 php /usr/bin/php; do
        if command -v "$php" >/dev/null 2>&1; then
            "$php" -n -l "$1" >/dev/null 2>&1
            return $?
        fi
    done
    return 0
}

if [ "$MODE" = remove ]; then
    if grep -qxF "$BEGIN" "$CONFIG"; then
        cp -a "$CONFIG" "$CONFIG.bak-$(date +%Y%m%d-%H%M%S)"
        sed -i "\|^$BEGIN\$|,\|^$END\$|d" "$CONFIG"
    fi
    rm -rf "$DEST"
    say "removed (markasjunk stays if the plugins list itself names it)"
    exit 0
fi

[ -f "$SRC/reqad_unsubscribe.php" ] || { say "packaged copy missing at $SRC, skipping"; exit 0; }

# 1. our plugin, replaced as a whole folder (files that left the package go)
if ! diff -rq "$SRC" "$DEST" >/dev/null 2>&1; then
    rm -rf "$DEST.new"
    cp -r "$SRC" "$DEST.new"
    chown -R reqad:reqad "$DEST.new"
    find "$DEST.new" -type d -exec chmod 0755 {} +
    find "$DEST.new" -type f -exec chmod 0644 {} +
    rm -rf "$DEST.old"
    [ -d "$DEST" ] && mv "$DEST" "$DEST.old"
    mv "$DEST.new" "$DEST"
    rm -rf "$DEST.old"
    say "plugin reqad_unsubscribe installed"
fi

# 2. the config block
block="$BEGIN
// markasjunk: Spam moves to the \\Junk folder, Not spam back to INBOX; Dovecot
// teaches SpamAssassin from the moves (setup_spam_learning.sh), so no driver.
// reqad_unsubscribe: the Unsubscribe bar of mailing list messages.
foreach (['markasjunk', 'reqad_unsubscribe'] as \$reqad_plugin) {
    if (is_dir(__DIR__ . '/../plugins/' . \$reqad_plugin) && !in_array(\$reqad_plugin, \$config['plugins'] ?? [], true)) {
        \$config['plugins'][] = \$reqad_plugin;
    }
}
unset(\$reqad_plugin);
$END"
cur=$(sed -n "\|^$BEGIN\$|,\|^$END\$|p" "$CONFIG")
if [ "$cur" != "$block" ]; then
    new="$CONFIG.mt-new"
    sed "\|^$BEGIN\$|,\|^$END\$|d" "$CONFIG" > "$new" && printf '\n%s\n' "$block" >> "$new"
    if ! grep -qxF "$BEGIN" "$new" || ! php_ok "$new"; then
        rm -f "$new"
        say "config check failed - $CONFIG left as it was" >&2
        exit 0
    fi
    cp -a "$CONFIG" "$CONFIG.bak-$(date +%Y%m%d-%H%M%S)"
    cat "$new" > "$CONFIG"
    rm -f "$new"
    say "Spam / Not spam buttons and Unsubscribe switched on in $CONFIG"
fi
exit 0
