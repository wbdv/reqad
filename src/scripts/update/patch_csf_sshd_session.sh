#!/bin/bash
# Make lfd see failed SSH logins again on OpenSSH 9.8 and later.
#
# From OpenSSH 9.8 on, each connection is handled by its own process, which logs
# as "sshd-session[pid]:" instead of "sshd[pid]:" (Rocky / Alma 9.8 ship 9.9p1).
# Every sshd pattern in csf's RegexMain.pm (14.24 and 15.00 alike) asks for
# "sshd\[\d+\]", so lfd read /var/log/secure but never counted a failure:
# LF_SSHD blocked nothing and LF_SSH_EMAIL_ALERT sent nothing. Found on v152
# (2026-11-20) after tens of thousands of failed root logins from one address.
#
# The fix makes "-session" optional in those patterns: sshd(?:-session)?\[\d+\],
# so older OpenSSH (EL8's 8.0) still matches and a server upgraded later is
# already covered - it is applied on every server, whatever its OpenSSH.
# New installs get it from the csf.tgz we host (repacked with the same edit).
#
# Backs the file up, checks it still compiles (only if it compiled before, so a
# csf broken for another reason is not blamed on this), rolls back otherwise,
# then restarts lfd so the new patterns are loaded. Idempotent; no-op without csf.

# CSF_ROOT lets this run against a copy of a csf tree for testing.
CSF_ROOT="${CSF_ROOT:-}"
CSF_LIBDIR=$CSF_ROOT/usr/local/csf/lib
FILE=$CSF_LIBDIR/ConfigServer/RegexMain.pm

[ -x "$CSF_ROOT/usr/sbin/csf" ] || exit 0          # csf not installed
if [ ! -f "$FILE" ]; then
	echo "csf sshd-session: $FILE missing, skipping (unrecognised csf layout)"
	exit 0
fi

# Old form left = still to do. Counted with fixed strings (grep -F) so the
# backslashes are literal, exactly as they are written in the Perl source.
OLD='sshd\[\d+\]'
NEW='sshd(?:-session)?\[\d+\]'
TODO=$(grep -cF "$OLD" "$FILE")
[ "$TODO" -gt 0 ] || exit 0

echo -n "Patch csf: lfd matches sshd-session log lines (OpenSSH 9.8+) "

BKP="${CSF_ROOT:-/root}/csf-sshd-session.bkp-$(date +%F-%H%M%S)"
mkdir -p "$BKP" && cp -a "$FILE" "$BKP/RegexMain.pm" || { echo "[ FAILED: cannot back up $FILE ]"; exit 1; }

COMPILED_BEFORE=0
perl -I"$CSF_LIBDIR" -c "$FILE" > /dev/null 2>&1 && COMPILED_BEFORE=1

# perl with quotemeta'd strings rather than sed: no escaping layers to get wrong.
OLD="$OLD" NEW="$NEW" perl -i -pe 'BEGIN { $o = quotemeta $ENV{OLD}; $n = $ENV{NEW} } s/$o/$n/g' "$FILE"

LEFT=$(grep -cF "$OLD" "$FILE")
if [ "$LEFT" -ne 0 ] || { [ "$COMPILED_BEFORE" = 1 ] && ! perl -I"$CSF_LIBDIR" -c "$FILE" > /dev/null 2>&1; }; then
	cp -a "$BKP/RegexMain.pm" "$FILE"
	echo "[ FAILED - ROLLED BACK ]"
	echo "  original restored from $BKP"
	exit 1
fi

# Only lfd holds the patterns in memory; the firewall rules are not touched.
if [ -z "$CSF_ROOT" ] && systemctl is-active --quiet lfd 2>/dev/null; then
	systemctl restart lfd > /dev/null 2>&1 || "$CSF_ROOT/usr/sbin/csf" --lfd restart > /dev/null 2>&1
fi

echo "[ OK ]"
echo "  $TODO sshd patterns in RegexMain.pm now also match sshd-session (original: $BKP)"
[ "$COMPILED_BEFORE" = 1 ] || echo "  note: RegexMain.pm did not compile before patching either, so that check could not verify anything"
exit 0
