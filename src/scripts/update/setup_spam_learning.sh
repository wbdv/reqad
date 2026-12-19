#!/bin/bash
# SpamAssassin learns from what mailbox owners move in and out of the spam folder.
#
# A message moved (or copied) INTO the spam folder - webmail's "Spam" button,
# or any mail app's junk button / drag and drop - is learned as spam for its
# hosting account; one moved OUT of it (webmail's "Not spam", or dragged to
# another folder) as not spam. Moving it to the trash teaches nothing. The
# Bayes database is the account's own (~/.spamassassin/bayes_*), the one spamd
# uses when it scans that account's mail (setup_spam_score_logging.sh), so the
# account's spam scores get better as its mailboxes sort their mail.
#
# How (measured on Dovecot 2.4.5 / SpamAssassin 3.4.6):
#   * IMAPSieve: /etc/dovecot/conf.d/95-reqad-spam-learn.conf runs
#     /var/lib/reqad/sieve/learn/learn-spam.sieve for copies into "spam" / "Junk"
#     and learn-ham.sieve for copies out of them (imapsieve_from; a mailbox with
#     its folders under INBOX - setup_dovecot_inbox_compat.sh --layout=inbox -
#     needs the INBOX.spam names there too). cause = copy only.
#   * The scripts pipe the message to reqad-sa-learn (in sieve_pipe_bin_dir,
#     /var/lib/reqad/sieve/bin; the panel's "Pipe to a program" list hides
#     reqad-*). It runs as the account inside the imap process and only puts the
#     message in ~/.spamassassin/reqad-learn/ - sa-learn itself cannot start
#     there (imap's 256 MB vsz_limit: perl fails to map its modules).
#   * It leaves a file in /var/lib/reqad/sa-learn/pending (1733, like /tmp; the
#     file's OWNER says whose queue to look at). reqad-sa-learn.path starts
#     reqad-sa-learn.service (root), which runs `reqad-sa-learn --drain` AS each
#     such account (runuser, nice, idle I/O): sa-learn over its queue, oldest
#     first, so "spam" then "not spam" of the same message ends as not spam.
#     Root never reads or writes inside a home.
#   * Messages over 1 MB are not learned; at most 5000 wait per account.
#
# Needs Pigeonhole delivery (90-sieve.conf), the imap_sieve plugins, sa-learn
# and the pipe folder from setup_sieve_pipe.sh (run before this one).
#
# Usage: setup_spam_learning.sh [--apply|--status|--remove]   (default --apply)
#   --apply   install / bring up to date (post_reqad_install.sh, every update);
#             reloads dovecot only when its config file changed, rolls back if
#             dovecot refuses it
#   --status  print "learning=<on|off>" and the accounts with messages waiting
#   --remove  take it all out (the queues left in homes are only files; the
#             accounts' Bayes data stays)

set -u
export LC_ALL=C

R=/usr/local/reqad
SRC=$R/scripts/mail/spam-learn
CONF=/etc/dovecot/conf.d/95-reqad-spam-learn.conf
SIEVE_CONF=/etc/dovecot/conf.d/90-sieve.conf
LEARN_DIR=/var/lib/reqad/sieve/learn
BIN_DIR=/var/lib/reqad/sieve/bin
PROG=$BIN_DIR/reqad-sa-learn
STATE=/var/lib/reqad/sa-learn
PENDING=$STATE/pending
UNITS="reqad-sa-learn.path reqad-sa-learn.service"
STAMP=$(date +%Y%m%d-%H%M%S)

say() { echo "spam learning: $*"; }

[ "$(id -u)" -eq 0 ] || { echo "ERROR: must run as root" >&2; exit 1; }

MODE=apply
case "${1:-}" in
    ''|--apply) MODE=apply ;;
    --status)   MODE=status ;;
    --remove)   MODE=remove ;;
    *) echo "usage: $0 [--apply|--status|--remove]" >&2; exit 2 ;;
esac

dovecot_reload() {
    systemctl reload dovecot 2>/dev/null || systemctl restart dovecot
}

if [ "$MODE" = status ]; then
    if [ -f "$CONF" ] && systemctl is-enabled reqad-sa-learn.path >/dev/null 2>&1; then
        echo "learning=on"
    else
        echo "learning=off"
    fi
    n=$(find "$PENDING" -mindepth 1 -maxdepth 1 2>/dev/null | wc -l)
    echo "waiting=$n"
    exit 0
fi

if [ "$MODE" = remove ]; then
    systemctl disable --now reqad-sa-learn.path >/dev/null 2>&1
    systemctl stop reqad-sa-learn.service >/dev/null 2>&1
    for u in $UNITS; do rm -f "/etc/systemd/system/$u"; done
    systemctl daemon-reload
    if [ -f "$CONF" ]; then
        rm -f "$CONF"
        if doveconf -n >/dev/null 2>&1; then
            dovecot_reload && say "dovecot config removed and reloaded"
        fi
    fi
    rm -rf "$LEARN_DIR" "$STATE"
    rm -f "$PROG"
    say "removed"
    exit 0
fi

