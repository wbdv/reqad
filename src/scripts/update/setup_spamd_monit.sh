#!/bin/bash
# Let monit watch spamd for exim's sake.
#
#   setup_spamd_monit.sh [install]  -> write /etc/monit.d/reqad-spamd when exim
#                                      scans with SpamAssassin, else take it out
#                                      (post-install, every update)
#   setup_spamd_monit.sh remove     -> take it out
#   setup_spamd_monit.sh status     -> watching | monit-stopped | not-loaded |
#                                      missing | no-monit | not-scanning
#
# Exim asks spamd about every incoming message while the sender waits. A spamd
# that accepts connections but never answers (all children stuck, the process
# frozen) made every message wait up to the time limit, and the connections
# piled up until exim took no more mail - what a hung clamd did on s10 on
# 2026-12-24. Exim now skips the scan while /run/reqad-spamd-paused exists
# (setup_spam_score_logging.sh writes that rule), and monit creates the file
# after two failed PINGs in a row (about 1.5 minutes) and removes it at the first
# answer. After about 7 minutes without an answer it asks systemd for ONE
# restart of spamd, without waiting for it (--no-block), so a spamd that
# cannot be stopped never holds monit's other checks up.
#
# The file in /etc/monit.d is ours alone: the admin's own checks (custom...)
# are never touched, and the service has its own name (reqad-spamd).
# Idempotent: nothing is written or reloaded when the file is already right.
set -uo pipefail

DST=/etc/monit.d/reqad-spamd
FLAG=/run/reqad-spamd-paused
MONITRC=/etc/monitrc
SERVICE=reqad-spamd
EXIMCONF=/etc/exim/exim.conf
MARK='  # SpamAssassin — inbound mail only.'

[ "$(id -u)" -eq 0 ] || { echo "setup_spamd_monit: must run as root" >&2; exit 1; }

have_monit() { [ -x /usr/bin/monit ]; }

# exim scans with spamd: our block is in exim.conf and spamd is installed
scanning() {
    grep -qF "$MARK" "$EXIMCONF" 2>/dev/null || return 1
    [ -x /usr/bin/spamd ] || return 1
    # no pipe into grep -q: with pipefail its early exit fails the pipeline
    [ -n "$(systemctl list-unit-files spamassassin.service --no-legend 2>/dev/null)" ]
}

monit_reload() {
    systemctl is-active --quiet monit || return 0
    systemctl reload monit >/dev/null 2>&1 || /usr/bin/monit reload >/dev/null 2>&1 || :
}

check_text() {
    cat <<'EOF'
# Reqad: keeps a hung spamd from holding up incoming mail.
# Written by /usr/local/reqad/scripts/update/setup_spamd_monit.sh on every
# update - changes here are lost. Your own checks belong in another file.
#
# While spamd does not answer, /run/reqad-spamd-paused exists and exim
# delivers incoming mail without a spam scan instead of waiting for spamd.
# The file goes as soon as spamd answers again. After about 7 minutes without
# an answer, spamd is restarted once.
check process reqad-spamd matching "bin/spamd( |$)"
    if does not exist then alert
    if failed host 127.0.0.1 port 783 type tcp protocol spamassassin with timeout 10 seconds for 2 cycles
        then exec "/bin/touch /run/reqad-spamd-paused"
        else if succeeded then exec "/bin/rm -f /run/reqad-spamd-paused"
    if failed host 127.0.0.1 port 783 type tcp protocol spamassassin with timeout 10 seconds for 10 cycles
        then exec "/usr/bin/systemctl restart --no-block spamassassin.service"
EOF
}

do_remove() {
    if [ -f "$DST" ]; then
        rm -f "$DST"
        have_monit && /usr/bin/monit -t >/dev/null 2>&1 && monit_reload
        echo "removed $DST"
    fi
    # nothing would ever remove a pause left behind
    rm -f "$FLAG"
}

case "${1:-install}" in
install)
    if ! have_monit; then echo "setup_spamd_monit: monit is not installed, nothing to do"; exit 0; fi
    if ! scanning; then do_remove; echo "setup_spamd_monit: exim does not scan with spamd, nothing to watch"; exit 0; fi
    new=$(mktemp) || exit 1
    trap 'rm -f "$new"' EXIT
    check_text > "$new"
    install -d -m 0755 /etc/monit.d
    if [ -f "$DST" ] && cmp -s "$new" "$DST"; then
        echo "setup_spamd_monit: $DST unchanged"
    else
        old=""
        if [ -f "$DST" ]; then old=$(mktemp); cp -a "$DST" "$old"; fi
        install -m 0644 "$new" "$DST"
        # the whole configuration must still load, else monit would keep
        # running on the old one and refuse its next restart
        if ! err=$(/usr/bin/monit -t 2>&1); then
            if [ -n "$old" ]; then cat "$old" > "$DST"; rm -f "$old"; else rm -f "$DST"; fi
            echo "setup_spamd_monit: monit refused the configuration with $DST, left as it was: $err" >&2
            exit 1
        fi
        [ -n "$old" ] && rm -f "$old"
        monit_reload
        echo "setup_spamd_monit: installed $DST"
    fi
    grep -qE '^[[:space:]]*include[[:space:]]+/etc/monit\.d/\*' "$MONITRC" 2>/dev/null \
        || echo "setup_spamd_monit: warning: $MONITRC does not include /etc/monit.d/*, so monit does not read $DST" >&2
    ;;
remove)
    do_remove
    ;;
status)
    if ! scanning; then echo not-scanning
    elif ! have_monit; then echo no-monit
    elif [ ! -f "$DST" ]; then echo missing
    elif ! systemctl is-active --quiet monit; then echo monit-stopped
    elif /usr/bin/monit summary "$SERVICE" >/dev/null 2>&1; then echo watching
    else echo not-loaded
    fi
    ;;
*) echo "usage: $0 [install|remove|status]" >&2; exit 2 ;;
esac
exit 0