# ---- apply ----------------------------------------------------------------

if [ ! -f "$SIEVE_CONF" ]; then
    say "no $SIEVE_CONF (server not on Pigeonhole delivery), nothing to do"
    exit 0
fi
for f in /usr/lib64/dovecot/lib95_imap_sieve_plugin.so /usr/lib64/dovecot/sieve/lib90_sieve_imapsieve_plugin.so \
         /usr/lib64/dovecot/sieve/lib90_sieve_extprograms_plugin.so; do
    [ -f "$f" ] || { say "$f missing (dovecot-pigeonhole too old?), nothing to do"; exit 0; }
done
command -v sa-learn >/dev/null 2>&1 || { say "no sa-learn (SpamAssassin not installed), nothing to do"; exit 0; }
for f in reqad-sa-learn learn-spam.sieve learn-ham.sieve 95-reqad-spam-learn.conf $UNITS; do
    [ -f "$SRC/$f" ] || { say "packaged file $SRC/$f missing, skipping"; exit 0; }
done
bindir=$(doveconf -h sieve_pipe_bin_dir 2>/dev/null)
if [ "$bindir" != "$BIN_DIR" ]; then
    say "sieve_pipe_bin_dir is '${bindir}', not $BIN_DIR (run setup_sieve_pipe.sh first), nothing to do"
    exit 0
fi
if ! doveconf -n 2>/dev/null | grep -qE '^namespace inbox \{'; then
    say "dovecot has no 'namespace inbox', not adding the spam folder scripts"
    exit 0
fi

# program, wake-up folder, units
mkdir -p "$BIN_DIR"
install -m 0755 -o root -g root "$SRC/reqad-sa-learn" "$PROG.new" && mv -f "$PROG.new" "$PROG"
mkdir -p "$PENDING"
chown root:root "$STATE" "$PENDING"
chmod 0711 "$STATE"
chmod 1733 "$PENDING"

units_changed=0
for u in $UNITS; do
    if ! cmp -s "$SRC/$u" "/etc/systemd/system/$u"; then
        install -m 0644 -o root -g root "$SRC/$u" "/etc/systemd/system/$u"
        units_changed=1
    fi
done
[ "$units_changed" -eq 1 ] && systemctl daemon-reload

# Sieve scripts, compiled here: the imap process runs as the account and cannot
# write a .svbin into this folder, so it would compile them on every move.
mkdir -p "$LEARN_DIR"
compile=0
for s in learn-spam learn-ham; do
    if ! cmp -s "$SRC/$s.sieve" "$LEARN_DIR/$s.sieve"; then
        install -m 0644 "$SRC/$s.sieve" "$LEARN_DIR/$s.sieve"
        compile=1
    fi
    [ -f "$LEARN_DIR/$s.svbin" ] || compile=1
done
chown -R dovecot:dovecot "$LEARN_DIR"
chmod 0755 "$LEARN_DIR"

# dovecot config (the scripts need the imapsieve plugin loaded to compile)
conf_changed=0
if ! cmp -s "$SRC/95-reqad-spam-learn.conf" "$CONF"; then
    [ -f "$CONF" ] && cp -a "$CONF" "$CONF.bak-$STAMP"
    install -m 0644 -o root -g root "$SRC/95-reqad-spam-learn.conf" "$CONF"
    if ! doveconf -n >/dev/null 2>&1; then
        say "doveconf refused $CONF - rolling back" >&2
        if [ -f "$CONF.bak-$STAMP" ]; then mv -f "$CONF.bak-$STAMP" "$CONF"; else rm -f "$CONF"; fi
        exit 1
    fi
    conf_changed=1
fi

if [ "$compile" -eq 1 ] || [ "$conf_changed" -eq 1 ]; then
    for s in learn-spam learn-ham; do
        if ! sievec -c /etc/dovecot/dovecot.conf "$LEARN_DIR/$s.sieve" "$LEARN_DIR/$s.svbin" >/dev/null 2>&1; then
            say "sievec could not compile $LEARN_DIR/$s.sieve:" >&2
            sievec -c /etc/dovecot/dovecot.conf "$LEARN_DIR/$s.sieve" "$LEARN_DIR/$s.svbin" >&2
        fi
    done
    chown -R dovecot:dovecot "$LEARN_DIR"
fi
# the imap process (the account) must read the binaries: sievec writes them 0600
chmod 0644 "$LEARN_DIR"/*.sieve "$LEARN_DIR"/*.svbin 2>/dev/null

if [ "$conf_changed" -eq 1 ]; then
    if ! dovecot_reload; then
        say "dovecot did not take the new config - rolling back" >&2
        if [ -f "$CONF.bak-$STAMP" ]; then mv -f "$CONF.bak-$STAMP" "$CONF"; else rm -f "$CONF"; fi
        systemctl restart dovecot
        exit 1
    fi
    say "dovecot config written and reloaded"
fi

systemctl enable --now reqad-sa-learn.path >/dev/null 2>&1 || say "could not start reqad-sa-learn.path" >&2
say "on (moves into / out of the spam folder teach SpamAssassin, per account)"
exit 0
